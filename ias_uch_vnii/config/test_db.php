<?php

$db = require __DIR__ . '/db.php';

// В CI можно указать изолированную тестовую БД через DB_TEST_NAME.
// Локально переиспользуется PostgreSQL-конфигурация из db.php, а тесты изолируются
// через транзакции Codeception (cleanup: true) и явные rollback-блоки.
$testDbName = getenv('DB_TEST_NAME');
if ($testDbName !== false && trim((string) $testDbName) !== '') {
    $host = getenv('DB_HOST') ?: 'localhost';
    $port = getenv('DB_PORT') ?: '5432';
    $db['dsn'] = "pgsql:host={$host};port={$port};dbname=" . trim((string) $testDbName);
}

$db['enableSchemaCache'] = false;

return $db;
