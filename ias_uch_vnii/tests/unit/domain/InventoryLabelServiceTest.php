<?php

namespace tests\unit\domain;

use app\components\InventoryLabelService;
use app\models\entities\Equipment;

/**
 * Unit & integration tests for offline Code128B barcode generation and A4 label sheet rendering.
 */
class InventoryLabelServiceTest extends \Codeception\Test\Unit
{
    /**
     * @var \UnitTester
     */
    protected $tester;

    public function testLayoutsReturnsSupportedA4GridsWithValidDimensions(): void
    {
        $layouts = InventoryLabelService::layouts();

        $this->assertArrayHasKey('3x8', $layouts);
        $this->assertArrayHasKey('3x7', $layouts);
        $this->assertArrayHasKey('4x10', $layouts);

        $expectedGrids = [
            '3x8' => ['cols' => 3, 'rows' => 8],
            '3x7' => ['cols' => 3, 'rows' => 7],
            '4x10' => ['cols' => 4, 'rows' => 10],
        ];

        foreach ($expectedGrids as $key => $expected) {
            $layout = $layouts[$key];
            $this->assertNotEmpty($layout['label'], "Layout {$key} must have a label");
            $this->assertSame($expected['cols'], $layout['cols'], "Layout {$key} cols mismatch");
            $this->assertSame($expected['rows'], $layout['rows'], "Layout {$key} rows mismatch");
            $this->assertGreaterThan(0, (float) $layout['w_mm'], "Layout {$key} width must be > 0");
            $this->assertGreaterThan(0, (float) $layout['h_mm'], "Layout {$key} height must be > 0");
            // Fits on A4 (210x297 mm) within small rounding tolerance
            $this->assertLessThanOrEqual(211.0, $layout['cols'] * (float) $layout['w_mm']);
            $this->assertLessThanOrEqual(298.0, $layout['rows'] * (float) $layout['h_mm']);
        }
    }

    public function testCode128SvgAndHtmlBarsForStandardAssetCodes(): void
    {
        foreach (['UTS-000001', 'MC04-001380'] as $code) {
            $svg = InventoryLabelService::renderCode128Svg($code, 40);

            $this->assertNotEmpty($svg);
            $this->assertStringContainsString('<svg', $svg);
            $this->assertStringContainsString('</svg>', $svg);
            $this->assertStringContainsString('<rect', $svg);
            $this->assertStringContainsString('aria-label="Code128 ' . $code . '"', $svg);

            $this->assertMatchesRegularExpression('/viewBox="0 0 (\d+) 40"/', $svg);
            preg_match('/viewBox="0 0 (\d+) 40"/', $svg, $matches);
            $totalModules = (int) ($matches[1] ?? 0);
            $this->assertGreaterThan(50, $totalModules, "Encoded {$code} must have positive balanced module width");

            // Must be well-formed XML with background rect + barcode bars
            $xml = @simplexml_load_string($svg);
            $this->assertNotFalse($xml, "SVG for {$code} must be valid XML");
            $rectCount = substr_count($svg, '<rect ');
            $this->assertGreaterThan(20, $rectCount, "SVG for {$code} must contain barcode bar rectangles");

            // HTML vector bars for Dompdf
            $htmlBars = InventoryLabelService::renderCode128HtmlBars($code, 9.5);
            $this->assertNotEmpty($htmlBars);
            $this->assertStringContainsString('<div', $htmlBars);
            $this->assertStringContainsString('height:9.50mm', $htmlBars);
            $this->assertStringContainsString('background:#000000', $htmlBars);
            $this->assertGreaterThan(20, substr_count($htmlBars, 'background:#000000'));
        }
    }

    public function testCode128HandlesEdgeCasesCyrillicAndNonAsciiGracefully(): void
    {
        $inputs = [
            '',
            '   ',
            'МЦ.04 №123 — Принтер Щука',
            "Кириллица ёЁъЪьЬ\t\n",
            "\x01\x02\x7F😀🔥",
            '<script>&"quoted"</script>',
        ];

        foreach ($inputs as $input) {
            $normalized = InventoryLabelService::normalizeBarcodeText($input);
            $this->assertNotSame('', $normalized);
            $this->assertMatchesRegularExpression('/^[\x20-\x7E]+$/', $normalized, 'Normalized text must be pure Code128B ASCII');

            $svg = InventoryLabelService::renderCode128Svg($input);
            $this->assertStringContainsString('<svg', $svg);
            $this->assertStringContainsString('<rect', $svg);
            $this->assertNotFalse(@simplexml_load_string($svg), 'Edge-case SVG must remain valid XML');

            $htmlBars = InventoryLabelService::renderCode128HtmlBars($input);
            $this->assertStringContainsString('<div', $htmlBars);
            $this->assertStringContainsString('background:#000000', $htmlBars);
        }

        $this->assertSame('N/A', InventoryLabelService::normalizeBarcodeText(''));
        $this->assertSame('N/A', InventoryLabelService::normalizeBarcodeText("   \t\n  "));
        $this->assertSame('N/A', InventoryLabelService::normalizeBarcodeText('😀🔥'));
    }

    public function testRenderA4SheetHtmlWithRealEquipmentModelsIsOfflineAndContainsAssetCodes(): void
    {
        $equipments = Equipment::find()
            ->where(['is_deleted' => false, 'is_archived' => false])
            ->andWhere(['not', ['asset_code' => null]])
            ->andWhere(['<>', 'asset_code', ''])
            ->orderBy(['id' => SORT_ASC])
            ->limit(4)
            ->all();

        $this->assertNotEmpty($equipments, 'Database must contain active equipment with asset_code');

        $html = InventoryLabelService::renderA4SheetHtml(
            $equipments,
            '3x8',
            InventoryLabelService::MODE_ASSET_AND_INV,
            false
        );

        $this->assertStringContainsString('<!DOCTYPE html>', $html);
        $this->assertStringContainsString('class="labels-grid"', $html);
        $this->assertStringContainsString('<svg', $html);

        foreach ($equipments as $eq) {
            $this->assertStringContainsString(
                (string) $eq->asset_code,
                $html,
                'Rendered A4 HTML sheet must contain equipment asset_code'
            );
        }

        // Verify zero external CDN / HTTP(S) URLs (excluding standard SVG xmlns attribute)
        $htmlWithoutXmlns = str_replace('xmlns="http://www.w3.org/2000/svg"', '', $html);
        $this->assertDoesNotMatchRegularExpression(
            '#https?://#i',
            $htmlWithoutXmlns,
            'A4 label sheet HTML must be 100% offline with zero external http(s) URLs'
        );

        // Also smoke-test 4x10 compact layout and inv_only mode
        $compactHtml = InventoryLabelService::renderA4SheetHtml(
            $equipments,
            '4x10',
            InventoryLabelService::MODE_INV_ONLY,
            false
        );
        $this->assertStringContainsString('class="labels-grid"', $compactHtml);
    }

    public function testRenderA4SheetPdfReturnsValidPdfBinary(): void
    {
        $equipments = Equipment::find()
            ->where(['is_deleted' => false, 'is_archived' => false])
            ->orderBy(['id' => SORT_ASC])
            ->limit(3)
            ->all();

        $this->assertNotEmpty($equipments, 'Database must contain active equipment for PDF sheet rendering');

        $pdfBinary = InventoryLabelService::renderA4SheetPdf(
            $equipments,
            '3x8',
            InventoryLabelService::MODE_ASSET_AND_INV
        );

        $this->assertIsString($pdfBinary);
        $this->assertStringStartsWith('%PDF-', $pdfBinary, 'Rendered A4 sheet PDF must start with %PDF- header');
        $this->assertGreaterThan(1000, strlen($pdfBinary), 'Rendered A4 sheet PDF must be > 1000 bytes');
    }
}
