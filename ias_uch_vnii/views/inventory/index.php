<?php
/**
 * Список кампаний инвентаризации ТС (Концепция 2).
 *
 * @var yii\web\View $this
 * @var app\models\entities\InventoryCampaign[] $campaigns
 * @var array $statsMap
 * @var app\models\entities\Location[] $locations
 * @var bool $isAdmin
 */

use app\assets\AppAsset;
use app\models\entities\InventoryCampaign;
use yii\helpers\Html;
use yii\helpers\Url;

$this->title = 'Инвентаризация ТС';
$this->params['breadcrumbs'] = [];

$this->registerJsFile('@web/js/inventory/inventory.js', [
    'depends' => [AppAsset::class],
]);

$campaignStatusLabels = InventoryCampaign::statusLabels();
$totalCampaigns = count($campaigns);
$activeCampaigns = 0;
$closedCampaigns = 0;
foreach ($campaigns as $c) {
    if ($c->status === InventoryCampaign::STATUS_ACTIVE) {
        $activeCampaigns++;
    } elseif ($c->status === InventoryCampaign::STATUS_CLOSED) {
        $closedCampaigns++;
    }
}

$campaignBadgeClass = static function (string $status): string {
    switch ($status) {
        case InventoryCampaign::STATUS_ACTIVE:
            return 'ias-badge ias-badge--ok';
        case InventoryCampaign::STATUS_DRAFT:
            return 'ias-badge ias-badge--warn';
        case InventoryCampaign::STATUS_CANCELLED:
            return 'ias-badge ias-badge--danger';
        case InventoryCampaign::STATUS_CLOSED:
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

$this->registerCss(<<<'CSS'
.inv-page {
    display: flex;
    flex-direction: column;
    gap: 1.25rem;
}
.inv-header {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    justify-content: space-between;
    gap: 1rem;
    padding-bottom: 1rem;
    border-bottom: 1px solid var(--border-default);
}
.inv-header__actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.5rem;
}
.inv-summary-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
    gap: var(--grid-gap, 1rem);
}
.inv-kpi-card {
    background: var(--bg-surface);
    border: 1px solid var(--border-default);
    border-radius: var(--radius-lg);
    padding: 0.9rem 1.1rem;
    box-shadow: var(--shadow-sm);
    display: flex;
    flex-direction: column;
    gap: 0.25rem;
}
.inv-kpi-card__label {
    font-size: var(--ias-font-caption);
    color: var(--text-muted);
    font-weight: 500;
}
.inv-kpi-card__value {
    font-size: 1.5rem;
    font-weight: 700;
    line-height: 1.2;
    color: var(--text-primary);
    font-variant-numeric: tabular-nums;
}
.inv-kpi-card__value--accent {
    color: var(--accent-primary);
}
.inv-kpi-card__value--ok {
    color: var(--status-ok-fg);
}
.inv-progress {
    display: flex;
    flex-direction: column;
    gap: 0.3rem;
    min-width: 140px;
}
.inv-progress__bar {
    height: 6px;
    border-radius: 999px;
    background: var(--bg-subtle);
    border: 1px solid var(--border-default);
    overflow: hidden;
}
.inv-progress__fill {
    height: 100%;
    background: var(--accent-primary);
    border-radius: 999px;
    transition: width 0.2s ease;
}
.inv-progress__meta {
    display: flex;
    justify-content: space-between;
    font-size: var(--ias-font-caption);
    color: var(--text-secondary);
    font-variant-numeric: tabular-nums;
}
.inv-discrepancies {
    display: flex;
    flex-wrap: wrap;
    gap: 0.3rem;
}
.inv-empty {
    text-align: center;
    padding: 3rem 1.5rem;
    color: var(--text-secondary);
}
.inv-empty__icon {
    font-size: 2.25rem;
    color: var(--text-muted);
    margin-bottom: 0.75rem;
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
CSS
);
?>

<div class="inv-page" data-inventory-page="index">
    <header class="inv-header">
        <div>
            <h1 class="arm-page__title mb-1"><?= Html::encode($this->title) ?></h1>
            <p class="text-muted mb-0">Проведение инвентаризации технических средств, потоковое сканирование штрихкодов и печать наклеек А4</p>
        </div>
        <div class="inv-header__actions">
            <?= Html::a(
                '<i class="fas fa-barcode me-1" aria-hidden="true"></i>Печать наклеек А4',
                ['/inventory/labels'],
                ['class' => 'btn btn-outline-primary']
            ) ?>
            <?php if ($isAdmin): ?>
                <button type="button"
                        class="btn btn-primary"
                        data-bs-toggle="modal"
                        data-bs-target="#inventoryCreateModal">
                    <i class="fas fa-plus me-1" aria-hidden="true"></i>Новая кампания
                </button>
            <?php endif; ?>
        </div>
    </header>

    <section class="inv-summary-grid" aria-label="Сводка по кампаниям">
        <div class="inv-kpi-card">
            <span class="inv-kpi-card__label">Всего кампаний</span>
            <span class="inv-kpi-card__value"><?= (int) $totalCampaigns ?></span>
        </div>
        <div class="inv-kpi-card">
            <span class="inv-kpi-card__label">Активных сейчас</span>
            <span class="inv-kpi-card__value inv-kpi-card__value--ok"><?= (int) $activeCampaigns ?></span>
        </div>
        <div class="inv-kpi-card">
            <span class="inv-kpi-card__label">Завершённых</span>
            <span class="inv-kpi-card__value inv-kpi-card__value--accent"><?= (int) $closedCampaigns ?></span>
        </div>
    </section>

    <section class="inv-table-card" aria-label="Список кампаний инвентаризации">
        <?php if ($campaigns === []): ?>
            <div class="inv-empty">
                <div class="inv-empty__icon" aria-hidden="true"><i class="fas fa-clipboard-check"></i></div>
                <h2 class="h5 mb-2">Кампаний инвентаризации пока нет</h2>
                <p class="mb-3">Создайте первую кампанию для фиксации фактического наличия ТС или перейдите к печати наклеек А4.</p>
                <div class="d-inline-flex flex-wrap gap-2 justify-content-center">
                    <?php if ($isAdmin): ?>
                        <button type="button"
                                class="btn btn-primary"
                                data-bs-toggle="modal"
                                data-bs-target="#inventoryCreateModal">
                            <i class="fas fa-plus me-1" aria-hidden="true"></i>Создать кампанию
                        </button>
                    <?php endif; ?>
                    <?= Html::a(
                        '<i class="fas fa-barcode me-1" aria-hidden="true"></i>Конструктор наклеек А4',
                        ['/inventory/labels'],
                        ['class' => 'btn btn-outline-secondary']
                    ) ?>
                </div>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle">
                    <thead>
                        <tr>
                            <th>Код</th>
                            <th>Кампания и основание</th>
                            <th>Охват</th>
                            <th>Статус</th>
                            <th>Прогресс проверки</th>
                            <th>Расхождения</th>
                            <th>Создана</th>
                            <th class="text-end">Действия</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($campaigns as $campaign): ?>
                            <?php
                            $cid = (int) $campaign->id;
                            $st = $statsMap[$cid] ?? [];
                            $total = (int) ($st['total'] ?? 0);
                            $checked = (int) ($st['checked'] ?? 0);
                            $moved = (int) ($st['moved_location'] ?? 0);
                            $shortage = (int) ($st['shortage'] ?? 0);
                            $surplus = (int) ($st['surplus'] ?? 0);
                            $faulty = (int) ($st['faulty'] ?? 0);
                            $percent = $total > 0 ? (int) min(100, round(($checked / $total) * 100)) : 0;
                            $statusKey = (string) $campaign->status;
                            $statusLabel = $campaignStatusLabels[$statusKey] ?? $statusKey;
                            $scopeLabel = $campaign->scope_type === InventoryCampaign::SCOPE_LOCATION
                                ? ($campaign->scopeLocation ? $campaign->scopeLocation->getDisplayLabel() : 'Выбранное помещение')
                                : 'Вся организация';
                            ?>
                            <tr>
                                <td>
                                    <span class="inv-code"><?= Html::encode((string) $campaign->code) ?></span>
                                </td>
                                <td>
                                    <div class="fw-semibold">
                                        <?= Html::a(
                                            Html::encode((string) $campaign->title),
                                            ['view', 'id' => $cid],
                                            ['class' => 'text-decoration-none']
                                        ) ?>
                                    </div>
                                    <?php if (!empty($campaign->order_number) || !empty($campaign->order_date)): ?>
                                        <div class="small text-muted">
                                            Приказ<?= !empty($campaign->order_number) ? ' № ' . Html::encode((string) $campaign->order_number) : '' ?>
                                            <?= !empty($campaign->order_date) ? ' от ' . Html::encode($formatDate((string) $campaign->order_date)) : '' ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="small"><?= Html::encode($scopeLabel) ?></span>
                                </td>
                                <td>
                                    <span class="<?= Html::encode($campaignBadgeClass($statusKey)) ?>">
                                        <?= Html::encode($statusLabel) ?>
                                    </span>
                                </td>
                                <td>
                                    <div class="inv-progress">
                                        <div class="inv-progress__bar" role="progressbar"
                                             aria-valuenow="<?= $percent ?>"
                                             aria-valuemin="0"
                                             aria-valuemax="100"
                                             aria-label="Проверено <?= $percent ?>%">
                                            <div class="inv-progress__fill" style="width: <?= $percent ?>%;"></div>
                                        </div>
                                        <div class="inv-progress__meta">
                                            <span><?= $checked ?> / <?= $total ?></span>
                                            <span><?= $percent ?>%</span>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <div class="inv-discrepancies">
                                        <?php if ($moved > 0): ?>
                                            <span class="ias-badge ias-badge--warn" title="Перемещено в другой кабинет">Перемещ.: <?= $moved ?></span>
                                        <?php endif; ?>
                                        <?php if ($shortage > 0): ?>
                                            <span class="ias-badge ias-badge--danger" title="Недостача">Недостача: <?= $shortage ?></span>
                                        <?php endif; ?>
                                        <?php if ($surplus > 0): ?>
                                            <span class="ias-badge ias-badge--danger" title="Неучтённые излишки">Излишки: <?= $surplus ?></span>
                                        <?php endif; ?>
                                        <?php if ($faulty > 0): ?>
                                            <span class="ias-badge ias-badge--warn" title="Неисправное ТС">Неиспр.: <?= $faulty ?></span>
                                        <?php endif; ?>
                                        <?php if ($moved === 0 && $shortage === 0 && $surplus === 0 && $faulty === 0): ?>
                                            <span class="small text-muted">Нет</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td>
                                    <div class="small tabular-nums"><?= Html::encode($formatDate((string) $campaign->created_at, true)) ?></div>
                                    <?php if ($campaign->createdByUser): ?>
                                        <div class="small text-muted"><?= Html::encode((string) $campaign->createdByUser->full_name) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end text-nowrap">
                                    <?= Html::a(
                                        '<i class="fas fa-barcode me-1" aria-hidden="true"></i>'
                                        . ($statusKey === InventoryCampaign::STATUS_ACTIVE ? 'Сканировать' : 'Открыть'),
                                        ['view', 'id' => $cid],
                                        ['class' => 'btn btn-sm ' . ($statusKey === InventoryCampaign::STATUS_ACTIVE ? 'btn-primary' : 'btn-outline-primary')]
                                    ) ?>
                                    <?= Html::a(
                                        '<i class="fas fa-file-excel" aria-hidden="true"></i>',
                                        ['export-act', 'id' => $cid],
                                        [
                                            'class' => 'btn btn-sm btn-outline-secondary ms-1',
                                            'title' => 'Скачать акт расхождений (XLSX)',
                                            'aria-label' => 'Скачать акт расхождений XLSX для ' . $campaign->code,
                                        ]
                                    ) ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</div>

<?php if ($isAdmin): ?>
<div class="modal fade" id="inventoryCreateModal" tabindex="-1" aria-labelledby="inventoryCreateModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <?= Html::beginForm(['create'], 'post', ['id' => 'inventoryCreateForm']) ?>
                <div class="modal-header">
                    <h2 class="modal-title" id="inventoryCreateModalTitle">Новая кампания инвентаризации</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Закрыть"></button>
                </div>
                <div class="modal-body d-flex flex-column gap-3">
                    <div>
                        <label class="form-label" for="invCreateTitle">Наименование кампании <span class="text-danger">*</span></label>
                        <input type="text"
                               class="form-control"
                               id="invCreateTitle"
                               name="title"
                               required
                               maxlength="255"
                               placeholder="Например: Плановая инвентаризация ТС — IV квартал <?= date('Y') ?>">
                    </div>

                    <div>
                        <label class="form-label" for="invCreateScopeType">Охват проверки</label>
                        <select class="form-select" id="invCreateScopeType" name="scope_type">
                            <option value="<?= Html::encode(InventoryCampaign::SCOPE_ALL) ?>">Вся организация (все активные ТС)</option>
                            <option value="<?= Html::encode(InventoryCampaign::SCOPE_LOCATION) ?>">Конкретное помещение / кабинет</option>
                        </select>
                    </div>

                    <div id="invCreateLocationWrap" hidden>
                        <label class="form-label" for="invCreateScopeLocation">Помещение <span class="text-danger">*</span></label>
                        <select class="form-select" id="invCreateScopeLocation" name="scope_location_id" disabled>
                            <option value="">— Выберите помещение —</option>
                            <?php foreach ($locations as $loc): ?>
                                <option value="<?= (int) $loc->id ?>"><?= Html::encode($loc->getDisplayLabel()) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="row g-2">
                        <div class="col-sm-6">
                            <label class="form-label" for="invCreateOrderNumber">Номер приказа</label>
                            <input type="text"
                                   class="form-control"
                                   id="invCreateOrderNumber"
                                   name="order_number"
                                   maxlength="100"
                                   placeholder="№ 124-ОД">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label" for="invCreateOrderDate">Дата приказа</label>
                            <input type="date"
                                   class="form-control"
                                   id="invCreateOrderDate"
                                   name="order_date">
                        </div>
                    </div>

                    <div>
                        <label class="form-label" for="invCreateNotes">Примечание</label>
                        <textarea class="form-control"
                                  id="invCreateNotes"
                                  name="notes"
                                  rows="2"
                                  placeholder="Состав комиссии или особенности проведения проверки"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Отмена</button>
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-play me-1" aria-hidden="true"></i>Создать и начать
                    </button>
                </div>
            <?= Html::endForm() ?>
        </div>
    </div>
</div>
<?php endif; ?>
