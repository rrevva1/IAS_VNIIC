<?php
/**
 * Официальная сличительная ведомость (акт) результатов инвентаризации (HTML и PDF А4 landscape).
 *
 * @var yii\web\View $this
 * @var app\models\entities\InventoryCampaign $campaign
 * @var array $stats
 * @var app\models\entities\InventoryItem[] $items
 * @var app\models\entities\InventoryItem[] $discrepancies
 * @var string $format
 * @var bool $isPdf
 */

use app\models\entities\InventoryCampaign;
use app\models\entities\InventoryItem;
use yii\helpers\Html;
use yii\helpers\Url;

$isPdf = (bool) ($isPdf ?? ($format === 'pdf'));
$itemStatusLabels = InventoryItem::statusLabels();

$formatDate = static function (?string $raw, bool $withTime = false): string {
    $raw = trim((string) $raw);
    if ($raw === '') {
        return '—';
    }
    try {
        $dt = new \DateTimeImmutable($raw);

        return $dt->format($withTime ? 'd.m.Y H:i' : 'd.m.Y');
    } catch (\Throwable $e) {
        return $raw;
    }
};

$scopeLabel = $campaign->scope_type === InventoryCampaign::SCOPE_LOCATION
    ? ($campaign->scopeLocation ? $campaign->scopeLocation->getDisplayLabel() : 'Выбранное помещение')
    : 'Вся организация';

$orderParts = [];
if (!empty($campaign->order_number)) {
    $orderParts[] = '№ ' . (string) $campaign->order_number;
}
if (!empty($campaign->order_date)) {
    $orderParts[] = 'от ' . $formatDate((string) $campaign->order_date);
}
$orderStr = $orderParts !== [] ? implode(' ', $orderParts) : '—';

$createdAtStr = $formatDate((string) $campaign->created_at, true);
$closedAtStr = !empty($campaign->closed_at) ? $formatDate((string) $campaign->closed_at, true) : '—';
$generatedAtStr = date('d.m.Y H:i');
$createdByName = $campaign->createdByUser ? trim((string) $campaign->createdByUser->full_name) : '';

$kpiTotal = (int) ($stats['total'] ?? count($items));
$kpiMatched = (int) ($stats['matched'] ?? 0);
$kpiMoved = (int) ($stats['moved_location'] ?? 0) + (int) ($stats['moved_user'] ?? 0);
$kpiShortage = (int) ($stats['shortage'] ?? 0);
$kpiSurplus = (int) ($stats['surplus'] ?? 0);
$kpiFaulty = (int) ($stats['faulty'] ?? 0);
$kpiPending = (int) ($stats['pending'] ?? 0);

$statusBadgeClass = static function (string $status): string {
    switch ($status) {
        case InventoryItem::STATUS_MATCHED:
            return 'badge badge--ok';
        case InventoryItem::STATUS_MOVED_LOCATION:
        case InventoryItem::STATUS_MOVED_USER:
        case InventoryItem::STATUS_FAULTY:
            return 'badge badge--warn';
        case InventoryItem::STATUS_SHORTAGE:
        case InventoryItem::STATUS_SURPLUS:
            return 'badge badge--danger';
        default:
            return 'badge badge--neutral';
    }
};

$pdfUrl = Url::to(['/inventory/print-act', 'id' => (int) $campaign->id, 'format' => 'pdf']);
$backUrl = Url::to(['/inventory/view', 'id' => (int) $campaign->id]);
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <title>Сличительная ведомость <?= Html::encode((string) $campaign->code) ?> — ФГУП «ВНИИ «Центр»</title>
    <style>
        @page {
            size: A4 landscape;
            margin: 11mm 11mm 12mm 14mm;
        }
        * {
            box-sizing: border-box;
        }
        html, body {
            margin: 0;
            padding: 0;
            font-family: "DejaVu Sans", Arial, Helvetica, sans-serif;
            font-size: 8.8pt;
            line-height: 1.35;
            color: #111827;
            background: <?= $isPdf ? '#ffffff' : '#e5e7eb' ?>;
        }
        .no-print {
            position: sticky;
            top: 0;
            z-index: 100;
            background: #111827;
            color: #f9fafb;
            padding: 10px 18px;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            font-size: 13px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.25);
        }
        .no-print__meta {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 10px;
        }
        .no-print__pill {
            background: rgba(255, 255, 255, 0.14);
            padding: 2px 9px;
            border-radius: 999px;
            font-size: 12px;
        }
        .no-print__pill--warn {
            background: rgba(220, 38, 38, 0.35);
            color: #fecaca;
        }
        .no-print__actions {
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .no-print__btn {
            display: inline-block;
            padding: 6px 14px;
            border-radius: 5px;
            font-size: 13px;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
            border: 1px solid transparent;
            font-family: inherit;
        }
        .no-print__btn--primary {
            background: #2563eb;
            color: #ffffff;
        }
        .no-print__btn--primary:hover {
            background: #1d4ed8;
        }
        .no-print__btn--secondary {
            background: transparent;
            color: #f9fafb;
            border-color: rgba(255, 255, 255, 0.35);
        }
        .no-print__btn--secondary:hover {
            background: rgba(255, 255, 255, 0.12);
        }
        .doc-page {
            background: #ffffff;
            <?= $isPdf
                ? 'width: 100%; margin: 0; padding: 0;'
                : 'max-width: 297mm; min-height: 210mm; margin: 16px auto 28px auto; padding: 11mm 11mm 12mm 14mm; box-shadow: 0 4px 18px rgba(15, 23, 42, 0.16);'
            ?>
        }
        .doc-org {
            text-align: center;
            font-size: 10pt;
            font-weight: 700;
            letter-spacing: 0.3px;
            text-transform: uppercase;
            padding-bottom: 4px;
            border-bottom: 1.5px solid #111827;
            margin-bottom: 10px;
        }
        .doc-title {
            text-align: center;
            font-size: 12pt;
            font-weight: 700;
            margin: 0 0 3px 0;
            text-transform: uppercase;
        }
        .doc-subtitle {
            text-align: center;
            font-size: 9pt;
            color: #374151;
            margin: 0 0 10px 0;
        }
        .meta-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 10px;
            font-size: 8.2pt;
        }
        .meta-table td {
            border: 0.6pt solid #9ca3af;
            padding: 3.5px 6px;
            vertical-align: top;
        }
        .meta-label {
            width: 15%;
            background: #f3f4f6;
            font-weight: 700;
            color: #1f2937;
        }
        .meta-value {
            width: 35%;
        }
        .kpi-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 12px;
            table-layout: fixed;
            font-size: 8pt;
        }
        .kpi-table th,
        .kpi-table td {
            border: 0.6pt solid #6b7280;
            padding: 4px 5px;
            text-align: center;
        }
        .kpi-table th {
            background: #f3f4f6;
            font-weight: 700;
            color: #1f2937;
        }
        .kpi-val {
            font-size: 10.5pt;
            font-weight: 700;
        }
        .kpi-val--ok { color: #166534; }
        .kpi-val--warn { color: #92400e; }
        .kpi-val--danger { color: #991b1b; }
        .section-heading {
            font-size: 9.5pt;
            font-weight: 700;
            margin: 12px 0 5px 0;
            padding: 4px 7px;
            background: #f3f4f6;
            border-left: 3pt solid #1f2937;
            page-break-after: avoid;
        }
        .section-heading--discrepancy {
            background: #fef2f2;
            border-left-color: #b91c1c;
            color: #7f1d1d;
        }
        .no-discrepancy-box {
            border: 0.8pt solid #16a34a;
            background: #f0fdf4;
            color: #166534;
            padding: 7px 10px;
            font-weight: 700;
            font-size: 8.8pt;
            margin-bottom: 10px;
        }
        .data-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 10px;
            font-size: 7.6pt;
            table-layout: fixed;
        }
        .data-table thead {
            display: table-header-group;
        }
        .data-table tr {
            page-break-inside: avoid;
        }
        .data-table th,
        .data-table td {
            border: 0.5pt solid #6b7280;
            padding: 3px 4px;
            vertical-align: top;
            word-wrap: break-word;
            overflow-wrap: break-word;
        }
        .data-table th {
            background: #f3f4f6;
            font-weight: 700;
            text-align: left;
            color: #111827;
        }
        .data-table--discrepancy th {
            background: #fee2e2;
            color: #7f1d1d;
        }
        .text-center {
            text-align: center;
        }
        .mono {
            font-family: "DejaVu Sans Mono", "DejaVu Sans", monospace;
            font-size: 7.2pt;
        }
        .muted {
            color: #6b7280;
        }
        .loc-mismatch {
            color: #92400e;
            font-weight: 700;
        }
        .badge {
            display: inline-block;
            padding: 1px 4px;
            border-radius: 2px;
            font-size: 7pt;
            font-weight: 700;
            border: 0.5pt solid #9ca3af;
            background: #f3f4f6;
            color: #374151;
        }
        .badge--ok {
            background: #dcfce7;
            border-color: #16a34a;
            color: #166534;
        }
        .badge--warn {
            background: #fef3c7;
            border-color: #d97706;
            color: #92400e;
        }
        .badge--danger {
            background: #fee2e2;
            border-color: #dc2626;
            color: #991b1b;
        }
        .signatures {
            margin-top: 16px;
            page-break-inside: avoid;
        }
        .sig-title {
            font-size: 9pt;
            font-weight: 700;
            margin-bottom: 6px;
        }
        .sig-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 8.2pt;
        }
        .sig-table td {
            padding: 6px 6px 2px 0;
            vertical-align: bottom;
        }
        .sig-role-col {
            width: 30%;
            font-weight: 700;
        }
        .sig-line-col {
            width: 24%;
            padding-right: 12px;
        }
        .sig-name-col {
            width: 28%;
            padding-right: 12px;
        }
        .sig-pos-col {
            width: 18%;
        }
        .sig-line {
            border-bottom: 0.7pt solid #111827;
            height: 14px;
        }
        .sig-hint-row td {
            padding: 1px 6px 5px 0;
            font-size: 6.8pt;
            color: #6b7280;
            text-align: center;
        }
        .sig-hint-row td.sig-role-col {
            text-align: left;
        }
        .sig-date {
            margin-top: 10px;
            font-size: 8.4pt;
        }
        .doc-footnote {
            margin-top: 10px;
            padding-top: 5px;
            border-top: 0.5pt solid #d1d5db;
            font-size: 7pt;
            color: #6b7280;
        }
        @media print {
            html, body {
                background: #ffffff;
            }
            .no-print {
                display: none !important;
            }
            .doc-page {
                max-width: none;
                min-height: 0;
                margin: 0;
                padding: 0;
                box-shadow: none;
            }
        }
    </style>
</head>
<body>
<?php if (!$isPdf): ?>
    <div class="no-print" role="region" aria-label="Панель печати сличительной ведомости">
        <div class="no-print__meta">
            <strong>Сличительная ведомость <?= Html::encode((string) $campaign->code) ?></strong>
            <span class="no-print__pill">Всего позиций: <?= $kpiTotal ?></span>
            <span class="no-print__pill <?= count($discrepancies) > 0 ? 'no-print__pill--warn' : '' ?>">
                Расхождений: <?= count($discrepancies) ?>
            </span>
            <span class="no-print__pill">Формат: A4 альбом</span>
        </div>
        <div class="no-print__actions">
            <button type="button" class="no-print__btn no-print__btn--primary" onclick="window.print()">Печать</button>
            <a href="<?= Html::encode($pdfUrl) ?>" class="no-print__btn no-print__btn--secondary">Скачать PDF</a>
            <a href="<?= Html::encode($backUrl) ?>" class="no-print__btn no-print__btn--secondary">К кампании</a>
        </div>
    </div>
<?php endif; ?>

<div class="doc-page">
    <div class="doc-org">ФГУП «ВНИИ «Центр»</div>
    <h1 class="doc-title">Сличительная ведомость (акт) результатов инвентаризации</h1>
    <p class="doc-subtitle"><?= Html::encode((string) $campaign->title) ?></p>

    <table class="meta-table">
        <tr>
            <td class="meta-label">Код кампании</td>
            <td class="meta-value mono"><?= Html::encode((string) $campaign->code) ?></td>
            <td class="meta-label">Приказ</td>
            <td class="meta-value"><?= Html::encode($orderStr) ?></td>
        </tr>
        <tr>
            <td class="meta-label">Охват</td>
            <td class="meta-value"><?= Html::encode($scopeLabel) ?></td>
            <td class="meta-label">Статус кампании</td>
            <td class="meta-value"><?= Html::encode($campaign->getStatusLabel()) ?></td>
        </tr>
        <tr>
            <td class="meta-label">Дата начала</td>
            <td class="meta-value"><?= Html::encode($createdAtStr) ?></td>
            <td class="meta-label">Дата завершения</td>
            <td class="meta-value"><?= Html::encode($closedAtStr) ?></td>
        </tr>
        <?php if ($createdByName !== ''): ?>
            <tr>
                <td class="meta-label">Инициатор кампании</td>
                <td class="meta-value"><?= Html::encode($createdByName) ?></td>
                <td class="meta-label">Дата формирования акта</td>
                <td class="meta-value"><?= Html::encode($generatedAtStr) ?></td>
            </tr>
        <?php endif; ?>
        <?php if (trim((string) ($campaign->notes ?? '')) !== ''): ?>
            <tr>
                <td class="meta-label">Примечание</td>
                <td class="meta-value" colspan="3"><?= nl2br(Html::encode((string) $campaign->notes)) ?></td>
            </tr>
        <?php endif; ?>
    </table>

    <table class="kpi-table">
        <thead>
            <tr>
                <th>Всего</th>
                <th>Подтверждено</th>
                <th>Перемещено</th>
                <th>Недостача</th>
                <th>Излишек</th>
                <th>Неисправно</th>
                <th>Не проверено</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td class="kpi-val"><?= $kpiTotal ?></td>
                <td class="kpi-val kpi-val--ok"><?= $kpiMatched ?></td>
                <td class="kpi-val kpi-val--warn"><?= $kpiMoved ?></td>
                <td class="kpi-val kpi-val--danger"><?= $kpiShortage ?></td>
                <td class="kpi-val kpi-val--danger"><?= $kpiSurplus ?></td>
                <td class="kpi-val kpi-val--warn"><?= $kpiFaulty ?></td>
                <td class="kpi-val"><?= $kpiPending ?></td>
            </tr>
        </tbody>
    </table>

    <div class="section-heading section-heading--discrepancy">
        1. Ведомость расхождений (выявлено: <?= count($discrepancies) ?>)
    </div>
    <?php if ($discrepancies === []): ?>
        <div class="no-discrepancy-box">Расхождений не выявлено.</div>
    <?php else: ?>
        <table class="data-table data-table--discrepancy">
            <thead>
                <tr>
                    <th style="width: 3.5%;" class="text-center">№</th>
                    <th style="width: 9.5%;">Код актива</th>
                    <th style="width: 9.5%;">Инв. №</th>
                    <th style="width: 10%;">Сер. №</th>
                    <th style="width: 19%;">Наименование</th>
                    <th style="width: 12%;">Учётное помещение</th>
                    <th style="width: 12%;">Фактическое помещение</th>
                    <th style="width: 9.5%;">МОЛ</th>
                    <th style="width: 8%;">Статус</th>
                    <th style="width: 7%;">Примечание</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($discrepancies as $idx => $item): ?>
                    <?php
                    $eq = $item->equipment;
                    $st = (string) $item->reconciliation_status;
                    $stLabel = $itemStatusLabels[$st] ?? $st;
                    $assetCode = ($eq && isset($eq->asset_code) && trim((string) $eq->asset_code) !== '')
                        ? (string) $eq->asset_code
                        : (string) ($item->scanned_code ?? '');
                    $invNum = $eq ? trim((string) ($eq->inventory_number ?? '')) : '';
                    $serialNum = $eq ? trim((string) ($eq->serial_number ?? '')) : '';
                    $eqName = $eq ? (string) ($eq->name ?? '') : 'Неучтённое ТС (излишек)';
                    $expectedLoc = $item->expectedLocation ? $item->expectedLocation->getDisplayLabel() : '—';
                    $actualLoc = $item->actualLocation ? $item->actualLocation->getDisplayLabel() : '—';
                    $molName = $item->expectedUser ? (string) $item->expectedUser->full_name : '—';
                    $noteText = trim((string) ($item->note ?? ''));
                    ?>
                    <tr>
                        <td class="text-center"><?= $idx + 1 ?></td>
                        <td class="mono"><?= $assetCode !== '' ? Html::encode($assetCode) : '<span class="muted">—</span>' ?></td>
                        <td class="mono"><?= $invNum !== '' ? Html::encode($invNum) : '<span class="muted">—</span>' ?></td>
                        <td class="mono"><?= $serialNum !== '' ? Html::encode($serialNum) : '<span class="muted">—</span>' ?></td>
                        <td><?= Html::encode($eqName) ?></td>
                        <td><?= Html::encode($expectedLoc) ?></td>
                        <td class="loc-mismatch"><?= Html::encode($actualLoc) ?></td>
                        <td><?= Html::encode($molName) ?></td>
                        <td><span class="<?= Html::encode($statusBadgeClass($st)) ?>"><?= Html::encode($stLabel) ?></span></td>
                        <td><?= $noteText !== '' ? Html::encode($noteText) : '<span class="muted">—</span>' ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <div class="section-heading">
        2. Полный реестр проверенных позиций (всего: <?= count($items) ?>)
    </div>
    <table class="data-table">
        <thead>
            <tr>
                <th style="width: 3.5%;" class="text-center">№</th>
                <th style="width: 9.5%;">Код актива</th>
                <th style="width: 9.5%;">Инв. №</th>
                <th style="width: 10.5%;">Сер. №</th>
                <th style="width: 20%;">Наименование</th>
                <th style="width: 19%;">Учётное / Фактическое помещение</th>
                <th style="width: 11%;">МОЛ</th>
                <th style="width: 8.5%;">Статус</th>
                <th style="width: 8.5%;">Примечание</th>
            </tr>
        </thead>
        <tbody>
            <?php if ($items === []): ?>
                <tr>
                    <td colspan="9" class="text-center muted">Позиции инвентаризации отсутствуют.</td>
                </tr>
            <?php else: ?>
                <?php foreach ($items as $idx => $item): ?>
                    <?php
                    $eq = $item->equipment;
                    $st = (string) $item->reconciliation_status;
                    $stLabel = $itemStatusLabels[$st] ?? $st;
                    $assetCode = ($eq && isset($eq->asset_code) && trim((string) $eq->asset_code) !== '')
                        ? (string) $eq->asset_code
                        : (string) ($item->scanned_code ?? '');
                    $invNum = $eq ? trim((string) ($eq->inventory_number ?? '')) : '';
                    $serialNum = $eq ? trim((string) ($eq->serial_number ?? '')) : '';
                    $eqName = $eq ? (string) ($eq->name ?? '') : 'Неучтённое ТС (излишек)';
                    $expectedLoc = $item->expectedLocation ? $item->expectedLocation->getDisplayLabel() : '—';
                    $actualLoc = $item->actualLocation ? $item->actualLocation->getDisplayLabel() : '';
                    $hasLocMismatch = $item->expected_location_id !== null
                        && $item->actual_location_id !== null
                        && (int) $item->expected_location_id !== (int) $item->actual_location_id;
                    $molName = $item->expectedUser ? (string) $item->expectedUser->full_name : '—';
                    $noteText = trim((string) ($item->note ?? ''));
                    ?>
                    <tr>
                        <td class="text-center"><?= $idx + 1 ?></td>
                        <td class="mono"><?= $assetCode !== '' ? Html::encode($assetCode) : '<span class="muted">—</span>' ?></td>
                        <td class="mono"><?= $invNum !== '' ? Html::encode($invNum) : '<span class="muted">—</span>' ?></td>
                        <td class="mono"><?= $serialNum !== '' ? Html::encode($serialNum) : '<span class="muted">—</span>' ?></td>
                        <td><?= Html::encode($eqName) ?></td>
                        <td>
                            <div><?= Html::encode($expectedLoc) ?></div>
                            <?php if ($actualLoc !== '' && ($hasLocMismatch || $expectedLoc === '—')): ?>
                                <div class="<?= $hasLocMismatch ? 'loc-mismatch' : 'muted' ?>">
                                    Факт: <?= Html::encode($actualLoc) ?>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td><?= Html::encode($molName) ?></td>
                        <td><span class="<?= Html::encode($statusBadgeClass($st)) ?>"><?= Html::encode($stLabel) ?></span></td>
                        <td><?= $noteText !== '' ? Html::encode($noteText) : '<span class="muted">—</span>' ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>

    <div class="signatures">
        <div class="sig-title">Подписи инвентаризационной комиссии</div>
        <table class="sig-table">
            <tr>
                <td class="sig-role-col">Председатель комиссии:</td>
                <td class="sig-pos-col"><div class="sig-line"></div></td>
                <td class="sig-line-col"><div class="sig-line"></div></td>
                <td class="sig-name-col"><div class="sig-line"></div></td>
            </tr>
            <tr class="sig-hint-row">
                <td class="sig-role-col"></td>
                <td class="sig-pos-col">должность</td>
                <td class="sig-line-col">подпись</td>
                <td class="sig-name-col">расшифровка подписи (Ф.И.О.)</td>
            </tr>
            <tr>
                <td class="sig-role-col">Члены комиссии:</td>
                <td class="sig-pos-col"><div class="sig-line"></div></td>
                <td class="sig-line-col"><div class="sig-line"></div></td>
                <td class="sig-name-col"><div class="sig-line"></div></td>
            </tr>
            <tr class="sig-hint-row">
                <td class="sig-role-col"></td>
                <td class="sig-pos-col">должность</td>
                <td class="sig-line-col">подпись</td>
                <td class="sig-name-col">расшифровка подписи (Ф.И.О.)</td>
            </tr>
            <tr>
                <td class="sig-role-col"></td>
                <td class="sig-pos-col"><div class="sig-line"></div></td>
                <td class="sig-line-col"><div class="sig-line"></div></td>
                <td class="sig-name-col"><div class="sig-line"></div></td>
            </tr>
            <tr class="sig-hint-row">
                <td class="sig-role-col"></td>
                <td class="sig-pos-col">должность</td>
                <td class="sig-line-col">подпись</td>
                <td class="sig-name-col">расшифровка подписи (Ф.И.О.)</td>
            </tr>
            <tr>
                <td class="sig-role-col">Материально ответственное лицо (МОЛ):</td>
                <td class="sig-pos-col"><div class="sig-line"></div></td>
                <td class="sig-line-col"><div class="sig-line"></div></td>
                <td class="sig-name-col"><div class="sig-line"></div></td>
            </tr>
            <tr class="sig-hint-row">
                <td class="sig-role-col"></td>
                <td class="sig-pos-col">должность</td>
                <td class="sig-line-col">подпись</td>
                <td class="sig-name-col">расшифровка подписи (Ф.И.О.)</td>
            </tr>
        </table>

        <div class="sig-date">
            Дата подписания акта: «____» ________________________ 20____ г.
        </div>
    </div>

    <div class="doc-footnote">
        Документ сформирован в ИАС УТС ФГУП «ВНИИ «Центр» <?= Html::encode($generatedAtStr) ?> · Кампания <?= Html::encode((string) $campaign->code) ?> (#<?= (int) $campaign->id ?>)
    </div>
</div>
</body>
</html>
