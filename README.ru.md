# GalaxyDBMigrationPostgres — руководство пользователя

Адаптер PostgreSQL/PDO для GalaxyDBMigration. PHP >= 8.4, ext-pdo_pgsql, common ^0.2.0.
MIT © 2026 Mylnikov Denis. Версия 0.1.0 доступна на [Packagist](https://packagist.org/packages/denetorus/galaxy-db-migration-postgres).
[English](README.md). Решения/гарантии: [ADR EN](docs/adr/ADR-001-GalaxyDBMigrationPostgres.md),
[ADR RU](docs/adr/ADR-001-GalaxyDBMigrationPostgres.ru.md).

## Посмотрите SQL до запуска миграции

Допустим, вы хотите создать таблицу `records`. В проекте с установленным пакетом сохраните `schema.json` рядом с `vendor/`. Установка описана ниже.

```json
{
  "tables": {
    "records": {
      "columns": {
        "id": {"type": "integer", "bits": 32},
        "name": {"type": "string", "length": 80, "nullable": true}
      },
      "primaryKey": ["id"]
    }
  }
}
```

Сохраните код в `plan.php` и запустите `php plan.php`. Подключение к PostgreSQL на этом шаге не нужно.

```php
<?php

use Galaxy\DBMigrationPostgres\GMigratorPostgres;

require __DIR__ . '/vendor/autoload.php';

$target = file_get_contents(__DIR__ . '/schema.json');
foreach (GMigratorPostgres::buildSchemaDiffSql(null, $target) as $statement) {
    echo $statement, ';', PHP_EOL;
}
```

Вы увидите `CREATE TABLE` для `public.records`. Чтобы увидеть SQL для добавления столбца в существующую таблицу, сохраните исходное описание в `previous.json`, добавьте новый столбец в `schema.json` и передайте содержимое `previous.json` вместо `null`. План покажет `ALTER TABLE … ADD COLUMN`.

### Что делать дальше

- **Проверить применение с нуля.** Запустите [готовый пример](examples/execute.php) на новой тестовой БД по инструкции ниже. Он создаст демонстрационную таблицу и запись в журнале. Успешно применённый файл при повторном запуске той же очереди будет пропущен.
- **Подключить существующую БД.** Получите описание нужных таблиц через `readDatabaseSchema(['records'])`, сверив его с ожидаемой структурой. Затем зарегистрируйте проверенный JSON через `registerDatabaseSchema($json, hash('sha256', $json))`. Мигратор сохранит исходную схему для следующих изменений.
- **Подготовить следующее изменение.** Измените целевой JSON, просмотрите `buildNextMigrationPlan()`, сохраните файл через `createMigration()` и примените очередь через `executeMigrations()` после проверки на тестовой БД.

## Установка

После выпуска версии 0.2 установите её через `composer require denetorus/galaxy-db-migration-postgres:^0.2.0`.
Адаптер требует `GalaxyDBMigration` (`denetorus/galaxy-db-migration:^0.2.0`).

Для проверки локальной копии создайте отдельный Composer-проект:

```text
php tests/create-consumer.php /absolute/new-pg-consumer /absolute/GalaxyDBMigrationPostgres /absolute/GalaxyDBMigration
cd /absolute/new-pg-consumer
composer install --no-dev --no-scripts --no-plugins
composer dump-autoload --optimize --strict-psr --no-scripts --no-plugins
composer check-platform-reqs
```

Только external fixture назначает local version 0.2.0 и repositories с symlink=false. Это не проверка
Packagist. Если common уже опубликован, опустите последний аргумент: именно так работает CI,
которому нужен настоящий common^0.2.0 из Packagist. Не обходите эту release dependency в workflow.

## Пример 1: безопасное SQL-планирование без соединения

Из корня адаптера:

```text
php examples/plan.php /absolute/new-pg-consumer/vendor/autoload.php
```

Полный автономный examples/plan.php содержит собственную схему demo_records(id integer PRIMARY KEY),
вызывает GMigratorPostgres::buildSchemaDiffSql(null,$schemaJson) и печатает CREATE TABLE.
Он не создаёт PDO, не читает app config, не подключается к серверу. Явный план:

```php
$plan = GMigratorPostgres::buildMigrationPlan($baseJson, $targetJson, $operationsJson);
```

План содержит base/target hashes, нормализованные operations,sql,checks,copy/backfill/verify steps,
deletions и confirmation для разрушительных действий. Просмотрите весь план, затем передайте его
точный SHA256 в createMigration для destructive changes. Любое изменение входов/порядка/SQL
меняет подтверждение. Произвольный SQL не импортируется.

## Пример 2: выполнение в собственной новой пустой тестовой БД

Отдельно подготовьте НОВУЮ disposable БД galaxy_migration_acceptance_<hex> на 127.0.0.1.
Через environment процесса задайте GALAXY_ACCEPTANCE_DSN строго вида
pgsql:host=127.0.0.1;port=5432;dbname=galaxy_migration_acceptance_<hex>,
GALAXY_ACCEPTANCE_USER и GALAXY_ACCEPTANCE_PASSWORD. Не помещайте реальные credentials в CLI arguments,
migrations, примеры или отчёты. Изолируйте fixture role/database от прикладных БД.

```text
php examples/execute.php /absolute/new-pg-consumer/vendor/autoload.php
```

Автономный пример отклоняет другие имена ДО подключения, сверяет current_database и пустые public/
galaxy_migration relations, создаёт собственную random temporary очередь и применяет одну initial migration.
Создаются только demo_records и служебные таблицы мигратора. Synthetic БД/файлы оставляются для проверки;
пример работает с заранее созданной БД. Для примера нужна отдельная пустая БД,
не та, на которой уже выполнялся acceptance. Запуск на прикладной базе запрещён guard-политикой примера.

## Прикладное использование

```php
$migrator = new GMigratorPostgres(
    connection: $pdo,
    migrationsDirectory: $queueDirectory,
    targetSchemaFile: $targetJsonFile,
    baseSchemaFile: null,
);
$status = $migrator->getMigrationQueueStatus();
$plan = $migrator->buildNextMigrationPlan();
// Отдельно: review, backup и остановка прикладного доступа, затем запись.
$results = $migrator->executeMigrations();
```

PDO создаёт/хранит вызывающий код. Адаптер проверяет driver pgsql и устанавливает ERRMODE_EXCEPTION;
не закрывает PDO и не поддерживает вызов внутри уже открытой транзакции. search_path и
standard_conforming_strings задаются transaction-local. Используйте отдельную migration connection/role.

API: readStoredSchema():?array (version/config/sha256 с проверкой checksum),
readDatabaseSchema(?array $scope=null):string (physical JSON, read-only transaction),
registerDatabaseSchema(config,expectedHash):bool (сверка/первичная регистрация),
getMigrationQueueStatus():array (applied/pending), buildNextMigrationPlan(operations?):array,
createMigration(slug,operations?,confirmation?):string,generatePhpSchema():string,executeMigrations():array.
Последний — единственная public точка выполнения очереди. Static planning выше не делает I/O.
`generatePhpSchema()` возвращает PHP-код метаданных схемы.

## Безопасность, транзакции и права

Сделайте backup и закройте ВЕСЬ прикладной доступ. До первой записи сверяются структура очереди,
журнал и physical managed scope: плохой metadata/план более позднего файла блокирует ранние записи.
Однако data-dependent проверки выполняются в транзакции КАЖДОГО файла, не всей очереди.
При поздней ошибке ранее committed files остаются применёнными; whole-queue rollback не обещан.
Повторное выполнение пропускает уже записанные в журнал идентичные файлы.

Каждый файл использует transaction/advisory lock, lock_timeout 5 секунд и relation locks, включая ACCESS EXCLUSIVE
для соответствующих проверок. DDL/data writes/final physical verification/snapshot/journal фиксируются
вместе, ошибка откатывает файл. Status не резервирует будущую запись; execute повторно проверяет именно
прочитанные для запуска bytes. Online migration/concurrency/backup/crash recovery гарантий нет.

Управляются public tables текущего recorded/target scope плюс имена будущих таблиц очереди.
Посторонние relations игнорируются, пока не занимают managed names. readDatabaseSchema без scope читает
ВСЕ public relations и может отклонить неподдерживаемые features/types; для managed export передайте scope.
Поддержан ограниченный общий формат tables/columns/ordinary indexes/PK/UNIQUE/FK/CHECK, не весь PostgreSQL.
Удаления — RESTRICT, без автоматического CASCADE. Для shrink/NOT NULL/conversion/CHECK проверяются данные.
Состав PK не меняется; поддержаны widening integer/column rename с сохранением ключей. Copy-then-drop требует
verifyColumnCopy после последней записи пары. Неподдерживаемые особенности не переписываются молча.
Полный JSON/operation контракт описан в руководстве общего компонента.

Файлы YYYYMMDDTHHMMSSZ_slug.json и raw SHA256: сохраните ВСЕ applied files, защитите их от изменения/
удаления/посторонней записи. Даже whitespace меняет identity. Снимок хранит исходный JSON с templates,
сравнения раскрывают/нормализуют его. galaxy_migration.schema_state — один текущий snapshot;
galaxy_migration.migrations — журнал применённых файлов. Если schema_state отсутствует, существующая
galaxy_migration.versions может читаться как fallback snapshot. Её строки не удаляются и не пополняются.
Это поддержка чтения имеющихся данных, а не обещание прежних классов/методов/API aliases.

Migration role нужны CONNECT, ownership/ALTER на managed tables, необходимые SELECT/UPDATE/DDL/index/
sequence rights, CREATE на БД для galaxy_migration и права в public. Доступ PUBLIC к metadata schema
отзывается; прикладная роль не должна менять journal/snapshot. Read-only/restricted права должны завершать
операцию ошибкой без частичного применения. Реальный grant-набор проверяйте отдельно: tests не доказывают
универсальную совместимость всех role configurations.

## Проверки для разработки

```text
php tests/planning.php /absolute/new-pg-consumer/vendor/autoload.php
php tests/acceptance.php /absolute/new-pg-consumer/vendor/autoload.php
php tests/lint.php
```

Planning не подключается к БД. Acceptance требует guarded localhost/empty DB, проверяет rollback/journal/
drift/replay/constraints/copies/destructive confirmation/metadata access. Credentials только в environment.
Синтетические файлы/БД сохраняются. Installed mode проверяет provenance классов без source overrides;
без аргумента tests требуют обычный checkout vendor/autoload.php, не sibling source mappings.

CI: Ubuntu/PHP 8.4, PostgreSQL 15/19 fresh services, contents:read, pinned actions, без публикации.
Совместимость проверена на PostgreSQL 10.20, 10.23 и на каждой основной ветке с 11 по 19.
На каждой проверенной версии прошли все 33 приёмочные проверки. Для новых установок выбирайте версию,
которую ещё поддерживает [проект PostgreSQL](https://www.postgresql.org/support/versioning/).
GitHub Actions проверил выпуск на PostgreSQL 15 и 19.
