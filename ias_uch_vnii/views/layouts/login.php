<?php
/** @var yii\web\View $this */
/** @var string $content */

use app\assets\LoginAsset;
use app\widgets\Alert;
use yii\bootstrap5\Html;

LoginAsset::register($this);

$this->registerCsrfMetaTags();
$this->registerMetaTag(['charset' => Yii::$app->charset], 'charset');
$this->registerMetaTag(['name' => 'viewport', 'content' => 'width=device-width, initial-scale=1, shrink-to-fit=no']);
$this->registerLinkTag(['rel' => 'icon', 'type' => 'image/x-icon', 'href' => Yii::getAlias('@web/favicon.ico')]);
$this->registerLinkTag([
    'rel' => 'stylesheet',
    'href' => Yii::$app->request->baseUrl . '/vendor/fontawesome/css/all.min.css',
]);
$this->registerCssFile('@web/css/common/tokens.css', ['depends' => [LoginAsset::class]]);
$this->registerCssFile('@web/css/common/theme-corporate.css', ['depends' => [LoginAsset::class]]);
?>
<?php $this->beginPage() ?>
<!DOCTYPE html>
<html lang="ru" class="h-100">
<head>
    <title><?= Html::encode($this->title) ?></title>
    <script>
        (function () {
            try {
                var root = document.documentElement;
                var ls = window.localStorage;
                var mode = ls ? ls.getItem('ias_theme_mode') : null;
                if (mode !== 'dark' && mode !== 'light' && mode !== 'system') {
                    var legacy = ls ? ls.getItem('ias_theme') : null;
                    mode = (legacy === 'dark' || legacy === 'light') ? legacy : 'light';
                }
                var theme = mode === 'system'
                    ? ((window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) ? 'dark' : 'light')
                    : mode;
                var preset = ls ? ls.getItem('ias_theme_preset') : null;
                var validPresets = { antigravity: 1, 'tokyo-night': 1, slate: 1, solarized: 1, emerald: 1, stone: 1 };
                if (!preset || !validPresets[preset]) {
                    preset = 'antigravity';
                }
                var density = ls ? ls.getItem('ias_density') : null;
                root.setAttribute('data-theme', theme);
                root.setAttribute('data-theme-preset', preset);
                root.setAttribute('data-density', density === 'compact' ? 'compact' : 'comfortable');
            } catch (e) {
                var r = document.documentElement;
                r.setAttribute('data-theme', 'light');
                r.setAttribute('data-theme-preset', 'antigravity');
                r.setAttribute('data-density', 'comfortable');
            }
        })();
    </script>
    <?php $this->head() ?>
</head>
<body class="login-layout">
<?php $this->beginBody() ?>

<main class="login-layout__main" role="main">
    <?= Alert::widget() ?>
    <?= $content ?>
</main>

<?php $this->endBody() ?>
</body>
</html>
<?php $this->endPage() ?>
