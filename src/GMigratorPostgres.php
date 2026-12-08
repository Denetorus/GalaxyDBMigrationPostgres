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

                $plan = PostgresMigrationSql::buildSchemaDiffPlan($base['config'] ?? null, $config);
                $sql = $plan['sql'];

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
                    $table = 'public.' . PostgresMigrationSql::formatSqlIdentifier($check['table']);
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
        return PostgresMigrationSql::buildMigrationPlan($previous, $next, $migration);
    }

    public static function buildSchemaDiffSql(?string $previous, string $next): array
    {
        return PostgresMigrationSql::buildSchemaDiffSql($previous, $next);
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

}
