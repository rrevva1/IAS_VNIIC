<?php

require_once __DIR__ . '/local-env.php';

$params = require __DIR__ . '/params.php';
$db = require __DIR__ . '/test_db.php';

/**
 * Конфигурация Yii2 для unit и functional (integration) тестов Codeception.
 */
return [
    'id' => 'ias-uts-tests',
    'name' => 'ИАС УТС ФГУП "ВНИИ "Центр"',
    'basePath' => dirname(__DIR__),
    'language' => 'ru-RU',
    'sourceLanguage' => 'ru-RU',
    'homeUrl' => ['site/index'],
    'aliases' => [
        '@bower' => '@vendor/bower-asset',
        '@npm'   => '@vendor/npm-asset',
        '@uploads' => dirname(__DIR__) . '/storage/uploads',
    ],
    'components' => [
        'db' => $db,
        'cache' => [
            'class' => \yii\caching\ArrayCache::class,
        ],
        'mailer' => [
            'class' => \yii\symfonymailer\Mailer::class,
            'viewPath' => '@app/mail',
            'useFileTransport' => true,
            'messageClass' => \yii\symfonymailer\Message::class,
        ],
        'assetManager' => [
            'basePath' => __DIR__ . '/../web/assets',
        ],
        'urlManager' => [
            'showScriptName' => true,
        ],
        'user' => [
            'identityClass' => \app\models\entities\Users::class,
            'enableAutoLogin' => false,
            'loginUrl' => ['site/login'],
        ],
        'errorHandler' => [
            'errorAction' => 'site/error',
        ],
        'request' => [
            'cookieValidationKey' => 'ias-uts-test-cookie-validation-key',
            'enableCsrfValidation' => false,
        ],
    ],
    'params' => $params,
];
