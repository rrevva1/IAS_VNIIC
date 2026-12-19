<?php
/** @var yii\web\View $this */
/** @var string $content */

use app\assets\AppAsset;
use app\assets\LayoutAsset;
use app\widgets\Alert;
use yii\bootstrap5\Html;
use yii\helpers\Url;

LayoutAsset::register($this);
AppAsset::register($this);

$this->registerCsrfMetaTags();
$this->registerMetaTag(['charset' => Yii::$app->charset], 'charset');
$this->registerMetaTag(['name' => 'viewport', 'content' => 'width=device-width, initial-scale=1, shrink-to-fit=no']);
$this->registerMetaTag(['name' => 'description', 'content' => $this->params['meta_description'] ?? '']);
$this->registerMetaTag(['name' => 'keywords', 'content' => $this->params['meta_keywords'] ?? '']);
$this->registerLinkTag(['rel' => 'icon', 'type' => 'image/x-icon', 'href' => Yii::getAlias('@web/favicon.ico')]);

$isGuest = Yii::$app->user->isGuest;
$identity = !$isGuest ? Yii::$app->user->identity : null;
$isAdmin = $identity !== null && $identity->isAdministrator();
$isSupportStaff = $identity !== null && $identity->isSupportStaff();
$canAccessArm = $identity !== null && $identity->canAccessArm();
$homeUrl = $identity !== null ? $identity->getHomeUrl() : ['/site/index'];

$displayName = null;
$displayNameFull = null;
if ($identity !== null) {
    $displayName = $identity->getSidebarDisplayName();
    $displayNameFull = trim((string) $identity->full_name) !== '' ? $identity->full_name : null;
}

$sidebarExpanded = !isset($_COOKIE['sidebarExpanded']) || $_COOKIE['sidebarExpanded'] === '1';
$mainClass = 'main-content d-flex flex-column';

// Формируем хлебные крошки для Topbar
$currentRoute = Yii::$app->controller->route ?? '';
$rawBreadcrumbs = $this->params['breadcrumbs'] ?? [];
$breadcrumbItems = [];

if (is_array($rawBreadcrumbs) && count($rawBreadcrumbs) > 0) {
    $firstItem = reset($rawBreadcrumbs);
    $firstLabel = is_array($firstItem) ? (string) ($firstItem['label'] ?? '') : (string) $firstItem;
    if (mb_strtolower(trim($firstLabel)) !== 'главная') {
        $breadcrumbItems[] = ['label' => 'Главная', 'url' => $homeUrl];
    }
    foreach ($rawBreadcrumbs as $crumb) {
        if (is_array($crumb)) {
            $label = trim((string) ($crumb['label'] ?? ''));
            if ($label !== '') {
                $breadcrumbItems[] = [
                    'label' => $label,
                    'url' => $crumb['url'] ?? null,
                ];
            }
        } else {
            $label = trim((string) $crumb);
            if ($label !== '') {
                $breadcrumbItems[] = [
                    'label' => $label,
                    'url' => null,
                ];
            }
        }
    }
} else {
    $pageTitle = trim((string) $this->title);
    if ($currentRoute === 'site/index' || mb_strtolower($pageTitle) === 'главная' || $pageTitle === '') {
        $breadcrumbItems[] = ['label' => 'Главная', 'url' => null];
    } else {
        $breadcrumbItems[] = ['label' => 'Главная', 'url' => $homeUrl];
        $breadcrumbItems[] = ['label' => $pageTitle, 'url' => null];
    }
}

$hasCreateDropdown = !$isGuest && ($isAdmin || $isSupportStaff || $canAccessArm);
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
<body class="app-body">
<?php $this->beginBody() ?>

<a class="ias-skip-link" href="#main-content">Перейти к основному содержимому</a>

<?= $this->render('_sidebar', [
    'sidebarExpanded' => $sidebarExpanded,
    'displayName' => $displayName,
    'displayNameFull' => $displayNameFull,
]) ?>

<div class="sidebar-backdrop" id="sidebarBackdrop" aria-hidden="true" hidden></div>

<main id="main-content" class="<?= $mainClass ?>" tabindex="-1">
    <header class="ias-topbar" role="banner">
        <div class="ias-topbar__left">
            <button type="button"
                    class="ias-topbar__menu-btn"
                    id="mobileMenuToggle"
                    aria-label="Открыть меню"
                    aria-controls="sidebar"
                    aria-expanded="false">
                <i class="fas fa-bars" aria-hidden="true"></i>
            </button>

            <nav class="ias-breadcrumbs-nav" aria-label="Навигация">
                <ol class="ias-breadcrumbs">
                    <?php $lastIndex = count($breadcrumbItems) - 1; ?>
                    <?php foreach ($breadcrumbItems as $idx => $item): ?>
                        <?php $isCurrent = ($idx === $lastIndex); ?>
                        <li class="ias-breadcrumbs__item<?= $isCurrent ? ' is-current' : '' ?>"<?= $isCurrent ? ' aria-current="page"' : '' ?>>
                            <?php if (!$isCurrent && !empty($item['url'])): ?>
                                <?= Html::a(Html::encode($item['label']), $item['url'], ['class' => 'ias-breadcrumbs__link']) ?>
                            <?php else: ?>
                                <span class="ias-breadcrumbs__text"><?= Html::encode($item['label']) ?></span>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ol>
            </nav>
        </div>

        <div class="ias-topbar__right">
            <?php if (!$isGuest): ?>
                <button type="button"
                        class="ias-cmdk-trigger"
                        data-ias-cmdk-open
                        aria-label="Открыть быстрый поиск и команды (Ctrl+K)"
                        title="Быстрый переход и команды (Ctrl+K)">
                    <i class="fas fa-search" aria-hidden="true"></i>
                    <span class="ias-cmdk-trigger__label">Поиск…</span>
                    <kbd class="ias-cmdk-trigger__kbd">Ctrl+K</kbd>
                </button>
            <?php endif; ?>

            <span class="ias-sync-badge" data-ias-sync-badge role="status" aria-live="polite" hidden></span>

            <?php if (!$isGuest): ?>
                <?php if ($hasCreateDropdown): ?>
                    <div class="dropdown ias-quick-create">
                        <button type="button"
                                class="btn btn-primary btn-sm dropdown-toggle ias-quick-create__btn"
                                id="topbarQuickCreateBtn"
                                data-bs-toggle="dropdown"
                                aria-expanded="false">
                            <i class="fas fa-plus" aria-hidden="true"></i>
                            <span class="ias-quick-create__label">Создать</span>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end ias-quick-create__menu" aria-labelledby="topbarQuickCreateBtn">
                            <li>
                                <a class="dropdown-item" href="<?= Url::to(['/tasks/create']) ?>">
                                    <i class="fas fa-clipboard-list fa-fw me-2" aria-hidden="true"></i>Новая заявка
                                </a>
                            </li>
                            <?php if ($isSupportStaff): ?>
                            <li>
                                <a class="dropdown-item" href="<?= Url::to(['/work-tasks/index', 'create' => 1]) ?>">
                                    <i class="fas fa-list-check fa-fw me-2" aria-hidden="true"></i>Внутренняя задача
                                </a>
                            </li>
                            <?php endif; ?>
                            <?php if ($canAccessArm): ?>
                            <li>
                                <a class="dropdown-item" href="<?= Url::to(['/delivery/index', 'ias_action' => 'create']) ?>">
                                    <i class="fas fa-truck fa-fw me-2" aria-hidden="true"></i>Поставка
                                </a>
                            </li>
                            <li>
                                <a class="dropdown-item" href="<?= Url::to(['/inventory/labels']) ?>">
                                    <i class="fas fa-barcode fa-fw me-2" aria-hidden="true"></i>Печать наклеек А4
                                </a>
                            </li>
                            <?php endif; ?>
                            <?php if ($isAdmin): ?>
                            <li><hr class="dropdown-divider"></li>
                            <li>
                                <a class="dropdown-item" href="<?= Url::to(['/arm/index', 'ias_action' => 'create']) ?>">
                                    <i class="fas fa-desktop fa-fw me-2" aria-hidden="true"></i>Новое ТС
                                </a>
                            </li>
                            <li>
                                <a class="dropdown-item" href="<?= Url::to(['/warehouse/index', 'ias_action' => 'issue-kit']) ?>">
                                    <i class="fas fa-box-open fa-fw me-2" aria-hidden="true"></i>Выдать комплект
                                </a>
                            </li>
                            <li>
                                <a class="dropdown-item" href="<?= Url::to(['/inventory/index', 'ias_action' => 'create']) ?>">
                                    <i class="fas fa-clipboard-check fa-fw me-2" aria-hidden="true"></i>Кампания инвентаризации
                                </a>
                            </li>
                            <li>
                                <a class="dropdown-item" href="<?= Url::to(['/users/index', 'ias_action' => 'create']) ?>">
                                    <i class="fas fa-user-plus fa-fw me-2" aria-hidden="true"></i>Новый пользователь
                                </a>
                            </li>
                            <?php endif; ?>
                        </ul>
                    </div>
                <?php else: ?>
                    <div class="ias-quick-create">
                        <?= Html::a(
                            '<i class="fas fa-plus" aria-hidden="true"></i><span class="ias-quick-create__label">Новая заявка</span>',
                            ['/tasks/create'],
                            ['class' => 'btn btn-primary btn-sm ias-quick-create__btn', 'encode' => false]
                        ) ?>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </header>

    <div class="content-wrapper flex-grow-1 p-4">
        <?= Alert::widget() ?>
        <?= $content ?>
    </div>
</main>

<?php $this->endBody() ?>
</body>
</html>
<?php $this->endPage() ?>
