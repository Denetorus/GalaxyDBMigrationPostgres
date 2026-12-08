<?php
declare(strict_types=1);

use Galaxy\DBMigration\MigrationFiles;
use Galaxy\DBMigration\PhpSchemaGenerator;
use Galaxy\DBMigration\SchemaPlanner;
use Galaxy\DBMigrationPostgres\GMigratorPostgres;

$autoload = $argv[1] ?? dirname(__DIR__) . '/vendor/autoload.php';
require $autoload;
if (isset($argv[1])) {

    foreach ([SchemaPlanner::class, GMigratorPostgres::class] as $class) {
        $file = str_replace('\\', '/', (new ReflectionClass($class))->getFileName());
        if (!str_contains($file, '/vendor/denetorus/galaxy-db-migration')) {
            throw new RuntimeException('Installed acceptance requires Composer consumer classes, no source override.');
        }
    }

}
$checks = 0;
function verifyCondition(bool $ok, string $label): void
{

    global $checks;
    if (!$ok) {
        throw new LogicException($label);
    }
    $checks++;
    echo "PASS $label\n";

}

function verifyRejection(callable $run, string $reason): void
{

    try {
        $run();
    } catch (InvalidArgumentException | RuntimeException $error) {
        verifyCondition(str_contains($error->getMessage(), $reason), 'rejects ' . $reason);
        return;
    }
    throw new LogicException('Accepted invalid case: ' . $reason);

}

function writeFile(string $path, string $content): void
{
    if (file_put_contents($path, $content) !== strlen($content)) {
        throw new RuntimeException('Could not write test fixture.');
    }
}

try {

    $dsn = getenv('GALAXY_ACCEPTANCE_DSN') ?: '';
    if (!preg_match(
            '/\Apgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=(galaxy_migration_acceptance_[a-f0-9]+)\z/D',
            $dsn,
            $match
        )) {
        throw new RuntimeException('Use a dedicated empty local galaxy_migration_acceptance_<hex> database.');
    }
    $pdo = new PDO($dsn, getenv('GALAXY_ACCEPTANCE_USER') ?: '', getenv('GALAXY_ACCEPTANCE_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    if ($pdo->query('SELECT current_database()')->fetchColumn() !== $match[1]
        || $pdo->query("SELECT EXISTS (
            SELECT 1 FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
            WHERE n.nspname IN ('public', 'galaxy_migration')
        )")->fetchColumn()) {
        throw new RuntimeException('Acceptance requires an empty database.');
    }

    $dir = sys_get_temp_dir() . '/galaxy-migration-acceptance-' . bin2hex(random_bytes(8));
    if (!mkdir($dir, 0700)) {
        throw new RuntimeException('Could not create fixture directory.');
    }
    $queue = $dir . '/queue';
    $names = $dir . '/names';
    mkdir($queue, 0700);
    mkdir($names, 0700);
    $json = static fn (array $value): string => json_encode($value, JSON_THROW_ON_ERROR);
    $schema = ['templates' => [
            'record' => ['columns' => ['id' => ['type' => 'serial']], 'primaryKey' => ['id']],
            'withSource' => ['template' => 'record', 'columns' => [
                    'src' => ['type' => 'string', 'nullable' => true],
                    'dst' => ['type' => 'integer', 'nullable' => true],
                ], 'indexes' => ['{table}_dst_idx' => ['dst']]],
        ], 'tables' => ['orders' => ['template' => 'withSource']]];
    $base = $json($schema);
    $hash = hash('sha256', $base);
    $expanded = SchemaPlanner::parseSchemaDefinition($base);
    verifyCondition(
        isset($expanded[
                'orders'
            ][
                'indexes'
            ][
                'orders_dst_idx'
            ])
        && $expanded[
            'orders'
        ][
            'columns'
        ][
            'id'
        ][
            'bits'
        ] === 32,
        'Nested templates, physical names and legacy type normalization'
    );
    $flat = $json(['tables' => $expanded]);
    verifyCondition(
        SchemaPlanner::buildSchemaDiffOperations(
            $base,
            $flat
        ) === []
        && PhpSchemaGenerator::generate(
            $base
        ) === PhpSchemaGenerator::generate(
            $flat
        ),
        'Equivalent templates and PHP metadata'
    );
    $cycle = $schema;
    $cycle['templates']['record']['template'] = 'withSource';
    verifyRejection(fn () => SchemaPlanner::parseSchemaDefinition($json($cycle)), 'Template cycle');
    $a = MigrationFiles::create($names, 'first', '{}');
    $b = MigrationFiles::create($names, 'second', '{}');
    verifyCondition(
        MigrationFiles::parseTimestamp(
            basename(
                $a
            )
        ) < MigrationFiles::parseTimestamp(
            basename(
                $b
            )
        ),
        'Generator UTC uniqueness'
    );

    $migrator = new GMigratorPostgres(connection: $pdo, migrationsDirectory: $queue);
    $first = $queue . '/20260101T000000Z_initial.json';
    $second = $queue . '/20260101T000001Z_transfer.json';
    $future = $flat;
    writeFile($second, $json(['base' => str_repeat('0', 64), 'schema' => $future]));
    writeFile($first, $json(['base' => null, 'schema' => $base]));
    verifyRejection(fn () => $migrator->executeMigrations(), 'Unexpected base SHA-256');
    verifyCondition(
        $migrator->readStoredSchema() === null
        && $pdo->query(
            "SELECT to_regclass('public.orders')"
        )->fetchColumn() === null,
        'Invalid later file blocks entire queue'
    );
    rename($second, $second . '.invalid');
    verifyCondition(count($migrator->getMigrationQueueStatus()['pending']) === 1, 'Read-only status shows pending');
    verifyCondition(!$migrator->executeMigrations()[0]['skipped'] && $migrator->executeMigrations()[0]['skipped'],
        'Initial creation and replay through public queue');

    $pdo->exec(
        "CREATE TABLE public.unmanaged (n numeric); CREATE VIEW public.unmanaged_view AS SELECT * FROM public.unmanaged"
    );
    verifyCondition(!$migrator->registerDatabaseSchema($base, $hash), 'Registration rechecks only managed tables');
    $pdo->exec('ALTER TABLE public.orders ADD COLUMN drift text');
    verifyRejection(fn () => $migrator->getMigrationQueueStatus(), 'Physical schema differs');
    $pdo->exec('ALTER TABLE public.orders DROP COLUMN drift');
    $pdo->exec("INSERT INTO public.orders(src,dst) VALUES ('0012',NULL),('3',13)");

    unset($expanded['orders']['columns']['src']);
    $target = $json(['tables' => $expanded]);
    $pair = ['table' => 'orders', 'from' => 'src', 'to' => 'dst', 'conversion' => 'decimalStringToInteger'];
    $copy = ['kind' => 'copyColumn', ...$pair, 'where' => 'targetIsNull'];
    $verify = ['kind' => 'verifyColumnCopy', ...$pair];
    $drop = ['kind' => 'dropColumn', 'table' => 'orders', 'column' => 'src'];
    verifyRejection(
        fn () => GMigratorPostgres::buildMigrationPlan(
            $base,
            $target,
            $json(
                [
                    'operations' => [
                        $copy,
                        $drop
                    ]
                ]
            )
        ),
        'Copy must be verified'
    );
    $ops = [$copy, $verify, $drop];
    $plan = GMigratorPostgres::buildMigrationPlan($base, $target, $json(['operations' => $ops]));
    $file = ['base' => $hash, 'schema' => $target, 'operations' => $ops];
    writeFile($second, $json($file));
    verifyRejection(fn () => $migrator->executeMigrations(), 'confirmation SHA-256');
    $file['confirmation'] = $plan['confirmation'];
    $bytes = $json($file);
    writeFile($second, $bytes);
    verifyRejection(fn () => $migrator->executeMigrations(), '1 mismatched rows');
    verifyCondition($migrator->readStoredSchema()['sha256'] === $hash
        && $pdo->query('SELECT dst FROM public.orders ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) === [null, 13]
        && count($migrator->getMigrationQueueStatus()['pending']) === 1, 'Failed transfer rolls back data, schema and journal');
    $pdo->exec("UPDATE public.orders SET dst=3 WHERE src='3'");
    $result = $migrator->executeMigrations();
    verifyCondition($result[0]['skipped'] && $result[1]['copies'][0]['updatedRows'] === 1
        && $pdo->query('SELECT dst FROM public.orders ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) === [12, 3],
        'Transfer fills only NULL and reports affected rows');
    $physical = $migrator->readDatabaseSchema(['orders']);
    verifyCondition(
        GMigratorPostgres::buildSchemaDiffSql(
            $physical,
            $target
        ) === []
        && GMigratorPostgres::buildSchemaDiffSql(
            $target,
            $physical
        ) === [],
        'Physical export matches applied target in both directions'
    );
    verifyCondition($pdo->query('SELECT count(*) FROM galaxy_migration.schema_state')->fetchColumn() === 1
        && count($migrator->getMigrationQueueStatus()['applied']) === 2, 'Single schema snapshot and complete journal');
    writeFile($second, $bytes . "\n");
    verifyRejection(fn () => $migrator->getMigrationQueueStatus(), 'differs from journal');
    writeFile($second, $bytes);
    $collision = $dir . '/collision';
    mkdir($collision, 0700);
    $migratorWithFiles = new GMigratorPostgres(connection: $pdo, migrationsDirectory: $queue);
    $latest = $migratorWithFiles->readStoredSchema();
    $next = $expanded;
    $next['orders']['columns']['dst']['nullable'] = true;
    $next['reserved'] = ['columns' => ['id' => ['type' => 'integer']]];
    $occupied = $queue . '/20260101T000002Z_reserved.json';
    writeFile($occupied, $json(['base' => $latest['sha256'], 'schema' => $json(['tables' => $next])]));
    $pdo->exec('CREATE SEQUENCE public.reserved');
    verifyRejection(fn () => $migratorWithFiles->executeMigrations(), 'public.reserved');
    rename($occupied, $collision . '/occupied.json');

    $data = $queue . '/20260101T000002Z_fill.json';
    $pdo->exec('INSERT INTO public.orders(dst) VALUES(NULL)');
    writeFile($data, $json(['base' => $latest['sha256'], 'schema' => null, 'operations' => [
                    ['kind' => 'backfillColumn', 'table' => 'orders', 'column' => 'dst', 'value' => 9, 'where' => 'isNull'],
                ]]));
    $result = $migratorWithFiles->executeMigrations();
    verifyCondition(
        $result[2]['backfills'][0]['updatedRows'] === 1 && $migratorWithFiles->readStoredSchema() === $latest
        && count(
            $migratorWithFiles->getMigrationQueueStatus()[
                'applied'
            ]
        ) === 3,
        'Data-only migration updates journal, not schema version'
    );


    // Public access to metadata is revoked without creating global roles or touching other databases.
    verifyCondition(!$pdo->query("SELECT EXISTS (
        SELECT 1 FROM pg_namespace n, LATERAL aclexplode(coalesce(n.nspacl, acldefault('n', n.nspowner))) a
        WHERE n.nspname='galaxy_migration' AND a.grantee=0 AND a.privilege_type IN ('USAGE','CREATE')
    )")->fetchColumn(), 'Migration metadata schema has no PUBLIC access');

    // Exercise existing legacy snapshot reads only inside a transaction that is always rolled back.
    $pdo->beginTransaction();
    try {

        $pdo->exec('ALTER TABLE galaxy_migration.schema_state RENAME TO preserved_schema_state');
        $pdo->exec(
            'CREATE TABLE galaxy_migration.versions AS SELECT version,config,sha256 '
            . 'FROM galaxy_migration.preserved_schema_state'
        );
        verifyCondition(
            $migratorWithFiles->readStoredSchema()[
                'sha256'
            ] === $latest[
                'sha256'
            ],
            'Existing versions snapshot is read, not an old API alias'
        );

    } finally {
        $pdo->rollBack();
    }
    verifyCondition($pdo->query("SELECT to_regclass('galaxy_migration.versions')")->fetchColumn() === null,
        'Legacy data fixture is rolled back');

    $current = $expanded;
    $current['orders']['columns']['dst']['default'] = 1;
    $current['orders']['uniqueKeys'] = ['orders_dst_uq' => ['dst']];
    $current['orders']['checks'] = ['orders_dst_ck' => ['column' => 'dst', 'operator' => '>', 'value' => 0]];
    $constraintsTarget = $json(['tables' => $current]);
    $constraints = $queue . '/20260101T000003Z_constraints.json';
    writeFile($constraints, $json(['base' => $latest['sha256'], 'schema' => $constraintsTarget, 'operations' => [
                    ['kind' => 'setDefault', 'table' => 'orders', 'column' => 'dst', 'value' => 1],
                    ['kind' => 'addUniqueKey', 'table' => 'orders', 'name' => 'orders_dst_uq'],
                    ['kind' => 'addCheck', 'table' => 'orders', 'name' => 'orders_dst_ck'],
                ]]));
    $pdo->exec("SET default_transaction_read_only=on");
    try {

        try {
            $migratorWithFiles->executeMigrations();
            throw new LogicException('Expected write protection.');
        } catch (PDOException $error) {
            verifyCondition($error->getCode() === '25006', 'Read-only connection rejects migration writes');
        }

    } finally {
        $pdo->exec("SET default_transaction_read_only=off");
    }
    verifyCondition($migratorWithFiles->readStoredSchema() === $latest
        && count($migratorWithFiles->getMigrationQueueStatus()['applied']) === 3,
        'Write protection leaves snapshot and journal unchanged');
    $pdo->exec('INSERT INTO public.orders(dst) VALUES(-1)');
    verifyRejection(fn () => $migratorWithFiles->executeMigrations(), '1 invalid rows');
    verifyCondition($migratorWithFiles->readStoredSchema() === $latest
        && !$pdo->query("SELECT EXISTS(SELECT 1 FROM pg_constraint WHERE conname='orders_dst_uq')")->fetchColumn()
        && count($migratorWithFiles->getMigrationQueueStatus()['applied']) === 3,
        'CHECK failure rolls back earlier DEFAULT, UNIQUE and journal writes');
    $pdo->exec('UPDATE public.orders SET dst=1 WHERE dst=-1');
    $migratorWithFiles->executeMigrations();
    verifyCondition(
        count(
            $migratorWithFiles->getMigrationQueueStatus()[
                'applied'
            ]
        ) === 4,
        'Defaults and constraints apply atomically'
    );
    $latest = $migratorWithFiles->readStoredSchema();

    $renamed = $current;
    $renamed['orders']['indexes'] = ['orders_dst_new_idx' => ['dst']];
    $renamed['orders']['uniqueKeys'] = ['orders_dst_new_uq' => ['dst']];
    $renamed['orders']['checks'] = ['orders_dst_new_ck' => $current['orders']['checks']['orders_dst_ck']];
    $renamed['orders']['columns']['id']['bits'] = 64;
    $renameTarget = $json(['tables' => $renamed]);
    writeFile($queue . '/20260101T000004Z_rename_widen.json', $json([
                'base' => $latest['sha256'], 'schema' => $renameTarget, 'operations' => [
                    ['kind' => 'renameIndex', 'table' => 'orders', 'from' => 'orders_dst_idx', 'to' => 'orders_dst_new_idx'],
                    ['kind' => 'renameConstraint', 'table' => 'orders', 'from' => 'orders_dst_uq', 'to' => 'orders_dst_new_uq'],
                    ['kind' => 'renameConstraint', 'table' => 'orders', 'from' => 'orders_dst_ck', 'to' => 'orders_dst_new_ck'],
                    ['kind' => 'alterColumnType', 'table' => 'orders', 'column' => 'id',
                        'to' => ['type' => 'integer', 'bits' => 64], 'conversion' => 'widenInteger'],
                ],
            ]));
    $migratorWithFiles->executeMigrations();
    verifyCondition(
        count($migratorWithFiles->getMigrationQueueStatus()['applied']) === 5
        && $pdo->query(
            "SELECT data_type FROM information_schema.columns WHERE table_schema='public' "
            . "AND table_name='orders' AND column_name='id'"
        )->fetchColumn() === 'bigint',
        'Rename constraints and index, widen generated primary key'
    );

    $latest = $migratorWithFiles->readStoredSchema();
    $dropOps = [
        ['kind' => 'dropIndex', 'table' => 'orders', 'name' => 'orders_dst_new_idx'],
        ['kind' => 'dropUniqueKey', 'table' => 'orders', 'name' => 'orders_dst_new_uq'],
        ['kind' => 'dropCheck', 'table' => 'orders', 'name' => 'orders_dst_new_ck'],
        ['kind' => 'dropTable', 'table' => 'orders'],
    ];
    $emptyTarget = '{"tables":{}}';
    $dropPlan = GMigratorPostgres::buildMigrationPlan($latest['config'], $emptyTarget, $json(['operations' => $dropOps]));
    $dropFile = ['base' => $latest['sha256'], 'schema' => $emptyTarget, 'operations' => $dropOps];
    $dropPath = $queue . '/20260101T000005Z_drop_owned.json';
    writeFile($dropPath, $json($dropFile));
    verifyRejection(fn () => $migratorWithFiles->executeMigrations(), 'confirmation SHA-256');
    verifyCondition(
        $pdo->query(
            "SELECT to_regclass('public.orders')"
        )->fetchColumn() !== null,
        'Unconfirmed deletion changes nothing'
    );
    $dropFile['confirmation'] = $dropPlan['confirmation'];
    writeFile($dropPath, $json($dropFile));
    $migratorWithFiles->executeMigrations();
    verifyCondition($pdo->query("SELECT to_regclass('public.orders')")->fetchColumn() === null
        && count($migratorWithFiles->getMigrationQueueStatus()['applied']) === 6,
        'Confirmed RESTRICT deletion applies and journals the empty target');
    verifyCondition($pdo->query("SELECT to_regclass('public.unmanaged')")->fetchColumn() !== null
        && $pdo->query("SELECT to_regclass('public.reserved')")->fetchColumn() !== null,
        'Unmanaged relations remain intact');


    $membership = ['tables' => ['membership_probe' => [
        'columns' => [
            'state' => ['type' => 'string', 'length' => 80, 'nullable' => true],
            'only_state' => ['type' => 'string'],
            'score' => ['type' => 'integer', 'bits' => 64],
            'flag' => ['type' => 'boolean'],
            'small' => ['type' => 'integer', 'bits' => 16],
        ],
        'checks' => [
            'small_ck' => ['column' => 'small', 'operator' => 'in', 'value' => [-32768]],
            'state_ck' => ['column' => 'state', 'operator' => 'in', 'value' => ["it's, ready", "x\\y OR z"]],
            'only_state_ck' => ['column' => 'only_state', 'operator' => 'in', 'value' => ["only', ]"]],
            'score_ck' => ['column' => 'score', 'operator' => 'in', 'value' => [PHP_INT_MIN, PHP_INT_MAX]],
            'flag_ck' => ['column' => 'flag', 'operator' => 'in', 'value' => [true, false]],
        ],
    ]]];
    $membershipJson = $json($membership);
    foreach (GMigratorPostgres::buildSchemaDiffSql(null, $membershipJson) as $sql) {
        $pdo->exec($sql);
    }
    $insertMembership = $pdo->prepare(
        'INSERT INTO public.membership_probe (state, only_state, score, flag, small) VALUES (?, ?, ?, TRUE, -32768)'
    );
    $insertMembership->execute(["it's, ready", "only', ]", (string) PHP_INT_MIN]);
    $insertMembership->execute([null, "only', ]", (string) PHP_INT_MAX]);
    try {
        $insertMembership->execute(['unexpected', "only', ]", (string) PHP_INT_MIN]);
        throw new LogicException('Expected an invalid membership value.');
    } catch (PDOException $error) {
        verifyCondition($error->getCode() === '23514', 'Engine enforces CHECK IN and permits NULL column value');
    }
    $pdo->exec("ALTER TABLE public.membership_probe ADD CONSTRAINT or_ck
        CHECK (state = 'it''s, ready' OR state = E'x\\\\y OR z')");
    $membership['tables']['membership_probe']['checks']['or_ck'] =
        $membership['tables']['membership_probe']['checks']['state_ck'];
    $expectedMembership = $json($membership);
    $actualMembership = $migratorWithFiles->readDatabaseSchema(['membership_probe']);
    verifyCondition(SchemaPlanner::buildSchemaDiffOperations($expectedMembership, $actualMembership) === []
        && SchemaPlanner::buildSchemaDiffOperations($actualMembership, $expectedMembership) === [],
        'Engine round-trips string, 64-bit integer, boolean and singleton IN, and native equality OR');

    echo "PASS $checks checks; PostgreSQL " . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n";
    echo "Fixture files: $dir\n";

} catch (Throwable $error) {
    fwrite(STDERR, $error instanceof PDOException ? 'PostgreSQL error ' . $error->getCode() . PHP_EOL
        : $error->getMessage() . PHP_EOL);
    exit(1);
}
