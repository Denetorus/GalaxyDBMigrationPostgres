<?php
declare(strict_types=1);

use Galaxy\DBMigrationPostgres\GMigratorPostgres;

require $argv[1] ?? dirname(__DIR__) . '/vendor/autoload.php';
$schema = '{"tables":{"demo_records":{"columns":{"id":{"type":"integer"}},"primaryKey":["id"]}}}';
echo json_encode(GMigratorPostgres::buildSchemaDiffSql(null, $schema), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
