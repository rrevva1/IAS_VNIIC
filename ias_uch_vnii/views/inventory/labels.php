<?php
/**
 * Конструктор печати штрихкод-наклеек А4 (Концепция 2).
 *
 * @var yii\web\View $this
 * @var app\models\entities\Equipment[] $equipments
 * @var int $totalMatched
 * @var int $maxLimit
 * @var app\models\entities\Location[] $locations
 * @var array $layouts
 * @var int|null $locationId
 * @var string $category
 * @var string $searchQuery
 */

use app\assets\AppAsset;
use yii\helpers\Html;
use yii\helpers\Url;

$this->title = 'Печать штрихкод-наклеек А4';
$this->params['breadcrumbs'] = [];

$this->registerJsFile('@web/js/inventory/inventory.js', [
    'depends' => [AppAsset::class],
]);

$defaultLayoutKey = array_key_exists('3x8', $layouts) ? '3x8' : (array_key_first($layouts) ?: '3x8');
$defaultLayout = $layouts[$defaultLayoutKey] ?? ['cols' => 3, 'rows' => 8, 'label' => '3×8 (24 шт/лист)'];
$defaultPerSheet = max(1, (int) ($defaultLayout['cols'] ?? 3) * (int) ($defaultLayout['rows'] ?? 8));

$this->registerCss(<<<'CSS'
.inv-labels-page {
    display: flex;
    flex-direction: column;
    gap: 1.15rem;
}
.inv-labels-header {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    justify-content: space-between;
    gap: 1rem;
    padding-bottom: 1rem;
    border-bottom: 1px solid var(--border-default);
}
.inv-labels-panel {
    background: var(--bg-surface);
    border: 1px solid var(--border-default);
    border-radius: var(--radius-lg);
    padding: 1rem 1.15rem;
    box-shadow: var(--shadow-sm);
}
.inv-labels-toolbar {
    position: sticky;
    top: 0.5rem;
    z-index: 20;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem 1rem;
    background: var(--bg-elevated);
    border: 1px solid var(--accent-border);
    border-radius: var(--radius-lg);
    padding: 0.85rem 1.1rem;
    box-shadow: var(--shadow-md);
}
.inv-labels-stats {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.75rem 1.25rem;
    font-size: var(--ias-font-body);
}
.inv-labels-stat-pill {
    display: inline-flex;
    align-items: center;
    gap: 0.4rem;
    padding: 0.25rem 0.65rem;
    border-radius: 999px;
    background: var(--accent-soft);
    color: var(--accent-primary);
    font-weight: 600;
    font-variant-numeric: tabular-nums;
}
.inv-labels-actions {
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
.inv-labels-row-selected {
    background-color: var(--accent-soft) !important;
}
CSS
);
?>

<div class="inv-labels-page"
     id="inventoryLabelsRoot"
     data-inventory-page="labels"
     data-max-limit="<?= (int) $maxLimit ?>"
     data-total-matched="<?= (int) $totalMatched ?>">

    <header class="inv-labels-header">
        <div>
            <div class="mb-2">
                <?= Html::a(
                    '<i class="fas fa-arrow-left me-1" aria-hidden="true"></i>К кампаниям инвентаризации',
                    ['index'],
                    ['class' => 'small text-decoration-none']
                ) ?>
            </div>
            <h1 class="arm-page__title mb-1"><?= Html::encode($this->title) ?></h1>
            <p class="text-muted mb-0">Формирование самоклеящихся листов А4 со штрихкодами Code128 для маркировки основных средств (ОС) и МЦ.04</p>
        </div>
    </header>

    <section class="inv-labels-panel" aria-label="Фильтрация технических средств">
        <form method="get" action="<?= Html::encode(Url::to(['labels'])) ?>" class="row g-2 align-items-end">
            <input type="hidden" name="r" value="inventory/labels">
            <div class="col-lg-3 col-md-4">
                <label class="form-label" for="invLabelsFilterLocation">Помещение / кабинет</label>
                <select class="form-select" id="invLabelsFilterLocation" name="location_id">
                    <option value="">Все помещения</option>
                    <?php foreach ($locations as $loc): ?>
                        <option value="<?= (int) $loc->id ?>" <?= $locationId === (int) $loc->id ? 'selected' : '' ?>>
                            <?= Html::encode($loc->getDisplayLabel()) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-lg-3 col-md-4">
                <label class="form-label" for="invLabelsFilterCategory">Категория учёта</label>
                <select class="form-select" id="invLabelsFilterCategory" name="category">
                    <option value="" <?= $category === '' ? 'selected' : '' ?>>Все категории (ОС и МЦ.04)</option>
                    <option value="os" <?= $category === 'os' ? 'selected' : '' ?>>Основные средства (ОС)</option>
                    <option value="mc04" <?= $category === 'mc04' ? 'selected' : '' ?>>Забалансовый учёт (МЦ.04)</option>
                </select>
            </div>

            <div class="col-lg-4 col-md-4">
                <label class="form-label" for="invLabelsFilterQuery">Поиск</label>
                <input type="search"
                       class="form-control"
                       id="invLabelsFilterQuery"
                       name="q"
                       value="<?= Html::encode($searchQuery) ?>"
                       placeholder="Код актива, инв. №, сер. №, наименование…">
            </div>

            <div class="col-lg-2 col-md-12 d-flex gap-2">
                <button type="submit" class="btn btn-primary flex-grow-1">
                    <i class="fas fa-filter me-1" aria-hidden="true"></i>Найти
                </button>
                <?php if ($locationId !== null || $category !== '' || $searchQuery !== ''): ?>
                    <?= Html::a(
                        '<i class="fas fa-rotate-left" aria-hidden="true"></i>',
                        ['labels'],
                        [
                            'class' => 'btn btn-outline-secondary',
                            'title' => 'Сбросить фильтры',
                            'aria-label' => 'Сбросить фильтры',
                        ]
                    ) ?>
                <?php endif; ?>
            </div>
        </form>
    </section>

    <?= Html::beginForm(['print-labels'], 'post', ['id' => 'invLabelsPrintForm']) ?>
        <input type="hidden" name="format" id="invLabelsFormatInput" value="html">
        <input type="hidden" name="print_all" id="invLabelsPrintAllInput" value="0">
        <input type="hidden" name="location_id" value="<?= $locationId !== null ? (int) $locationId : '' ?>">
        <input type="hidden" name="category" value="<?= Html::encode($category) ?>">
        <input type="hidden" name="q" value="<?= Html::encode($searchQuery) ?>">

        <section class="inv-labels-panel mb-3" aria-label="Параметры листа наклеек А4">
            <div class="row g-3 align-items-end">
                <div class="col-md-5">
                    <label class="form-label" for="invLabelsLayout">Сетка самоклеящейся бумаги А4</label>
                    <select class="form-select" id="invLabelsLayout" name="layout">
                        <?php foreach ($layouts as $key => $meta): ?>
                            <?php
                            $cols = (int) ($meta['cols'] ?? 3);
                            $rows = (int) ($meta['rows'] ?? 8);
                            $perSheet = max(1, $cols * $rows);
                            $label = (string) ($meta['label'] ?? ($key . ' (' . $perSheet . ' шт/лист)'));
                            ?>
                            <option value="<?= Html::encode((string) $key) ?>"
                                    data-per-sheet="<?= $perSheet ?>"
                                    <?= (string) $key === (string) $defaultLayoutKey ? 'selected' : '' ?>>
                                <?= Html::encode($label) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-5">
                    <label class="form-label" for="invLabelsCodeMode">Содержимое штрихкода и подписи</label>
                    <select class="form-select" id="invLabelsCodeMode" name="code_mode">
                        <option value="asset_and_inv" selected>Код актива (UTS/MC04) + бух. инв. №</option>
                        <option value="inv_only">Только инвентарный номер</option>
                    </select>
                </div>

                <div class="col-md-2 text-md-end small text-muted">
                    Найдено активных ТС: <strong class="tabular-nums text-body"><?= (int) $totalMatched ?></strong>
                    <?php if ($totalMatched > count($equipments)): ?>
                        <div>Показаны первые <?= count($equipments) ?></div>
                    <?php endif; ?>
                </div>
            </div>
        </section>

        <section class="inv-labels-toolbar mb-3" aria-label="Счётчик выбранных наклеек и кнопки печати">
            <div class="inv-labels-stats">
                <span class="inv-labels-stat-pill">
                    <i class="fas fa-check-double" aria-hidden="true"></i>
                    <span>Выбрано: <span id="invLabelsSelectedCount">0</span></span>
                </span>
                <span class="text-secondary tabular-nums">
                    Листов А4: <strong id="invLabelsSheetsCount">0</strong>
                    <span class="small text-muted">(<span id="invLabelsPerSheetHint"><?= $defaultPerSheet ?></span> шт./лист)</span>
                </span>
                <?php if ($totalMatched > $maxLimit): ?>
                    <span class="small text-muted">Лимит одной печати: <?= (int) $maxLimit ?> шт.</span>
                <?php endif; ?>
            </div>

            <div class="inv-labels-actions">
                <?php if ($totalMatched > 0): ?>
                    <button type="button"
                            class="btn btn-sm btn-outline-secondary"
                            id="invLabelsPrintAllHtmlBtn"
                            data-print-format="html"
                            data-print-all="1"
                            title="Сформировать лист для всех отфильтрованных ТС (до <?= (int) $maxLimit ?> шт.)">
                        <i class="fas fa-layer-group me-1" aria-hidden="true"></i>Все отфильтрованные (<?= (int) min($totalMatched, $maxLimit) ?>)
                    </button>
                <?php endif; ?>
                <button type="button"
                        class="btn btn-primary"
                        id="invLabelsPrintHtmlBtn"
                        data-print-format="html"
                        disabled>
                    <i class="fas fa-print me-1" aria-hidden="true"></i>Открыть А4 для печати (браузер)
                </button>
                <button type="button"
                        class="btn btn-outline-primary"
                        id="invLabelsPrintPdfBtn"
                        data-print-format="pdf"
                        disabled>
                    <i class="fas fa-file-pdf me-1" aria-hidden="true"></i>Скачать PDF (А4)
                </button>
            </div>
        </section>

        <section class="inv-table-card" aria-label="Список технических средств для печати наклеек">
            <div class="table-responsive">
                <table class="table table-hover align-middle" id="invLabelsTable">
                    <thead>
                        <tr>
                            <th style="width: 42px;">
                                <div class="form-check mb-0">
                                    <input class="form-check-input"
                                           type="checkbox"
                                           id="invLabelsSelectAll"
                                           aria-label="Выбрать все показанные ТС">
                                </div>
                            </th>
                            <th>Код актива</th>
                            <th>Инв. №</th>
                            <th>Категория</th>
                            <th>Тип ТС</th>
                            <th>Наименование</th>
                            <th>Помещение</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($equipments === []): ?>
                            <tr>
                                <td colspan="7" class="text-center text-muted py-4">
                                    Активных технических средств по заданному фильтру не найдено.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($equipments as $eq): ?>
                                <?php
                                $eqId = (int) $eq->id;
                                $assetCode = isset($eq->asset_code) && trim((string) $eq->asset_code) !== ''
                                    ? (string) $eq->asset_code
                                    : ('UTS-' . str_pad((string) $eqId, 6, '0', STR_PAD_LEFT));
                                $invNum = (string) ($eq->inventory_number ?? '');
                                $accCat = isset($eq->accounting_category) && trim((string) $eq->accounting_category) !== ''
                                    ? (string) $eq->accounting_category
                                    : ((preg_match('/^(МЦ|MC)/ui', $invNum) === 1) ? 'mc04' : 'os');
                                $typeName = (string) ($eq->equipment_type ?? '');
                                $locLabel = $eq->location ? $eq->location->getDisplayLabel() : '—';
                                ?>
                                <tr>
                                    <td>
                                        <div class="form-check mb-0">
                                            <input class="form-check-input js-inv-label-check"
                                                   type="checkbox"
                                                   name="ids[]"
                                                   value="<?= $eqId ?>"
                                                   id="invLabelCheck_<?= $eqId ?>"
                                                   aria-label="Выбрать <?= Html::encode($assetCode . ' ' . $eq->name) ?>">
                                        </div>
                                    </td>
                                    <td>
                                        <label for="invLabelCheck_<?= $eqId ?>" class="mb-0" style="cursor: pointer;">
                                            <span class="inv-code"><?= Html::encode($assetCode) ?></span>
                                        </label>
                                    </td>
                                    <td class="tabular-nums small">
                                        <?= $invNum !== '' ? Html::encode($invNum) : '<span class="text-muted">—</span>' ?>
                                    </td>
                                    <td>
                                        <span class="ias-badge <?= $accCat === 'mc04' ? 'ias-badge--warn' : 'ias-badge--neutral' ?>">
                                            <?= $accCat === 'mc04' ? 'МЦ.04' : 'ОС' ?>
                                        </span>
                                    </td>
                                    <td class="small text-secondary">
                                        <?= $typeName !== '' ? Html::encode($typeName) : '—' ?>
                                    </td>
                                    <td class="fw-medium">
                                        <?= Html::encode((string) $eq->name) ?>
                                    </td>
                                    <td class="small">
                                        <?= Html::encode($locLabel) ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?= Html::endForm() ?>
</div>
