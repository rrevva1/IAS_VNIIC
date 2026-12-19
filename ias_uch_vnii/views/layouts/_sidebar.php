<?php
/**
 * Боковое меню навигации (Этап 4 — сценарная группировка).
 *
 * Группы:
 * — Главная;
 * — Поддержка: Заявки, Доска задач;
 * — Активы и склад: Реестр ТС, Склад и выдача, Поставки, Инвентаризация, Карточки МОЛ, ПО и лицензии;
 * — Аналитика: Статистика, Перемещения, Журнал аудита;
 * — Организация: Телефоны, Пользователи, Справочники НСИ;
 * — Футер: компактный поповер профиля (профиль, тема, плотность, утилиты, выход).
 *
 * @var yii\web\View $this
 * @var bool $sidebarExpanded
 * @var string|null $displayName
 * @var string|null $displayNameFull полное ФИО для подсказки
 */

use yii\helpers\Html;
use yii\helpers\Json;
use yii\helpers\Url;

$currentRoute = Yii::$app->controller->route ?? '';

$isActive = static function (array $routes, array $excludePrefixes = []) use ($currentRoute): bool {
    foreach ($excludePrefixes as $exclude) {
        if ($currentRoute === $exclude || strncmp($currentRoute, $exclude . '/', strlen($exclude) + 1) === 0) {
            return false;
        }
    }
    foreach ($routes as $route) {
        if ($currentRoute === $route || strncmp($currentRoute, $route . '/', strlen($route) + 1) === 0) {
            return true;
        }
    }

    return false;
};

$linkClass = static function (array $routes, array $excludePrefixes = []) use ($isActive): string {
    return 'sidebar-nav__link' . ($isActive($routes, $excludePrefixes) ? ' is-active' : '');
};

$renderLink = static function (
    string $icon,
    string $label,
    array $url,
    array $routes,
    array $extraOptions = [],
    array $excludePrefixes = []
) use ($isActive, $linkClass): string {
    $active = $isActive($routes, $excludePrefixes);
    $options = array_merge([
        'class' => $linkClass($routes, $excludePrefixes),
        'title' => $label,
    ], $extraOptions);
    if ($active) {
        $options['aria-current'] = 'page';
    }

    return Html::a(
        '<span class="sidebar-nav__icon" aria-hidden="true"><i class="' . $icon . '" aria-hidden="true"></i></span>'
        . '<span class="sidebar-nav__text">' . Html::encode($label) . '</span>',
        $url,
        $options
    );
};

$renderSection = static function (string $title): string {
    return '<li class="sidebar-nav__section-item" role="presentation">'
        . '<div class="sidebar-nav__section">' . Html::encode($title) . '</div>'
        . '<div class="sidebar-nav__divider" role="separator" aria-hidden="true"></div>'
        . '</li>';
};

$isGuest = Yii::$app->user->isGuest;
$identity = !$isGuest ? Yii::$app->user->identity : null;
$userId = !$isGuest ? (int) Yii::$app->user->id : null;
$isAdmin = $identity !== null && $identity->isAdministrator();
$isSupportStaff = $identity !== null && $identity->isSupportStaff();
$canAccessArm = $identity !== null && $identity->canAccessArm();
$homeUrl = $identity !== null ? $identity->getHomeUrl() : ['/site/login'];
$roleLabel = '';
if ($identity !== null && method_exists($identity, 'getRoleDisplayName')) {
    $roleLabel = trim((string) $identity->getRoleDisplayName());
}

// Формируем конфиг навигации и быстрых действий для Command Palette (Ctrl+K)
$cmdRoutes = [];
$cmdQuickActions = [];
$cmdAdvanced = [];

if (!$isGuest) {
    $cmdRoutes[] = [
        'label' => 'Главная',
        'url' => Url::to(['/site/index']),
        'icon' => 'fas fa-house',
        'group' => 'Навигация',
        'keywords' => 'дашборд обзор требует внимания',
    ];
    $cmdRoutes[] = [
        'label' => 'Заявки',
        'url' => Url::to(['/tasks/index']),
        'icon' => 'fas fa-clipboard-list',
        'group' => 'Поддержка',
        'keywords' => 'helpdesk обращения тикеты поддержка',
    ];
    if ($isSupportStaff) {
        $cmdRoutes[] = [
            'label' => 'Доска задач',
            'url' => Url::to(['/work-tasks/index']),
            'icon' => 'fas fa-list-check',
            'group' => 'Поддержка',
            'keywords' => 'канбан задачи поручения тп',
        ];
    }
    if ($canAccessArm) {
        $cmdRoutes[] = [
            'label' => 'Реестр ТС',
            'url' => Url::to(['/arm/index']),
            'icon' => 'fas fa-desktop',
            'group' => 'Активы и склад',
            'keywords' => 'арм техника оборудование учет компьютеры',
        ];
        $cmdRoutes[] = [
            'label' => 'Склад и выдача',
            'url' => Url::to(['/warehouse/index']),
            'icon' => 'fas fa-warehouse',
            'group' => 'Активы и склад',
            'keywords' => 'склад выдача комплект остатки',
        ];
        $cmdRoutes[] = [
            'label' => 'Поставки',
            'url' => Url::to(['/delivery/index']),
            'icon' => 'fas fa-truck',
            'group' => 'Активы и склад',
            'keywords' => 'приход закупка партии ввод',
        ];
        $cmdRoutes[] = [
            'label' => 'Инвентаризация',
            'url' => Url::to(['/inventory/index']),
            'icon' => 'fas fa-barcode',
            'group' => 'Активы и склад',
            'keywords' => 'сканер штрихкод сверка наклейки',
        ];
        if ($isAdmin) {
            $cmdRoutes[] = [
                'label' => 'Карточки МОЛ',
                'url' => Url::to(['/user-equipment-cards/index']),
                'icon' => 'fas fa-id-card',
                'group' => 'Активы и склад',
                'keywords' => 'карточки тс подпись материально ответственные',
            ];
            $cmdRoutes[] = [
                'label' => 'ПО и лицензии',
                'url' => Url::to(['/software/index']),
                'icon' => 'fas fa-key',
                'group' => 'Активы и склад',
                'keywords' => 'софт ключи программы лицензирование',
            ];
        }

        $cmdRoutes[] = [
            'label' => 'Статистика',
            'url' => Url::to(['/tasks/statistics']),
            'icon' => 'fas fa-chart-column',
            'group' => 'Аналитика',
            'keywords' => 'отчеты графики показатели sla',
        ];
        $cmdRoutes[] = [
            'label' => 'Перемещения',
            'url' => Url::to(['/tasks/movement-history']),
            'icon' => 'fas fa-route',
            'group' => 'Аналитика',
            'keywords' => 'история перемещений техника передача',
        ];
        if ($isAdmin) {
            $cmdRoutes[] = [
                'label' => 'Журнал аудита',
                'url' => Url::to(['/audit/index']),
                'icon' => 'fas fa-clock-rotate-left',
                'group' => 'Аналитика',
                'keywords' => 'логи события безопасность аудит',
            ];
        }
    }
}

$cmdRoutes[] = [
    'label' => 'Телефоны',
    'url' => Url::to(['/phone-directory/index']),
    'icon' => 'fas fa-address-book',
    'group' => 'Организация',
    'keywords' => 'телефонный справочник контакты сотрудники',
];

if ($isAdmin) {
    $cmdRoutes[] = [
        'label' => 'Пользователи',
        'url' => Url::to(['/users/index']),
        'icon' => 'fas fa-users',
        'group' => 'Организация',
        'keywords' => 'сотрудники роли учетные записи',
    ];
    $cmdRoutes[] = [
        'label' => 'Справочники НСИ',
        'url' => Url::to(['/references/locations']),
        'icon' => 'fas fa-book',
        'group' => 'Организация',
        'keywords' => 'нси локации статусы комплектующие характеристики',
    ];
}

if (!$isGuest) {
    $cmdQuickActions[] = [
        'label' => 'Новая заявка',
        'url' => Url::to(['/tasks/create']),
        'icon' => 'fas fa-plus-circle',
        'group' => 'Создать',
        'keywords' => 'создать заявку обращение',
    ];
    if ($isSupportStaff) {
        $cmdQuickActions[] = [
            'label' => 'Внутренняя задача',
            'url' => Url::to(['/work-tasks/index', 'create' => 1]),
            'icon' => 'fas fa-list-check',
            'group' => 'Создать',
            'keywords' => 'создать задачу канбан поручение',
        ];
    }
    if ($canAccessArm) {
        $cmdQuickActions[] = [
            'label' => 'Поставка',
            'url' => Url::to(['/delivery/index', 'ias_action' => 'create']),
            'icon' => 'fas fa-truck',
            'group' => 'Создать',
            'keywords' => 'создать поставку приход',
        ];
        $cmdQuickActions[] = [
            'label' => 'Печать наклеек А4',
            'url' => Url::to(['/inventory/labels']),
            'icon' => 'fas fa-barcode',
            'group' => 'Создать',
            'keywords' => 'штрихкоды этикетки печать а4',
        ];
    }
    if ($isAdmin) {
        $cmdQuickActions[] = [
            'label' => 'Новое ТС',
            'url' => Url::to(['/arm/index', 'ias_action' => 'create']),
            'icon' => 'fas fa-desktop',
            'group' => 'Создать',
            'keywords' => 'добавить технику оборудование арм',
        ];
        $cmdQuickActions[] = [
            'label' => 'Выдать комплект',
            'url' => Url::to(['/warehouse/index', 'ias_action' => 'issue-kit']),
            'icon' => 'fas fa-box-open',
            'group' => 'Создать',
            'keywords' => 'выдача склад комплект арм',
        ];
        $cmdQuickActions[] = [
            'label' => 'Кампания инвентаризации',
            'url' => Url::to(['/inventory/index', 'ias_action' => 'create']),
            'icon' => 'fas fa-clipboard-check',
            'group' => 'Создать',
            'keywords' => 'новая инвентаризация кампания',
        ];
        $cmdQuickActions[] = [
            'label' => 'Новый пользователь',
            'url' => Url::to(['/users/index', 'ias_action' => 'create']),
            'icon' => 'fas fa-user-plus',
            'group' => 'Создать',
            'keywords' => 'добавить пользователя сотрудника',
        ];
    }

    if ($userId !== null) {
        $cmdAdvanced[] = [
            'label' => 'Мой профиль',
            'url' => Url::to(['/users/view', 'id' => $userId]),
            'icon' => 'fas fa-id-badge',
            'group' => 'Утилиты',
            'keywords' => 'профиль пароль аккаунт',
        ];
    }
    $cmdAdvanced[] = [
        'label' => 'О системе',
        'url' => Url::to(['/site/about']),
        'icon' => 'fas fa-circle-info',
        'group' => 'Утилиты',
        'keywords' => 'о проекте версия окружение',
    ];
    $cmdAdvanced[] = [
        'label' => 'Обратная связь',
        'url' => Url::to(['/site/contact']),
        'icon' => 'fas fa-envelope',
        'group' => 'Утилиты',
        'keywords' => 'поддержка контакты написать',
    ];
    if ($isAdmin) {
        $cmdAdvanced[] = [
            'label' => 'Импорт ОУ (legacy)',
            'url' => Url::to(['/import/index']),
            'icon' => 'fas fa-file-import',
            'group' => 'Утилиты',
            'keywords' => 'импорт excel legacy загрузка',
        ];
    }
}

$navConfig = [
    'isAdmin' => $isAdmin,
    'isSupport' => $isSupportStaff,
    'canAccessArm' => $canAccessArm,
    'routes' => $cmdRoutes,
    'quickActions' => $cmdQuickActions,
    'advanced' => $cmdAdvanced,
];
?>

<nav class="<?= $sidebarExpanded ? 'sidebar expanded' : 'sidebar' ?> bg-dark text-white d-flex flex-column" id="sidebar" aria-label="Основное меню">
    <div class="sidebar-header">
        <a href="<?= Url::to($homeUrl) ?>" class="sidebar-brand" title="<?= Html::encode(Yii::$app->name) ?>">
            <span class="sidebar-brand__icon" aria-hidden="true"><i class="fas fa-desktop" aria-hidden="true"></i></span>
            <span class="sidebar-brand__text">
                <span class="sidebar-brand__title">ИАС УТС</span>
                <span class="sidebar-brand__subtitle">Учёт техники</span>
            </span>
        </a>
        <button type="button" class="btn btn-sidebar-toggle" id="toggleSidebar"
                title="<?= $sidebarExpanded ? 'Свернуть меню' : 'Развернуть меню' ?>"
                aria-label="Свернуть или развернуть меню"
                aria-expanded="<?= $sidebarExpanded ? 'true' : 'false' ?>"
                aria-controls="sidebar-nav">
            <i class="fas fa-angles-left sidebar-toggle-icon" aria-hidden="true"></i>
        </button>
        <button type="button" class="btn btn-sidebar-toggle btn-sidebar-close-mobile" id="mobileSidebarClose"
                title="Закрыть меню"
                aria-label="Закрыть меню">
            <i class="fas fa-xmark" aria-hidden="true"></i>
        </button>
    </div>

    <div class="sidebar-content flex-grow-1" id="sidebar-nav">
        <ul class="sidebar-nav list-unstyled mb-0">
            <?php if (!$isGuest): ?>
                <li class="sidebar-nav__item">
                    <?= $renderLink('fas fa-house', 'Главная', ['/site/index'], ['site/index']) ?>
                </li>
                <li class="sidebar-nav__section-item" role="presentation">
                    <div class="sidebar-nav__divider" role="separator" aria-hidden="true"></div>
                </li>

                <?= $renderSection('Поддержка') ?>
                <li class="sidebar-nav__item">
                    <?= $renderLink(
                        'fas fa-clipboard-list',
                        'Заявки',
                        ['/tasks/index'],
                        ['tasks'],
                        [],
                        ['tasks/statistics', 'tasks/movement-history']
                    ) ?>
                </li>
                <?php if ($isSupportStaff): ?>
                <li class="sidebar-nav__item">
                    <?= $renderLink('fas fa-list-check', 'Доска задач', ['/work-tasks/index'], ['work-tasks']) ?>
                </li>
                <?php endif; ?>
            <?php endif; ?>

            <?php if ($canAccessArm): ?>
                <?= $renderSection('Активы и склад') ?>
                <li class="sidebar-nav__item">
                    <?= $renderLink('fas fa-desktop', 'Реестр ТС', ['/arm/index'], ['arm']) ?>
                </li>
                <li class="sidebar-nav__item">
                    <?= $renderLink('fas fa-warehouse', 'Склад и выдача', ['/warehouse/index'], ['warehouse']) ?>
                </li>
                <li class="sidebar-nav__item">
                    <?= $renderLink('fas fa-truck', 'Поставки', ['/delivery/index'], ['delivery']) ?>
                </li>
                <li class="sidebar-nav__item">
                    <?= $renderLink('fas fa-barcode', 'Инвентаризация', ['/inventory/index'], ['inventory']) ?>
                </li>
                <?php if ($isAdmin): ?>
                <li class="sidebar-nav__item">
                    <?= $renderLink('fas fa-id-card', 'Карточки МОЛ', ['/user-equipment-cards/index'], ['user-equipment-cards']) ?>
                </li>
                <li class="sidebar-nav__item">
                    <?= $renderLink('fas fa-key', 'ПО и лицензии', ['/software/index'], ['software']) ?>
                </li>
                <?php endif; ?>

                <?= $renderSection('Аналитика') ?>
                <li class="sidebar-nav__item">
                    <?= $renderLink('fas fa-chart-column', 'Статистика', ['/tasks/statistics'], ['tasks/statistics']) ?>
                </li>
                <li class="sidebar-nav__item">
                    <?= $renderLink('fas fa-route', 'Перемещения', ['/tasks/movement-history'], ['tasks/movement-history']) ?>
                </li>
                <?php if ($isAdmin): ?>
                <li class="sidebar-nav__item">
                    <?= $renderLink('fas fa-clock-rotate-left', 'Журнал аудита', ['/audit/index'], ['audit']) ?>
                </li>
                <?php endif; ?>
            <?php endif; ?>

            <?= $renderSection('Организация') ?>
            <li class="sidebar-nav__item">
                <?= $renderLink('fas fa-address-book', 'Телефоны', ['/phone-directory/index'], ['phone-directory']) ?>
            </li>
            <?php if ($isAdmin): ?>
            <li class="sidebar-nav__item">
                <?= $renderLink('fas fa-users', 'Пользователи', ['/users/index'], ['users']) ?>
            </li>
            <li class="sidebar-nav__item">
                <?= $renderLink('fas fa-book', 'Справочники НСИ', ['/references/locations'], ['references']) ?>
            </li>
            <?php endif; ?>
        </ul>
    </div>

    <div class="sidebar-footer">
        <?php if ($isGuest): ?>
            <?= Html::a(
                '<i class="fas fa-right-to-bracket" aria-hidden="true"></i><span class="sidebar-footer__text">Войти</span>',
                ['/site/login'],
                ['class' => 'btn btn-sidebar-login w-100', 'encode' => false]
            ) ?>
        <?php else: ?>
            <div class="sidebar-profile-wrap">
                <button type="button"
                        class="ias-profile-btn"
                        id="sidebarProfileBtn"
                        aria-haspopup="menu"
                        aria-expanded="false"
                        aria-controls="sidebarProfilePopover"
                        title="<?= Html::encode($displayNameFull ?: ($displayName ?: 'Меню профиля')) ?>">
                    <span class="ias-profile-btn__avatar" aria-hidden="true">
                        <i class="fas fa-user" aria-hidden="true"></i>
                    </span>
                    <span class="ias-profile-btn__meta sidebar-footer__text">
                        <span class="ias-profile-btn__name"><?= Html::encode($displayName ?: 'Пользователь') ?></span>
                        <?php if ($roleLabel !== ''): ?>
                            <span class="ias-profile-btn__role"><?= Html::encode($roleLabel) ?></span>
                        <?php endif; ?>
                    </span>
                    <span class="ias-profile-btn__caret sidebar-footer__text" aria-hidden="true">
                        <i class="fas fa-ellipsis-vertical" aria-hidden="true"></i>
                    </span>
                </button>

                <div class="ias-profile-popover"
                     id="sidebarProfilePopover"
                     role="menu"
                     aria-labelledby="sidebarProfileBtn"
                     hidden>
                    <div class="ias-profile-popover__header">
                        <div class="ias-profile-popover__name"><?= Html::encode($displayNameFull ?: ($displayName ?: 'Пользователь')) ?></div>
                        <?php if ($roleLabel !== ''): ?>
                            <div class="ias-profile-popover__role"><?= Html::encode($roleLabel) ?></div>
                        <?php endif; ?>
                    </div>

                    <?php if ($userId !== null): ?>
                        <?= Html::a(
                            '<i class="fas fa-id-badge" aria-hidden="true"></i><span>Мой профиль</span>',
                            ['/users/view', 'id' => $userId],
                            ['class' => 'ias-profile-popover__item', 'role' => 'menuitem', 'encode' => false]
                        ) ?>
                    <?php endif; ?>

                    <div class="ias-profile-popover__divider" role="separator"></div>

                    <div class="ias-appearance" role="group" aria-label="Оформление интерфейса">
                        <div class="ias-appearance__block">
                            <div class="ias-appearance__label">Режим</div>
                            <div class="ias-mode-segment" role="group" aria-label="Режим темы">
                                <button type="button"
                                        class="ias-mode-segment__btn"
                                        data-ias-set-mode="light"
                                        aria-pressed="false"
                                        title="Светлая тема">
                                    <i class="fas fa-sun" aria-hidden="true"></i>
                                    <span>Светлая</span>
                                </button>
                                <button type="button"
                                        class="ias-mode-segment__btn"
                                        data-ias-set-mode="dark"
                                        aria-pressed="false"
                                        title="Тёмная тема">
                                    <i class="fas fa-moon" aria-hidden="true"></i>
                                    <span>Тёмная</span>
                                </button>
                                <button type="button"
                                        class="ias-mode-segment__btn"
                                        data-ias-set-mode="system"
                                        aria-pressed="false"
                                        title="Как в системе">
                                    <i class="fas fa-circle-half-stroke" aria-hidden="true"></i>
                                    <span>Авто</span>
                                </button>
                            </div>
                        </div>

                        <div class="ias-appearance__block">
                            <div class="ias-appearance__label">Палитра</div>
                            <div class="ias-preset-grid" role="group" aria-label="Цветовая палитра">
                                <?php
                                $themePresets = [
                                    ['id' => 'antigravity', 'label' => 'Antigravity', 'title' => 'Antigravity — мягкий графит'],
                                    ['id' => 'tokyo-night', 'label' => 'Tokyo Night', 'title' => 'Tokyo Night — вечерний индиго'],
                                    ['id' => 'slate', 'label' => 'Сланцевая', 'title' => 'Сланцевая (Nord) — спокойный арктический'],
                                    ['id' => 'solarized', 'label' => 'Solarized', 'title' => 'Solarized — бережный к глазам'],
                                    ['id' => 'emerald', 'label' => 'Изумрудная', 'title' => 'Изумрудная — приглушённый хвойный'],
                                    ['id' => 'stone', 'label' => 'Камень', 'title' => 'Камень (Stone) — тёплый матовый графит'],
                                ];
                                foreach ($themePresets as $presetItem):
                                ?>
                                    <button type="button"
                                            class="ias-preset-btn"
                                            data-ias-set-preset="<?= Html::encode($presetItem['id']) ?>"
                                            aria-pressed="false"
                                            title="<?= Html::encode($presetItem['title']) ?>">
                                        <span class="ias-preset-swatch" aria-hidden="true">
                                            <span class="ias-preset-swatch__c"></span>
                                            <span class="ias-preset-swatch__s"></span>
                                            <span class="ias-preset-swatch__a"></span>
                                        </span>
                                        <span class="ias-preset-btn__name"><?= Html::encode($presetItem['label']) ?></span>
                                        <i class="fas fa-check ias-preset-btn__check" aria-hidden="true"></i>
                                    </button>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>

                    <div class="ias-profile-popover__divider" role="separator"></div>

                    <button type="button"
                            class="ias-profile-popover__item"
                            role="menuitem"
                            data-ias-toggle-density
                            aria-pressed="false"
                            aria-label="Переключить на компактную плотность"
                            title="Плотность: Комфортно">
                        <i class="fas fa-compress-alt" aria-hidden="true" data-ias-density-icon></i>
                        <span class="ias-profile-popover__item-body">
                            <span>Плотность</span>
                            <span class="ias-profile-popover__value" data-ias-density-label>Комфортно</span>
                        </span>
                    </button>

                    <div class="ias-profile-popover__divider" role="separator"></div>

                    <?= Html::a(
                        '<i class="fas fa-circle-info" aria-hidden="true"></i><span>О системе</span>',
                        ['/site/about'],
                        ['class' => 'ias-profile-popover__item', 'role' => 'menuitem', 'encode' => false]
                    ) ?>
                    <?= Html::a(
                        '<i class="fas fa-envelope" aria-hidden="true"></i><span>Обратная связь</span>',
                        ['/site/contact'],
                        ['class' => 'ias-profile-popover__item', 'role' => 'menuitem', 'encode' => false]
                    ) ?>
                    <?php if ($isAdmin): ?>
                        <?= Html::a(
                            '<i class="fas fa-file-import" aria-hidden="true"></i><span>Импорт ОУ (legacy)</span>',
                            ['/import/index'],
                            ['class' => 'ias-profile-popover__item', 'role' => 'menuitem', 'encode' => false]
                        ) ?>
                    <?php endif; ?>

                    <div class="ias-profile-popover__divider" role="separator"></div>

                    <?= Html::beginForm(['/site/logout'], 'post', [
                        'id' => 'sidebarLogoutForm',
                        'class' => 'ias-logout-form',
                    ]) ?>
                        <button type="submit"
                                class="ias-profile-popover__item ias-profile-popover__item--danger"
                                role="menuitem"
                                data-ias-logout-btn>
                            <i class="fas fa-right-from-bracket" aria-hidden="true"></i>
                            <span>Выйти</span>
                        </button>
                    <?= Html::endForm() ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
</nav>

<script>
window.IASAppNavConfig = <?= Json::htmlEncode($navConfig) ?>;
</script>
