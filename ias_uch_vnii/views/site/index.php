<?php

use app\assets\DashboardAsset;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var array $dashboard */

DashboardAsset::register($this);

$summary = $dashboard['summary'] ?? ['critical' => 0, 'warning' => 0, 'info' => 0];
$widgets = $dashboard['widgets'] ?? [];
$hasIssues = ((int) ($summary['critical'] ?? 0) + (int) ($summary['warning'] ?? 0) + (int) ($summary['info'] ?? 0)) > 0;
$idleWidgetCount = count(array_filter(
    $widgets,
    static fn(array $widget): bool => (int) ($widget['count'] ?? 0) === 0
));

$this->title = 'Главная';
$this->params['breadcrumbs'] = [];

$severityLabels = [
    'critical' => ['label' => 'Критично', 'icon' => 'fa-circle-exclamation'],
    'warning' => ['label' => 'Скоро', 'icon' => 'fa-clock'],
    'info' => ['label' => 'Информация', 'icon' => 'fa-circle-info'],
];
?>
<div class="arm-page section-grid-page dashboard-page">
    <header class="arm-page__header">
        <div class="arm-page__heading">
            <h1 class="arm-page__title">Требует внимания</h1>
            <p class="arm-page__subtitle text-muted mb-0">
                Сводка проблем, сроков и нерешённых задач. Перейдите в раздел по ссылке для подробностей.
            </p>
        </div>
    </header>

    <div class="arm-grid-card arm-content-panel dashboard-panel">
        <div class="dashboard-summary" role="group" aria-label="Фильтр виджетов по уровню важности">
            <?php foreach ($severityLabels as $severity => $meta): ?>
                <div class="dashboard-summary__item dashboard-summary__item--<?= Html::encode($severity) ?>"
                     role="button"
                     tabindex="0"
                     aria-pressed="false"
                     aria-controls="dashboard-widgets"
                     data-severity-filter="<?= Html::encode($severity) ?>"
                     data-severity-label="<?= Html::encode($meta['label']) ?>"
                     title="Фильтровать по уровню: <?= Html::encode($meta['label']) ?>">
                    <span class="dashboard-summary__icon" aria-hidden="true">
                        <i class="fas <?= Html::encode($meta['icon']) ?>"></i>
                    </span>
                    <div class="dashboard-summary__content">
                        <span class="dashboard-summary__count"><?= (int) ($summary[$severity] ?? 0) ?></span>
                        <span class="dashboard-summary__label"><?= Html::encode($meta['label']) ?></span>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <div class="dashboard-filter-bar" id="dashboard-filter-bar" role="status" aria-live="polite" hidden>
            <span class="dashboard-filter-bar__text">
                Активный фильтр: <strong id="dashboard-filter-label"></strong>
            </span>
            <button type="button" class="btn btn-sm btn-outline-secondary dashboard-filter-bar__reset" id="dashboard-filter-reset">
                <i class="fas fa-xmark" aria-hidden="true"></i>
                Сбросить фильтр
            </button>
        </div>

        <?php if ($widgets === []): ?>
            <div class="dashboard-all-clear">
                <i class="fas fa-circle-check" aria-hidden="true"></i>
                <p class="mb-0">Для вашей роли нет доступных виджетов на главной странице.</p>
            </div>
        <?php else: ?>
            <?php if (!$hasIssues): ?>
                <div class="dashboard-all-clear">
                    <i class="fas fa-circle-check" aria-hidden="true"></i>
                    <p class="mb-0">На текущий момент проблем, требующих внимания, не обнаружено.</p>
                </div>
            <?php endif; ?>

            <?php if ($idleWidgetCount > 0): ?>
                <div class="dashboard-widgets-toolbar">
                    <button type="button"
                            class="btn btn-sm btn-light dashboard-widgets-toggle"
                            id="dashboard-widgets-toggle"
                            data-idle-count="<?= (int) $idleWidgetCount ?>"
                            aria-expanded="false"
                            aria-controls="dashboard-widgets">
                        <i class="fas fa-layer-group" aria-hidden="true"></i>
                        <span class="dashboard-widgets-toggle__label">Показать все виджеты</span>
                        <span class="dashboard-widgets-toggle__count"><?= (int) $idleWidgetCount ?></span>
                    </button>
                </div>
            <?php endif; ?>

            <div class="dashboard-widgets-section">
            <div class="dashboard-filter-empty" id="dashboard-filter-empty" role="status" hidden>
                <i class="fas fa-filter" aria-hidden="true"></i>
                <p class="mb-0">Нет виджетов выбранного уровня с активными событиями.</p>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-dashboard-filter-clear>
                    Показать все
                </button>
            </div>
            <div class="dashboard-widgets" id="dashboard-widgets">
                <?php foreach ($widgets as $widget): ?>
                    <?= $this->render('_attention_widget', [
                        'widgetId' => (string) ($widget['id'] ?? 'widget'),
                        'title' => (string) ($widget['title'] ?? ''),
                        'icon' => (string) ($widget['icon'] ?? 'fas fa-circle'),
                        'severity' => (string) ($widget['severity'] ?? 'info'),
                        'count' => (int) ($widget['count'] ?? 0),
                        'items' => $widget['items'] ?? [],
                        'url' => $widget['url'] ?? null,
                        'urlLabel' => (string) ($widget['url_label'] ?? 'Перейти'),
                        'emptyText' => (string) ($widget['empty_text'] ?? 'Нет записей.'),
                    ]) ?>
                <?php endforeach; ?>
            </div>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php
$this->registerJs(<<<'JS'
(function () {
    'use strict';

    var filterCards = Array.prototype.slice.call(
        document.querySelectorAll('.dashboard-summary__item[data-severity-filter]')
    );
    var widgetsContainer = document.getElementById('dashboard-widgets');
    var filterBar = document.getElementById('dashboard-filter-bar');
    var filterLabel = document.getElementById('dashboard-filter-label');
    var filterReset = document.getElementById('dashboard-filter-reset');
    var filterEmpty = document.getElementById('dashboard-filter-empty');
    var idleToggle = document.getElementById('dashboard-widgets-toggle');

    if (!filterCards.length) {
        return;
    }

    var activeSeverity = null;

    function updateFilterUI() {
        var activeCard = null;
        filterCards.forEach(function (card) {
            var sev = card.getAttribute('data-severity-filter');
            var isSelected = activeSeverity !== null && sev === activeSeverity;
            card.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
            card.classList.toggle('is-active', isSelected);
            card.classList.toggle('is-dimmed', activeSeverity !== null && !isSelected);
            if (isSelected) {
                activeCard = card;
            }
        });

        if (filterBar && filterLabel) {
            if (activeSeverity && activeCard) {
                filterLabel.textContent = activeCard.getAttribute('data-severity-label') || activeSeverity;
                filterBar.hidden = false;
            } else {
                filterLabel.textContent = '';
                filterBar.hidden = true;
            }
        }

        if (!widgetsContainer) {
            return;
        }

        var showIdle = widgetsContainer.classList.contains('dashboard-widgets--show-idle');
        var visibleCount = 0;
        var widgets = widgetsContainer.querySelectorAll('.dashboard-widget');
        widgets.forEach(function (widget) {
            var matches = !activeSeverity || widget.classList.contains('dashboard-widget--' + activeSeverity);
            widget.classList.toggle('dashboard-widget--filtered-out', !matches);
            widget.hidden = !matches;
            if (matches && (showIdle || !widget.classList.contains('dashboard-widget--idle'))) {
                visibleCount += 1;
            }
        });

        if (filterEmpty) {
            filterEmpty.hidden = !(activeSeverity !== null && visibleCount === 0);
        }
    }

    function toggleSeverity(severity) {
        activeSeverity = activeSeverity === severity ? null : severity;
        updateFilterUI();
    }

    function resetFilter() {
        activeSeverity = null;
        updateFilterUI();
    }

    filterCards.forEach(function (card) {
        var severity = card.getAttribute('data-severity-filter');
        card.addEventListener('click', function () {
            toggleSeverity(severity);
        });
        card.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' || e.key === ' ' || e.key === 'Spacebar') {
                e.preventDefault();
                toggleSeverity(severity);
            }
        });
    });

    if (filterReset) {
        filterReset.addEventListener('click', resetFilter);
    }

    document.querySelectorAll('[data-dashboard-filter-clear]').forEach(function (btn) {
        btn.addEventListener('click', resetFilter);
    });

    if (idleToggle) {
        idleToggle.addEventListener('click', function () {
            window.setTimeout(updateFilterUI, 0);
        });
    }
})();
JS
);
?>
