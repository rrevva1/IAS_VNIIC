<?php
/** @var yii\web\View $this */
/** @var string $content */

use app\assets\AppAsset;
use app\assets\LayoutAsset;
use app\widgets\Alert;
use yii\bootstrap5\Breadcrumbs;
use yii\bootstrap5\Html;

LayoutAsset::register($this);
AppAsset::register($this);

$this->registerCsrfMetaTags();
$this->registerMetaTag(['charset' => Yii::$app->charset], 'charset');
$this->registerMetaTag(['name' => 'viewport', 'content' => 'width=device-width, initial-scale=1, shrink-to-fit=no']);
$this->registerMetaTag(['name' => 'description', 'content' => $this->params['meta_description'] ?? '']);
$this->registerMetaTag(['name' => 'keywords', 'content' => $this->params['meta_keywords'] ?? '']);
$this->registerLinkTag(['rel' => 'icon', 'type' => 'image/x-icon', 'href' => Yii::getAlias('@web/favicon.ico')]);

$displayName = null;
$displayNameFull = null;
if (!Yii::$app->user->isGuest && Yii::$app->user->identity) {
    $u = Yii::$app->user->identity;
    $displayName = $u->getSidebarDisplayName();
    $displayNameFull = trim((string) $u->full_name) !== '' ? $u->full_name : null;
}

$sidebarExpanded = !isset($_COOKIE['sidebarExpanded']) || $_COOKIE['sidebarExpanded'] === '1';
$mainClass = 'main-content d-flex flex-column';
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
                var theme = window.localStorage ? window.localStorage.getItem('ias_theme') : null;
                var density = window.localStorage ? window.localStorage.getItem('ias_density') : null;
                root.setAttribute('data-theme', theme === 'dark' ? 'dark' : 'light');
                root.setAttribute('data-density', density === 'compact' ? 'compact' : 'comfortable');
            } catch (e) {
                document.documentElement.setAttribute('data-theme', 'light');
                document.documentElement.setAttribute('data-density', 'comfortable');
            }
        })();
    </script>
    <?php $this->head() ?>
</head>
<body class="app-body">
<?php $this->beginBody() ?>

<a class="ias-skip-link" href="#main-content">Перейти к основному содержимому</a>

<?= $this->render('_sidebar', [
    'sidebarExpanded' => $sidebarExpanded,
    'displayName' => $displayName,
    'displayNameFull' => $displayNameFull,
]) ?>

<main id="main-content" class="<?= $mainClass ?>" tabindex="-1">
    <div class="content-wrapper flex-grow-1 p-4">
        <?php
        // Breadcrumbs отключены по требованию: на страницах не используются
        // заголовки/маршрутизация вида "Учет ТС / ...".
        ?>
        <?= Alert::widget() ?>
        <?= $content ?>
    </div>
</main>

<?php $this->endBody() ?>
</body>
</html>
<?php $this->endPage() ?>
