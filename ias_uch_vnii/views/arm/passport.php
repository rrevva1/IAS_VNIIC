<?php
/**
 * Паспорт технического средства (standalone A4 portrait HTML для печати и PDF через Dompdf).
 *
 * @var yii\web\View $this
 * @var app\models\entities\Equipment $model
 * @var string $format html|pdf
 * @var array<string, mixed> $chars Характеристики из part_char_values (без секретов)
 * @var bool $isHost
 * @var list<array{type_label: string, icon_class: string, id: ?int, label: string, inventory_number: string}> $linkedComponentRows
 * @var app\models\entities\EquipHistory[] $history
 * @var app\models\entities\Tasks[] $relatedTasks
 * @var string $assetCode
 * @var string $barcodeValue
 * @var string $barcodeMarkup
 * @var string $accountingCategoryCode
 * @var string $accountingCategoryLabel
 * @var bool $canAccessArm
 * @var string $generatedAt
 * @var string $generatedBy
 */

use app\components\EquipmentCharCatalog;
use app\components\EquipmentSecretService;
use app\models\entities\Equipment;
use yii\helpers\Html;
use yii\helpers\Url;

$isPdf = ($format ?? 'html') === 'pdf';
$equipmentTypeName = $model->resolveEquipmentTypeName() ?: '—';
$displayTitle = trim((string) ($model->name ?: ''));
if ($displayTitle === '') {
    $displayTitle = trim((string) ($model->inventory_number ?: ('Техника #' . (int) $model->id)));
}

$status = $model->equipmentStatus;
$statusName = $status ? (string) $status->status_name : '—';
$statusCode = $status ? (string) $status->status_code : '';

$formatDate = static function (?string $date): string {
    if ($date === null || trim($date) === '') {
        return '—';
    }
    try {
        return (new \DateTimeImmutable(trim($date)))->format('d.m.Y');
    } catch (\Throwable $e) {
        return trim($date);
    }
};

$formatDateTime = static function (?string $date): string {
    if ($date === null || trim($date) === '') {
        return '—';
    }
    try {
        return (new \DateTimeImmutable(trim($date)))->format('d.m.Y H:i');
    } catch (\Throwable $e) {
        return trim($date);
    }
};

$warrantySummary = '—';
$warrantyNote = '';
if ($model->warranty_years !== null && $model->warranty_years !== '') {
    $years = (float) $model->warranty_years;
    $yearsLabel = $years == 1 ? '1 год' : (($years >= 2 && $years <= 4) ? $years . ' года' : $years . ' лет');
    $until = $model->getWarrantyUntilDisplay();
    $warrantySummary = $yearsLabel . ($until !== '' ? ', до ' . $until : '');
} elseif ($model->getWarrantyUntilDisplay() !== '') {
    $warrantySummary = 'до ' . $model->getWarrantyUntilDisplay();
}

$warrantyRaw = trim((string) ($model->warranty_until ?? ''));
if ($warrantyRaw !== '') {
    try {
        $todayDt = new \DateTimeImmutable('today');
        $wDt = new \DateTimeImmutable($warrantyRaw);
        $diff = $todayDt->diff($wDt);
        $daysDelta = $diff->invert ? -((int) $diff->days) : (int) $diff->days;
        if ($daysDelta < 0) {
            $warrantyNote = 'истекла';
        } elseif ($daysDelta <= 60) {
            $warrantyNote = 'осталось ' . $daysDelta . ' дн.';
        }
    } catch (\Throwable $e) {
        $warrantyNote = '';
    }
}

$isOrgTech = EquipmentCharCatalog::isPrinterOrMfuType($equipmentTypeName);
$isMiscEquipment = EquipmentCharCatalog::isMiscType($equipmentTypeName);
$isMonitorEquipment = str_contains(mb_strtolower(trim($equipmentTypeName), 'UTF-8'), 'монитор');
$isHost = !empty($isHost);

$charLabels = array_merge([
    'cpu' => 'Процессор',
    'ram' => 'Оперативная память',
    'disk' => 'Накопители',
    'monitor' => 'Монитор',
    'screen_diagonal' => 'Диагональ экрана',
    'monitor_inv' => '№ монитора',
    'hostname' => 'Имя компьютера',
    'ip' => 'IP-адрес',
    'os' => 'Операционная система',
    'ups_battery' => 'Модель аккумулятора',
    'ups_battery_replaced_at' => 'Дата замены аккумулятора',
    'ups_battery_service_life' => 'Срок службы аккумулятора',
], array_merge(
    EquipmentCharCatalog::getPrinterMfuCharDisplayLabels(),
    EquipmentCharCatalog::getScannerCharDisplayLabels(),
    EquipmentCharCatalog::getServerCharDisplayLabels(),
    EquipmentCharCatalog::getMiscCharDisplayLabels()
));

// Явно исключаем любые секреты/пароли из печатного паспорта
unset($charLabels[EquipmentSecretService::KEY_PRINTER_PASSWORD]);

$visibleSpecs = [];
foreach ($charLabels as $key => $label) {
    $keyLower = strtolower((string) $key);
    if ($key === EquipmentSecretService::KEY_PRINTER_PASSWORD
        || str_contains($keyLower, 'password')
        || str_contains($keyLower, 'secret')
    ) {
        continue;
    }
    if ($isMiscEquipment && $key === 'misc_description') {
        continue;
    }
    if ($key === 'monitor_inv' && $isMonitorEquipment) {
        continue;
    }
    if ($isHost && in_array($key, ['monitor', 'monitor_inv'], true)) {
        continue;
    }
    if (!empty($chars[$key])) {
        $displayValue = (string) $chars[$key];
        if ($key === 'ups_battery_replaced_at') {
            $displayValue = EquipmentCharCatalog::formatPartCharDateDisplay($displayValue);
        } elseif ($key === 'ups_battery_service_life') {
            $displayValue = EquipmentCharCatalog::formatUpsBatteryServiceLifeDisplay($displayValue);
        }
        $visibleSpecs[] = ['label' => (string) $label, 'value' => $displayValue];
    }
}

$cartridgeStatus = $isOrgTech ? EquipmentCharCatalog::formatCartridgeProcurementStatus($model->description) : '';
if ($isOrgTech && $cartridgeStatus !== '') {
    $visibleSpecs[] = ['label' => 'Закупка картриджей', 'value' => $cartridgeStatus];
}

if ($isMiscEquipment) {
    $noteText = EquipmentCharCatalog::normalizeEquipmentComment($chars['misc_description'] ?? '');
    if ($noteText === '') {
        $noteText = EquipmentCharCatalog::normalizeEquipmentComment($model->description);
    }
} elseif ($isOrgTech) {
    $noteText = EquipmentCharCatalog::formatPrinterComment($model->description);
} else {
    $noteText = EquipmentCharCatalog::normalizeEquipmentComment($model->description);
}

$eventTypeLabels = [
    'create' => 'Создание записи',
    'update' => 'Изменение данных',
    'move' => 'Перемещение',
    'assign' => 'Назначение МОЛ',
    'unassign' => 'Снятие МОЛ',
    'status_change' => 'Смена статуса',
    'maintenance' => 'Обслуживание',
    'writeoff' => 'Списание',
    'archive' => 'Архивация',
    'restore' => 'Восстановление',
];

$responsibleName = $model->responsibleUser ? $model->responsibleUser->getDisplayName() : 'Не назначен';
$locationName = $model->location ? $model->location->name : 'Не указано';
$isMc04 = ($accountingCategoryCode ?? '') === Equipment::ACCOUNTING_CATEGORY_MC04;
$pdfUrl = Url::to(['/arm/passport', 'id' => (int) $model->id, 'format' => 'pdf']);
$labelUrl = Url::to(['/inventory/print-labels', 'ids' => (int) $model->id, 'layout' => '3x8', 'format' => 'html']);
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <title>Паспорт ТС — <?= Html::encode($displayTitle) ?> (<?= Html::encode($barcodeValue) ?>)</title>
    <style>
        @page {
            size: A4 portrait;
            margin: 12mm 13mm 12mm 13mm;
        }
        * {
            box-sizing: border-box;
        }
        html, body {
            margin: 0;
            padding: 0;
            background: <?= $isPdf ? '#ffffff' : '#e2e8f0' ?>;
            font-family: "DejaVu Sans", Arial, sans-serif;
            font-size: 9pt;
            line-height: 1.38;
            color: #0f172a;
        }
        .no-print {
            position: sticky;
            top: 0;
            z-index: 100;
            background: #0f172a;
            color: #f8fafc;
            padding: 10px 18px;
            border-bottom: 1px solid #1e293b;
            font-size: 13px;
        }
        .no-print-table {
            width: 100%;
            border-collapse: collapse;
        }
        .no-print-table td {
            vertical-align: middle;
        }
        .no-print-actions {
            text-align: right;
            white-space: nowrap;
        }
        .toolbar-btn {
            display: inline-block;
            text-decoration: none;
            padding: 6px 13px;
            border-radius: 5px;
            font-size: 12.5px;
            font-weight: 600;
            cursor: pointer;
            border: 1px solid transparent;
            margin-left: 6px;
            font-family: "DejaVu Sans", Arial, sans-serif;
        }
        .toolbar-btn--primary {
            background: #2563eb;
            color: #ffffff;
        }
        .toolbar-btn--secondary {
            background: #1e293b;
            color: #f8fafc;
            border-color: #475569;
        }
        .sheet {
            width: <?= $isPdf ? '100%' : '210mm' ?>;
            min-height: <?= $isPdf ? 'auto' : '297mm' ?>;
            margin: <?= $isPdf ? '0' : '14px auto' ?>;
            padding: <?= $isPdf ? '0' : '12mm 13mm' ?>;
            background: #ffffff;
            <?= $isPdf ? '' : 'box-shadow: 0 3px 16px rgba(15, 23, 42, 0.16);' ?>
        }
        .doc-header {
            width: 100%;
            border-collapse: collapse;
            border-bottom: 1.5pt solid #1e3a5f;
            padding-bottom: 6px;
            margin-bottom: 10px;
        }
        .doc-header td {
            vertical-align: top;
            padding-bottom: 8px;
        }
        .doc-org {
            font-size: 8.5pt;
            font-weight: 700;
            letter-spacing: 0.4px;
            text-transform: uppercase;
            color: #334155;
            margin-bottom: 3px;
        }
        .doc-title {
            font-size: 14pt;
            font-weight: 700;
            color: #0f172a;
            margin: 0 0 4px 0;
            letter-spacing: 0.2px;
        }
        .doc-subtitle {
            font-size: 8pt;
            color: #475569;
        }
        .barcode-cell {
            width: 58mm;
            text-align: right;
        }
        .barcode-box {
            display: inline-block;
            width: 56mm;
            border: 0.6pt solid #cbd5e1;
            border-radius: 3px;
            padding: 4px 6px 5px;
            text-align: center;
            background: #ffffff;
        }
        .barcode-svg {
            width: 100%;
            line-height: 0;
            margin-bottom: 3px;
        }
        .barcode-code {
            font-family: "DejaVu Sans Mono", "Courier New", monospace;
            font-size: 9pt;
            font-weight: 700;
            color: #000000;
            letter-spacing: 0.5px;
        }
        .badge {
            display: inline-block;
            padding: 1.5px 6px;
            border-radius: 3px;
            font-size: 7.5pt;
            font-weight: 700;
            border: 0.6pt solid #0f172a;
        }
        .badge--os {
            background: #f1f5f9;
            color: #0f172a;
            border-color: #64748b;
        }
        .badge--mc04 {
            background: #0f172a;
            color: #ffffff;
            border-color: #0f172a;
        }
        .badge--status-in_use {
            background: #dcfce7;
            color: #166534;
            border-color: #86efac;
        }
        .badge--status-in_stock {
            background: #f1f5f9;
            color: #334155;
            border-color: #cbd5e1;
        }
        .badge--status-in_repair {
            background: #fef3c7;
            color: #92400e;
            border-color: #fcd34d;
        }
        .badge--status-faulty,
        .badge--status-writeoff {
            background: #fee2e2;
            color: #991b1b;
            border-color: #fca5a5;
        }
        .section {
            margin-bottom: 10px;
            page-break-inside: avoid;
        }
        .section--breakable {
            margin-bottom: 10px;
        }
        .section-title {
            font-size: 9.5pt;
            font-weight: 700;
            color: #1e3a5f;
            text-transform: uppercase;
            letter-spacing: 0.3px;
            background: #f1f5f9;
            border-left: 3pt solid #1e3a5f;
            padding: 3.5px 8px;
            margin: 0 0 6px 0;
        }
        .kv-table {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
        }
        .kv-table th,
        .kv-table td {
            border: 0.5pt solid #cbd5e1;
            padding: 4px 6px;
            vertical-align: top;
            word-wrap: break-word;
        }
        .kv-table th {
            width: 22%;
            background: #f8fafc;
            color: #475569;
            font-weight: 700;
            text-align: left;
            font-size: 8.2pt;
        }
        .kv-table td {
            width: 28%;
            color: #0f172a;
            font-size: 8.6pt;
        }
        .mono {
            font-family: "DejaVu Sans Mono", "Courier New", monospace;
            font-weight: 600;
        }
        .data-table {
            width: 100%;
            border-collapse: collapse;
        }
        .data-table th,
        .data-table td {
            border: 0.5pt solid #cbd5e1;
            padding: 3.5px 6px;
            vertical-align: top;
            text-align: left;
            font-size: 8.2pt;
        }
        .data-table th {
            background: #1e3a5f;
            color: #ffffff;
            font-weight: 700;
            font-size: 8pt;
        }
        .data-table tr:nth-child(even) td {
            background: #f8fafc;
        }
        .note-box {
            border: 0.5pt solid #cbd5e1;
            background: #f8fafc;
            padding: 6px 8px;
            font-size: 8.5pt;
            white-space: pre-wrap;
        }
        .empty-note {
            color: #64748b;
            font-style: italic;
            font-size: 8.3pt;
            margin: 2px 0 4px;
        }
        .warn-text {
            color: #b91c1c;
            font-weight: 700;
            font-size: 8pt;
        }
        .signatures {
            margin-top: 14px;
            padding-top: 8px;
            border-top: 1pt solid #94a3b8;
            page-break-inside: avoid;
        }
        .sig-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 6px;
        }
        .sig-table td {
            width: 50%;
            vertical-align: bottom;
            padding: 6px 10px 4px 0;
            font-size: 8.3pt;
        }
        .sig-line {
            border-bottom: 0.6pt solid #334155;
            height: 18px;
            margin: 4px 16px 2px 0;
        }
        .sig-caption {
            font-size: 7.3pt;
            color: #64748b;
        }
        .doc-footer {
            margin-top: 10px;
            padding-top: 5px;
            border-top: 0.5pt dashed #cbd5e1;
            font-size: 7.5pt;
            color: #64748b;
        }
        .doc-footer-table {
            width: 100%;
            border-collapse: collapse;
        }
        @media print {
            html, body {
                background: #ffffff;
            }
            .no-print {
                display: none !important;
            }
            .sheet {
                width: 100%;
                min-height: auto;
                margin: 0;
                padding: 0;
                box-shadow: none;
            }
        }
    </style>
</head>
<body>
<?php if (!$isPdf): ?>
    <div class="no-print" role="region" aria-label="Панель печати паспорта">
        <table class="no-print-table">
            <tr>
                <td>
                    <strong>Паспорт технического средства</strong>
                    &nbsp;·&nbsp; <?= Html::encode($displayTitle) ?>
                    &nbsp;(<?= Html::encode($barcodeValue) ?>)
                </td>
                <td class="no-print-actions">
                    <button type="button" class="toolbar-btn toolbar-btn--primary" onclick="window.print()">Печать</button>
                    <a href="<?= Html::encode($pdfUrl) ?>" class="toolbar-btn toolbar-btn--secondary">Скачать PDF</a>
                    <?php if (!empty($canAccessArm)): ?>
                        <a href="<?= Html::encode($labelUrl) ?>" target="_blank" rel="noopener" class="toolbar-btn toolbar-btn--secondary">Наклейка А4</a>
                    <?php endif; ?>
                </td>
            </tr>
        </table>
    </div>
<?php endif; ?>

<div class="sheet">
    <table class="doc-header">
        <tr>
            <td>
                <div class="doc-org">ФГУП «ВНИИ «Центр»</div>
                <h1 class="doc-title">ПАСПОРТ ТЕХНИЧЕСКОГО СРЕДСТВА</h1>
                <div class="doc-subtitle">
                    Учётный ID: №<?= (int) $model->id ?>
                    &nbsp;|&nbsp; Категория учёта:
                    <span class="badge <?= $isMc04 ? 'badge--mc04' : 'badge--os' ?>"><?= Html::encode($accountingCategoryLabel) ?></span>
                    <?php if ($model->is_archived): ?>
                        &nbsp;|&nbsp; <span class="warn-text">АРХИВНАЯ ЗАПИСЬ</span>
                    <?php endif; ?>
                </div>
            </td>
            <td class="barcode-cell">
                <div class="barcode-box">
                    <div class="barcode-svg"><?= $barcodeMarkup ?></div>
                    <div class="barcode-code"><?= Html::encode($barcodeValue) ?></div>
                </div>
            </td>
        </tr>
    </table>

    <div class="section">
        <h2 class="section-title">1. Основные идентификационные сведения</h2>
        <table class="kv-table">
            <tr>
                <th>Наименование</th>
                <td colspan="3"><strong><?= Html::encode($displayTitle) ?></strong></td>
            </tr>
            <tr>
                <th>Тип ТС</th>
                <td><?= Html::encode($equipmentTypeName) ?></td>
                <th>Статус</th>
                <td>
                    <?php $statusCls = $statusCode !== '' ? 'badge--status-' . preg_replace('/[^a-z0-9_]/i', '', $statusCode) : 'badge--status-in_stock'; ?>
                    <span class="badge <?= Html::encode($statusCls) ?>"><?= Html::encode($statusName) ?></span>
                </td>
            </tr>
            <tr>
                <th>Код актива</th>
                <td class="mono"><?= Html::encode($assetCode !== '' ? $assetCode : $barcodeValue) ?></td>
                <th>Категория учёта</th>
                <td><?= Html::encode($accountingCategoryLabel) ?></td>
            </tr>
            <tr>
                <th>Инвентарный №</th>
                <td class="mono"><?= Html::encode(trim((string) ($model->inventory_number ?? '')) ?: '—') ?></td>
                <th>Серийный №</th>
                <td class="mono"><?= Html::encode(trim((string) ($model->serial_number ?? '')) ?: '—') ?></td>
            </tr>
        </table>
    </div>

    <div class="section">
        <h2 class="section-title">2. Закрепление, поставка и гарантия</h2>
        <table class="kv-table">
            <tr>
                <th>МОЛ (ответственный)</th>
                <td><?= Html::encode($responsibleName) ?></td>
                <th>Помещение / кабинет</th>
                <td><?= Html::encode($locationName) ?></td>
            </tr>
            <tr>
                <th>Поставщик</th>
                <td><?= Html::encode(trim((string) ($model->supplier ?? '')) ?: '—') ?></td>
                <th>Дата закупки</th>
                <td><?= Html::encode($formatDate($model->purchase_date)) ?></td>
            </tr>
            <tr>
                <th>Ввод в эксплуатацию</th>
                <td><?= Html::encode($formatDate($model->commissioning_date)) ?></td>
                <th>Гарантия</th>
                <td>
                    <?= Html::encode($warrantySummary) ?>
                    <?php if ($warrantyNote !== ''): ?>
                        <span class="warn-text">(<?= Html::encode($warrantyNote) ?>)</span>
                    <?php endif; ?>
                </td>
            </tr>
        </table>
    </div>

    <div class="section">
        <h2 class="section-title">3. Технические характеристики</h2>
        <?php if ($visibleSpecs !== []): ?>
            <table class="data-table">
                <thead>
                    <tr>
                        <th style="width: 34%;">Параметр</th>
                        <th style="width: 66%;">Значение</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($visibleSpecs as $spec): ?>
                        <tr>
                            <td><strong><?= Html::encode($spec['label']) ?></strong></td>
                            <td><?= nl2br(Html::encode($spec['value'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php else: ?>
            <p class="empty-note">Технические характеристики не заполнены.</p>
        <?php endif; ?>

        <?php if ($noteText !== ''): ?>
            <div style="margin-top: 6px;">
                <div style="font-size: 8pt; font-weight: 700; color: #475569; margin-bottom: 2px;">Примечание:</div>
                <div class="note-box"><?= nl2br(Html::encode($noteText)) ?></div>
            </div>
        <?php endif; ?>
    </div>

    <?php if (!empty($linkedComponentRows)): ?>
    <div class="section">
        <h2 class="section-title">4. Привязанные компоненты комплекта</h2>
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 24%;">Тип компонента</th>
                    <th style="width: 50%;">Наименование / модель</th>
                    <th style="width: 26%;">Инв. №</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($linkedComponentRows as $row): ?>
                    <tr>
                        <td><?= Html::encode((string) ($row['type_label'] ?? '—')) ?></td>
                        <td><?= Html::encode((string) ($row['label'] ?? '—')) ?></td>
                        <td class="mono"><?= Html::encode(trim((string) ($row['inventory_number'] ?? '')) ?: '—') ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>

    <div class="section--breakable">
        <h2 class="section-title"><?= !empty($linkedComponentRows) ? '5.' : '4.' ?> История перемещений и изменений (последние <?= count($history) ?>)</h2>
        <?php if (!empty($history)): ?>
            <table class="data-table">
                <thead>
                    <tr>
                        <th style="width: 17%;">Дата и время</th>
                        <th style="width: 18%;">Событие</th>
                        <th style="width: 43%;">Описание изменения</th>
                        <th style="width: 22%;">Исполнитель</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($history as $h): ?>
                        <?php
                        $details = trim($h->getFormattedDetails());
                        $commentLabel = $h->getCommentLabel();
                        $actorName = $h->changedByUser
                            ? trim((string) ($h->changedByUser->full_name ?: $h->changedByUser->email ?: ''))
                            : '—';
                        $descParts = [];
                        if ($details !== '') {
                            $descParts[] = $details;
                        }
                        if ($commentLabel !== null && $commentLabel !== '') {
                            $descParts[] = '[' . $commentLabel . ']';
                        }
                        ?>
                        <tr>
                            <td><?= Html::encode($formatDateTime($h->changed_at)) ?></td>
                            <td><?= Html::encode($eventTypeLabels[$h->event_type] ?? (string) $h->event_type) ?></td>
                            <td><?= Html::encode($descParts !== [] ? implode(' ', $descParts) : '—') ?></td>
                            <td><?= Html::encode($actorName !== '' ? $actorName : '—') ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php else: ?>
            <p class="empty-note">Записи об изменениях отсутствуют.</p>
        <?php endif; ?>
    </div>

    <div class="section--breakable">
        <h2 class="section-title"><?= !empty($linkedComponentRows) ? '6.' : '5.' ?> Связанные заявки Help Desk (последние <?= count($relatedTasks) ?>)</h2>
        <?php if (!empty($relatedTasks)): ?>
            <table class="data-table">
                <thead>
                    <tr>
                        <th style="width: 11%;">№ заявки</th>
                        <th style="width: 55%;">Тема / описание</th>
                        <th style="width: 18%;">Статус</th>
                        <th style="width: 16%;">Дата</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($relatedTasks as $t): ?>
                        <?php
                        $taskSummary = trim((string) ($t->title ?? ''));
                        if ($taskSummary === '') {
                            $taskSummary = mb_substr(trim((string) ($t->description ?? '')), 0, 100, 'UTF-8');
                        }
                        ?>
                        <tr>
                            <td class="mono">№<?= (int) $t->id ?></td>
                            <td><?= Html::encode($taskSummary !== '' ? $taskSummary : '—') ?></td>
                            <td><?= Html::encode($t->status ? (string) $t->status->status_name : '—') ?></td>
                            <td><?= Html::encode($formatDate($t->created_at)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php else: ?>
            <p class="empty-note">Связанные заявки отсутствуют.</p>
        <?php endif; ?>
    </div>

    <div class="signatures">
        <table class="sig-table">
            <tr>
                <td>
                    <strong>Материально ответственное лицо (МОЛ):</strong>
                    <div class="sig-line"></div>
                    <div class="sig-caption">подпись / <?= Html::encode($responsibleName) ?></div>
                </td>
                <td>
                    <strong>Ответственный за учёт ТС (ИТ-служба):</strong>
                    <div class="sig-line"></div>
                    <div class="sig-caption">подпись / <?= Html::encode($generatedBy !== '' ? $generatedBy : '_____________________') ?></div>
                </td>
            </tr>
        </table>
        <div class="doc-footer">
            <table class="doc-footer-table">
                <tr>
                    <td>ИАС «Учёт технических средств» · ФГУП «ВНИИ «Центр»</td>
                    <td style="text-align: right;">Сформировано: <?= Html::encode($generatedAt) ?></td>
                </tr>
            </table>
        </div>
    </div>
</div>
</body>
</html>
