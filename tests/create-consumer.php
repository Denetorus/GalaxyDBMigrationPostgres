<?php
declare(strict_types=1);

$directory = $argv[1] ?? throw new InvalidArgumentException('New consumer directory required.');
$package = realpath($argv[2] ?? dirname(__DIR__));
if ($package === false || file_exists($directory)) {
    throw new InvalidArgumentException('Use a new fixture directory and an existing package.');
}
mkdir($directory, 0700, true);
$repositories = [['type' => 'path', 'url' => str_replace('\\', '/', $package),
        'options' => ['symlink' => false, 'versions' => ['denetorus/galaxy-db-migration-postgres' => '0.1.0']]]];
// Optional LOCAL verification only. CI omits this argument and requires published common ^0.1.0.
if (isset($argv[3])) {

    $common = realpath($argv[3]);
    if ($common === false) {
        throw new InvalidArgumentException('Common fixture package does not exist.');
    }
    $repositories[] = ['type' => 'path', 'url' => str_replace('\\', '/', $common),
        'options' => ['symlink' => false, 'versions' => ['denetorus/galaxy-db-migration' => '0.1.0']]];
    $repositories[] = ['packagist.org' => false];

}
$manifest = ['name' => 'galaxy-check/migration-postgres-consumer', 'type' => 'project', 'license' => 'MIT',
    'require' => ['php' => '>=8.4', 'denetorus/galaxy-db-migration-postgres' => '^0.1.0'],
    'repositories' => $repositories];
file_put_contents($directory . '/composer.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
