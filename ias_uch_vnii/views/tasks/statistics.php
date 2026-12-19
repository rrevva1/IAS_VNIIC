<?php

use app\assets\StatisticsAsset;
use yii\helpers\Html;
use yii\helpers\Url;

/** @var yii\web\View $this */
/** @var array $report */
/** @var string|null $dateFrom */
/** @var string|null $dateTo */

StatisticsAsset::register($this);

$executors = $report['executors'] ?? [];
$summary = $report['summary'] ?? [];
$workSummary = $report['work_summary'] ?? [];
$statusDistribution = $report['status_distribution'] ?? [];
$workStatusDistribution = $report['work_status_distribution'] ?? [];
$monthlyCompleted = $report['monthly_completed'] ?? [];
$dailyCompleted = $report['daily_completed'] ?? [];
$workTotalCount = array_sum(array_column($workStatusDistribution, 'count'));
$statsTab = Yii::$app->request->get('tab', 'tasks');
$allowedTabs = ['tasks', 'requests'];
if (!in_array($statsTab, $allowedTabs, true)) {
    $statsTab = 'tasks';
}
$trendMode = Yii::$app->request->get('trend', 'day');
if (!in_array($trendMode, ['month', 'day'], true)) {
    $trendMode = 'day';
}

$maxExecutorCount = $executors !== [] ? max(array_column($executors, 'completed_count')) : 1;
$maxStatusCount = $statusDistribution !== [] ? max(array_column($statusDistribution, 'count')) : 1;
$maxWorkStatusCount = $workStatusDistribution !== [] ? max(array_column($workStatusDistribution, 'count')) : 1;
$maxMonthly = $monthlyCompleted !== [] ? max(array_column($monthlyCompleted, 'count')) : 1;
$maxDaily = $dailyCompleted !== [] ? max(array_column($dailyCompleted, 'count')) : 1;

$this->title = 'Статистика';
$this->params['breadcrumbs'][] = $this->title;

$gridQuery = [];
if ($dateFrom) {
    $gridQuery['date_from'] = $dateFrom;
}
if ($dateTo) {
    $gridQuery['date_to'] = $dateTo;
}
$executorGridUrl = Url::to(array_merge(['tasks/statistics-get-grid-data', 'type' => 'executor'], $gridQuery));
$requesterGridUrl = Url::to(array_merge(['tasks/statistics-get-grid-data', 'type' => 'requester'], $gridQuery));

$buildTabLink = static function (string $key, string $label) use ($statsTab, $dateFrom, $dateTo): string {
    $params = ['/tasks/statistics', 'tab' => $key];
    if ($dateFrom) {
        $params['date_from'] = $dateFrom;
    }
    if ($dateTo) {
        $params['date_to'] = $dateTo;
    }

    return Html::a($label, $params, [
        'class' => 'nav-link arm-type-tab' . ($statsTab === $key ? ' active' : ''),
        'role' => 'tab',
        'aria-selected' => $statsTab === $key ? 'true' : 'false',
    ]);
};

$buildTrendLink = static function (string $mode, string $label) use ($trendMode): string {
    return Html::a($label, '#', [
        'class' => 'nav-link tasks-kpi-trend-tab' . ($trendMode === $mode ? ' active' : ''),
        'data-trend-mode' => $mode,
    ]);
};

$statsFormAction = Yii::$app->request->scriptUrl ?: Url::to(['/']);
$todayIso = date('Y-m-d');
$periodPresets = [
    ['label' => '7 дней', 'from' => date('Y-m-d', strtotime('-7 days')), 'to' => $todayIso],
    ['label' => '30 дней', 'from' => date('Y-m-d', strtotime('-30 days')), 'to' => $todayIso],
    ['label' => 'Квартал', 'from' => date('Y-m-d', strtotime('-3 months')), 'to' => $todayIso],
    ['label' => 'Год', 'from' => date('Y-m-d', strtotime('-1 year')), 'to' => $todayIso],
];
$exportItems = $statsTab === 'tasks'
    ? [
        [
            'label' => 'Excel (.xlsx)',
            'icon' => 'fas fa-file-excel text-success',
            'url' => array_merge(['/tasks/export-executor-stats'], $gridQuery),
            'newTab' => false,
        ],
        [
            'label' => 'PDF',
            'icon' => 'fas fa-file-pdf text-danger',
            'url' => array_merge(['/tasks/export-executor-stats-pdf'], $gridQuery),
            'newTab' => false,
        ],
        [
            'label' => 'HTML (в браузере)',
            'icon' => 'fas fa-file-code text-primary',
            'url' => array_merge(['/tasks/export-executor-stats-html'], $gridQuery),
            'newTab' => true,
        ],
    ]
    : [
        [
            'label' => 'Excel (.xlsx)',
            'icon' => 'fas fa-file-excel text-success',
            'url' => array_merge(['/tasks/export-user-stats'], $gridQuery),
            'newTab' => false,
        ],
        [
            'label' => 'PDF',
            'icon' => 'fas fa-file-pdf text-danger',
            'url' => array_merge(['/tasks/export-user-stats-pdf'], $gridQuery),
            'newTab' => false,
        ],
        [
            'label' => 'HTML (в браузере)',
            'icon' => 'fas fa-file-code text-primary',
            'url' => array_merge(['/tasks/export-user-stats-html'], $gridQuery),
            'newTab' => true,
        ],
    ];
?>

<div class="tasks-page tasks-page--stats tasks-kpi arm-page section-grid-page">
    <header class="tasks-page__header arm-page__header">
        <div class="tasks-page__heading arm-page__heading">
            <h1 class="tasks-page__title arm-page__title"><?= Html::encode($this->title) ?></h1>
        </div>
    </header>

    <div class="tasks-stats-tabs d-flex flex-wrap align-items-center justify-content-between gap-2" role="tablist" aria-label="Разделы статистики">
        <ul class="nav arm-type-tabs">
            <li class="nav-item"><?= $buildTabLink('tasks', 'Статистика по задачам') ?></li>
            <li class="nav-item"><?= $buildTabLink('requests', 'Статистика по заявкам') ?></li>
        </ul>
        <div class="dropdown">
            <button type="button"
                    class="btn btn-outline-secondary btn-sm dropdown-toggle tasks-tool-btn"
                    id="statsExportDropdown"
                    data-bs-toggle="dropdown"
                    aria-expanded="false">
                <i class="fas fa-file-export" aria-hidden="true"></i> Экспорт
            </button>
            <ul class="dropdown-menu dropdown-menu-end" aria-labelledby="statsExportDropdown">
                <?php foreach ($exportItems as $item):
                    $linkOptions = ['class' => 'dropdown-item d-flex align-items-center gap-2'];
                    if ($item['newTab']) {
                        $linkOptions['target'] = '_blank';
                        $linkOptions['rel'] = 'noopener';
                    }
                ?>
                <li>
                    <?= Html::a(
                        '<i class="' . Html::encode($item['icon']) . '" aria-hidden="true"></i><span>' . Html::encode($item['label']) . '</span>',
                        $item['url'],
                        $linkOptions
                    ) ?>
                </li>
                <?php endforeach; ?>
            </ul>
        </div>
    </div>

    <form method="get" action="<?= Html::encode($statsFormAction) ?>" class="tasks-kpi-filter" id="tasksStatsFilterForm">
        <?= Html::hiddenInput('r', $this->context->route) ?>
        <input type="hidden" name="tab" value="<?= Html::encode($statsTab) ?>">
        <input type="hidden" name="trend" value="<?= Html::encode($trendMode) ?>">
        <div class="tasks-kpi-filter__fields">
            <div class="tasks-kpi-filter__field">
                <label for="statsDateFrom">Период с</label>
                <input type="date" id="statsDateFrom" name="date_from" class="form-control"
                       value="<?= Html::encode($dateFrom ?? '') ?>">
            </div>
            <div class="tasks-kpi-filter__field">
                <label for="statsDateTo">по</label>
                <input type="date" id="statsDateTo" name="date_to" class="form-control"
                       value="<?= Html::encode($dateTo ?? '') ?>">
            </div>
            <button type="submit" class="btn btn-primary tasks-tool-btn">Применить</button>
            <?= Html::a('Сбросить', ['/tasks/statistics', 'tab' => $statsTab, 'trend' => $trendMode], ['class' => 'btn btn-outline-secondary tasks-tool-btn']) ?>
        </div>
        <div class="tasks-kpi-filter__presets d-flex flex-wrap align-items-center gap-1 mt-2" role="group" aria-label="Быстрый выбор периода">
            <span class="small text-muted me-1">Быстрый период:</span>
            <?php foreach ($periodPresets as $preset):
                $isActivePreset = ($dateFrom === $preset['from'] && $dateTo === $preset['to']);
            ?>
            <button type="button"
                    class="btn btn-sm rounded-pill <?= $isActivePreset ? 'btn-primary' : 'btn-outline-secondary' ?> js-stats-period-preset"
                    data-date-from="<?= Html::encode($preset['from']) ?>"
                    data-date-to="<?= Html::encode($preset['to']) ?>"
                    aria-pressed="<?= $isActivePreset ? 'true' : 'false' ?>">
                <?= Html::encode($preset['label']) ?>
            </button>
            <?php endforeach; ?>
        </div>
    </form>

    <?php if ($statsTab === 'tasks'): ?>
    <div class="tasks-stats-tab-pane tasks-stats-tab-pane--tasks">
    <div class="tasks-kpi-cards" aria-label="Ключевые показатели по задачам">
        <div class="tasks-kpi-card tasks-kpi-card--total">
            <span class="tasks-kpi-card__label">Всего задач</span>
            <span class="tasks-kpi-card__value"><?= (int) $workTotalCount ?></span>
        </div>
        <div class="tasks-kpi-card tasks-kpi-card--done">
            <span class="tasks-kpi-card__label">Выполнено / закрыто</span>
            <span class="tasks-kpi-card__value"><?= (int) ($workSummary['completed'] ?? 0) ?></span>
        </div>
        <div class="tasks-kpi-card tasks-kpi-card--time-avg">
            <span class="tasks-kpi-card__label">Среднее время решения</span>
            <span class="tasks-kpi-card__value tasks-kpi-card__value--sm"><?= Html::encode($workSummary['avg_resolution_label'] ?? '—') ?></span>
        </div>
        <div class="tasks-kpi-card tasks-kpi-card--time-total">
            <span class="tasks-kpi-card__label">Медианное время</span>
            <span class="tasks-kpi-card__value tasks-kpi-card__value--sm"><?= Html::encode($workSummary['median_resolution_label'] ?? '—') ?></span>
        </div>
        <div class="tasks-kpi-card tasks-kpi-card--executors">
            <span class="tasks-kpi-card__label">Активных исполнителей</span>
            <span class="tasks-kpi-card__value"><?= (int) ($workSummary['active_executors'] ?? 0) ?></span>
        </div>
    </div>
    <div class="tasks-kpi-panels">
        <section class="tasks-kpi-panel" aria-labelledby="kpiExecutorsTitle">
            <header class="tasks-kpi-panel__header">
                <h2 id="kpiExecutorsTitle" class="tasks-kpi-panel__title">
                    <i class="fas fa-user-check" aria-hidden="true"></i> Выполнено по исполнителям
                </h2>
            </header>
            <?php if ($executors === []): ?>
                <p class="tasks-kpi-panel__empty">Нет выполненных задач за выбранный период.</p>
            <?php else: ?>
                <ul class="tasks-kpi-bars">
                    <?php foreach (array_slice($executors, 0, 8) as $row):
                        $pct = $maxExecutorCount > 0 ? round(($row['completed_count'] / $maxExecutorCount) * 100) : 0;
                    ?>
                    <li class="tasks-kpi-bars__row">
                        <span class="tasks-kpi-bars__label" title="<?= Html::encode($row['name']) ?>">
                            <?= Html::encode($row['name']) ?>
                        </span>
                        <span class="tasks-kpi-bars__track">
                            <span class="tasks-kpi-bars__fill" style="width: <?= (int) $pct ?>%"></span>
                        </span>
                        <span class="tasks-kpi-bars__value"><?= (int) $row['completed_count'] ?></span>
                    </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <section class="tasks-kpi-panel" aria-labelledby="kpiStatusTitle">
            <header class="tasks-kpi-panel__header">
                <h2 id="kpiStatusTitle" class="tasks-kpi-panel__title">
                    <i class="fas fa-chart-pie" aria-hidden="true"></i> По статусам
                </h2>
            </header>
            <?php if ($workStatusDistribution === []): ?>
                <p class="tasks-kpi-panel__empty">Нет данных.</p>
            <?php else: ?>
                <ul class="tasks-kpi-bars tasks-kpi-bars--muted">
                    <?php foreach ($workStatusDistribution as $row):
                        $pct = $maxWorkStatusCount > 0 ? round(($row['count'] / $maxWorkStatusCount) * 100) : 0;
                    ?>
                    <li class="tasks-kpi-bars__row">
                        <span class="tasks-kpi-bars__label"><?= Html::encode($row['name']) ?></span>
                        <span class="tasks-kpi-bars__track">
                            <span class="tasks-kpi-bars__fill tasks-kpi-bars__fill--status" style="width: <?= (int) $pct ?>%"></span>
                        </span>
                        <span class="tasks-kpi-bars__value"><?= (int) $row['count'] ?></span>
                    </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <?php if ($monthlyCompleted !== [] || $dailyCompleted !== []): ?>
        <section class="tasks-kpi-panel tasks-kpi-panel--wide" aria-labelledby="kpiMonthlyTitle">
            <header class="tasks-kpi-panel__header">
                <h2 id="kpiMonthlyTitle" class="tasks-kpi-panel__title">
                    <i class="fas fa-calendar-check" aria-hidden="true"></i> Динамика выполнения
                </h2>
            </header>
            <ul class="nav nav-tabs tasks-kpi-trend-tabs">
                <li class="nav-item"><?= $buildTrendLink('day', 'По дням') ?></li>
                <li class="nav-item"><?= $buildTrendLink('month', 'По месяцам') ?></li>
            </ul>
            <div class="tasks-kpi-trend-chart" data-trend-panel="month"<?= $trendMode === 'month' ? '' : ' hidden' ?>>
                <?php foreach ($monthlyCompleted as $row):
                    $h = $maxMonthly > 0 ? max(8, round(($row['count'] / $maxMonthly) * 100)) : 8;
                ?>
                <div class="tasks-kpi-trend-chart__col" title="<?= (int) $row['count'] ?> задач">
                    <div class="tasks-kpi-trend-chart__bar" style="height: <?= (int) $h ?>%"></div>
                    <span class="tasks-kpi-trend-chart__count"><?= (int) $row['count'] ?></span>
                    <span class="tasks-kpi-trend-chart__label"><?= Html::encode($row['label']) ?></span>
                </div>
                <?php endforeach; ?>
            </div>
            <div class="tasks-kpi-trend-chart" data-trend-panel="day"<?= $trendMode === 'day' ? '' : ' hidden' ?>>
                    <?php foreach ($dailyCompleted as $row):
                        $h = $maxDaily > 0 ? max(8, round(($row['count'] / $maxDaily) * 100)) : 8;
                    ?>
                    <div class="tasks-kpi-trend-chart__col" title="<?= (int) $row['count'] ?> задач">
                        <div class="tasks-kpi-trend-chart__bar" style="height: <?= (int) $h ?>%"></div>
                        <span class="tasks-kpi-trend-chart__count"><?= (int) $row['count'] ?></span>
                        <span class="tasks-kpi-trend-chart__label"><?= Html::encode($row['label']) ?></span>
                    </div>
                    <?php endforeach; ?>
        </div>
            <?php if ($monthlyCompleted === [] && $dailyCompleted === []): ?>
                <p class="tasks-kpi-panel__empty">Нет данных для выбранного режима.</p>
            <?php endif; ?>
        </section>
        <?php endif; ?>
    </div>

    <section class="tasks-kpi-table-section" aria-labelledby="kpiExecutorTableTitle">
        <header class="tasks-kpi-panel__header">
            <h2 id="kpiExecutorTableTitle" class="tasks-kpi-panel__title">
                <i class="fas fa-table" aria-hidden="true"></i> Детализация по исполнителям
            </h2>
        </header>
        <div class="arm-grid-card tasks-stats-grid-card">
            <div class="arm-grid-card__body">
                <div id="agGridStatisticsExecutorContainer"
                     class="ag-theme-quartz tasks-kpi-grid"
                     data-url="<?= Html::encode($executorGridUrl) ?>"
                     data-grid-type="executor"></div>
                    </div>
                </div>
    </section>
    </div>
    <?php endif; ?>

    <?php if ($statsTab === 'requests'): ?>
        <div class="tasks-stats-tab-pane tasks-stats-tab-pane--requests">
        <div class="tasks-kpi-cards" aria-label="Ключевые показатели по заявкам">
            <div class="tasks-kpi-card tasks-kpi-card--total">
                <span class="tasks-kpi-card__label">Всего заявок</span>
                <span class="tasks-kpi-card__value"><?= (int) ($summary['total'] ?? 0) ?></span>
            </div>
            <div class="tasks-kpi-card tasks-kpi-card--done">
                <span class="tasks-kpi-card__label">Закрыто</span>
                <span class="tasks-kpi-card__value"><?= (int) ($summary['completed'] ?? 0) ?></span>
            </div>
            <div class="tasks-kpi-card tasks-kpi-card--open">
                <span class="tasks-kpi-card__label">Открыто</span>
                <span class="tasks-kpi-card__value"><?= (int) ($summary['open'] ?? 0) ?></span>
            </div>
            <div class="tasks-kpi-card tasks-kpi-card--time-avg">
                <span class="tasks-kpi-card__label">Среднее время решения</span>
                <span class="tasks-kpi-card__value tasks-kpi-card__value--sm"><?= Html::encode($summary['avg_resolution_label'] ?? '—') ?></span>
            </div>
            <div class="tasks-kpi-card tasks-kpi-card--time-total">
                <span class="tasks-kpi-card__label">Медианное время</span>
                <span class="tasks-kpi-card__value tasks-kpi-card__value--sm"><?= Html::encode($summary['median_resolution_label'] ?? '—') ?></span>
            </div>
        </div>
        <section class="tasks-kpi-panel" aria-labelledby="kpiStatusTitleRequests">
            <header class="tasks-kpi-panel__header">
                <h2 id="kpiStatusTitleRequests" class="tasks-kpi-panel__title">
                    <i class="fas fa-chart-pie" aria-hidden="true"></i> Распределение по статусам
                </h2>
            </header>
            <?php if ($statusDistribution === []): ?>
                <p class="tasks-kpi-panel__empty">Нет данных за выбранный период.</p>
            <?php else: ?>
                <ul class="tasks-kpi-bars tasks-kpi-bars--muted">
                    <?php foreach ($statusDistribution as $row):
                        $pct = $maxStatusCount > 0 ? round(($row['count'] / $maxStatusCount) * 100) : 0;
                    ?>
                    <li class="tasks-kpi-bars__row">
                        <span class="tasks-kpi-bars__label"><?= Html::encode($row['name']) ?></span>
                        <span class="tasks-kpi-bars__track">
                            <span class="tasks-kpi-bars__fill tasks-kpi-bars__fill--status" style="width: <?= (int) $pct ?>%"></span>
                        </span>
                        <span class="tasks-kpi-bars__value"><?= (int) $row['count'] ?></span>
                    </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <section class="tasks-kpi-table-section" aria-labelledby="kpiRequesterTableTitle">
            <header class="tasks-kpi-panel__header">
                <h2 id="kpiRequesterTableTitle" class="tasks-kpi-panel__title">
                    <i class="fas fa-users" aria-hidden="true"></i> Заявки по авторам
                </h2>
            </header>
            <div class="arm-grid-card tasks-stats-grid-card">
                <div class="arm-grid-card__body">
                    <div id="agGridStatisticsRequesterContainer"
                         class="ag-theme-quartz tasks-kpi-grid"
                         data-url="<?= Html::encode($requesterGridUrl) ?>"
                         data-grid-type="requester"></div>
                </div>
            </div>
        </section>
        </div>
    <?php endif; ?>
</div>
<?php
$this->registerJs(<<<JS
(function () {
    var filterForm = document.getElementById('tasksStatsFilterForm');
    var dateFromInput = document.getElementById('statsDateFrom');
    var dateToInput = document.getElementById('statsDateTo');
    var presetBtns = document.querySelectorAll('.js-stats-period-preset');
    if (filterForm && dateFromInput && dateToInput && presetBtns.length) {
        presetBtns.forEach(function (btn) {
            btn.addEventListener('click', function () {
                dateFromInput.value = btn.getAttribute('data-date-from') || '';
                dateToInput.value = btn.getAttribute('data-date-to') || '';
                filterForm.submit();
            });
        });
    }

    var tabs = document.querySelectorAll('.tasks-kpi-trend-tab[data-trend-mode]');
    if (!tabs.length) return;
    var trendInput = document.querySelector('input[name="trend"]');
    var panels = document.querySelectorAll('[data-trend-panel]');

    function setMode(mode) {
        tabs.forEach(function (tab) {
            tab.classList.toggle('active', tab.getAttribute('data-trend-mode') === mode);
        });
        panels.forEach(function (panel) {
            panel.hidden = panel.getAttribute('data-trend-panel') !== mode;
        });
        if (trendInput) {
            trendInput.value = mode;
        }
    }

    tabs.forEach(function (tab) {
        tab.addEventListener('click', function (e) {
            e.preventDefault();
            setMode(tab.getAttribute('data-trend-mode'));
        });
    });
})();
JS);
?>
