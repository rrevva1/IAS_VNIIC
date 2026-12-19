<?php
/**
 * Официальная печатная форма акта приёмки технических средств (HTML и PDF А4 portrait).
 *
 * @var yii\web\View $this
 * @var app\models\entities\EquipmentDelivery $model
 * @var app\models\entities\EquipmentDeliveryLine[] $lines
 * @var app\models\entities\EquipmentDeliveryUnit[] $units
 * @var string $format
 * @var bool $isPdf
 */

use yii\helpers\Html;
use yii\helpers\Url;

$isPdf = (bool) ($isPdf ?? ($format === 'pdf'));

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

$deliveryDateStr = $formatDate($model->delivery_date);
$generatedAtStr = date('d.m.Y H:i');
$linesCount = count($lines);
$unitsCount = count($units);
$totalQtyFromLines = 0;
foreach ($lines as $line) {
    $totalQtyFromLines += (int) $line->quantity;
}

$authorName = $model->createdByUser ? trim((string) $model->createdByUser->full_name) : '';
$pdfUrl = Url::to(['/delivery/print-act', 'id' => (int) $model->id, 'format' => 'pdf']);
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <title>Акт приёмки ТС № <?= (int) $model->id ?> от <?= Html::encode($deliveryDateStr) ?> — ФГУП «ВНИИ «Центр»</title>
    <style>
        @page {
            size: A4 portrait;
            margin: 14mm 12mm 14mm 18mm;
        }
        * {
            box-sizing: border-box;
        }
        html, body {
            margin: 0;
            padding: 0;
            font-family: "DejaVu Sans", Arial, Helvetica, sans-serif;
            font-size: 9.5pt;
            line-height: 1.38;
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
                : 'max-width: 210mm; min-height: 297mm; margin: 16px auto 28px auto; padding: 14mm 12mm 14mm 18mm; box-shadow: 0 4px 18px rgba(15, 23, 42, 0.16);'
            ?>
        }
        .doc-org {
            text-align: center;
            font-size: 10.5pt;
            font-weight: 700;
            letter-spacing: 0.3px;
            text-transform: uppercase;
            padding-bottom: 5px;
            border-bottom: 1.5px solid #111827;
            margin-bottom: 12px;
        }
        .doc-title {
            text-align: center;
            font-size: 12.5pt;
            font-weight: 700;
            margin: 0 0 4px 0;
            text-transform: uppercase;
        }
        .doc-subtitle {
            text-align: center;
            font-size: 9pt;
            color: #4b5563;
            margin: 0 0 14px 0;
        }
        .meta-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 14px;
            font-size: 8.8pt;
        }
        .meta-table td {
            border: 0.6pt solid #9ca3af;
            padding: 4px 7px;
            vertical-align: top;
        }
        .meta-label {
            width: 22%;
            background: #f3f4f6;
            font-weight: 700;
            color: #1f2937;
        }
        .meta-value {
            width: 28%;
            color: #111827;
        }
        .section-heading {
            font-size: 10pt;
            font-weight: 700;
            margin: 14px 0 6px 0;
            padding-bottom: 3px;
            border-bottom: 1px solid #374151;
            page-break-after: avoid;
        }
        .data-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 12px;
            font-size: 8.2pt;
        }
        .data-table thead {
            display: table-header-group;
        }
        .data-table tr {
            page-break-inside: avoid;
        }
        .data-table th,
        .data-table td {
            border: 0.6pt solid #6b7280;
            padding: 4px 5px;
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
        .data-table tfoot td {
            background: #f9fafb;
            font-weight: 700;
        }
        .text-center {
            text-align: center;
        }
        .text-right {
            text-align: right;
        }
        .mono {
            font-family: "DejaVu Sans Mono", "DejaVu Sans", monospace;
            font-size: 7.8pt;
        }
        .muted {
            color: #6b7280;
        }
        .signatures {
            margin-top: 22px;
            page-break-inside: avoid;
        }
        .sig-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 8.8pt;
        }
        .sig-table td {
            width: 50%;
            vertical-align: top;
            padding: 4px 10px 10px 0;
        }
        .sig-table td:last-child {
            padding: 4px 0 10px 10px;
        }
        .sig-role {
            font-weight: 700;
            margin-bottom: 2px;
        }
        .sig-role-sub {
            font-size: 8pt;
            color: #4b5563;
            margin-bottom: 18px;
        }
        .sig-line {
            border-bottom: 0.7pt solid #111827;
            height: 14px;
            margin-bottom: 3px;
        }
        .sig-hint {
            font-size: 7.5pt;
            color: #6b7280;
            text-align: center;
        }
        .sig-footer {
            margin-top: 14px;
            width: 100%;
            border-collapse: collapse;
            font-size: 8.8pt;
        }
        .sig-footer td {
            vertical-align: middle;
        }
        .doc-stamp {
            text-align: right;
            font-weight: 700;
            letter-spacing: 1px;
        }
        .doc-footnote {
            margin-top: 14px;
            padding-top: 6px;
            border-top: 0.5pt solid #d1d5db;
            font-size: 7.5pt;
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
    <div class="no-print" role="region" aria-label="Панель печати акта приёмки">
        <div class="no-print__meta">
            <strong>Акт приёмки ТС № <?= (int) $model->id ?></strong>
            <span class="no-print__pill">Позиций: <?= $linesCount ?></span>
            <span class="no-print__pill">Единиц: <?= $unitsCount ?></span>
            <span class="no-print__pill">Формат: A4 портрет</span>
        </div>
        <div class="no-print__actions">
            <button type="button" class="no-print__btn no-print__btn--primary" onclick="window.print()">Печать</button>
            <a href="<?= Html::encode($pdfUrl) ?>" class="no-print__btn no-print__btn--secondary">Скачать PDF</a>
        </div>
    </div>
<?php endif; ?>

<div class="doc-page">
    <div class="doc-org">ФГУП «ВНИИ «Центр»</div>
    <h1 class="doc-title">Акт приёмки технических средств № <?= (int) $model->id ?> от <?= Html::encode($deliveryDateStr) ?></h1>
    <p class="doc-subtitle">Информационно-аналитическая система учёта технических средств (ИАС УТС)</p>

    <table class="meta-table">
        <tr>
            <td class="meta-label">Наименование поставки</td>
            <td class="meta-value" colspan="3"><?= Html::encode((string) $model->name) ?></td>
        </tr>
        <tr>
            <td class="meta-label">Поставщик</td>
            <td class="meta-value"><?= Html::encode($model->supplier ? (string) $model->supplier : '—') ?></td>
            <td class="meta-label">Дата поставки</td>
            <td class="meta-value"><?= Html::encode($deliveryDateStr) ?></td>
        </tr>
        <tr>
            <td class="meta-label">Статус поставки</td>
            <td class="meta-value"><?= Html::encode($model->getStatusLabel()) ?></td>
            <td class="meta-label">Всего позиций / единиц</td>
            <td class="meta-value"><?= $linesCount ?> / <?= $unitsCount ?></td>
        </tr>
        <?php if ($authorName !== ''): ?>
            <tr>
                <td class="meta-label">Ответственный за оформление</td>
                <td class="meta-value"><?= Html::encode($authorName) ?></td>
                <td class="meta-label">Дата формирования акта</td>
                <td class="meta-value"><?= Html::encode($generatedAtStr) ?></td>
            </tr>
        <?php endif; ?>
        <?php if (trim((string) ($model->notes ?? '')) !== ''): ?>
            <tr>
                <td class="meta-label">Примечание</td>
                <td class="meta-value" colspan="3"><?= nl2br(Html::encode((string) $model->notes)) ?></td>
            </tr>
        <?php endif; ?>
    </table>

    <div class="section-heading">1. Сводка по позициям поставки</div>
    <table class="data-table">
        <thead>
            <tr>
                <th style="width: 6%;" class="text-center">№</th>
                <th style="width: 20%;">Тип ТС</th>
                <th style="width: 39%;">Наименование / модель</th>
                <th style="width: 23%;">Склад</th>
                <th style="width: 12%;" class="text-right">Количество</th>
            </tr>
        </thead>
        <tbody>
            <?php if ($lines === []): ?>
                <tr>
                    <td colspan="5" class="text-center muted">Строки поставки не добавлены.</td>
                </tr>
            <?php else: ?>
                <?php foreach ($lines as $idx => $line): ?>
                    <?php
                    $whName = $line->warehouseLocation
                        ? (string) $line->warehouseLocation->name
                        : ($model->warehouseLocation ? (string) $model->warehouseLocation->name : '—');
                    ?>
                    <tr>
                        <td class="text-center"><?= $idx + 1 ?></td>
                        <td><?= Html::encode((string) $line->equipment_type) ?></td>
                        <td><?= Html::encode((string) $line->name) ?></td>
                        <td><?= Html::encode($whName) ?></td>
                        <td class="text-right"><?= (int) $line->quantity ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
        <?php if ($lines !== []): ?>
            <tfoot>
                <tr>
                    <td colspan="4" class="text-right">Итого по позициям:</td>
                    <td class="text-right"><?= $totalQtyFromLines ?></td>
                </tr>
            </tfoot>
        <?php endif; ?>
    </table>

    <div class="section-heading">2. Поединичный перечень технических средств</div>
    <table class="data-table">
        <thead>
            <tr>
                <th style="width: 5%;" class="text-center">№</th>
                <th style="width: 13%;">Тип</th>
                <th style="width: 24%;">Наименование</th>
                <th style="width: 14%;">Код актива</th>
                <th style="width: 15%;">Инв. №</th>
                <th style="width: 15%;">Сер. №</th>
                <th style="width: 14%;">Склад</th>
            </tr>
        </thead>
        <tbody>
            <?php if ($units === []): ?>
                <tr>
                    <td colspan="7" class="text-center muted">Единицы технических средств отсутствуют.</td>
                </tr>
            <?php else: ?>
                <?php foreach ($units as $idx => $unit): ?>
                    <?php
                    $line = $unit->deliveryLine;
                    $eq = $unit->equipment;
                    $typeLabel = $line ? (string) $line->equipment_type : '—';
                    $nameLabel = $line ? (string) $line->name : ($eq ? (string) $eq->name : '—');
                    $assetCode = ($eq && isset($eq->asset_code) && trim((string) $eq->asset_code) !== '')
                        ? (string) $eq->asset_code
                        : '';
                    $invNumber = trim((string) ($unit->inventory_number ?? ''));
                    if ($invNumber === '' && $eq) {
                        $invNumber = trim((string) ($eq->inventory_number ?? ''));
                    }
                    $serialNumber = trim((string) ($unit->serial_number ?? ''));
                    if ($serialNumber === '' && $eq) {
                        $serialNumber = trim((string) ($eq->serial_number ?? ''));
                    }
                    $unitWarehouse = ($line && $line->warehouseLocation)
                        ? (string) $line->warehouseLocation->name
                        : ($model->warehouseLocation ? (string) $model->warehouseLocation->name : '—');
                    ?>
                    <tr>
                        <td class="text-center"><?= $idx + 1 ?></td>
                        <td><?= Html::encode($typeLabel) ?></td>
                        <td><?= Html::encode($nameLabel) ?></td>
                        <td class="mono"><?= $assetCode !== '' ? Html::encode($assetCode) : '<span class="muted">—</span>' ?></td>
                        <td class="mono"><?= $invNumber !== '' ? Html::encode($invNumber) : '<span class="muted">—</span>' ?></td>
                        <td class="mono"><?= $serialNumber !== '' ? Html::encode($serialNumber) : '<span class="muted">—</span>' ?></td>
                        <td><?= Html::encode($unitWarehouse) ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>

    <div class="signatures">
        <table class="sig-table">
            <tr>
                <td>
                    <div class="sig-role">Сдал</div>
                    <div class="sig-role-sub">(представитель поставщика)</div>
                    <div class="sig-line"></div>
                    <div class="sig-hint">подпись / расшифровка подписи</div>
                </td>
                <td>
                    <div class="sig-role">Принял</div>
                    <div class="sig-role-sub">(ответственный сотрудник ИТ / склада)</div>
                    <div class="sig-line"></div>
                    <div class="sig-hint">подпись / расшифровка подписи</div>
                </td>
            </tr>
        </table>

        <table class="sig-footer">
            <tr>
                <td style="width: 65%;">Дата приёмки: «____» ________________________ 20____ г.</td>
                <td style="width: 35%;" class="doc-stamp">М.П.</td>
            </tr>
        </table>
    </div>

    <div class="doc-footnote">
        Документ сформирован в ИАС УТС ФГУП «ВНИИ «Центр» <?= Html::encode($generatedAtStr) ?> · Поставка #<?= (int) $model->id ?>
    </div>
</div>
</body>
</html>
