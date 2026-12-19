<?php
/**
 * Карточка кампании инвентаризации и потоковое сканирование USB HID-сканером (Концепция 2).
 *
 * @var yii\web\View $this
 * @var app\models\entities\InventoryCampaign $campaign
 * @var array $stats
 * @var app\models\entities\InventoryItem[] $items
 * @var app\models\entities\Location[] $locations
 * @var string $statusFilter
 * @var string $searchQuery
 * @var bool $isAdmin
 */

use app\assets\AppAsset;
use app\models\entities\InventoryCampaign;
use app\models\entities\InventoryItem;
use yii\helpers\Html;
use yii\helpers\Url;

$this->title = $campaign->title . ' (' . $campaign->code . ')';
$this->params['breadcrumbs'] = [];

$this->registerJsFile('@web/js/inventory/inventory.js', [
    'depends' => [AppAsset::class],
]);

$isActive = $campaign->status === InventoryCampaign::STATUS_ACTIVE;
$campaignStatusLabels = InventoryCampaign::statusLabels();
$itemStatusLabels = InventoryItem::statusLabels();

$total = (int) ($stats['total'] ?? 0);
$pending = (int) ($stats['pending'] ?? 0);
$matched = (int) ($stats['matched'] ?? 0);
$movedLocation = (int) ($stats['moved_location'] ?? 0);
$shortage = (int) ($stats['shortage'] ?? 0);
$surplus = (int) ($stats['surplus'] ?? 0);
$faulty = (int) ($stats['faulty'] ?? 0);
$checked = (int) ($stats['checked'] ?? 0);
$progressPct = $total > 0 ? (int) min(100, round(($checked / $total) * 100)) : 0;

$campaignBadgeClass = static function (string $status): string {
    switch ($status) {
        case InventoryCampaign::STATUS_ACTIVE:
            return 'ias-badge ias-badge--ok';
        case InventoryCampaign::STATUS_DRAFT:
            return 'ias-badge ias-badge--warn';
        case InventoryCampaign::STATUS_CANCELLED:
            return 'ias-badge ias-badge--danger';
        default:
            return 'ias-badge ias-badge--neutral';
    }
};

$itemBadgeClass = static function (string $status): string {
    switch ($status) {
        case InventoryItem::STATUS_MATCHED:
            return 'ias-badge ias-badge--ok';
        case InventoryItem::STATUS_MOVED_LOCATION:
        case InventoryItem::STATUS_MOVED_USER:
        case InventoryItem::STATUS_FAULTY:
            return 'ias-badge ias-badge--warn';
        case InventoryItem::STATUS_SHORTAGE:
        case InventoryItem::STATUS_SURPLUS:
            return 'ias-badge ias-badge--danger';
        case InventoryItem::STATUS_PENDING:
        default:
            return 'ias-badge ias-badge--neutral';
    }
};

$formatDate = static function (?string $value, bool $withTime = false): string {
    $value = trim((string) $value);
    if ($value === '') {
        return '—';
    }
    try {
        $dt = new \DateTimeImmutable($value);

        return $dt->format($withTime ? 'd.m.Y H:i' : 'd.m.Y');
    } catch (\Throwable $e) {
        return $value;
    }
};

$scopeLabel = $campaign->scope_type === InventoryCampaign::SCOPE_LOCATION
    ? ($campaign->scopeLocation ? $campaign->scopeLocation->getDisplayLabel() : 'Выбранное помещение')
    : 'Вся организация';

$manualStatuses = [
    InventoryItem::STATUS_MATCHED => $itemStatusLabels[InventoryItem::STATUS_MATCHED] ?? 'Подтверждено',
    InventoryItem::STATUS_MOVED_LOCATION => $itemStatusLabels[InventoryItem::STATUS_MOVED_LOCATION] ?? 'Перемещено',
    InventoryItem::STATUS_FAULTY => $itemStatusLabels[InventoryItem::STATUS_FAULTY] ?? 'Неисправно',
    InventoryItem::STATUS_SHORTAGE => $itemStatusLabels[InventoryItem::STATUS_SHORTAGE] ?? 'Недостача',
    InventoryItem::STATUS_PENDING => $itemStatusLabels[InventoryItem::STATUS_PENDING] ?? 'Ожидает',
];

$this->registerCss(<<<'CSS'
.inv-view {
    display: flex;
    flex-direction: column;
    gap: 1.15rem;
}
.inv-view-header {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    justify-content: space-between;
    gap: 1rem;
    padding-bottom: 1rem;
    border-bottom: 1px solid var(--border-default);
}
.inv-view-header__meta {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.65rem 1.25rem;
    margin-top: 0.45rem;
    font-size: var(--ias-font-caption);
    color: var(--text-secondary);
}
.inv-view-header__actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.5rem;
}
.inv-code {
    font-family: var(--font-mono);
    font-size: var(--ias-font-caption);
    font-weight: 600;
    padding: 0.15rem 0.45rem;
    border-radius: var(--radius-sm);
    background: var(--bg-subtle);
    border: 1px solid var(--border-default);
    color: var(--text-primary);
    white-space: nowrap;
}
.inv-kpi-panel {
    background: var(--bg-surface);
    border: 1px solid var(--border-default);
    border-radius: var(--radius-lg);
    padding: 1rem 1.15rem;
    box-shadow: var(--shadow-sm);
    display: flex;
    flex-direction: column;
    gap: 0.85rem;
}
.inv-kpi-progress__head {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: baseline;
    gap: 0.5rem;
    font-size: var(--ias-font-body);
    margin-bottom: 0.4rem;
}
.inv-kpi-progress__track {
    height: 10px;
    background: var(--bg-subtle);
    border: 1px solid var(--border-default);
    border-radius: 999px;
    overflow: hidden;
}
.inv-kpi-progress__fill {
    height: 100%;
    background: var(--accent-primary);
    border-radius: 999px;
    transition: width 0.25s ease;
}
.inv-kpi-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(126px, 1fr));
    gap: 0.65rem;
}
.inv-stat-tile {
    display: flex;
    flex-direction: column;
    gap: 0.15rem;
    padding: 0.65rem 0.8rem;
    border-radius: var(--radius-md);
    border: 1px solid var(--border-default);
    background: var(--bg-subtle);
    text-decoration: none;
    color: var(--text-primary);
    transition: border-color 0.15s ease, background-color 0.15s ease, box-shadow 0.15s ease;
}
.inv-stat-tile:hover {
    border-color: var(--accent-primary);
    background: var(--accent-soft);
    color: var(--text-primary);
}
.inv-stat-tile.is-active {
    border-color: var(--accent-primary);
    background: var(--accent-soft);
    box-shadow: 0 0 0 1px var(--accent-primary);
}
.inv-stat-tile__label {
    font-size: var(--ias-font-caption);
    color: var(--text-secondary);
}
.inv-stat-tile__val {
    font-size: 1.3rem;
    font-weight: 700;
    line-height: 1.2;
    font-variant-numeric: tabular-nums;
}
.inv-stat-tile--ok .inv-stat-tile__val { color: var(--status-ok-fg); }
.inv-stat-tile--warn .inv-stat-tile__val { color: var(--status-warn-fg); }
.inv-stat-tile--danger .inv-stat-tile__val { color: var(--status-danger-fg); }
.inv-scanner-card {
    background: var(--bg-surface);
    border: 2px solid var(--accent-border);
    border-radius: var(--radius-lg);
    padding: 1.1rem 1.25rem;
    box-shadow: var(--shadow-sm);
    display: flex;
    flex-direction: column;
    gap: 0.85rem;
}
.inv-scanner-card__head {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 0.5rem;
}
.inv-scanner-card__title {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    font-size: var(--ias-font-section-title);
    font-weight: 600;
    margin: 0;
}
.inv-scanner-input {
    font-family: var(--font-mono) !important;
    font-size: 1.05rem !important;
    font-weight: 600;
    letter-spacing: 0.02em;
    min-height: 44px !important;
}
.inv-scan-feedback {
    display: flex;
    align-items: flex-start;
    gap: 0.75rem;
    padding: 0.85rem 1rem;
    border-radius: var(--radius-md);
    border: 1px solid var(--border-default);
    background: var(--bg-subtle);
    transition: background-color 0.2s ease, border-color 0.2s ease;
}
.inv-scan-feedback[hidden] {
    display: none;
}
.inv-scan-feedback--ok {
    background: var(--status-ok-bg);
    border-color: var(--status-ok-border);
    color: var(--status-ok-fg);
}
.inv-scan-feedback--warn {
    background: var(--status-warn-bg);
    border-color: var(--status-warn-border);
    color: var(--status-warn-fg);
}
.inv-scan-feedback--danger {
    background: var(--status-danger-bg);
    border-color: var(--status-danger-border);
    color: var(--status-danger-fg);
}
.inv-scan-feedback__icon {
    font-size: 1.25rem;
    line-height: 1.2;
    margin-top: 0.1rem;
    flex-shrink: 0;
}
.inv-scan-feedback__body {
    flex: 1 1 auto;
    min-width: 0;
}
.inv-scan-feedback__title {
    font-weight: 700;
    margin-bottom: 0.15rem;
}
.inv-scan-feedback__meta {
    font-size: var(--ias-font-caption);
    opacity: 0.92;
}
.inv-scan-feedback--pulse {
    animation: invPulse 0.35s ease;
}
@keyframes invPulse {
    0% { transform: scale(0.99); opacity: 0.7; }
    100% { transform: scale(1); opacity: 1; }
}
.inv-filter-bar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.65rem;
    padding: 0.85rem 1rem;
    background: var(--bg-surface);
    border: 1px solid var(--border-default);
    border-radius: var(--radius-lg);
}
.inv-table-card {
    background: var(--bg-surface);
    border: 1px solid var(--border-default);
    border-radius: var(--radius-lg);
    box-shadow: var(--shadow-sm);
    overflow: hidden;
}
.inv-table-card .table {
    margin-bottom: 0;
}
.inv-row--highlight {
    background-color: var(--accent-soft) !important;
    transition: background-color 1.2s ease;
}
.inv-loc-diff {
    display: inline-flex;
    align-items: center;
    gap: 0.35rem;
    color: var(--status-warn-fg);
    font-weight: 600;
}
.inv-status-select {
    min-width: 145px;
    max-width: 175px;
}
CSS
);
?>

<div class="inv-view"
     id="inventoryViewRoot"
     data-inventory-page="view"
     data-campaign-id="<?= (int) $campaign->id ?>"
     data-campaign-active="<?= $isActive ? '1' : '0' ?>"
     data-scan-url="<?= Html::encode(Url::to(['scan', 'id' => (int) $campaign->id])) ?>"
     data-update-item-url="<?= Html::encode(Url::to(['update-item', 'id' => (int) $campaign->id])) ?>"
     data-status-labels="<?= Html::encode(json_encode($itemStatusLabels, JSON_UNESCAPED_UNICODE)) ?>">

    <header class="inv-view-header">
        <div>
            <div class="mb-2">
                <?= Html::a(
                    '<i class="fas fa-arrow-left me-1" aria-hidden="true"></i>К списку кампаний',
                    ['index'],
                    ['class' => 'small text-decoration-none']
                ) ?>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <h1 class="arm-page__title mb-0"><?= Html::encode((string) $campaign->title) ?></h1>
                <span class="inv-code"><?= Html::encode((string) $campaign->code) ?></span>
                <span class="<?= Html::encode($campaignBadgeClass((string) $campaign->status)) ?>">
                    <?= Html::encode($campaignStatusLabels[(string) $campaign->status] ?? (string) $campaign->status) ?>
                </span>
            </div>
            <div class="inv-view-header__meta">
                <span><i class="fas fa-building me-1" aria-hidden="true"></i>Охват: <strong><?= Html::encode($scopeLabel) ?></strong></span>
                <?php if (!empty($campaign->order_number) || !empty($campaign->order_date)): ?>
                    <span>
                        <i class="fas fa-file-signature me-1" aria-hidden="true"></i>Приказ<?= !empty($campaign->order_number) ? ' № ' . Html::encode((string) $campaign->order_number) : '' ?>
                        <?= !empty($campaign->order_date) ? ' от ' . Html::encode($formatDate((string) $campaign->order_date)) : '' ?>
                    </span>
                <?php endif; ?>
                <span><i class="fas fa-calendar me-1" aria-hidden="true"></i>Создана: <?= Html::encode($formatDate((string) $campaign->created_at, true)) ?></span>
                <?php if (!empty($campaign->closed_at)): ?>
                    <span><i class="fas fa-lock me-1" aria-hidden="true"></i>Закрыта: <?= Html::encode($formatDate((string) $campaign->closed_at, true)) ?></span>
                <?php endif; ?>
            </div>
            <?php if (!empty($campaign->notes)): ?>
                <p class="small text-muted mb-0 mt-2"><?= Html::encode((string) $campaign->notes) ?></p>
            <?php endif; ?>
        </div>

        <div class="inv-view-header__actions">
            <div class="btn-group">
                <button type="button"
                        class="btn btn-outline-secondary dropdown-toggle"
                        id="invActExportDropdown"
                        data-bs-toggle="dropdown"
                        aria-expanded="false">
                    <i class="fas fa-file-lines me-1" aria-hidden="true"></i>Акт / Экспорт
                </button>
                <ul class="dropdown-menu dropdown-menu-end" aria-labelledby="invActExportDropdown">
                    <li>
                        <?= Html::a(
                            '<i class="fas fa-print me-2" aria-hidden="true"></i>Печать ведомости (HTML)',
                            ['print-act', 'id' => (int) $campaign->id, 'format' => 'html'],
                            [
                                'class' => 'dropdown-item',
                                'target' => '_blank',
                                'rel' => 'noopener',
                            ]
                        ) ?>
                    </li>
                    <li>
                        <?= Html::a(
                            '<i class="fas fa-file-pdf me-2" aria-hidden="true"></i>Скачать акт (PDF)',
                            ['print-act', 'id' => (int) $campaign->id, 'format' => 'pdf'],
                            [
                                'class' => 'dropdown-item',
                            ]
                        ) ?>
                    </li>
                    <li><hr class="dropdown-divider"></li>
                    <li>
                        <?= Html::a(
                            '<i class="fas fa-file-excel me-2" aria-hidden="true"></i>Ведомость расхождений (Excel .xlsx)',
                            ['export-act', 'id' => (int) $campaign->id],
                            [
                                'class' => 'dropdown-item',
                            ]
                        ) ?>
                    </li>
                </ul>
            </div>
            <?= Html::a(
                '<i class="fas fa-barcode me-1" aria-hidden="true"></i>Наклейки А4',
                array_filter([
                    'labels',
                    'location_id' => $campaign->scope_location_id ? (int) $campaign->scope_location_id : null,
                ]),
                ['class' => 'btn btn-outline-primary']
            ) ?>
            <?php if ($isAdmin && $isActive): ?>
                <?= Html::beginForm(['close', 'id' => (int) $campaign->id], 'post', ['id' => 'invCloseCampaignForm', 'class' => 'd-inline']) ?>
                    <button type="submit"
                            class="btn btn-danger"
                            id="invCloseCampaignBtn"
                            data-campaign-title="<?= Html::encode((string) $campaign->title) ?>"
                            data-pending-count="<?= $pending ?>">
                        <i class="fas fa-flag-checkered me-1" aria-hidden="true"></i>Закрыть кампанию
                    </button>
                <?= Html::endForm() ?>
            <?php endif; ?>
        </div>
    </header>

    <section class="inv-kpi-panel" aria-label="Показатели сверки">
        <div>
            <div class="inv-kpi-progress__head">
                <span class="fw-semibold">Прогресс инвентаризации</span>
                <span class="tabular-nums text-secondary">
                    Проверено <strong data-inv-stat="checked"><?= $checked ?></strong> из <strong data-inv-stat="total"><?= $total ?></strong>
                    (<strong data-inv-stat="percent"><?= $progressPct ?></strong>%)
                </span>
            </div>
            <div class="inv-kpi-progress__track"
                 role="progressbar"
                 id="invProgressBar"
                 aria-valuenow="<?= $progressPct ?>"
                 aria-valuemin="0"
                 aria-valuemax="100">
                <div class="inv-kpi-progress__fill" id="invProgressFill" style="width: <?= $progressPct ?>%;"></div>
            </div>
        </div>

        <div class="inv-kpi-grid">
            <?= Html::a(
                '<span class="inv-stat-tile__label">Всего позиций</span><span class="inv-stat-tile__val" data-inv-stat="total">' . $total . '</span>',
                ['view', 'id' => (int) $campaign->id, 'q' => $searchQuery !== '' ? $searchQuery : null],
                ['class' => 'inv-stat-tile' . ($statusFilter === '' ? ' is-active' : '')]
            ) ?>
            <?= Html::a(
                '<span class="inv-stat-tile__label">Ожидает</span><span class="inv-stat-tile__val" data-inv-stat="pending">' . $pending . '</span>',
                ['view', 'id' => (int) $campaign->id, 'status' => InventoryItem::STATUS_PENDING, 'q' => $searchQuery !== '' ? $searchQuery : null],
                ['class' => 'inv-stat-tile' . ($statusFilter === InventoryItem::STATUS_PENDING ? ' is-active' : '')]
            ) ?>
            <?= Html::a(
                '<span class="inv-stat-tile__label">Подтверждено</span><span class="inv-stat-tile__val" data-inv-stat="matched">' . $matched . '</span>',
                ['view', 'id' => (int) $campaign->id, 'status' => InventoryItem::STATUS_MATCHED, 'q' => $searchQuery !== '' ? $searchQuery : null],
                ['class' => 'inv-stat-tile inv-stat-tile--ok' . ($statusFilter === InventoryItem::STATUS_MATCHED ? ' is-active' : '')]
            ) ?>
            <?= Html::a(
                '<span class="inv-stat-tile__label">Перемещено</span><span class="inv-stat-tile__val" data-inv-stat="moved_location">' . $movedLocation . '</span>',
                ['view', 'id' => (int) $campaign->id, 'status' => InventoryItem::STATUS_MOVED_LOCATION, 'q' => $searchQuery !== '' ? $searchQuery : null],
                ['class' => 'inv-stat-tile inv-stat-tile--warn' . ($statusFilter === InventoryItem::STATUS_MOVED_LOCATION ? ' is-active' : '')]
            ) ?>
            <?= Html::a(
                '<span class="inv-stat-tile__label">Недостача</span><span class="inv-stat-tile__val" data-inv-stat="shortage">' . $shortage . '</span>',
                ['view', 'id' => (int) $campaign->id, 'status' => InventoryItem::STATUS_SHORTAGE, 'q' => $searchQuery !== '' ? $searchQuery : null],
                ['class' => 'inv-stat-tile inv-stat-tile--danger' . ($statusFilter === InventoryItem::STATUS_SHORTAGE ? ' is-active' : '')]
            ) ?>
            <?= Html::a(
                '<span class="inv-stat-tile__label">Излишки</span><span class="inv-stat-tile__val" data-inv-stat="surplus">' . $surplus . '</span>',
                ['view', 'id' => (int) $campaign->id, 'status' => InventoryItem::STATUS_SURPLUS, 'q' => $searchQuery !== '' ? $searchQuery : null],
                ['class' => 'inv-stat-tile inv-stat-tile--danger' . ($statusFilter === InventoryItem::STATUS_SURPLUS ? ' is-active' : '')]
            ) ?>
            <?= Html::a(
                '<span class="inv-stat-tile__label">Неисправно</span><span class="inv-stat-tile__val" data-inv-stat="faulty">' . $faulty . '</span>',
                ['view', 'id' => (int) $campaign->id, 'status' => InventoryItem::STATUS_FAULTY, 'q' => $searchQuery !== '' ? $searchQuery : null],
                ['class' => 'inv-stat-tile inv-stat-tile--warn' . ($statusFilter === InventoryItem::STATUS_FAULTY ? ' is-active' : '')]
            ) ?>
        </div>
    </section>

    <?php if ($isActive): ?>
        <section class="inv-scanner-card" aria-label="Потоковое сканирование штрихкодов">
            <div class="inv-scanner-card__head">
                <h2 class="inv-scanner-card__title">
                    <i class="fas fa-barcode text-primary" aria-hidden="true"></i>
                    <span>USB HID-сканер и быстрый ввод кода</span>
                </h2>
                <div class="d-flex flex-wrap align-items-center gap-3 small">
                    <label class="form-check form-switch mb-0 d-inline-flex align-items-center gap-2">
                        <input class="form-check-input" type="checkbox" id="invScanSoundToggle" checked>
                        <span>Звуковой отклик</span>
                    </label>
                    <span class="text-muted" id="invScanSessionCounter">Сканов в сессии: <strong class="tabular-nums">0</strong></span>
                </div>
            </div>

            <form id="invScanForm" class="row g-2 align-items-end" autocomplete="off">
                <div class="col-lg-3 col-md-4">
                    <label class="form-label" for="invScanLocation">Текущий кабинет сканирования</label>
                    <select class="form-select" id="invScanLocation" name="actual_location_id">
                        <option value="">— Не проверять кабинет —</option>
                        <?php foreach ($locations as $loc): ?>
                            <option value="<?= (int) $loc->id ?>"
                                <?= ((int) $campaign->scope_location_id === (int) $loc->id) ? 'selected' : '' ?>>
                                <?= Html::encode($loc->getDisplayLabel()) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-lg-5 col-md-8">
                    <label class="form-label" for="invScanInput">Штрихкод / Код актива / Инв. № / Сер. №</label>
                    <input type="text"
                           class="form-control inv-scanner-input"
                           id="invScanInput"
                           name="code"
                           autofocus
                           autocomplete="off"
                           spellcheck="false"
                           placeholder="Наведите сканер или введите код (UTS-000123) и нажмите Enter">
                </div>

                <div class="col-lg-2 col-md-6">
                    <label class="form-label" for="invScanNote">Примечание</label>
                    <input type="text"
                           class="form-control"
                           id="invScanNote"
                           name="note"
                           maxlength="255"
                           placeholder="Необязательно">
                </div>

                <div class="col-lg-2 col-md-6 d-grid">
                    <button type="submit" class="btn btn-primary" id="invScanSubmitBtn" style="min-height: 44px;">
                        <i class="fas fa-check me-1" aria-hidden="true"></i>Зафиксировать
                    </button>
                </div>
            </form>

            <div class="inv-scan-feedback" id="invScanFeedback" role="status" aria-live="polite" hidden>
                <div class="inv-scan-feedback__icon" id="invScanFeedbackIcon" aria-hidden="true">
                    <i class="fas fa-circle-check"></i>
                </div>
                <div class="inv-scan-feedback__body">
                    <div class="inv-scan-feedback__title" id="invScanFeedbackTitle"></div>
                    <div class="inv-scan-feedback__meta" id="invScanFeedbackMeta"></div>
                </div>
            </div>
        </section>
    <?php else: ?>
        <div class="alert alert-secondary mb-0 d-flex align-items-center gap-2" role="status">
            <i class="fas fa-lock" aria-hidden="true"></i>
            <span>Кампания закрыта — сканирование и ручное изменение статусов заблокированы. Доступен просмотр результатов и выгрузка акта расхождений.</span>
        </div>
    <?php endif; ?>

    <form class="inv-filter-bar" method="get" action="<?= Html::encode(Url::to(['view'])) ?>" role="search" aria-label="Фильтр позиций инвентаризации">
        <input type="hidden" name="r" value="inventory/view">
        <input type="hidden" name="id" value="<?= (int) $campaign->id ?>">
        <div style="min-width: 200px;">
            <label class="visually-hidden" for="invFilterStatus">Статус сверки</label>
            <select class="form-select form-select-sm" id="invFilterStatus" name="status">
                <option value="">Все статусы</option>
                <?php foreach ($itemStatusLabels as $key => $label): ?>
                    <option value="<?= Html::encode($key) ?>" <?= $statusFilter === $key ? 'selected' : '' ?>>
                        <?= Html::encode($label) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="flex-grow-1" style="min-width: 240px;">
            <label class="visually-hidden" for="invFilterQuery">Поиск по списку позиций</label>
            <input type="search"
                   class="form-control form-control-sm"
                   id="invFilterQuery"
                   name="q"
                   value="<?= Html::encode($searchQuery) ?>"
                   placeholder="Поиск по коду UTS/MC04, инв. №, сер. №, наименованию…">
        </div>
        <div class="d-flex gap-2">
            <button type="submit" class="btn btn-sm btn-primary">
                <i class="fas fa-filter me-1" aria-hidden="true"></i>Применить
            </button>
            <?php if ($statusFilter !== '' || $searchQuery !== ''): ?>
                <?= Html::a(
                    'Сбросить',
                    ['view', 'id' => (int) $campaign->id],
                    ['class' => 'btn btn-sm btn-outline-secondary']
                ) ?>
            <?php endif; ?>
        </div>
    </form>

    <section class="inv-table-card" aria-label="Ведомость позиций инвентаризации">
        <div class="table-responsive">
            <table class="table table-hover align-middle" id="invItemsTable">
                <thead>
                    <tr>
                        <th>Код / Штрихкод</th>
                        <th>Инв. № / Сер. №</th>
                        <th>Наименование ТС</th>
                        <th>Учёт → Факт (кабинет)</th>
                        <th>МОЛ</th>
                        <th>Статус</th>
                        <th>Скан / Примечание</th>
                        <?php if ($isActive): ?>
                            <th class="text-end">Действие</th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody id="invItemsTbody">
                    <?php if ($items === []): ?>
                        <tr id="invEmptyRow">
                            <td colspan="<?= $isActive ? 8 : 7 ?>" class="text-center text-muted py-4">
                                Позиций по текущему фильтру не найдено.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($items as $item): ?>
                            <?php
                            $eq = $item->equipment;
                            $itemStatus = (string) $item->reconciliation_status;
                            $statusLabel = $itemStatusLabels[$itemStatus] ?? $itemStatus;
                            $assetCode = ($eq && isset($eq->asset_code) && trim((string) $eq->asset_code) !== '')
                                ? (string) $eq->asset_code
                                : '';
                            $displayCode = $assetCode !== '' ? $assetCode : (string) ($item->scanned_code ?? '—');
                            $invNum = $eq ? (string) ($eq->inventory_number ?? '') : '';
                            $serialNum = $eq ? (string) ($eq->serial_number ?? '') : '';
                            $eqName = $eq ? (string) ($eq->name ?? '') : 'Неучтённое ТС (излишек)';
                            $expectedLocName = $item->expectedLocation ? $item->expectedLocation->getDisplayLabel() : '—';
                            $actualLocName = $item->actualLocation ? $item->actualLocation->getDisplayLabel() : '—';
                            $hasLocMismatch = $item->expected_location_id !== null
                                && $item->actual_location_id !== null
                                && (int) $item->expected_location_id !== (int) $item->actual_location_id;
                            $expectedUserName = $item->expectedUser ? (string) $item->expectedUser->full_name : '—';
                            $scannedByName = $item->scannedByUser ? (string) $item->scannedByUser->full_name : '';
                            ?>
                            <tr data-item-id="<?= (int) $item->id ?>"
                                data-equipment-id="<?= $item->equipment_id !== null ? (int) $item->equipment_id : '' ?>"
                                data-status="<?= Html::encode($itemStatus) ?>">
                                <td>
                                    <span class="inv-code js-item-code"><?= Html::encode($displayCode) ?></span>
                                    <?php if ($eq && isset($eq->accounting_category)): ?>
                                        <div class="mt-1">
                                            <span class="ias-badge <?= $eq->accounting_category === 'mc04' ? 'ias-badge--warn' : 'ias-badge--neutral' ?>">
                                                <?= $eq->accounting_category === 'mc04' ? 'МЦ.04' : 'ОС' ?>
                                            </span>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="tabular-nums small">
                                    <div><?= $invNum !== '' ? Html::encode($invNum) : '<span class="text-muted">—</span>' ?></div>
                                    <?php if ($serialNum !== ''): ?>
                                        <div class="text-muted">S/N: <?= Html::encode($serialNum) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="fw-medium"><?= Html::encode($eqName) ?></div>
                                    <?php if ($eq && !empty($eq->equipment_type)): ?>
                                        <div class="small text-muted"><?= Html::encode((string) $eq->equipment_type) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="small js-item-location">
                                    <div><?= Html::encode($expectedLocName) ?></div>
                                    <?php if ($item->actual_location_id !== null): ?>
                                        <div class="<?= $hasLocMismatch ? 'inv-loc-diff' : 'text-muted' ?>">
                                            <i class="fas fa-arrow-right" aria-hidden="true"></i>
                                            <span><?= Html::encode($actualLocName) ?></span>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="small"><?= Html::encode($expectedUserName) ?></td>
                                <td class="js-item-status-cell">
                                    <span class="<?= Html::encode($itemBadgeClass($itemStatus)) ?>">
                                        <?= Html::encode($statusLabel) ?>
                                    </span>
                                </td>
                                <td class="small js-item-scan-cell">
                                    <?php if (!empty($item->scanned_at)): ?>
                                        <div class="tabular-nums"><?= Html::encode($formatDate((string) $item->scanned_at, true)) ?></div>
                                    <?php endif; ?>
                                    <?php if ($scannedByName !== ''): ?>
                                        <div class="text-muted"><?= Html::encode($scannedByName) ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($item->note)): ?>
                                        <div class="text-muted mt-1"><i class="fas fa-comment-dots me-1" aria-hidden="true"></i><?= Html::encode((string) $item->note) ?></div>
                                    <?php endif; ?>
                                    <?php if (empty($item->scanned_at) && empty($item->note)): ?>
                                        <span class="text-muted">—</span>
                                    <?php endif; ?>
                                </td>
                                <?php if ($isActive): ?>
                                    <td class="text-end text-nowrap">
                                        <div class="d-inline-flex align-items-center gap-1">
                                            <select class="form-select form-select-sm inv-status-select js-inv-item-status"
                                                    aria-label="Изменить статус позиции <?= Html::encode($displayCode) ?>"
                                                    data-item-id="<?= (int) $item->id ?>"
                                                    data-prev-status="<?= Html::encode($itemStatus) ?>">
                                                <?php if (!isset($manualStatuses[$itemStatus])): ?>
                                                    <option value="<?= Html::encode($itemStatus) ?>" selected>
                                                        <?= Html::encode($statusLabel) ?>
                                                    </option>
                                                <?php endif; ?>
                                                <?php foreach ($manualStatuses as $sKey => $sLabel): ?>
                                                    <option value="<?= Html::encode($sKey) ?>" <?= $itemStatus === $sKey ? 'selected' : '' ?>>
                                                        <?= Html::encode($sLabel) ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="button"
                                                    class="btn btn-sm btn-outline-secondary js-inv-item-edit-btn"
                                                    title="Указать кабинет или примечание"
                                                    aria-label="Редактировать примечание и кабинет для <?= Html::encode($displayCode) ?>"
                                                    data-item-id="<?= (int) $item->id ?>"
                                                    data-item-code="<?= Html::encode($displayCode) ?>"
                                                    data-item-name="<?= Html::encode($eqName) ?>"
                                                    data-item-status="<?= Html::encode($itemStatus) ?>"
                                                    data-item-actual-location="<?= $item->actual_location_id !== null ? (int) $item->actual_location_id : '' ?>"
                                                    data-item-note="<?= Html::encode((string) ($item->note ?? '')) ?>">
                                                <i class="fas fa-pen" aria-hidden="true"></i>
                                            </button>
                                        </div>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>

<?php if ($isActive): ?>
<div class="modal fade" id="invItemEditModal" tabindex="-1" aria-labelledby="invItemEditModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form id="invItemEditForm">
                <div class="modal-header">
                    <h2 class="modal-title" id="invItemEditModalTitle">Уточнить позицию инвентаризации</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Закрыть"></button>
                </div>
                <div class="modal-body d-flex flex-column gap-3">
                    <input type="hidden" id="invEditItemId" name="item_id" value="">
                    <div class="small text-muted" id="invEditItemSummary"></div>

                    <div>
                        <label class="form-label" for="invEditItemStatus">Статус сверки</label>
                        <select class="form-select" id="invEditItemStatus" name="status">
                            <?php foreach ($itemStatusLabels as $sKey => $sLabel): ?>
                                <option value="<?= Html::encode($sKey) ?>"><?= Html::encode($sLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div>
                        <label class="form-label" for="invEditItemLocation">Фактическое помещение</label>
                        <select class="form-select" id="invEditItemLocation" name="actual_location_id">
                            <option value="">— Не указано —</option>
                            <?php foreach ($locations as $loc): ?>
                                <option value="<?= (int) $loc->id ?>"><?= Html::encode($loc->getDisplayLabel()) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div>
                        <label class="form-label" for="invEditItemNote">Примечание комиссии</label>
                        <textarea class="form-control"
                                  id="invEditItemNote"
                                  name="note"
                                  rows="3"
                                  maxlength="500"
                                  placeholder="Например: наклейка повреждена, находится в ремонте, передано в каб. 205"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Отмена</button>
                    <button type="submit" class="btn btn-primary" id="invEditItemSaveBtn">Сохранить</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>
