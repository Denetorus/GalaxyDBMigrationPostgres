<?php
declare(strict_types=1);

namespace Galaxy\DBMigrationPostgres;

use Galaxy\DBMigration\SchemaPlanner;
use InvalidArgumentException;

/** @internal */
final class PostgresMigrationSql
{

    public static function buildSchemaDiffPlan(?string $previous, string $next): array
    {

        self::validateRelationNames($next);
        $operations = SchemaPlanner::buildSchemaDiffOperations($previous, $next);
        $sql = array_map(self::buildSchemaDiffOperationSql(...), $operations);
        $checks = [];
        foreach ($operations as $index => $operation) {
            if ($operation['kind'] === 'addCheck') {
                $checks[$index] = self::buildCheckConstraintValidationQuery($operation);
            }
        }
        return ['sql' => $sql, 'checks' => $checks];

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
            'in' => self::formatCheckMembershipExpression($column, $check['value']),
            default => $column . ' ' . $check['operator'] . ' ' . self::formatSqlLiteral($check['value']),
        };

    }

    private static function formatCheckMembershipExpression(string $column, array $values): string
    {

        $literals = array_map(
            static fn (bool|int|string $value): string => is_int($value)
                ? "'$value'::bigint"
                : self::formatSqlLiteral($value),
            $values,
        );
        // PostgreSQL folds a one-item IN list into a scalar comparison.
        if (count($literals) === 1) {
            return $column . ' = ANY (ARRAY[' . $literals[0] . '])';
        }
        return $column . ' IN (' . implode(', ', $literals) . ')';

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

    public static function formatSqlIdentifier(mixed $name): string
    {
        if (!is_string($name) || !preg_match('/\A[a-z_][a-z0-9_]{0,62}\z/D', $name)) {
            throw new InvalidArgumentException('Invalid PostgreSQL identifier.');
        }
        return '"' . $name . '"';
    }

}
