<?php
declare(strict_types=1);

namespace Galaxy\DBMigrationPostgres;

use PDO;
use RuntimeException;

final class PostgresSchemaReader
{

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function readSchemaDefinition(bool $lock = false, ?array $scope = null): array
    {

        if ($lock && !$this->pdo->inTransaction()) {
            throw new RuntimeException('Schema locks require a transaction.');
        }
        $tables = [];
        $relations = $this->readRelations($scope);
        foreach ($relations as $relation) {

            $name = $relation['relname'];
            if (!preg_match('/\A[a-z_][a-z0-9_]{0,62}\z/D', $name) || $relation['relkind'] !== 'r'
                || $relation['relpersistence'] !== 'p' || $relation['relrowsecurity'] || $relation['relispartition']) {
                throw new RuntimeException('Occupied or unsupported PostgreSQL relation: public.' . $name);
            }
            if ($lock) {
                $this->pdo->exec('LOCK TABLE ONLY public."' . $name . '" IN SHARE UPDATE EXCLUSIVE MODE');
            }
            $tables[$name] = $this->readTableDefinition($relation['oid'], $name);

        }
        if ($lock && $relations !== $this->readRelations($scope)) {
            throw new RuntimeException('Public relations changed during inspection.');
        }
        return ['tables' => $tables];

    }

    private function readRelations(?array $scope): array
    {

        $relations = $this->pdo->query(
            "SELECT c.oid,c.relname,c.relkind,c.relpersistence,c.relrowsecurity,c.relispartition
             FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid=c.relnamespace
             WHERE n.nspname='public'"
            . ($scope === null ? " AND c.relkind IN ('r','p','v','m','f')" : '')
            . ' ORDER BY c.relname'
        )->fetchAll(PDO::FETCH_ASSOC);
        return $scope === null ? $relations : array_values(array_filter(
                $relations, static fn (array $relation): bool => in_array($relation['relname'], $scope, true),
            ));

    }

    private function readTableDefinition(int|string $oid, string $name): array
    {

        $statement = $this->pdo->prepare(
            "SELECT a.attnum,a.attname,format_type(a.atttypid,a.atttypmod) AS type,a.attnotnull,a.attidentity,
                    a.attcollation=t.typcollation AS normal_collation,pg_get_expr(d.adbin,d.adrelid) AS default_value,
                    pg_get_serial_sequence(quote_ident('public')||'.'||quote_ident(c.relname),a.attname)::regclass::text AS seq
             FROM pg_attribute a JOIN pg_class c ON c.oid=a.attrelid JOIN pg_type t ON t.oid=a.atttypid
             LEFT JOIN pg_attrdef d ON d.adrelid=a.attrelid AND d.adnum=a.attnum
             WHERE a.attrelid=? AND a.attnum>0 AND NOT a.attisdropped ORDER BY a.attnum"
        );
        $statement->execute([$oid]);
        $columns = [];
        $numbers = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {

            $column = $row['attname'];
            $numbers[$row['attnum']] = $column;
            $native = $row['type'];
            $options = match ($native) {

                'smallint' => ['type' => 'integer', 'bits' => 16],
                'integer' => ['type' => 'integer', 'bits' => 32],
                'bigint' => ['type' => 'integer', 'bits' => 64],
                'text' => ['type' => 'string'],
                'bytea' => ['type' => 'binary'],
                'timestamp without time zone' => ['type' => 'localDateTime'],
                'timestamp with time zone' => ['type' => 'instant'],
                'json', 'boolean' => ['type' => $native],
                default => preg_match('/\Acharacter varying\(([1-9][0-9]*)\)\z/D', $native, $matches)
                ? ['type' => 'string', 'length' => (int) $matches[1]]
                : throw new RuntimeException('Unsupported column type in ' . $name . '.' . $column),

            };
            $type = $options['type'];
            $default = $row['default_value'];
            if (!$row['normal_collation'] || $row['attidentity'] !== '') {
                throw new RuntimeException('Unsupported column attributes in ' . $name . '.' . $column);
            }
            if ($row['seq'] !== null) {
                if ($type !== 'integer' || $default !== "nextval('" . $row['seq'] . "'::regclass)") {
                    throw new RuntimeException('Unsupported sequence default in ' . $name . '.' . $column);
                }
                $options['generated'] = 'sequence';
            } elseif ($default !== null) {
                $options['default'] = self::parseSqlValue($type, $default, $name . '.' . $column);
            }

            if (!$row['attnotnull']) {
                $options['nullable'] = true;
            }
            $columns[$column] = $options;

        }

        $statement = $this->pdo->prepare(
            "SELECT k.conname,k.contype,k.conkey::text AS keys,k.condeferrable,k.convalidated,k.connoinherit,
                    k.confdeltype,k.confupdtype,k.confmatchtype,k.conindid,
                    n.nspname AS target_schema,c.relname AS target_table,
                    to_json(ARRAY(SELECT a.attname FROM unnest(k.confkey) WITH ORDINALITY AS f(num,pos)
                        JOIN pg_attribute a ON a.attrelid=k.confrelid AND a.attnum=f.num
                        ORDER BY f.pos))::text AS target_keys,
                    pg_get_constraintdef(k.oid) AS definition
             FROM pg_constraint k LEFT JOIN pg_class c ON c.oid=k.confrelid
             LEFT JOIN pg_namespace n ON n.oid=c.relnamespace WHERE k.conrelid=? ORDER BY k.conname"
        );
        $statement->execute([$oid]);
        $primary = [];
        $unique = [];
        $foreign = [];
        $checks = [];
        $uniqueIndexes = [];
        $quote = $this->pdo->prepare('SELECT quote_ident(?)');
        $ident = static function (string $value) use ($quote): string {
            $quote->execute([$value]);
            return $quote->fetchColumn();
        };
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $constraint) {

            if ($constraint['condeferrable'] || !$constraint['convalidated']) {
                throw new RuntimeException('Unsupported constraint on ' . $name);
            }
            $keys = array_map(static fn (string $number): string => $numbers[(int) $number],
                explode(',', trim($constraint['keys'] ?? '', '{}')));
            if ($constraint['contype'] === 'n') {
                if (count($keys) !== 1 || ($columns[$keys[0]]['nullable'] ?? false)) {
                    throw new RuntimeException('Unsupported NOT NULL constraint on ' . $name);
                }
                // PostgreSQL 18+ also exposes NOT NULL in pg_constraint. Column metadata already contains it.
                continue;
            }

            $key = $constraint['conname'];
            switch ($constraint['contype']) {

                case 'p':
                if ($key !== $name . '_pkey') {
                    throw new RuntimeException('Unsupported primary key name on ' . $name);
                }
                $primary = $keys;
                break;
                case 'u':
                $unique[$key] = $keys;
                $uniqueIndexes[$constraint['conindid']] = true;
                break;
                case 'c':
                if (count($keys) !== 1 || $constraint['connoinherit']) {
                    throw new RuntimeException('Unsupported CHECK on ' . $name);
                }
                $column = $keys[0];
                $checks[$key] = self::parseCheckConstraintDefinition(
                    $constraint['definition'], $ident($column), $column, $columns[$column]['type'],
                );
                break;
                case 'f':
                $action = match ($constraint['confdeltype']) {
                    'r' => ['restrict', 'RESTRICT'],
                    'n' => ['setNull', 'SET NULL'],
                    default => throw new RuntimeException('Unsupported delete action on ' . $name),
                };
                $remote = json_decode($constraint['target_keys'], true, flags: JSON_THROW_ON_ERROR);
                $expected = 'FOREIGN KEY (' . implode(', ', array_map($ident, $keys)) . ') REFERENCES public.'
                . $ident($constraint['target_table']) . '(' . implode(', ', array_map($ident, $remote))
                . ') ON DELETE ' . $action[1];
                if ($constraint['target_schema'] !== 'public' || $constraint['confupdtype'] !== 'a'
                    || $constraint['confmatchtype'] !== 's' || $constraint['definition'] !== $expected) {
                    throw new RuntimeException('Unsupported foreign key on ' . $name);
                }
                $foreign[$key] = ['columns' => $keys,
                    'references' => ['table' => $constraint['target_table'], 'columns' => $remote],
                    'onDelete' => $action[0]];
                break;
                default:
                throw new RuntimeException('Unsupported constraint on ' . $name);

            }

        }


        $statement = $this->pdo->prepare(
            "SELECT i.indexrelid,i.indisprimary,i.indisvalid,i.indisready,i.indkey::text AS keys,c.relname,
                    pg_get_indexdef(i.indexrelid) AS definition
             FROM pg_index i JOIN pg_class c ON c.oid=i.indexrelid WHERE i.indrelid=? ORDER BY c.relname"
        );
        $statement->execute([$oid]);
        $indexes = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $index) {

            $keys = [];
            foreach (explode(' ', $index['keys']) as $number) {
                if (!isset($numbers[(int) $number])) {
                    throw new RuntimeException('Unsupported index expression on ' . $name);
                }
                $keys[] = $numbers[(int) $number];
            }
            $constraintIndex = $index['indisprimary'] || isset($uniqueIndexes[$index['indexrelid']]);
            $prefix = $constraintIndex ? 'CREATE UNIQUE INDEX ' : 'CREATE INDEX ';
            $expected = $prefix . $ident($index['relname']) . ' ON public.' . $ident($name)
            . ' USING btree (' . implode(', ', array_map($ident, $keys)) . ')';
            if (!$index['indisvalid'] || !$index['indisready'] || $index['definition'] !== $expected) {
                throw new RuntimeException('Unsupported index on ' . $name);
            }
            if (!$constraintIndex) {
                $indexes[$index['relname']] = $keys;
            }

        }

        $statement = $this->pdo->prepare(
            'SELECT EXISTS (SELECT 1 FROM pg_inherits WHERE inhrelid=? OR inhparent=?)
                 OR EXISTS (SELECT 1 FROM pg_trigger WHERE tgrelid=? AND NOT tgisinternal)'
        );
        $statement->execute([$oid, $oid, $oid]);
        if ($statement->fetchColumn()) {
            throw new RuntimeException('Unsupported inheritance or triggers on ' . $name);
        }
        return ['columns' => $columns, 'primaryKey' => $primary, 'indexes' => $indexes,
            'uniqueKeys' => $unique, 'foreignKeys' => $foreign, 'checks' => $checks];

    }

    private static function parseCheckConstraintDefinition(
        string $definition,
        string $identifier,
        string $column,
        string $type
    ): array
    {

        $prefix = 'CHECK ((';
        if (!str_starts_with($definition, $prefix) || !str_ends_with($definition, '))')) {
            throw new RuntimeException('Unsupported CHECK expression on ' . $column);
        }
        $expression = substr($definition, strlen($prefix), -2);
        $check = ['column' => $column];
        if ($expression === $identifier . ' IS NULL') {
            return [...$check, 'operator' => 'isNull'];
        }
        if ($expression === $identifier . ' IS NOT NULL') {
            return [...$check, 'operator' => 'isNotNull'];
        }

        $left = preg_quote($identifier, '~');
        if ($type === 'string') {
            $left = '(?:' . $left . '|\(' . $left . '\)::text)';
        }
        if (!in_array($type, ['integer', 'string', 'boolean'], true)) {
            throw new RuntimeException('Unsupported CHECK comparison on ' . $column);
        }
        $values = self::parseCheckMembership($expression, $left, $type, $column);
        if ($values !== null) {
            return [...$check, 'operator' => 'in', 'value' => $values];
        }
        if (!preg_match('~\A' . $left . ' (<>|>=|<=|=|>|<) (.+)\z~sD', $expression, $parts)) {
            throw new RuntimeException('Unsupported CHECK comparison on ' . $column);
        }
        return [...$check, 'operator' => $parts[1] === '<>' ? '!=' : $parts[1],
            'value' => self::parseSqlValue($type, $parts[2], $column)];

    }


    private static function parseCheckMembership(
        string $expression,
        string $left,
        string $type,
        string $column,
    ): ?array
    {

        if (preg_match('~\A' . $left . ' = ANY \((.+)\)\z~sD', $expression, $any)) {

            $array = $any[1];
            if ($type === 'string' && preg_match('~\A\((ARRAY\[.*\])\)::text\[\]\z~sD', $array, $cast)) {
                $array = $cast[1];
            }
            if (!preg_match('~\AARRAY\[(.+)\]\z~sD', $array, $parts)) {
                throw new RuntimeException('Unsupported CHECK array on ' . $column);
            }
            $values = [];
            foreach (self::splitCheckTerms($parts[1], ',') as $literal) {
                $values[] = self::parseCheckMembershipLiteral($type, trim($literal), $column);
            }
            return $values;

        }

        if (!str_contains($expression, ' OR ')) {
            return null;
        }
        $terms = self::splitCheckTerms($expression, ' OR ');
        if (count($terms) === 1) {
            return null;
        }
        $values = [];
        foreach ($terms as $term) {
            if (!preg_match('~\A\(' . $left . ' = (.+)\)\z~sD', $term, $comparison)) {
                throw new RuntimeException('Unsupported CHECK disjunction on ' . $column);
            }
            $values[] = self::parseCheckMembershipLiteral($type, $comparison[1], $column);
        }
        return $values;

    }


    private static function splitCheckTerms(string $expression, string $separator): array
    {
        // pg_get_constraintdef with standard_conforming_strings=on doubles quotes in string literals.
        $terms = preg_split("~'(?:[^']++|'')*'(*SKIP)(*F)|" . preg_quote($separator, '~') . '~s', $expression);
        if ($terms === false) {
            throw new RuntimeException('Could not tokenize CHECK literals.');
        }
        return $terms;
    }


    private static function parseCheckMembershipLiteral(string $type, string $literal, string $column): bool|int|string
    {

        // PostgreSQL may add a widening cast to an array element after resolving a common integer type.
        if ($type === 'integer'
            && preg_match("/\A\((-?[0-9]+|'-?[0-9]+'::(?:smallint|integer))\)::bigint\z/D", $literal, $cast)) {
            $literal = $cast[1];
        }
        return self::parseSqlValue($type, $literal, $column);

    }


    private static function parseSqlValue(string $type, string $default, string $column): mixed
    {

        if ($type === 'instant' && $default === 'CURRENT_TIMESTAMP') {
            return ['expression' => 'now'];
        }
        if ($type === 'boolean' && in_array($default, ['true', 'false'], true)) {
            return $default === 'true';
        }
        if ($type === 'integer'
            && preg_match("/\A(?:'(-?[0-9]+)'::(?:smallint|integer|bigint)|\((-?[0-9]+)\)|(-?[0-9]+))\z/D", $default, $value,
                PREG_UNMATCHED_AS_NULL)) {
            $number = filter_var($value[1] ?? $value[2] ?? $value[3], FILTER_VALIDATE_INT);
            if ($number !== false) {
                return $number;
            }
        }
        if ($type === 'string'
            && preg_match("/\A'((?:[^']|'')*)'::(?:text|character varying)\z/sD", $default, $value)) {
            return str_replace("''", "'", $value[1]);
        }
        throw new RuntimeException('Unsupported default in ' . $column);

    }

}
