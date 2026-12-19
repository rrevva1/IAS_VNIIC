<?php

require_once __DIR__ . '/local-env.php';

$params = require __DIR__ . '/params.php';
$db = require __DIR__ . '/db.php';

$secretsFile = __DIR__ . '/secrets-local.php';
$secrets = is_file($secretsFile) ? require $secretsFile : [];
$legacyCookieKeyEnv = getenv('COOKIE_VALIDATION_KEY');
$legacyCookieKey = ($legacyCookieKeyEnv !== false && $legacyCookieKeyEnv !== '')
    ? (string) $legacyCookieKeyEnv
    : (is_array($secrets) && !empty($secrets['cookieValidationKey']) ? (string) $secrets['cookieValidationKey'] : '');

$isDevEnv = defined('YII_ENV_DEV') && YII_ENV_DEV;
$isTestEnv = defined('YII_ENV_TEST') && YII_ENV_TEST;
$isProdEnv = !$isDevEnv && !$isTestEnv;

$primaryCookieKeyEnv = getenv('YII_COOKIE_VALIDATION_KEY');
$cookieValidationKey = ($primaryCookieKeyEnv === false || trim((string) $primaryCookieKeyEnv) === '') && $legacyCookieKey !== ''
    ? $legacyCookieKey
    : ias_get_secret('YII_COOKIE_VALIDATION_KEY', $isProdEnv);

$isDebug = defined('YII_DEBUG') && YII_DEBUG;
$isSecureCookie = !$isDevEnv
    && !empty($_SERVER['HTTPS'])
    && strtolower((string) $_SERVER['HTTPS']) !== 'off';

$config = [
    'id' => 'basic',
    'name' => 'ИАС УТС ФГУП "ВНИИ "Центр"',
    'basePath' => dirname(__DIR__),
    'bootstrap' => ['log'],
    'language' => 'ru-RU',
    'sourceLanguage' => 'ru-RU',
    'homeUrl' => ['site/index'],
    'on beforeRequest' => static function () {
        if (!Yii::$app->user->isGuest && Yii::$app->user->identity instanceof \app\models\entities\Users) {
            Yii::$app->setHomeUrl(Yii::$app->user->identity->getHomeUrl());
        }
    },
    'aliases' => [
        '@bower' => '@vendor/bower-asset',
        '@npm'   => '@vendor/npm-asset',
        /** Вложения вне document root (недоступны по прямому URL) */
        '@uploads' => dirname(__DIR__) . '/storage/uploads',
    ],
    'components' => [
        'request' => [
            // Секретный ключ подписи cookie загружается через ias_get_secret('YII_COOKIE_VALIDATION_KEY', ...)
            'cookieValidationKey' => $cookieValidationKey,
            'trustedHosts' => ['127.0.0.1', '::1'],
        ],
        // Разные имена cookie сессии по порту: на 8080 и 8081 — отдельные сессии (две учётки в браузере).
        'session' => [
            'name' => 'PHPSESSID_' . (isset($_SERVER['SERVER_PORT']) ? $_SERVER['SERVER_PORT'] : '80'),
            'timeout' => 3600,
            'cookieParams' => [
                'httpOnly' => true,
                'secure' => $isSecureCookie,
                'sameSite' => \yii\web\Cookie::SAME_SITE_LAX,
            ],
        ],
        'cache' => [
            'class' => 'yii\caching\FileCache',
        ],
        'user' => [
            'identityClass' => 'app\models\entities\Users',
            'enableAutoLogin' => true,
            'loginUrl' => ['site/login'],
            // Разные cookie автологина по порту — выход на одном порту не сбрасывает вход на другом
            'identityCookie' => [
                'name' => '_identity_' . (isset($_SERVER['SERVER_PORT']) ? $_SERVER['SERVER_PORT'] : '80'),
                'httpOnly' => true,
                'secure' => $isSecureCookie,
                'sameSite' => \yii\web\Cookie::SAME_SITE_LAX,
            ],
        ],
        'errorHandler' => [
            'errorAction' => 'site/error',
        ],
        'mailer' => [
            'class' => \yii\symfonymailer\Mailer::class,
            'viewPath' => '@app/mail',
            // отправлять все письма в файл по умолчанию.
            'useFileTransport' => true,
        ],
        'log' => [
            'traceLevel' => $isDebug ? 3 : 0,
            'targets' => [
                [
                    'class' => 'yii\log\FileTarget',
                    'levels' => ['error', 'warning'],
                    'logVars' => $isDebug ? ['_GET', '_POST', '_FILES', '_SERVER'] : ['_GET'],
                    'maskVars' => [
                        '_POST.LoginForm.password',
                        '_POST.Users.password_plain',
                        '_POST.Users.password_confirm',
                        '_POST.password',
                        '_POST.password_plain',
                        '_POST.password_confirm',
                        '_POST._csrf',
                        '_POST.printer_password',
                        '_SERVER.DB_PASSWORD',
                        '_SERVER.PGPASSWORD',
                        '_SERVER.POSTGRES_PASSWORD',
                        '_SERVER.LOCAL_DB_PASSWORD',
                        '_SERVER.COOKIE_VALIDATION_KEY',
                        '_SERVER.YII_COOKIE_VALIDATION_KEY',
                        '_SERVER.HTTP_AUTHORIZATION',
                        '_SERVER.PHP_AUTH_PW',
                        '_SERVER.HTTP_COOKIE',
                        '_COOKIE',
                        '_SESSION',
                    ],
                ],
            ],
        ],
        'db' => $db,
        'assetManager' => [
            'appendTimestamp' => true,
            'bundles' => [
                // Highcharts: скрипты в npm пакете лежат в подпапке package/
                'miloschuman\highcharts\HighchartsAsset' => [
                    'class' => 'app\assets\HighchartsAssetOverride',
                ],
            ],
        ],
        /*
        'urlManager' => [
            'enablePrettyUrl' => true,
            'showScriptName' => false,
            'rules' => [
            ],
        ],
        */
    ],
    'modules' => [
   'gridview' =>  [
        'class' => '\kartik\grid\Module',
        // другие настройки модуля grid
    ],
   'gridviewKrajee' =>  [
        'class' => '\kartik\grid\Module',
        // другие настройки модуля grid
    ]
   ],
 
    'params' => $params,
];

if (defined('YII_ENV_DEV') && YII_ENV_DEV) {
    // настройки конфигурации для 'dev' окружения (модули подключаются только если установлены)
    if (class_exists('yii\debug\Module')) {
        $config['bootstrap'][] = 'debug';
        $config['modules']['debug'] = [
            'class' => 'yii\debug\Module',
            'allowedIPs' => ['127.0.0.1', '::1'],
            'checkAccessCallback' => static function ($action) {
                $controller = Yii::$app->controller;
                if ($controller !== null && $controller->id === 'site') {
                    $actionId = $action !== null ? $action->id : ($controller->action->id ?? null);
                    if ($actionId === 'login') {
                        return false;
                    }
                }
                return true;
            },
        ];
    }
    if (class_exists('yii\gii\Module')) {
        $config['bootstrap'][] = 'gii';
        $config['modules']['gii'] = [
            'class' => 'yii\gii\Module',
            'allowedIPs' => ['127.0.0.1', '::1'],
        ];
    }
}

return $config;
