<?php
/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

namespace app\assets;

use yii\web\AssetBundle;

/**
 * Главный asset bundle приложения.
 *
 * @author Qiang Xue <qiang.xue@gmail.com>
 * @since 2.0
 */
class AppAsset extends AssetBundle
{
    public $basePath = '@webroot';
    public $baseUrl = '@web';
    public $css = [
        'vendor/fontawesome/css/all.min.css',
        'css/common/typography.css',
        'css/common/site.css',
        'css/common/tokens.css',
        'css/common/theme-corporate.css',
    ];
    public $js = [
        'js/common/escape.js',
        'js/common/ui-prefs.js',
        'js/common/ias-drawer.js',
        'js/common/ias-command-palette.js',
    ];
    public $depends = [
        'yii\web\YiiAsset',
        'yii\bootstrap5\BootstrapAsset'
    ];
}
