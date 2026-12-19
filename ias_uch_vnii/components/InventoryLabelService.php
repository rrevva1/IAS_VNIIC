<?php

namespace app\components;

use app\models\entities\Equipment;

/**
 * Офлайн-сервис генерации штрихкодов Code128B и листов самоклеящихся наклеек формата А4 (HTML и PDF).
 */
class InventoryLabelService
{
    public const MODE_ASSET_AND_INV = 'asset_and_inv';
    public const MODE_INV_ONLY = 'inv_only';

    private const CODE128_START_B = 104;
    private const CODE128_STOP = 106;
    private const QUIET_ZONE_MODULES = 10;

    /**
     * Таблица шаблонов Code 128 (ISO/IEC 15417), значения 0..106.
     *
     * @var string[]
     */
    private const CODE128_PATTERNS = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
        '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
        '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
        '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
        '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
        '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
        '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
        '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
        '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
        '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
    ];

    /**
     * Поддерживаемые сетки офисных самоклеящихся листов А4.
     *
     * @return array<string, array{label: string, cols: int, rows: int, w_mm: float, h_mm: float}>
     */
    public static function layouts(): array
    {
        return [
            '3x8' => [
                'label' => '3×8 (24 шт/лист, 70×37 мм)',
                'cols' => 3,
                'rows' => 8,
                'w_mm' => 70,
                'h_mm' => 37,
            ],
            '3x7' => [
                'label' => '3×7 (21 шт/лист, 70×42.3 мм)',
                'cols' => 3,
                'rows' => 7,
                'w_mm' => 70,
                'h_mm' => 42.3,
            ],
            '4x10' => [
                'label' => '4×10 (40 шт/лист, 52.5×29.7 мм)',
                'cols' => 4,
                'rows' => 10,
                'w_mm' => 52.5,
                'h_mm' => 29.7,
            ],
        ];
    }

    /**
     * Транслитерирует кириллицу и очищает строку до ASCII-совместимого набора Code128B (0x20..0x7E).
     */
    public static function normalizeBarcodeText(string $text): string
    {
        $text = trim($text);
        if ($text === '') {
            return 'N/A';
        }

        static $map = [
            'А' => 'A', 'Б' => 'B', 'В' => 'V', 'Г' => 'G', 'Д' => 'D', 'Е' => 'E', 'Ё' => 'E',
            'Ж' => 'ZH', 'З' => 'Z', 'И' => 'I', 'Й' => 'Y', 'К' => 'K', 'Л' => 'L', 'М' => 'M',
            'Н' => 'N', 'О' => 'O', 'П' => 'P', 'Р' => 'R', 'С' => 'S', 'Т' => 'T', 'У' => 'U',
            'Ф' => 'F', 'Х' => 'KH', 'Ц' => 'C', 'Ч' => 'CH', 'Ш' => 'SH', 'Щ' => 'SHCH',
            'Ъ' => '', 'Ы' => 'Y', 'Ь' => '', 'Э' => 'E', 'Ю' => 'YU', 'Я' => 'YA',
            'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'e',
            'ж' => 'zh', 'з' => 'z', 'и' => 'i', 'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm',
            'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u',
            'ф' => 'f', 'х' => 'kh', 'ц' => 'c', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'shch',
            'ъ' => '', 'ы' => 'y', 'ь' => '', 'э' => 'e', 'ю' => 'yu', 'я' => 'ya',
            '№' => 'N', '—' => '-', '–' => '-',
        ];

        $trans = strtr($text, $map);
        $clean = preg_replace('/[^\x20-\x7E]/', '', $trans);
        $clean = trim((string) $clean);

        return $clean !== '' ? $clean : 'N/A';
    }

    /**
     * Кодирует текст в список чёрных штрихов Code128B (позиция и ширина в модулях) + общую ширину в модулях.
     *
     * @return array{bars: array<int, array{x: int, w: int}>, totalModules: int, encodedText: string}
     */
    private static function encodeCode128B(string $text): array
    {
        $encoded = self::normalizeBarcodeText($text);
        $codes = [self::CODE128_START_B];
        $checksum = self::CODE128_START_B;

        $len = strlen($encoded);
        for ($i = 0; $i < $len; $i++) {
            $ord = ord($encoded[$i]);
            if ($ord < 32 || $ord > 126) {
                continue;
            }
            $val = $ord - 32;
            $codes[] = $val;
            $checksum += $val * ($i + 1);
        }

        $codes[] = $checksum % 103;
        $codes[] = self::CODE128_STOP;

        $bars = [];
        $x = self::QUIET_ZONE_MODULES;

        foreach ($codes as $codeVal) {
            $pattern = self::CODE128_PATTERNS[$codeVal];
            $pLen = strlen($pattern);
            for ($j = 0; $j < $pLen; $j++) {
                $width = (int) $pattern[$j];
                if ($j % 2 === 0) {
                    $bars[] = ['x' => $x, 'w' => $width];
                }
                $x += $width;
            }
        }

        $totalModules = $x + self::QUIET_ZONE_MODULES;

        return [
            'bars' => $bars,
            'totalModules' => $totalModules,
            'encodedText' => $encoded,
        ];
    }

    /**
     * Генерирует чистый офлайн SVG штрихкода Code128B (белый фон, чёрные штрихи, тихие зоны).
     */
    public static function renderCode128Svg(string $text, int $height = 36): string
    {
        $height = max(16, min(200, $height));
        $data = self::encodeCode128B($text);
        $totalModules = $data['totalModules'];
        $safeLabel = htmlspecialchars($data['encodedText'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $rects = '';
        foreach ($data['bars'] as $bar) {
            $rects .= '<rect x="' . $bar['x'] . '" y="0" width="' . $bar['w'] . '" height="' . $height . '" fill="#000000"/>';
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $totalModules . ' ' . $height . '"'
            . ' width="100%" height="' . $height . '" preserveAspectRatio="none" shape-rendering="crispEdges"'
            . ' role="img" aria-label="Code128 ' . $safeLabel . '">'
            . '<rect x="0" y="0" width="' . $totalModules . '" height="' . $height . '" fill="#ffffff"/>'
            . $rects
            . '</svg>';
    }

    /**
     * Генерирует векторные HTML-полосы штрихкода Code128B для гарантированно чёткого рендера в Dompdf.
     */
    public static function renderCode128HtmlBars(string $text, float $heightMm = 9.5): string
    {
        $heightMm = max(4.0, min(30.0, $heightMm));
        $data = self::encodeCode128B($text);
        $totalModules = $data['totalModules'];

        $barsHtml = '';
        foreach ($data['bars'] as $bar) {
            $leftPct = number_format(($bar['x'] / $totalModules) * 100, 4, '.', '');
            $widthPct = number_format(($bar['w'] / $totalModules) * 100, 4, '.', '');
            $barsHtml .= '<div style="position:absolute;top:0;bottom:0;left:' . $leftPct . '%;width:' . $widthPct . '%;background:#000000;"></div>';
        }

        $h = number_format($heightMm, 2, '.', '');

        return '<div style="position:relative;width:100%;height:' . $h . 'mm;background:#ffffff;overflow:hidden;">'
            . $barsHtml
            . '</div>';
    }

    /**
     * Генерирует готовую А4 HTML-разметку листов наклеек для браузерной печати или Dompdf.
     *
     * @param array<int, Equipment|array<string, mixed>> $equipments
     */
    public static function renderA4SheetHtml(
        array $equipments,
        string $layoutKey = '3x8',
        string $codeMode = self::MODE_ASSET_AND_INV,
        bool $forPdf = false
    ): string {
        $layouts = self::layouts();
        if (!isset($layouts[$layoutKey])) {
            $layoutKey = '3x8';
        }
        $layout = $layouts[$layoutKey];
        $codeMode = in_array($codeMode, [self::MODE_ASSET_AND_INV, self::MODE_INV_ONLY], true)
            ? $codeMode
            : self::MODE_ASSET_AND_INV;

        $cols = $layout['cols'];
        $rows = $layout['rows'];
        $perSheet = $cols * $rows;
        $cellW = (float) $layout['w_mm'];
        // В Dompdf оставляем микрозапас по высоте ячейки и убираем padding с <td> (переносим во внутренний div),
        // чтобы 8/7/10 строк гарантированно умещались строго на 1 лист А4 (297 мм) без пустой второй страницы.
        $cellH = $forPdf ? round((294.0 / $rows), 2) : (float) $layout['h_mm'];

        $isCompact = $layoutKey === '4x10';
        $barcodeSvgHeight = $isCompact ? 26 : 36;
        $barcodePdfHeightMm = $isCompact ? 7.2 : ($layoutKey === '3x7' ? 11.2 : 9.4);
        $nameMaxLen = $isCompact ? 26 : 40;

        $items = array_values($equipments);
        $sheets = $items === [] ? [[]] : array_chunk($items, $perSheet);
        $sheetCount = count($sheets);
        $totalCount = count($items);

        $cellWStr = number_format($cellW, 2, '.', '');
        $cellHStr = number_format($cellH, 2, '.', '');
        $padY = $isCompact ? '1.2mm' : '1.8mm';
        $padX = $isCompact ? '1.8mm' : '2.6mm';
        $orgFont = $isCompact ? '6pt' : '6.8pt';
        $badgeFont = $isCompact ? '5.5pt' : '6.2pt';
        $codeFont = $isCompact ? '7.5pt' : '9pt';
        $invFont = $isCompact ? '6pt' : '7pt';
        $nameFont = $isCompact ? '5.6pt' : '6.6pt';

        $css = <<<CSS
@page {
    size: A4 portrait;
    margin: 0;
}
* {
    box-sizing: border-box;
}
html, body {
    margin: 0;
    padding: 0;
    background: #f1f5f9;
    font-family: "DejaVu Sans", Arial, sans-serif;
    color: #0f172a;
}
.no-print {
    position: sticky;
    top: 0;
    z-index: 100;
    background: #0f172a;
    color: #f8fafc;
    padding: 10px 18px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    font-size: 13px;
    box-shadow: 0 2px 8px rgba(15, 23, 42, 0.25);
}
.no-print-meta {
    display: flex;
    align-items: center;
    gap: 14px;
    flex-wrap: wrap;
}
.no-print-btn {
    background: #2563eb;
    color: #ffffff;
    border: none;
    border-radius: 6px;
    padding: 7px 14px;
    font-size: 13px;
    font-weight: 600;
    cursor: pointer;
}
.no-print-btn:hover {
    background: #1d4ed8;
}
.a4-sheet {
    width: 210mm;
    background: #ffffff;
    margin: 12px auto;
    box-shadow: 0 2px 12px rgba(15, 23, 42, 0.12);
    page-break-after: always;
}
.a4-sheet-last {
    page-break-after: auto;
}
.labels-grid {
    width: 210mm;
    border-collapse: collapse;
    table-layout: fixed;
    margin: 0;
    padding: 0;
}
.label-cell {
    width: {$cellWStr}mm;
    height: {$cellHStr}mm;
    padding: 0;
    vertical-align: top;
    border: 0.15mm dashed #cbd5e1;
    overflow: hidden;
}
.label-inner {
    padding: {$padY} {$padX};
    overflow: hidden;
}
.label-header {
    width: 100%;
    border-collapse: collapse;
    margin-bottom: 1mm;
}
.label-header td {
    padding: 0;
    vertical-align: middle;
}
.label-org {
    font-size: {$orgFont};
    font-weight: 700;
    color: #1e293b;
    letter-spacing: 0.2px;
}
.label-badge-cell {
    text-align: right;
    width: 14mm;
}
.label-badge {
    display: inline-block;
    font-size: {$badgeFont};
    font-weight: 700;
    padding: 0.3mm 1.2mm;
    border-radius: 1mm;
    border: 0.25mm solid #0f172a;
    color: #0f172a;
    background: #ffffff;
}
.label-badge-mc04 {
    background: #0f172a;
    color: #ffffff;
}
.label-barcode {
    margin: 0.5mm 0 0.7mm 0;
    text-align: center;
    line-height: 0;
}
.label-code {
    font-size: {$codeFont};
    font-weight: 700;
    text-align: center;
    letter-spacing: 0.4px;
    color: #000000;
    line-height: 1.15;
    margin-bottom: 0.4mm;
}
.label-inv {
    font-size: {$invFont};
    text-align: center;
    color: #334155;
    line-height: 1.15;
    margin-bottom: 0.4mm;
    white-space: nowrap;
    overflow: hidden;
}
.label-name {
    font-size: {$nameFont};
    text-align: center;
    color: #1e293b;
    line-height: 1.15;
    overflow: hidden;
}
@media print {
    html, body {
        background: #ffffff;
    }
    .no-print {
        display: none !important;
    }
    .a4-sheet {
        margin: 0;
        box-shadow: none;
    }
    .label-cell {
        border: none;
    }
}
CSS;

        if ($forPdf) {
            $css .= "\nhtml, body { background: #ffffff; }\n.a4-sheet { margin: 0; box-shadow: none; }\n.label-cell { border: 0.1mm solid #e2e8f0; }\n";
        }

        $toolbarHtml = '';
        if (!$forPdf) {
            $safeLayoutLabel = self::esc($layout['label']);
            $toolbarHtml = '<div class="no-print">'
                . '<div class="no-print-meta">'
                . '<strong>Наклейки инвентаризации А4</strong>'
                . '<span>Сетка: ' . $safeLayoutLabel . '</span>'
                . '<span>Наклеек: ' . $totalCount . '</span>'
                . '<span>Листов А4: ' . $sheetCount . '</span>'
                . '</div>'
                . '<button type="button" class="no-print-btn" onclick="window.print()">Печать (Ctrl+P)</button>'
                . '</div>';
        }

        $sheetsHtml = '';
        foreach ($sheets as $sheetIdx => $sheetItems) {
            $isLast = ($sheetIdx === $sheetCount - 1);
            $sheetClass = $isLast ? 'a4-sheet a4-sheet-last' : 'a4-sheet';
            $sheetsHtml .= '<div class="' . $sheetClass . '"><table class="labels-grid">';

            for ($r = 0; $r < $rows; $r++) {
                $sheetsHtml .= '<tr>';
                for ($c = 0; $c < $cols; $c++) {
                    $idx = $r * $cols + $c;
                    if (!isset($sheetItems[$idx])) {
                        $sheetsHtml .= '<td class="label-cell"></td>';
                        continue;
                    }

                    $eq = self::extractEquipmentFields($sheetItems[$idx]);
                    $isMc04 = $eq['accounting_category'] === Equipment::ACCOUNTING_CATEGORY_MC04;
                    $badgeText = $isMc04 ? 'МЦ.04' : 'ОС';
                    $badgeClass = $isMc04 ? 'label-badge label-badge-mc04' : 'label-badge';

                    $barcodeValue = $eq['asset_code'];
                    $primaryCode = $eq['asset_code'];
                    $secondaryLine = '';

                    if ($codeMode === self::MODE_INV_ONLY) {
                        $barcodeValue = $eq['inventory_number'] !== '' ? $eq['inventory_number'] : $eq['asset_code'];
                        $primaryCode = $barcodeValue;
                    } else {
                        if ($eq['inventory_number'] !== '') {
                            $secondaryLine = 'Инв. № ' . $eq['inventory_number'];
                        }
                    }

                    $barcodeMarkup = $forPdf
                        ? self::renderCode128HtmlBars($barcodeValue, $barcodePdfHeightMm)
                        : self::renderCode128Svg($barcodeValue, $barcodeSvgHeight);

                    $shortName = self::truncate($eq['name'], $nameMaxLen);

                    $sheetsHtml .= '<td class="label-cell"><div class="label-inner">'
                        . '<table class="label-header"><tr>'
                        . '<td class="label-org">ВНИИ «Центр»</td>'
                        . '<td class="label-badge-cell"><span class="' . $badgeClass . '">' . $badgeText . '</span></td>'
                        . '</tr></table>'
                        . '<div class="label-barcode">' . $barcodeMarkup . '</div>'
                        . '<div class="label-code">' . self::esc($primaryCode) . '</div>'
                        . ($secondaryLine !== '' ? '<div class="label-inv">' . self::esc(self::truncate($secondaryLine, $nameMaxLen)) . '</div>' : '')
                        . '<div class="label-name">' . self::esc($shortName) . '</div>'
                        . '</div></td>';
                }
                $sheetsHtml .= '</tr>';
            }

            $sheetsHtml .= '</table></div>';
        }

        return '<!DOCTYPE html>'
            . '<html lang="ru">'
            . '<head>'
            . '<meta charset="UTF-8">'
            . '<title>Наклейки инвентаризации А4 — ИАС УТС</title>'
            . '<style>' . $css . '</style>'
            . '</head>'
            . '<body>'
            . $toolbarHtml
            . $sheetsHtml
            . '</body>'
            . '</html>';
    }

    /**
     * Генерирует бинарный PDF-документ А4 с наклейками через Dompdf.
     *
     * @param array<int, Equipment|array<string, mixed>> $equipments
     * @throws \RuntimeException
     */
    public static function renderA4SheetPdf(
        array $equipments,
        string $layoutKey = '3x8',
        string $codeMode = self::MODE_ASSET_AND_INV
    ): string {
        if (!class_exists(\Dompdf\Dompdf::class)) {
            throw new \RuntimeException('Библиотека Dompdf не установлена.');
        }

        $html = self::renderA4SheetHtml($equipments, $layoutKey, $codeMode, true);

        $options = new \Dompdf\Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isHtml5ParserEnabled', true);

        $dompdf = new \Dompdf\Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return (string) $dompdf->output();
    }

    /**
     * @param Equipment|array<string, mixed> $item
     * @return array{id: int, asset_code: string, inventory_number: string, accounting_category: string, name: string}
     */
    private static function extractEquipmentFields($item): array
    {
        if ($item instanceof Equipment) {
            $id = (int) $item->id;
            $inv = trim((string) ($item->inventory_number ?? ''));
            $cat = trim((string) ($item->hasAttribute('accounting_category') ? ($item->getAttribute('accounting_category') ?? '') : ''));
            if ($cat === '') {
                $cat = Equipment::detectAccountingCategory($inv);
            }
            $assetCode = trim((string) ($item->hasAttribute('asset_code') ? ($item->getAttribute('asset_code') ?? '') : ''));
            if ($assetCode === '') {
                $assetCode = Equipment::formatAssetCode(max(1, $id), $cat);
            }
            $name = trim((string) ($item->name ?? ''));

            return [
                'id' => $id,
                'asset_code' => $assetCode,
                'inventory_number' => $inv,
                'accounting_category' => $cat,
                'name' => $name,
            ];
        }

        $arr = is_array($item) ? $item : [];
        $id = (int) ($arr['id'] ?? 0);
        $inv = trim((string) ($arr['inventory_number'] ?? ''));
        $cat = trim((string) ($arr['accounting_category'] ?? ''));
        if ($cat === '') {
            $cat = Equipment::detectAccountingCategory($inv);
        }
        $assetCode = trim((string) ($arr['asset_code'] ?? ''));
        if ($assetCode === '') {
            $assetCode = Equipment::formatAssetCode(max(1, $id), $cat);
        }
        $name = trim((string) ($arr['name'] ?? ''));

        return [
            'id' => $id,
            'asset_code' => $assetCode,
            'inventory_number' => $inv,
            'accounting_category' => $cat,
            'name' => $name,
        ];
    }

    private static function truncate(string $value, int $maxLen): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
        if (mb_strlen($value, 'UTF-8') <= $maxLen) {
            return $value;
        }

        return rtrim(mb_substr($value, 0, max(1, $maxLen - 1), 'UTF-8')) . '…';
    }

    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
