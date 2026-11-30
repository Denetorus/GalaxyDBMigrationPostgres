<?php
declare(strict_types=1);

use Galaxy\DBMigration\MigrationFiles;
use Galaxy\DBMigrationPostgres\GMigratorPostgres;

require $argv[1] ?? dirname(__DIR__) . '/vendor/autoload.php';
$dsn = getenv('GALAXY_ACCEPTANCE_DSN') ?: '';
if (!preg_match('/\Apgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=(galaxy_migration_acceptance_[a-f0-9]+)\z/D', $dsn, $match)) {
    throw new RuntimeException('Use an explicitly provisioned empty acceptance database, never an application database.');
}
try {

    $pdo = new PDO($dsn, getenv('GALAXY_ACCEPTANCE_USER') ?: '', getenv('GALAXY_ACCEPTANCE_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    if ($pdo->query('SELECT current_database()')->fetchColumn() !== $match[1]
        || $pdo->query("SELECT EXISTS(SELECT 1 FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
            WHERE n.nspname IN ('public','galaxy_migration'))")->fetchColumn()) {
        throw new RuntimeException('Example requires its own empty acceptance database.');
    }
    $directory = sys_get_temp_dir() . '/galaxy-migration-example-' . bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $schema = '{"tables":{"demo_records":{"columns":{"id":{"type":"integer"}},"primaryKey":["id"]}}}';
    MigrationFiles::create($directory, 'initial', json_encode(['base' => null, 'schema' => $schema], JSON_THROW_ON_ERROR));
    $migrator = new GMigratorPostgres(connection: $pdo, migrationsDirectory: $directory);
    $status = $migrator->getMigrationQueueStatus();
    if (count($status['pending']) !== 1) {
        throw new RuntimeException('Unexpected example queue.');
    }
    $results = $migrator->executeMigrations();
    if (count($results) !== 1 || $migrator->readStoredSchema() === null) {
        throw new RuntimeException('Example migration was not applied.');
    }
    echo 'PASS guarded execution example; synthetic database and files retained for inspection.', PHP_EOL;

} catch (PDOException $error) {
    fwrite(STDERR, 'PostgreSQL example failed, SQLSTATE ' . $error->getCode() . PHP_EOL);
    exit(1);
}
