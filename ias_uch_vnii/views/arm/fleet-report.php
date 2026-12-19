<?php
/**
 * Сводный отчёт по парку активных ТС (standalone A4 landscape HTML для печати и PDF через Dompdf).
 *
 * @var yii\web\View $this
 * @var array<string, mixed> $report
 * @var string $format html|pdf
 * @var string $generatedAt
 * @var string $generatedBy
 */

use yii\helpers\Html;
use yii\helpers\Url;

$isPdf = ($format ?? 'html') === 'pdf';
$kpis = $report['kpis'] ?? [];
$statusColumns = $report['statusColumns'] ?? [];
$statusTotals = $report['statusTotals'] ?? [];
$byType = $report['byType'] ?? [];
$byLocation = $report['byLocation'] ?? [];
$riskItems = $report['riskItems'] ?? [];
$risksTruncated = !empty($report['risksTruncated']);
$byCategory = $report['byCategory'] ?? [];
$categoryByType = $report['categoryByType'] ?? [];
$asOfDate = (string) ($report['asOfDate'] ?? date('d.m.Y'));

$pdfUrl = Url::to(['/arm/export-fleet-summary', 'format' => 'pdf']);
$xlsxUrl = Url::to(['/arm/export-fleet-summary', 'format' => 'xlsx']);

$fmtInt = static fn($v): string => number_format((int) $v, 0, ',', ' ');
$fmtPct = static fn($v): string => number_format((float) $v, 1, ',', ' ') . '%';
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <title>Сводный отчёт по парку ТС — ФГУП «ВНИИ «Центр»</title>
    <style>
        @page {
            size: A4 landscape;
            margin: 10mm 11mm;
        }
        * {
            box-sizing: border-box;
        }
        html, body {
            margin: 0;
            padding: 0;
            background: <?= $isPdf ? '#ffffff' : '#e2e8f0' ?>;
            font-family: "DejaVu Sans", Arial, sans-serif;
            font-size: 8.4pt;
            line-height: 1.35;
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
        .report-container {
            width: <?= $isPdf ? '100%' : '297mm' ?>;
            margin: <?= $isPdf ? '0' : '14px auto' ?>;
            padding: <?= $isPdf ? '0' : '10mm 11mm' ?>;
            background: #ffffff;
            <?= $isPdf ? '' : 'box-shadow: 0 3px 16px rgba(15, 23, 42, 0.16);' ?>
        }
        .report-header {
            width: 100%;
            border-collapse: collapse;
            border-bottom: 1.5pt solid #1e3a5f;
            margin-bottom: 10px;
        }
        .report-header td {
            padding-bottom: 6px;
            vertical-align: bottom;
        }
        .report-org {
            font-size: 8pt;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            color: #334155;
        }
        .report-title {
            font-size: 13.5pt;
            font-weight: 700;
            margin: 2px 0 0 0;
            color: #0f172a;
        }
        .report-meta {
            text-align: right;
            font-size: 7.8pt;
            color: #475569;
        }
        .kpi-table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 5px 5px;
            margin: 0 -5px 8px -5px;
        }
        .kpi-card {
            border: 0.6pt solid #cbd5e1;
            border-radius: 4px;
            background: #f8fafc;
            padding: 6px 8px;
            text-align: left;
            vertical-align: top;
        }
        .kpi-card--primary {
            background: #eff6ff;
            border-color: #93c5fd;
        }
        .kpi-card--ok {
            background: #f0fdf4;
            border-color: #86efac;
        }
        .kpi-card--warn {
            background: #fffbeb;
            border-color: #fcd34d;
        }
        .kpi-card--danger {
            background: #fef2f2;
            border-color: #fca5a5;
        }
        .kpi-label {
            font-size: 7.2pt;
            color: #475569;
            text-transform: uppercase;
            letter-spacing: 0.2px;
        }
        .kpi-value {
            font-size: 13pt;
            font-weight: 700;
            color: #0f172a;
            margin-top: 2px;
        }
        .section {
            margin-bottom: 12px;
        }
        .section-break {
            page-break-before: always;
        }
        .section-title {
            font-size: 9.5pt;
            font-weight: 700;
            color: #1e3a5f;
            text-transform: uppercase;
            letter-spacing: 0.3px;
            background: #f1f5f9;
            border-left: 3pt solid #1e3a5f;
            padding: 4px 8px;
            margin: 0 0 6px 0;
        }
        .data-table {
            width: 100%;
            border-collapse: collapse;
        }
        .data-table th,
        .data-table td {
            border: 0.5pt solid #cbd5e1;
            padding: 3.5px 5px;
            vertical-align: top;
            font-size: 7.8pt;
        }
        .data-table th {
            background: #1e3a5f;
            color: #ffffff;
            font-weight: 700;
            text-align: left;
        }
        .data-table th.num,
        .data-table td.num {
            text-align: right;
            white-space: nowrap;
        }
        .data-table tbody tr:nth-child(even) td {
            background: #f8fafc;
        }
        .data-table tr.row-total td {
            background: #e2e8f0 !important;
            font-weight: 700;
            border-top: 1pt solid #475569;
        }
        .data-table tr.row-expired td {
            background: #fee2e2 !important;
        }
        .data-table tr.row-expiring td {
            background: #fef3c7 !important;
        }
        .mono {
            font-family: "DejaVu Sans Mono", "Courier New", monospace;
        }
        .empty-note {
            color: #64748b;
            font-style: italic;
            font-size: 8pt;
        }
        .cap-notice {
            background: #fffbeb;
            border: 0.5pt solid #f59e0b;
            color: #92400e;
            padding: 4px 8px;
            font-size: 7.8pt;
            margin-bottom: 6px;
        }
        .report-footer {
            margin-top: 12px;
            padding-top: 6px;
            border-top: 0.5pt dashed #cbd5e1;
            font-size: 7.5pt;
            color: #64748b;
        }
        .report-footer-table {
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
            .report-container {
                width: 100%;
                margin: 0;
                padding: 0;
                box-shadow: none;
            }
        }
    </style>
</head>
<body>
<?php if (!$isPdf): ?>
    <div class="no-print" role="region" aria-label="Панель управления отчётом">
        <table class="no-print-table">
            <tr>
                <td>
                    <strong>Сводный отчёт по парку ТС</strong>
                    &nbsp;·&nbsp; Активных единиц: <?= Html::encode($fmtInt($kpis['total'] ?? 0)) ?>
                    &nbsp;·&nbsp; на <?= Html::encode($asOfDate) ?>
                </td>
                <td class="no-print-actions">
                    <button type="button" class="toolbar-btn toolbar-btn--primary" onclick="window.print()">Печать</button>
                    <a href="<?= Html::encode($pdfUrl) ?>" class="toolbar-btn toolbar-btn--secondary">Скачать PDF</a>
                    <a href="<?= Html::encode($xlsxUrl) ?>" class="toolbar-btn toolbar-btn--secondary">Скачать Excel (.xlsx)</a>
                </td>
            </tr>
        </table>
    </div>
<?php endif; ?>

<div class="report-container">
    <table class="report-header">
        <tr>
            <td>
                <div class="report-org">ФГУП «ВНИИ «Центр» · ИАС «Учёт технических средств»</div>
                <h1 class="report-title">СВОДНЫЙ ОТЧЁТ ПО ПАРКУ ТЕХНИЧЕСКИХ СРЕДСТВ</h1>
            </td>
            <td class="report-meta">
                <div>По состоянию на: <strong><?= Html::encode($asOfDate) ?></strong></div>
                <div>Сформировано: <?= Html::encode($generatedAt) ?><?= $generatedBy !== '' ? ' · ' . Html::encode($generatedBy) : '' ?></div>
                <div>Охват: активные (неархивные, неудалённые) ТС</div>
            </td>
        </tr>
    </table>

    <!-- Ключевые показатели (KPI) -->
    <table class="kpi-table">
        <tr>
            <td class="kpi-card kpi-card--primary" style="width: 16.6%;">
                <div class="kpi-label">Всего активных ТС</div>
                <div class="kpi-value"><?= Html::encode($fmtInt($kpis['total'] ?? 0)) ?></div>
            </td>
            <td class="kpi-card kpi-card--ok" style="width: 16.6%;">
                <div class="kpi-label">В эксплуатации</div>
                <div class="kpi-value"><?= Html::encode($fmtInt($kpis['in_use'] ?? 0)) ?></div>
            </td>
            <td class="kpi-card" style="width: 16.6%;">
                <div class="kpi-label">На складе</div>
                <div class="kpi-value"><?= Html::encode($fmtInt($kpis['in_stock'] ?? 0)) ?></div>
            </td>
            <td class="kpi-card kpi-card--warn" style="width: 16.6%;">
                <div class="kpi-label">В ремонте</div>
                <div class="kpi-value"><?= Html::encode($fmtInt($kpis['in_repair'] ?? 0)) ?></div>
            </td>
            <td class="kpi-card kpi-card--danger" style="width: 16.6%;">
                <div class="kpi-label">Неисправно</div>
                <div class="kpi-value"><?= Html::encode($fmtInt($kpis['faulty'] ?? 0)) ?></div>
            </td>
            <td class="kpi-card" style="width: 17%;">
                <div class="kpi-label">Списано (акт.)</div>
                <div class="kpi-value"><?= Html::encode($fmtInt($kpis['writeoff'] ?? 0)) ?></div>
            </td>
        </tr>
    </table>
    <table class="kpi-table" style="margin-bottom: 12px;">
        <tr>
            <td class="kpi-card" style="width: 20%;">
                <div class="kpi-label">Основные средства (ОС)</div>
                <div class="kpi-value"><?= Html::encode($fmtInt($kpis['os_count'] ?? 0)) ?></div>
            </td>
            <td class="kpi-card" style="width: 20%;">
                <div class="kpi-label">Малоценные (МЦ.04)</div>
                <div class="kpi-value"><?= Html::encode($fmtInt($kpis['mc04_count'] ?? 0)) ?></div>
            </td>
            <td class="kpi-card kpi-card--warn" style="width: 20%;">
                <div class="kpi-label">Без МОЛ (вне склада)</div>
                <div class="kpi-value"><?= Html::encode($fmtInt($kpis['without_responsible'] ?? 0)) ?></div>
            </td>
            <td class="kpi-card kpi-card--warn" style="width: 20%;">
                <div class="kpi-label">Гарантия ≤ 60 дн.</div>
                <div class="kpi-value"><?= Html::encode($fmtInt($kpis['expiring_warranty'] ?? 0)) ?></div>
            </td>
            <td class="kpi-card kpi-card--danger" style="width: 20%;">
                <div class="kpi-label">Гарантия истекла</div>
                <div class="kpi-value"><?= Html::encode($fmtInt($kpis['expired_warranty'] ?? 0)) ?></div>
            </td>
        </tr>
    </table>

    <!-- Раздел 1: По типам и статусам -->
    <div class="section">
        <h2 class="section-title">1. Распределение парка по типам ТС и статусам</h2>
        <?php if (!empty($byType)): ?>
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Тип ТС</th>
                        <?php foreach ($statusColumns as $stName): ?>
                            <th class="num"><?= Html::encode($stName) ?></th>
                        <?php endforeach; ?>
                        <th class="num">Итого</th>
                        <th class="num">Доля</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($byType as $row): ?>
                        <tr>
                            <td><strong><?= Html::encode($row['type_name']) ?></strong></td>
                            <?php foreach (array_keys($statusColumns) as $stCode): ?>
                                <td class="num"><?= Html::encode($fmtInt($row['statuses'][$stCode] ?? 0)) ?></td>
                            <?php endforeach; ?>
                            <td class="num"><strong><?= Html::encode($fmtInt($row['total'])) ?></strong></td>
                            <td class="num"><?= Html::encode($fmtPct($row['pct'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <tr class="row-total">
                        <td>Итого</td>
                        <?php foreach (array_keys($statusColumns) as $stCode): ?>
                            <td class="num"><?= Html::encode($fmtInt($statusTotals[$stCode] ?? 0)) ?></td>
                        <?php endforeach; ?>
                        <td class="num"><?= Html::encode($fmtInt($kpis['total'] ?? 0)) ?></td>
                        <td class="num"><?= Html::encode(($kpis['total'] ?? 0) > 0 ? '100,0%' : '0,0%') ?></td>
                    </tr>
                </tbody>
            </table>
        <?php else: ?>
            <p class="empty-note">Активное оборудование не найдено.</p>
        <?php endif; ?>
    </div>

    <!-- Раздел 2: Учётные категории (ОС vs МЦ.04) -->
    <div class="section">
        <h2 class="section-title">2. Учётные категории (ОС и МЦ.04)</h2>
        <table class="data-table">
            <thead>
                <tr>
                    <th>Категория учёта</th>
                    <th>Префикс кода</th>
                    <th class="num">Всего</th>
                    <th class="num">Доля</th>
                    <th class="num">В эксплуатации</th>
                    <th class="num">На складе</th>
                    <th class="num">В ремонте</th>
                    <th class="num">Неисправно</th>
                    <th class="num">Списано</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($byCategory as $cRow): ?>
                    <tr>
                        <td><strong><?= Html::encode($cRow['label']) ?></strong></td>
                        <td class="mono"><?= Html::encode($cRow['prefix']) ?></td>
                        <td class="num"><strong><?= Html::encode($fmtInt($cRow['total'])) ?></strong></td>
                        <td class="num"><?= Html::encode($fmtPct($cRow['pct'])) ?></td>
                        <td class="num"><?= Html::encode($fmtInt($cRow['in_use'])) ?></td>
                        <td class="num"><?= Html::encode($fmtInt($cRow['in_stock'])) ?></td>
                        <td class="num"><?= Html::encode($fmtInt($cRow['in_repair'])) ?></td>
                        <td class="num"><?= Html::encode($fmtInt($cRow['faulty'])) ?></td>
                        <td class="num"><?= Html::encode($fmtInt($cRow['writeoff'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                <tr class="row-total">
                    <td>Итого</td>
                    <td>—</td>
                    <td class="num"><?= Html::encode($fmtInt($kpis['total'] ?? 0)) ?></td>
                    <td class="num"><?= Html::encode(($kpis['total'] ?? 0) > 0 ? '100,0%' : '0,0%') ?></td>
                    <td class="num"><?= Html::encode($fmtInt($kpis['in_use'] ?? 0)) ?></td>
                    <td class="num"><?= Html::encode($fmtInt($kpis['in_stock'] ?? 0)) ?></td>
                    <td class="num"><?= Html::encode($fmtInt($kpis['in_repair'] ?? 0)) ?></td>
                    <td class="num"><?= Html::encode($fmtInt($kpis['faulty'] ?? 0)) ?></td>
                    <td class="num"><?= Html::encode($fmtInt($kpis['writeoff'] ?? 0)) ?></td>
                </tr>
            </tbody>
        </table>

        <?php if (!empty($categoryByType)): ?>
            <div style="margin-top: 8px; font-size: 8.2pt; font-weight: 700; color: #334155; margin-bottom: 4px;">
                Соотношение ОС и МЦ.04 по типам ТС:
            </div>
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Тип ТС</th>
                        <th class="num">ОС (шт.)</th>
                        <th class="num">МЦ.04 (шт.)</th>
                        <th class="num">Всего (шт.)</th>
                        <th class="num">Доля МЦ.04</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($categoryByType as $ctRow): ?>
                        <tr>
                            <td><?= Html::encode($ctRow['type_name']) ?></td>
                            <td class="num"><?= Html::encode($fmtInt($ctRow['os_count'])) ?></td>
                            <td class="num"><?= Html::encode($fmtInt($ctRow['mc04_count'])) ?></td>
                            <td class="num"><strong><?= Html::encode($fmtInt($ctRow['total'])) ?></strong></td>
                            <td class="num"><?= Html::encode($fmtPct($ctRow['mc04_pct'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>

    <!-- Раздел 3: По помещениям / кабинетам -->
    <div class="section section-break">
        <h2 class="section-title">3. Распределение по помещениям и кабинетам (<?= count($byLocation) ?>)</h2>
        <?php if (!empty($byLocation)): ?>
            <?php
            $locTotals = ['total' => 0, 'in_use' => 0, 'in_stock' => 0, 'faulty_repair' => 0, 'writeoff' => 0];
            ?>
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Помещение / кабинет</th>
                        <th>Тип</th>
                        <th class="num">Всего</th>
                        <th class="num">В эксплуатации</th>
                        <th class="num">На складе</th>
                        <th class="num">Неисправно / ремонт</th>
                        <th class="num">Списано</th>
                        <th class="num">Доля</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($byLocation as $lRow): ?>
                        <?php
                        $locTotals['total'] += (int) $lRow['total'];
                        $locTotals['in_use'] += (int) $lRow['in_use'];
                        $locTotals['in_stock'] += (int) $lRow['in_stock'];
                        $locTotals['faulty_repair'] += (int) $lRow['faulty_repair'];
                        $locTotals['writeoff'] += (int) $lRow['writeoff'];
                        ?>
                        <tr>
                            <td><?= Html::encode($lRow['location_name']) ?></td>
                            <td><?= Html::encode($lRow['location_type']) ?></td>
                            <td class="num"><strong><?= Html::encode($fmtInt($lRow['total'])) ?></strong></td>
                            <td class="num"><?= Html::encode($fmtInt($lRow['in_use'])) ?></td>
                            <td class="num"><?= Html::encode($fmtInt($lRow['in_stock'])) ?></td>
                            <td class="num"><?= Html::encode($fmtInt($lRow['faulty_repair'])) ?></td>
                            <td class="num"><?= Html::encode($fmtInt($lRow['writeoff'])) ?></td>
                            <td class="num"><?= Html::encode($fmtPct($lRow['pct'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <tr class="row-total">
                        <td>Итого</td>
                        <td>—</td>
                        <td class="num"><?= Html::encode($fmtInt($locTotals['total'])) ?></td>
                        <td class="num"><?= Html::encode($fmtInt($locTotals['in_use'])) ?></td>
                        <td class="num"><?= Html::encode($fmtInt($locTotals['in_stock'])) ?></td>
                        <td class="num"><?= Html::encode($fmtInt($locTotals['faulty_repair'])) ?></td>
                        <td class="num"><?= Html::encode($fmtInt($locTotals['writeoff'])) ?></td>
                        <td class="num"><?= Html::encode($locTotals['total'] > 0 ? '100,0%' : '0,0%') ?></td>
                    </tr>
                </tbody>
            </table>
        <?php else: ?>
            <p class="empty-note">Данные по помещениям отсутствуют.</p>
        <?php endif; ?>
    </div>

    <!-- Раздел 4: Риски и контроль -->
    <div class="section section-break">
        <h2 class="section-title">4. Риски и контроль: гарантия и закрепление МОЛ (<?= count($riskItems) ?>)</h2>
        <?php if ($risksTruncated): ?>
            <div class="cap-notice">
                Показаны первые 2 000 записей (применено ограничение объёма отчёта).
            </div>
        <?php endif; ?>
        <?php if (!empty($riskItems)): ?>
            <table class="data-table">
                <thead>
                    <tr>
                        <th style="width: 4%;" class="num">№</th>
                        <th style="width: 10%;">Код актива</th>
                        <th style="width: 10%;">Инв. №</th>
                        <th style="width: 18%;">Наименование</th>
                        <th style="width: 9%;">Тип ТС</th>
                        <th style="width: 6%;">Кат.</th>
                        <th style="width: 9%;">Статус</th>
                        <th style="width: 10%;">Помещение</th>
                        <th style="width: 10%;">МОЛ</th>
                        <th style="width: 6%;">Гарантия</th>
                        <th style="width: 14%;">Причина контроля</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($riskItems as $idx => $item): ?>
                        <?php
                        $rowClass = '';
                        if ($item['severity'] === 'expired') {
                            $rowClass = 'row-expired';
                        } elseif ($item['severity'] === 'expiring') {
                            $rowClass = 'row-expiring';
                        }
                        ?>
                        <tr<?= $rowClass !== '' ? ' class="' . $rowClass . '"' : '' ?>>
                            <td class="num"><?= $idx + 1 ?></td>
                            <td class="mono"><?= Html::encode($item['asset_code'] !== '' ? $item['asset_code'] : '—') ?></td>
                            <td class="mono"><?= Html::encode($item['inventory_number'] !== '' ? $item['inventory_number'] : '—') ?></td>
                            <td><?= Html::encode($item['name']) ?></td>
                            <td><?= Html::encode($item['type_name']) ?></td>
                            <td><?= Html::encode($item['category_label']) ?></td>
                            <td><?= Html::encode($item['status_name']) ?></td>
                            <td><?= Html::encode($item['location_name']) ?></td>
                            <td><?= Html::encode($item['responsible_name']) ?></td>
                            <td><?= Html::encode($item['warranty_until']) ?></td>
                            <td><?= Html::encode($item['reason']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php else: ?>
            <p class="empty-note">Единиц техники с истёкшей/истекающей гарантией или без назначенного МОЛ не выявлено.</p>
        <?php endif; ?>
    </div>

    <div class="report-footer">
        <table class="report-footer-table">
            <tr>
                <td>ИАС «Учёт технических средств» · ФГУП «ВНИИ «Центр» · Сводный отчёт по парку ТС</td>
                <td style="text-align: right;">Сформировано: <?= Html::encode($generatedAt) ?></td>
            </tr>
        </table>
    </div>
</div>
</body>
</html>
