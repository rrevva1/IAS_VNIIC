<?php

require_once __DIR__ . '/local-env.php';

// Учётные данные БД читаются из переменных окружения (DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASSWORD)
// с резервным чтением из локального файла config/secrets-local.php (не отслеживается в Git).
$secretsFile = __DIR__ . '/secrets-local.php';
$secrets = is_file($secretsFile) ? require $secretsFile : [];
$dbSecrets = is_array($secrets) && isset($secrets['db']) && is_array($secrets['db'])
    ? $secrets['db']
    : [];

$readEnv = static function (string $name): ?string {
    $val = getenv($name);
    if ($val === false) {
        return null;
    }
    $val = (string) $val;
    return $val !== '' ? $val : null;
};

$readSecret = static function (string $key) use ($dbSecrets): ?string {
    if (!isset($dbSecrets[$key])) {
        return null;
    }
    $val = (string) $dbSecrets[$key];
    return $val !== '' ? $val : null;
};

$host = $readEnv('DB_HOST') ?? $readSecret('host') ?? 'localhost';
$port = $readEnv('DB_PORT') ?? $readSecret('port') ?? '5432';
$dbname = $readEnv('DB_NAME') ?? $readSecret('dbname') ?? 'ias_vniic';
$username = $readEnv('DB_USER') ?? $readSecret('username') ?? 'postgres';
$password = $readEnv('DB_PASSWORD') ?? $readSecret('password');

if ($password === null || $password === '') {
    throw new \RuntimeException(
        'Не задан пароль подключения к БД (DB_PASSWORD). '
        . 'Установите переменную окружения DB_PASSWORD или скопируйте '
        . 'config/secrets-local.example.php в config/secrets-local.php и укажите db.password.'
    );
}

$yiiEnv = getenv('YII_ENV') ?: 'prod';

return [
    'class' => 'yii\db\Connection',
    'dsn' => "pgsql:host={$host};port={$port};dbname={$dbname}",
    'username' => $username,
    'password' => $password,
    'charset' => 'utf8',
    // Целевая схема в БД — tech_accounting.
    // По умолчанию Yii2 для PostgreSQL считает defaultSchema = public,
    // поэтому явно переназначаем схему, чтобы таблицы без префикса
    // (users, roles, tasks и т.п.) искались в tech_accounting.
    'schemaMap' => [
        'pgsql' => [
            'class' => \yii\db\pgsql\Schema::class,
            'defaultSchema' => 'tech_accounting',
        ],
    ],
    // Дополнительно фиксируем search_path для совместимости с SQL‑скриптами.
    'on afterOpen' => function ($event) {
        $event->sender->createCommand('SET search_path TO tech_accounting')->execute();
    },

    // Schema cache options (for production environment)
    'enableSchemaCache' => $yiiEnv === 'prod',
    'schemaCacheDuration' => 3600,
    'schemaCache' => 'cache',
];


