<?php
declare(strict_types=1);

use Galaxy\DBMigration\SchemaPlanner;
use Galaxy\DBMigrationPostgres\GMigratorPostgres;
use Galaxy\DBMigrationPostgres\PostgresSchemaReader;

$autoload = $argv[1] ?? dirname(__DIR__) . '/vendor/autoload.php';
require $autoload;
foreach (isset($argv[1]) ? [SchemaPlanner::class, GMigratorPostgres::class, PostgresSchemaReader::class] : [] as $class) {
    $file = str_replace('\\', '/', (new ReflectionClass($class))->getFileName());
    if (!str_contains($file, '/vendor/denetorus/galaxy-db-migration')) {
        throw new RuntimeException('Use installed packages from an independent Composer consumer.');
    }
}
$checks = 0;
$verify = static function (bool $value) use (&$checks): void {
    if (!$value) {
        throw new RuntimeException('SQL planning check failed: ' . ($checks + 1));
    }
    $checks++;
};
$reject = static function (Closure $run) use ($verify): void {

    try {
        $run();
    } catch (InvalidArgumentException) {
        $verify(true);
        return;
    }
    throw new LogicException('Expected planning guard.');

};
$json = static fn (array $v): string => json_encode($v, JSON_THROW_ON_ERROR);
$schema = static fn (array $v): string => $json(['tables' => ['records' => $v]]);
$base = ['columns' => ['id' => ['type' => 'integer', 'bits' => 32],
        'value' => ['type' => 'string', 'nullable' => true]], 'primaryKey' => ['id']];
$initial = $schema($base);
$sql = GMigratorPostgres::buildSchemaDiffSql(null, $initial);
$verify(count($sql) === 1 && str_contains($sql[0], 'CREATE TABLE public."records"'));
$verify(str_contains($sql[0], 'PRIMARY KEY'));
$verify(GMigratorPostgres::buildSchemaDiffSql($initial, $initial) === []);
$build = static fn (array $before, array $after, array $ops): array => GMigratorPostgres::buildMigrationPlan(
    $schema($before), $schema($after), $json(['operations' => $ops])
);
$next = $base;
$next['columns']['value']['default'] = "O'Reilly";
$plan = $build($base, $next, [['kind' => 'setDefault', 'table' => 'records', 'column' => 'value', 'value' => "O'Reilly"]]);
$verify(str_contains(implode(';', $plan['sql']), "'O''Reilly'"));
$verify($plan['confirmation'] === null);
$plan = $build($next, $base, [['kind' => 'dropDefault', 'table' => 'records', 'column' => 'value']]);
$verify(str_contains(implode(';', $plan['sql']), 'DROP DEFAULT'));
$next = $base;
$next['columns']['id']['bits'] = 64;
$plan = $build($base, $next, [['kind' => 'alterColumnType', 'table' => 'records', 'column' => 'id',
            'to' => ['type' => 'integer', 'bits' => 64], 'conversion' => 'widenInteger']]);
$verify(str_contains(implode(';', $plan['sql']), 'bigint'));
$next = $base;
$next['columns']['value']['length'] = 5;
$plan = $build($base, $next, [['kind' => 'alterColumnLength', 'table' => 'records', 'column' => 'value', 'to' => 5]]);
$verify($plan['checks'] !== [] && str_contains(implode(';', $plan['sql']), 'varchar(5)'));
$next = $base;
$next['columns']['value'] = ['type' => 'integer', 'nullable' => true];
$plan = $build($base, $next, [['kind' => 'alterColumnType', 'table' => 'records', 'column' => 'value',
            'to' => ['type' => 'integer', 'bits' => 32], 'conversion' => 'decimalStringToInteger']]);
$verify($plan['checks'] !== [] && str_contains(implode(';', $plan['sql']), 'USING'));
$next = $base;
$next['columns']['value']['nullable'] = false;
$plan = $build(
    $base,
    $next,
    [
        [
            'kind' => 'backfillColumn',
            'table' => 'records',
            'column' => 'value',
            'value' => 'x',
            'where' => 'isNull'
        ],
        ['kind' => 'setNotNull', 'table' => 'records', 'column' => 'value']
    ]
);
$verify($plan['backfillSteps'] !== [] && str_contains(implode(';', $plan['sql']), 'IS NULL'));
$verify(str_contains(implode(';', $plan['sql']), 'SET NOT NULL'));
$plan = $build($next, $base, [['kind' => 'dropNotNull', 'table' => 'records', 'column' => 'value']]);
$verify(str_contains(implode(';', $plan['sql']), 'DROP NOT NULL'));
foreach (['indexes' => ['value_idx' => ['value']], 'uniqueKeys' => ['value_uq' => ['value']],
        'checks' => ['value_ck' => ['column' => 'value', 'operator' => '!=', 'value' => 'bad']]] as $group => $definition) {

    $next = $base + [$group => $definition];
    $name = array_key_first($definition);
    $kind = ['indexes' => 'createIndex', 'uniqueKeys' => 'addUniqueKey', 'checks' => 'addCheck'][$group];
    $plan = $build($base, $next, [['kind' => $kind, 'table' => 'records', 'name' => $name]]);
    $verify(count($plan['sql']) === 1 && str_contains($plan['sql'][0], $name));
    if ($group === 'checks') {
        $verify($plan['checks'] !== []);
    }
    $renamed = $base + [$group => ['new_name' => current($definition)]];
    $plan = $build($next, $renamed, [['kind' => $group === 'indexes' ? 'renameIndex' : 'renameConstraint',
                'table' => 'records', 'from' => $name, 'to' => 'new_name']]);
    $verify(str_contains(implode(';', $plan['sql']), 'RENAME'));
    $kind = ['indexes' => 'dropIndex', 'uniqueKeys' => 'dropUniqueKey', 'checks' => 'dropCheck'][$group];
    $plan = $build($next, $base, [['kind' => $kind, 'table' => 'records', 'name' => $name]]);
    $verify(str_contains(implode(';', $plan['sql']), 'RESTRICT') && strlen($plan['confirmation']) === 64);

}
$next = $base;
unset($next['columns']['value']);
$ops = [['kind' => 'dropColumn', 'table' => 'records', 'column' => 'value']];
$plan = $build($base, $next, $ops);
$verify(str_contains(implode(';', $plan['sql']), 'DROP COLUMN "value" RESTRICT'));
$verify($plan['deletions'] !== [] && strlen($plan['confirmation']) === 64);
$verify($plan === $build($base, $next, $ops));
$next['columns']['extra'] = ['type' => 'boolean', 'nullable' => true];
$other = [
    [
        'kind' => 'addColumn',
        'table' => 'records',
        'column' => 'extra',
        'definition' => $next[
            'columns'
        ][
            'extra'
        ]
    ],
    ...$ops
];
$verify($build($base, $next, $other)['confirmation'] !== $plan['confirmation']);
$copyBase = $base;
$copyBase['columns']['dest'] = ['type' => 'integer', 'nullable' => true];
$copyTarget = $copyBase;
unset($copyTarget['columns']['value']);
$pair = ['table' => 'records', 'from' => 'value', 'to' => 'dest', 'conversion' => 'decimalStringToInteger'];
$copy = ['kind' => 'copyColumn', ...$pair, 'where' => 'targetIsNull'];
$verifyCopy = ['kind' => 'verifyColumnCopy', ...$pair];
$drop = ['kind' => 'dropColumn', 'table' => 'records', 'column' => 'value'];
$reject(fn () => $build($copyBase, $copyTarget, [$copy, $drop]));
$plan = $build($copyBase, $copyTarget, [$copy, $verifyCopy, $drop]);
$verify($plan['copySteps'] !== [] && $plan['verifySteps'] !== []);
$verify(str_contains(implode(';', $plan['sql']), 'RESTRICT'));
$reject(fn () => GMigratorPostgres::buildSchemaDiffSql($initial, '{"tables":{}}'));
$reject(fn () => GMigratorPostgres::buildSchemaDiffSql(null,
        '{"tables":{"records":{"columns":{"id":{"type":"integer"}},"indexes":{"records":["id"]}}}}'));
$verify(!class_exists('App\\GApp', false) && !class_exists('Galaxy\\DB\\TableSchema', false));
$related = ['tables' => ['parents' => ['columns' => ['id' => ['type' => 'integer']], 'primaryKey' => ['id']],
        'children' => ['columns' => ['parent_id' => ['type' => 'integer', 'nullable' => true]],
            'foreignKeys' => ['parent_fk' => ['columns' => ['parent_id'],
                    'references' => ['table' => 'parents', 'columns' => ['id']], 'onDelete' => 'setNull']]]]];
$sql = GMigratorPostgres::buildSchemaDiffSql(null, $json($related));
$verify(count($sql) === 3 && str_contains($sql[2], 'FOREIGN KEY'));
$verify(str_contains($sql[2], 'ON DELETE SET NULL'));
$membership = $base + ['checks' => ['value_ck' => [
    'column' => 'value', 'operator' => 'in', 'value' => ["O'Reilly", 'a,b'],
]]];
$sql = GMigratorPostgres::buildSchemaDiffSql(null, $schema($membership));
$verify(str_contains($sql[1], "\"value\" IN (E'O''Reilly', E'a,b')"));
$plan = $build($base, $membership, [['kind' => 'addCheck', 'table' => 'records', 'name' => 'value_ck']]);
$verify(str_contains($plan['checks'][0]['sql'], 'IS FALSE') && str_contains($plan['checks'][0]['sql'], ' IN ('));
$membership['checks']['value_ck']['value'] = ['solo'];
$sql = GMigratorPostgres::buildSchemaDiffSql(null, $schema($membership));
$verify(str_contains($sql[1], " = ANY (ARRAY[E'solo'])"));

$parse = (new ReflectionMethod(PostgresSchemaReader::class, 'parseCheckConstraintDefinition'))->invoke(...);
$fixture = "CHECK (((value)::text = ANY ((ARRAY['it''s, OR '::character varying, 'x'::character varying])::text[])))";
$verify($parse(null, $fixture, 'value', 'value', 'string') ===
    ['column' => 'value', 'operator' => 'in', 'value' => ["it's, OR ", 'x']]);
$fixture = "CHECK ((((value)::text = 'OR a,b'::text) OR ((value)::text = 'it''s'::text)))";
$verify($parse(null, $fixture, 'value', 'value', 'string')['value'] === ['OR a,b', "it's"]);
$fixture = "CHECK ((value <> 'bad'::text))";
$verify($parse(null, $fixture, 'value', 'value', 'string')['operator'] === '!=');
foreach (['CHECK (((id = 1) OR (id > 2)))', 'CHECK ((id = ANY (ARRAY[1, NULL])))', 'CHECK ((id = ANY (ARRAY[])))']
    as $fixture) {
    try {
        $parse(null, $fixture, 'id', 'id', 'integer');
    } catch (RuntimeException) {
        $verify(true);
        continue;
    }
    throw new LogicException('Unsupported CHECK was accepted.');
}
echo 'PASS PostgreSQL installed SQL planning: ', $checks, ' checks; no database connection.', PHP_EOL;
