<?php
declare(strict_types=1);

namespace Galaxy\DBMigrationPostgres;

use Galaxy\DBMigration\GMigrator;
use Galaxy\DBMigration\MigrationFiles;
use Galaxy\DBMigration\SchemaPlanner;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final class GMigratorPostgres extends GMigrator
{

    private readonly PDO $pdo;

    public function __construct(
        PDO $connection,
        ?string $migrationsDirectory = null,
        ?string $targetSchemaFile = null,
        ?string $baseSchemaFile = null,
    ) {

        parent::__construct($migrationsDirectory, $targetSchemaFile, $baseSchemaFile);
        $pdo = $this->pdo = $connection;
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            throw new InvalidArgumentException('PostgreSQL connection required.');
        }
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    }

    public function readStoredSchema(): ?array
    {

        if ($this->pdo->query("SELECT to_regclass('galaxy_migration.schema_state') IS NOT NULL")->fetchColumn()) {
            $sql = 'SELECT version, config, sha256 FROM galaxy_migration.schema_state WHERE singleton';
        } elseif ($this->pdo->query("SELECT to_regclass('galaxy_migration.versions') IS NOT NULL")->fetchColumn()) {
            $sql = 'SELECT version, config, sha256 FROM galaxy_migration.versions ORDER BY version DESC LIMIT 1';
        } else {
            return null;
        }
        $row = $this->pdo->query($sql)->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }
        if (hash('sha256', $row['config']) !== $row['sha256']) {
            throw new RuntimeException('Stored configuration checksum mismatch.');
        }
        return $row;

    }

    private function executeMigrationInTransaction(
        ?string $config,
        ?string $expectedHash,
        ?string $expectedBase,
        ?string $migration,
        ?string $confirmation,
        array $file,
    ): array
    {

        if ($config !== null && hash('sha256', $config) !== $expectedHash) {
            throw new InvalidArgumentException('Configuration changed since planning.');
        }
        $this->pdo->beginTransaction();
        try {

            $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $this->pdo->exec('SET LOCAL lock_timeout = \'5s\'');
            $this->pdo->query('SELECT pg_advisory_xact_lock(421893, 70319)')->closeCursor();
            if ($this->shouldSkipMigration($file)) {
                $this->pdo->commit();
                return ['id' => $file['id'], 'skipped' => true, 'applied' => [], 'backfills' => [], 'copies' => []];
            }
            $base = $this->readStoredSchema();
            $before = $base === null ? null : (int) $base['version'];
            if ($config === null) {
                if ($base === null) {
                    throw new RuntimeException('Data migration requires an applied schema.');
                }
                $config = $base['config'];
                $expectedHash = $base['sha256'];
            }

            if (($base['sha256'] ?? null) !== $expectedBase) {
                throw new RuntimeException('Database configuration changed since planning.');
            }

            if ($migration === null) {

                self::validateRelationNames($config);
                $operations = SchemaPlanner::buildSchemaDiffOperations($base['config'] ?? null, $config);
                $sql = array_map(self::buildSchemaDiffOperationSql(...), $operations);
                foreach ($operations as $index => $operation) {
                    if ($operation['kind'] === 'addCheck') {
                        $plan['checks'][$index] = self::buildCheckConstraintValidationQuery($operation);
                    }
                }

            } else {

                if ($base === null) {
                    throw new RuntimeException('Explicit operations require an applied base schema.');
                }
                $plan = self::buildMigrationPlan($base['config'], $config, $migration);
                if ($plan['confirmation'] !== null
                    && !hash_equals($plan['confirmation'], $confirmation ?? '')) {
                    throw new InvalidArgumentException('Deletion requires the confirmation SHA-256 from the reviewed plan.');
                }
                $sql = $plan['sql'];

            }
            $this->verifyDatabaseSchema($base['config'] ?? '{"tables":{}}', $config);
            $backfills = [];
            $copies = [];
            foreach ($sql as $index => $statement) {

                if (isset($plan['checks'][$index])) {

                    $check = $plan['checks'][$index];
                    $table = 'public.' . self::formatSqlIdentifier($check['table']);
                    $this->pdo->exec('LOCK TABLE ONLY ' . $table . ' IN ACCESS EXCLUSIVE MODE');
                    $invalid = (int) $this->pdo->query($check['sql'])->fetchColumn();
                    if ($invalid !== 0) {
                        throw new RuntimeException(
                            $check['table'] . '.' . $check['column'] . ': ' . $invalid . ' invalid rows.',
                        );
                    }

                }

                if (isset($plan['verifySteps'][$index])) {

                    $step = $plan['verifySteps'][$index];
                    $mismatches = (int) $this->pdo->query($statement)->fetchColumn();
                    if ($mismatches !== 0) {
                        throw new RuntimeException($step['table'] . '.' . $step['column'] . ': '
                            . $mismatches . ' mismatched rows.');
                    }
                    continue;

                }
                $affected = $this->pdo->exec($statement);
                if (isset($plan['copySteps'][$index])) {
                    $copies[] = [...$plan['copySteps'][$index], 'updatedRows' => $affected];
                }
                if (isset($plan['backfillSteps'][$index])) {
                    $backfills[] = [...$plan['backfillSteps'][$index], 'updatedRows' => $affected];
                }

            }
            $this->verifyDatabaseSchema($config, $base['config'] ?? null);
            $after = $before;
            if ($base === null || $base['sha256'] !== $expectedHash) {
                $after = ($before ?? 0) + 1;
                $this->writeStoredSchema($config, $expectedHash, $after);
            }
            $this->writeMigrationJournalEntry($file, $before, $after);
            $this->pdo->commit();
            return ['id' => $file['id'], 'skipped' => false]
            + ['applied' => $sql, 'backfills' => $backfills, 'copies' => $copies];

        } catch (Throwable $error) {
            $this->pdo->rollBack();
            throw $error;
        }

    }

    protected function validateMigrationQueue(array $queue, ?string &$projectedSchema = null): array
    {

        $this->pdo->beginTransaction();
        try {

            $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            $base = $this->readStoredSchema();
            $current = $base['config'] ?? null;
            $scope = $current === null ? [] : array_keys(SchemaPlanner::parseSchemaDefinition($current));
            $journal = $this->readMigrationJournal($base);
            $latest = $journal === [] ? '' : end($journal)['file_timestamp'];
            $pending = [];
            $applied = [];
            $projected = $current;
            foreach ($queue as $file) {

                $id = $file['identity']['id'];
                if (isset($journal[$id])) {

                    $entry = $journal[$id];
                    if ($entry['file_timestamp'] !== $file['identity']['time']
                        || !hash_equals($entry['sha256'], $file['identity']['sha256'])) {
                        throw new RuntimeException('Applied migration file differs from journal: ' . $id);
                    }
                    $applied[] = $id;
                    unset($journal[$id]);
                    continue;

                }
                if (strcmp($file['identity']['time'], $latest) <= 0) {
                    throw new RuntimeException('Migration is out of UTC order: ' . $id);
                }
                if ($file['base'] !== ($projected === null ? null : hash('sha256', $projected))) {
                    throw new RuntimeException('Unexpected base SHA-256 for migration: ' . $id);
                }

                $target = $file['schema'] ?? $projected;
                if ($target === null) {
                    throw new RuntimeException('No target schema for migration: ' . $id);
                }
                $scope = [...$scope, ...array_keys(SchemaPlanner::parseSchemaDefinition($target))];
                try {
                    self::validateMigrationPlan($file, $projected, $target);
                } catch (Throwable $error) {
                    throw new RuntimeException('Invalid migration plan for ' . $id . ': ' . $error->getMessage(), 0, $error);
                }
                $pending[] = $id;
                $projected = $target;

            }
            if ($journal !== []) {
                throw new RuntimeException('Applied migration files are missing: ' . implode(', ', array_keys($journal)));
            }

            $actual = $this->readDatabaseSchemaInTransaction(false, array_values(array_unique($scope)));
            $expected = $current ?? '{"tables":{}}';
            try {

                if (SchemaPlanner::buildSchemaDiffOperations(
                        $actual,
                        $expected
                    ) !== []
                    || SchemaPlanner::buildSchemaDiffOperations(
                        $expected,
                        $actual
                    ) !== []) {
                    throw new RuntimeException('Different table definitions.');
                }

            } catch (InvalidArgumentException | RuntimeException $error) {
                throw new RuntimeException(
                    'Physical schema differs from the recorded schema: ' . $error->getMessage(),
                    0,
                    $error
                );
            }

            $this->pdo->commit();
            $projectedSchema = $projected;
            return ['version' => $base['version'] ?? null, 'sha256' => $base['sha256'] ?? null,
                'physicalSchema' => 'matches', 'applied' => $applied, 'pending' => $pending];

        } catch (Throwable $error) {
            $this->pdo->rollBack();
            throw $error;
        }

    }

    private function readMigrationJournal(?array $state): array
    {

        if (!$this->pdo->query("SELECT to_regclass('galaxy_migration.migrations') IS NOT NULL")->fetchColumn()) {
            return [];
        }
        $rows = $this->pdo->query('SELECT id, file_timestamp, sha256, schema_version_before, schema_version_after
            FROM galaxy_migration.migrations ORDER BY file_timestamp')->fetchAll(PDO::FETCH_ASSOC);
        $result = [];
        $previous = null;
        foreach ($rows as $entry) {

            $before = $entry['schema_version_before'] === null ? null : (int) $entry['schema_version_before'];
            $after = (int) $entry['schema_version_after'];
            if (MigrationFiles::parseTimestamp($entry['id'] . '.json') !== $entry['file_timestamp']
                || !preg_match('/\A[a-f0-9]{64}\z/D', $entry['sha256'])
                || ($previous !== null && $before !== $previous)
                || ($before === null ? $after !== 1 : ($before < 1 || !in_array($after, [$before, $before + 1], true)))) {
                throw new RuntimeException('Inconsistent file journal at ' . $entry['id']);
            }
            $previous = $after;
            $result[$entry['id']] = $entry;

        }
        if ($previous !== null && ($state === null || (int) $state['version'] !== $previous)) {
            throw new RuntimeException('File journal and current schema version disagree.');
        }
        return $result;

    }

    private static function validateMigrationPlan(array $file, ?string $previous, string $target): void
    {

        if ($file['operations'] === null) {
            self::buildSchemaDiffSql($previous, $target);
            return;
        }
        if ($previous === null) {
            throw new RuntimeException('Explicit operations require an applied base schema.');
        }
        $plan = self::buildMigrationPlan($previous, $target, $file['operations']);
        if ($plan['confirmation'] !== null && !hash_equals($plan['confirmation'], $file['confirmation'] ?? '')) {
            throw new InvalidArgumentException('Deletion requires the confirmation SHA-256 from the reviewed plan.');
        }

    }

    protected function executeMigration(array $file): array
    {

        return $this->executeMigrationInTransaction(
            $file['schema'],
            $file['schema'] === null ? null : hash('sha256', $file['schema']),
            $file['base'],
            $file['operations'],
            $file['confirmation'],
            $file['identity'],
        );

    }


    private function shouldSkipMigration(array $file): bool
    {

        if (!$this->pdo->query("SELECT to_regclass('galaxy_migration.migrations') IS NOT NULL")->fetchColumn()) {
            return false;
        }
        $query = $this->pdo->prepare('SELECT sha256 FROM galaxy_migration.migrations WHERE id = ?');
        $query->execute([$file['id']]);
        $hash = $query->fetchColumn();
        if ($hash !== false) {
            if (!hash_equals($hash, $file['sha256'])) {
                throw new RuntimeException('Applied migration file has changed: ' . $file['id']);
            }
            return true;
        }
        $latest = $this->pdo->query('SELECT max(file_timestamp) FROM galaxy_migration.migrations')->fetchColumn();
        if ($latest !== null && strcmp($file['time'], $latest) <= 0) {
            throw new RuntimeException('Migration is out of UTC order: ' . $file['id']);
        }
        return false;

    }

    private function writeMigrationJournalEntry(array $file, ?int $before, int $after): void
    {

        $this->pdo->exec('CREATE TABLE IF NOT EXISTS galaxy_migration.migrations (
            id text PRIMARY KEY, file_timestamp text COLLATE "C" NOT NULL UNIQUE, sha256 text NOT NULL,
            schema_version_before bigint, schema_version_after bigint NOT NULL,
            applied_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP
        )');
        $this->pdo->prepare('INSERT INTO galaxy_migration.migrations
            (id, file_timestamp, sha256, schema_version_before, schema_version_after) VALUES (?, ?, ?, ?, ?)')
        ->execute([$file['id'], $file['time'], $file['sha256'], $before, $after]);

    }


    public function readDatabaseSchema(?array $scope = null): string
    {

        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            $config = $this->readDatabaseSchemaInTransaction(false, $scope);
            $this->pdo->commit();
            return $config;
        } catch (Throwable $error) {
            $this->pdo->rollBack();
            throw $error;
        }

    }

    public function registerDatabaseSchema(string $config, string $expectedHash): bool
    {

        if (hash('sha256', $config) !== $expectedHash) {
            throw new InvalidArgumentException('Configuration checksum mismatch.');
        }
        $scope = array_keys(SchemaPlanner::parseSchemaDefinition($config));
        $this->pdo->beginTransaction();
        try {

            $this->pdo->exec("SET LOCAL lock_timeout = '5s'");
            $this->pdo->query('SELECT pg_advisory_xact_lock(421893, 70319)')->closeCursor();
            $actual = $this->readDatabaseSchemaInTransaction(true, $scope);
            if (SchemaPlanner::buildSchemaDiffOperations(
                    $actual,
                    $config
                ) !== []
                || SchemaPlanner::buildSchemaDiffOperations(
                    $config,
                    $actual
                ) !== []) {
                throw new RuntimeException('Physical schema does not match the configuration.');
            }

            $base = $this->readStoredSchema();
            if ($base !== null && (SchemaPlanner::buildSchemaDiffOperations($base['config'], $config) !== []
                    || SchemaPlanner::buildSchemaDiffOperations($config, $base['config']) !== [])) {
                throw new RuntimeException('Database already has a different recorded configuration.');
            }
            if ($base === null) {
                $this->writeStoredSchema($config, $expectedHash);
            }
            $this->pdo->commit();
            return $base === null;

        } catch (Throwable $error) {
            $this->pdo->rollBack();
            throw $error;
        }

    }

    private function readDatabaseSchemaInTransaction(bool $lock, ?array $scope): string
    {

        $this->pdo->exec('SET LOCAL search_path TO pg_catalog');
        $this->pdo->exec('SET LOCAL standard_conforming_strings TO on');
        $schema = (new PostgresSchemaReader($this->pdo))->readSchemaDefinition($lock, $scope);
        $config = json_encode($schema, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
        $scope = array_keys(SchemaPlanner::parseSchemaDefinition($config));
        return $config;

    }

    private function writeStoredSchema(string $config, string $hash, int $version = 1): void
    {

        $this->pdo->exec('CREATE SCHEMA IF NOT EXISTS galaxy_migration');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS galaxy_migration.schema_state (
            singleton boolean PRIMARY KEY DEFAULT TRUE CHECK (singleton),
            version bigint NOT NULL, config text NOT NULL, sha256 text NOT NULL,
            applied_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP
        )');
        $this->pdo->exec('REVOKE ALL ON SCHEMA galaxy_migration FROM PUBLIC');
        $this->pdo->prepare('INSERT INTO galaxy_migration.schema_state (version, config, sha256) VALUES (?, ?, ?)
            ON CONFLICT (singleton) DO UPDATE SET version = EXCLUDED.version, config = EXCLUDED.config,
                sha256 = EXCLUDED.sha256, applied_at = EXCLUDED.applied_at')
        ->execute([$version, $config, $hash]);

    }


    public static function buildMigrationPlan(string $previous, string $next, string $migration): array
    {

        self::validateRelationNames($next);
        $operations = SchemaPlanner::buildMigrationOperations($previous, $next, $migration);
        $base = hash('sha256', $previous);
        $target = hash('sha256', $next);
        $deletions = array_values(
            array_filter(
                $operations,
                static fn (array $operation): bool =>
                in_array(
                    $operation[
                        'kind'
                    ],
                    [
                        'dropColumn',
                        'dropTable',
                        'dropIndex',
                        'dropUniqueKey',
                        'dropForeignKey',
                        'dropCheck'
                    ],
                    true
                )
            )
        );
        $sql = [];
        $backfillSteps = [];
        $checks = [];
        $copySteps = $verifySteps = [];
        foreach ($operations as $operation) {

            if ($operation['kind'] === 'backfillColumn') {
                $backfillSteps[count($sql)] = ['table' => $operation['table'], 'column' => $operation['column']];
            }
            if (in_array($operation['kind'], ['copyColumn', 'verifyColumnCopy'], true)) {

                $step = ['table' => $operation['table'], 'column' => $operation['to'], 'from' => $operation['column']];
                if ($operation['kind'] === 'copyColumn') {
                    $copySteps[count($sql)] = $step;
                } else {
                    $verifySteps[count($sql)] = $step;
                }

            }
            if ($operation['kind'] === 'addCheck') {
                $checks[count($sql)] = self::buildCheckConstraintValidationQuery($operation);
            }
            $check = self::buildColumnConversionValidationSql($operation);
            if ($check !== null) {
                $checks[count($sql)] = ['table' => $operation['table'], 'column' => $operation['column'], 'sql' => $check];
            }
            array_push($sql, ...self::buildMigrationOperationSql($operation));

        }
        return [
            'base' => $base,
            'sha256' => $target,
            'operations' => $operations,
            'sql' => $sql,
            'copySteps' => $copySteps,
            'verifySteps' => $verifySteps,
            'checks' => $checks,
            'backfillSteps' => $backfillSteps,
            'deletions' => $deletions,
            'confirmation' => $deletions === [] ? null
            : hash('sha256', $base . $target . hash('sha256', $migration)
                . json_encode($sql, JSON_THROW_ON_ERROR))
        ];

    }

    private static function buildMigrationOperationSql(array $operation): array
    {

        if ($operation['kind'] === 'renameTable') {

            $from = self::formatSqlIdentifier($operation['from']);
            $to = self::formatSqlIdentifier($operation['to']);
            $sql = ['ALTER TABLE public.' . $from . ' RENAME TO ' . $to];
            if ($operation['primaryKey']) {
                $sql[] = 'ALTER TABLE public.' . $to . ' RENAME CONSTRAINT '
                . self::formatSqlIdentifier($operation['from'] . '_pkey') . ' TO '
                . self::formatSqlIdentifier($operation['to'] . '_pkey');
            }
            return $sql;

        }
        $table = 'public.' . self::formatSqlIdentifier($operation['table']);
        return match ($operation['kind']) {

            'renameIndex' => ['ALTER INDEX public.' . self::formatSqlIdentifier($operation['from'])
                . ' RENAME TO ' . self::formatSqlIdentifier($operation['to'])],
            'renameConstraint' => [
                'ALTER TABLE ' . $table . ' RENAME CONSTRAINT ' . self::formatSqlIdentifier(
                    $operation[
                        'from'
                    ]
                )
                . ' TO ' . self::formatSqlIdentifier($operation['to'])
            ],

            'renameColumn' => ['ALTER TABLE ' . $table . ' RENAME COLUMN ' . self::formatSqlIdentifier($operation['from'])
                . ' TO ' . self::formatSqlIdentifier($operation['to'])],
            'addColumn' => ['ALTER TABLE ' . $table . ' ADD COLUMN ' . self::formatSqlIdentifier($operation['column'])
                . ' ' . self::formatColumnDefinitionSql($operation['definition'])],
            'backfillColumn' => [self::buildBackfillColumnSql($table, $operation['column'], $operation['value'])],
            'setDefault' => ['ALTER TABLE ' . $table . ' ALTER COLUMN ' . self::formatSqlIdentifier($operation['column'])
                . ' SET DEFAULT ' . self::formatColumnDefaultSql($operation['value'])],
            'dropDefault', 'dropNotNull' => ['ALTER TABLE ' . $table . ' ALTER COLUMN '
                . self::formatSqlIdentifier($operation['column'])
                . ($operation['kind'] === 'dropDefault' ? ' DROP DEFAULT' : ' DROP NOT NULL')],

            'setNotNull' => ['ALTER TABLE ' . $table . ' ALTER COLUMN '
                . self::formatSqlIdentifier($operation['column']) . ' SET NOT NULL'],

            'copyColumn', 'verifyColumnCopy' => [self::buildCopyColumnValuesSql($table, $operation)],
            'alterColumnLength' => ['ALTER TABLE ' . $table . ' ALTER COLUMN '
                . self::formatSqlIdentifier($operation['column']) . ' TYPE varchar(' . $operation['length'] . ')'],
            'convertDecimalString' => [self::buildDecimalStringConversionSql($table, $operation['column'], $operation['bits'])],
            'alterColumnType' => self::buildIntegerWideningSql($table, $operation),
            'dropColumn' => ['ALTER TABLE ' . $table . ' DROP COLUMN '
                . self::formatSqlIdentifier($operation['column']) . ' RESTRICT'],
            'dropIndex' => ['DROP INDEX public.' . self::formatSqlIdentifier($operation['name']) . ' RESTRICT'],
            'dropUniqueKey', 'dropForeignKey', 'dropCheck' => ['ALTER TABLE ' . $table . ' DROP CONSTRAINT '
                . self::formatSqlIdentifier($operation['name']) . ' RESTRICT'],
            'createIndex', 'addUniqueKey', 'addForeignKey', 'addCheck' => [self::buildSchemaDiffOperationSql($operation)],

            'dropTable' => ['DROP TABLE ' . $table . ' RESTRICT'],

        };

    }

    private static function buildBackfillColumnSql(string $table, string $name, bool|int|string $value): string
    {
        $column = self::formatSqlIdentifier($name);
        return 'UPDATE ' . $table . ' SET ' . $column . ' = ' . self::formatSqlLiteral(
            $value
        ) . ' WHERE ' . $column . ' IS NULL';
    }

    private static function formatColumnDefaultSql(bool|int|string|array $value): string
    {
        return is_array($value) ? 'CURRENT_TIMESTAMP' : self::formatSqlLiteral($value);
    }

    private static function formatCheckConstraintExpression(array $check): string
    {

        $column = self::formatSqlIdentifier($check['column']);
        return match ($check['operator']) {
            'isNull' => $column . ' IS NULL',
            'isNotNull' => $column . ' IS NOT NULL',
            default => $column . ' ' . $check['operator'] . ' ' . self::formatSqlLiteral($check['value']),
        };

    }

    private static function buildAddCheckConstraintSql(array $operation): string
    {
        return 'ALTER TABLE public.' . self::formatSqlIdentifier($operation['table'])
        . ' ADD CONSTRAINT ' . self::formatSqlIdentifier($operation['name'])
        . ' CHECK (' . self::formatCheckConstraintExpression($operation['key']) . ')';
    }

    private static function buildCheckConstraintValidationQuery(array $operation): array
    {
        return ['table' => $operation['table'], 'column' => $operation['name'],
            'sql' => 'SELECT count(*) FROM public.' . self::formatSqlIdentifier($operation['table'])
            . ' WHERE (' . self::formatCheckConstraintExpression($operation['key']) . ') IS FALSE'];
    }


    private static function formatSqlLiteral(bool|int|string $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'TRUE' : 'FALSE',
            is_int($value) => (string) $value,
            is_string($value) => "E'" . str_replace(["\\", "'"], ["\\\\", "''"], $value) . "'",
        };
    }


    private static function buildColumnConversionValidationSql(array $operation): ?string
    {

        $kind = $operation['kind'];
        if (!in_array(
                $kind,
                [
                    'convertDecimalString',
                    'copyColumn',
                    'verifyColumnCopy'
                ],
                true
            )
            && !($kind === 'alterColumnLength'
                && $operation[
                    'checkLength'
                ])) {
            return null;
        }
        $table = 'public.' . self::formatSqlIdentifier($operation['table']);
        $column = self::formatSqlIdentifier($operation['column']);
        if ($kind === 'alterColumnLength') {
            return 'SELECT count(*) FROM ' . $table . ' WHERE char_length(' . $column . ') > ' . $operation['length'];
        }

        [$positive, $negative] = match ($operation['bits']) {
            16 => ['32767', '32768'],
            32 => ['2147483647', '2147483648'],
            64 => ['9223372036854775807', '9223372036854775808'],
        };
        $digits = "ltrim(ltrim($column, '-'), '0')";
        $limit = "(CASE WHEN left($column, 1) = '-' THEN '$negative' ELSE '$positive' END)";
        $width = strlen($positive);
        return "SELECT count(*) FROM $table WHERE $column IS NOT NULL AND ("
        . "$column COLLATE \"C\" !~ '^-?[0-9]+$' OR length($digits) > $width"
        . " OR (length($digits) = $width AND $digits COLLATE \"C\" > $limit))";

    }

    private static function buildDecimalStringConversionSql(string $table, string $name, int $bits): string
    {

        $column = self::formatSqlIdentifier($name);
        $type = match ($bits) {
            16 => 'smallint', 32 => 'integer', 64 => 'bigint'
        };
        return "ALTER TABLE $table ALTER COLUMN $column TYPE $type USING " . self::buildDecimalStringConversionExpression(
            $column,
            $bits
        );

    }

    private static function buildDecimalStringConversionExpression(string $column, int $bits): string
    {

        $type = match ($bits) {
            16 => 'smallint', 32 => 'integer', 64 => 'bigint'
        };
        $normalized = "(CASE WHEN left($column, 1) = '-' THEN '-' ELSE '' END)"
        . " || COALESCE(NULLIF(ltrim(ltrim($column, '-'), '0'), ''), '0')";
        return "(CASE WHEN $column IS NULL THEN NULL ELSE ($normalized)::$type END)";

    }

    private static function buildCopyColumnValuesSql(string $table, array $operation): string
    {

        $from = self::formatSqlIdentifier($operation['column']);
        $to = self::formatSqlIdentifier($operation['to']);
        $converted = self::buildDecimalStringConversionExpression($from, $operation['bits']);
        return $operation['kind'] === 'copyColumn'
        ? "UPDATE $table SET $to = $converted WHERE $to IS NULL AND $from IS NOT NULL"
        : "SELECT count(*) FROM $table WHERE $to IS DISTINCT FROM $converted";

    }


    private static function buildIntegerWideningSql(string $table, array $operation): array
    {

        $type = $operation['bits'] === 64 ? 'bigint' : 'integer';
        $column = self::formatSqlIdentifier($operation['column']);
        $sql = ['ALTER TABLE ' . $table . ' ALTER COLUMN ' . $column . ' TYPE ' . $type];
        if ($operation['generated']) {
            // The table and column were validated by the planner. PostgreSQL quotes the resolved sequence name.
            $sql[] = "DO \$galaxy\$ BEGIN EXECUTE format('ALTER SEQUENCE %s AS $type', "
            . "pg_get_serial_sequence('$table', '" . $operation['column'] . "')::regclass); END \$galaxy\$";
        }
        return $sql;

    }


    private function verifyDatabaseSchema(string $config, ?string $other = null): void
    {

        $scope = array_keys(SchemaPlanner::parseSchemaDefinition($config));
        if ($other !== null) {
            $scope = array_values(array_unique([...$scope, ...array_keys(SchemaPlanner::parseSchemaDefinition($other))]));
        }
        $actual = $this->readDatabaseSchemaInTransaction(true, $scope);
        if (SchemaPlanner::buildSchemaDiffOperations(
                $actual,
                $config
            ) !== []
            || SchemaPlanner::buildSchemaDiffOperations(
                $config,
                $actual
            ) !== []) {
            throw new RuntimeException('Physical schema does not match the migration base or target.');
        }

    }


    private static function validateRelationNames(string $config): void
    {

        $tables = SchemaPlanner::parseSchemaDefinition($config);
        $names = array_fill_keys(array_keys($tables), true);
        foreach ($tables as $table => $definition) {

            $indexes = [...array_keys($definition['indexes'] ?? []), ...array_keys($definition['uniqueKeys'] ?? [])];
            if (($definition['primaryKey'] ?? []) !== []) {
                $indexes[] = substr($table, 0, 58) . '_pkey';
            }
            foreach ($indexes as $name) {
                if (isset($names[$name])) {
                    throw new InvalidArgumentException('Duplicate PostgreSQL relation name: ' . $name);
                }
                $names[$name] = true;
            }

        }

    }

    public static function buildSchemaDiffSql(?string $previous, string $next): array
    {
        self::validateRelationNames($next);
        return array_map(self::buildSchemaDiffOperationSql(...), SchemaPlanner::buildSchemaDiffOperations($previous, $next));
    }

    private static function buildSchemaDiffOperationSql(array $operation): string
    {

        $table = 'public.' . self::formatSqlIdentifier($operation['table']);
        return match ($operation['kind']) {

            'createTable' => self::buildCreateTableSql($table, $operation['columns'], $operation['primaryKey']),
            'addColumn' => 'ALTER TABLE ' . $table . ' ADD COLUMN ' . self::formatSqlIdentifier($operation['name'])
            . ' ' . self::formatColumnDefinitionSql($operation['options']),
            'addCheck' => self::buildAddCheckConstraintSql($operation),
            'addUniqueKey' => 'ALTER TABLE ' . $table . ' ADD CONSTRAINT ' . self::formatSqlIdentifier($operation['name'])
            . ' UNIQUE (' . self::formatSqlIdentifierList($operation['key']) . ')',
            'addForeignKey' => self::buildAddForeignKeySql($table, $operation['name'], $operation['key']),

            'createIndex' => 'CREATE INDEX ' . self::formatSqlIdentifier($operation['name']) . ' ON ' . $table
            . ' (' . self::formatSqlIdentifierList($operation['columns']) . ')',

        };

    }

    private static function buildAddForeignKeySql(string $table, string $name, array $key): string
    {

        $reference = $key['references'];
        return 'ALTER TABLE ' . $table . ' ADD CONSTRAINT ' . self::formatSqlIdentifier($name)
        . ' FOREIGN KEY (' . self::formatSqlIdentifierList($key['columns']) . ') REFERENCES public.'
        . self::formatSqlIdentifier(
            $reference[
                'table'
            ]
        ) . ' (' . self::formatSqlIdentifierList(
            $reference[
                'columns'
            ]
        ) . ') ON DELETE '
        . ($key['onDelete'] === 'setNull' ? 'SET NULL' : 'RESTRICT');

    }


    private static function buildCreateTableSql(string $table, array $columns, array $keys): string
    {

        $parts = [];
        foreach ($columns as $name => $options) {
            $parts[] = self::formatSqlIdentifier($name) . ' ' . self::formatColumnDefinitionSql($options);
        }
        if ($keys !== []) {
            $parts[] = 'PRIMARY KEY (' . self::formatSqlIdentifierList($keys) . ')';
        }
        return 'CREATE TABLE ' . $table . ' (' . implode(', ', $parts) . ')';

    }

    private static function formatColumnDefinitionSql(array $options): string
    {

        $type = match ($options['type']) {

            'integer' => match ([$options['bits'], isset($options['generated'])]) {
                [16, false] => 'smallint', [32, false] => 'integer', [64, false] => 'bigint',
                [16, true] => 'smallserial', [32, true] => 'serial', [64, true] => 'bigserial',
            },
            'string' => isset($options['length']) ? 'varchar(' . $options['length'] . ')' : 'text',
            'binary' => 'bytea',
            'localDateTime' => 'timestamp without time zone',
            'instant' => 'timestamp with time zone',
            'boolean', 'json' => $options['type'],

        };
        $default = $options['default'] ?? null;
        $literal = $default === null ? null : self::formatColumnDefaultSql($default);
        return $type . ($options['nullable'] ? '' : ' NOT NULL')
        . ($literal === null ? '' : ' DEFAULT ' . $literal);

    }


    private static function formatSqlIdentifierList(array $names): string
    {
        return implode(', ', array_map(self::formatSqlIdentifier(...), $names));
    }

    private static function formatSqlIdentifier(mixed $name): string
    {
        if (!is_string($name) || !preg_match('/\A[a-z_][a-z0-9_]{0,62}\z/D', $name)) {
            throw new InvalidArgumentException('Invalid PostgreSQL identifier.');
        }
        return '"' . $name . '"';
    }

}
