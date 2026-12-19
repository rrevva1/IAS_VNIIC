<?php
define('YII_ENV', 'test');
defined('YII_DEBUG') or define('YII_DEBUG', true);

require_once __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';
require __DIR__ . '/../vendor/autoload.php';

if (PHP_VERSION_ID < 80400 && !class_exists(\Dom\HTMLDocument::class, false)) {
    require_once __DIR__ . '/_support/DomHtmlDocumentCompat.php';
}
