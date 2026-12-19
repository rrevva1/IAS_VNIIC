<?php

require_once __DIR__ . '/../config/local-env.php';

// Fail-closed по умолчанию: prod и выключенный debug/display_errors.
$yiiEnvRaw = getenv('YII_ENV');
$yiiEnv = ($yiiEnvRaw !== false && trim((string) $yiiEnvRaw) !== '')
    ? strtolower(trim((string) $yiiEnvRaw))
    : 'prod';
if (!in_array($yiiEnv, ['prod', 'dev', 'test'], true)) {
    $yiiEnv = 'prod';
}

$yiiDebugRaw = getenv('YII_DEBUG');
$yiiDebug = $yiiDebugRaw !== false
    ? in_array(strtolower(trim((string) $yiiDebugRaw)), ['1', 'true', 'yes', 'on'], true)
    : false;

// В режиме prod отладка всегда запрещена.
if ($yiiEnv === 'prod') {
    $yiiDebug = false;
}

error_reporting($yiiDebug ? E_ALL : (E_ALL & ~E_NOTICE & ~E_DEPRECATED & ~E_STRICT));
ini_set('display_errors', $yiiDebug ? '1' : '0');

defined('YII_DEBUG') or define('YII_DEBUG', $yiiDebug);
defined('YII_ENV') or define('YII_ENV', $yiiEnv);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';

$config = require __DIR__ . '/../config/web.php';

(new yii\web\Application($config))->run();
