<?php

namespace tests\unit\domain;

use app\components\EquipmentSecretService;
use app\controllers\ArmController;
use app\models\entities\Equipment;
use app\models\entities\Users;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Yii;
use yii\web\Response;

/**
 * Integration tests for Fleet Summary KPI invariants & exports (HTML/XLSX/PDF)
 * and Equipment Passport (HTML/PDF + secret leak protection).
 */
class FleetReportAndPassportTest extends \Codeception\Test\Unit
{
    /**
     * @var \UnitTester
     */
    protected $tester;

    private ?ArmController $controller = null;

    protected function _before(): void
    {
        parent::_before();
        $admin = $this->findAdminUser();
        $this->assertNotNull($admin, 'An active admin user must exist in DB');
        Yii::$app->user->setIdentity($admin);

        $this->controller = new ArmController('arm', Yii::$app);
        Yii::$app->controller = $this->controller;
        Yii::$app->response->clear();
    }

    protected function _after(): void
    {
        Yii::$app->response->off(Response::EVENT_AFTER_SEND);
        Yii::$app->response->clear();
        Yii::$app->controller = null;
        if (Yii::$app->has('user', true)) {
            Yii::$app->user->setIdentity(null);
        }
        $this->controller = null;
        parent::_after();
    }

    public function testFleetSummaryDataKpiInvariants(): void
    {
        $method = new \ReflectionMethod(ArmController::class, 'buildFleetSummaryData');
        $method->setAccessible(true);

        /** @var array<string, mixed> $report */
        $report = $method->invoke($this->controller);

        $this->assertArrayHasKey('kpis', $report);
        $this->assertArrayHasKey('statusTotals', $report);
        $this->assertArrayHasKey('byType', $report);
        $this->assertArrayHasKey('byLocation', $report);
        $this->assertArrayHasKey('byCategory', $report);

        $kpis = $report['kpis'];
        $totalActive = (int) $kpis['total'];
        $this->assertGreaterThan(0, $totalActive, 'Active equipment fleet must be non-empty');

        foreach ($kpis as $key => $val) {
            $this->assertIsInt($val, "KPI {$key} must be an integer");
            $this->assertGreaterThanOrEqual(0, $val, "KPI {$key} must be non-negative");
        }

        // Invariant 1: sum of status totals equals total active
        $sumByStatus = array_sum(array_map('intval', $report['statusTotals']));
        $this->assertSame($totalActive, $sumByStatus, 'Sum of statusTotals must equal kpis.total');

        // Invariant 2: OS + MC.04 equals total active
        $this->assertSame(
            $totalActive,
            (int) $kpis['os_count'] + (int) $kpis['mc04_count'],
            'os_count + mc04_count must equal kpis.total'
        );

        // Invariant 3: sum of byType totals equals total active
        $sumByType = 0;
        foreach ($report['byType'] as $typeRow) {
            $sumByType += (int) ($typeRow['total'] ?? 0);
        }
        $this->assertSame($totalActive, $sumByType, 'Sum of byType totals must equal kpis.total');

        // Invariant 4: sum of byLocation totals equals total active
        $sumByLocation = 0;
        foreach ($report['byLocation'] as $locRow) {
            $sumByLocation += (int) ($locRow['total'] ?? 0);
        }
        $this->assertSame($totalActive, $sumByLocation, 'Sum of byLocation totals must equal kpis.total');
    }

    public function testExportFleetSummaryHtmlHasZeroExternalUrls(): void
    {
        $html = $this->controller->actionExportFleetSummary('html');

        $this->assertIsString($html);
        $this->assertStringContainsString('<!DOCTYPE html>', $html);
        $this->assertStringContainsString('Сводный отчёт', $html);

        $htmlWithoutXmlns = str_replace('xmlns="http://www.w3.org/2000/svg"', '', $html);
        $this->assertDoesNotMatchRegularExpression(
            '#https?://#i',
            $htmlWithoutXmlns,
            'Fleet summary HTML export must contain zero external http(s) CDN URLs'
        );
    }

    public function testExportFleetSummaryXlsxContainsFourExpectedWorksheets(): void
    {
        $response = null;
        $tempFilePath = null;
        $spreadsheet = null;

        try {
            $response = $this->controller->actionExportFleetSummary('xlsx');
            $this->assertInstanceOf(Response::class, $response);
            $this->assertIsArray($response->stream, 'XLSX response must expose a file stream');
            $this->assertIsResource($response->stream[0] ?? null);

            $meta = stream_get_meta_data($response->stream[0]);
            $tempFilePath = $meta['uri'] ?? null;
            $this->assertNotEmpty($tempFilePath);
            $this->assertFileExists($tempFilePath);

            // Close stream handle first so Windows allows reading & cleanup cleanly
            fclose($response->stream[0]);
            $response->stream = null;

            $spreadsheet = IOFactory::load($tempFilePath);
            $this->assertSame(4, $spreadsheet->getSheetCount());
            $this->assertSame(
                ['Сводка по типам', 'По помещениям', 'Гарантия и контроль', 'ОС и МЦ.04'],
                $spreadsheet->getSheetNames()
            );
        } finally {
            if ($spreadsheet !== null) {
                $spreadsheet->disconnectWorksheets();
                unset($spreadsheet);
            }
            if ($response instanceof Response) {
                if (is_array($response->stream) && is_resource($response->stream[0] ?? null)) {
                    fclose($response->stream[0]);
                }
                $response->stream = null;
                $response->off(Response::EVENT_AFTER_SEND);
            }
            if ($tempFilePath !== null && is_file($tempFilePath)) {
                @unlink($tempFilePath);
            }
        }
    }

    public function testExportFleetSummaryPdfReturnsValidPdfBinary(): void
    {
        $response = $this->controller->actionExportFleetSummary('pdf');

        $this->assertInstanceOf(Response::class, $response);
        $this->assertIsString($response->content);
        $this->assertStringStartsWith('%PDF-', $response->content);
        $this->assertGreaterThan(2048, strlen($response->content), 'Fleet summary PDF must be > 2 KB');
    }

    public function testEquipmentPassportHtmlAndPdfExcludePrinterPasswordAndExternalUrls(): void
    {
        /** @var Equipment|null $equipment */
        $equipment = Equipment::find()
            ->where(['is_deleted' => false, 'is_archived' => false])
            ->andWhere(['not', ['name' => null]])
            ->andWhere(['<>', 'name', ''])
            ->orderBy(['id' => SORT_ASC])
            ->one();
        $this->assertNotNull($equipment, 'DB must contain at least one active named equipment');

        // Store a sentinel printer_password secret inside the rolled-back transaction
        // to deterministically prove actionPassport never leaks it into HTML or PDF output.
        $sentinelSecret = 'PASSPORT-SENTINEL-SECRET-987654321';
        $secretService = new EquipmentSecretService();
        if ($secretService->isTableReady()) {
            $saved = $secretService->setSecret(
                (int) $equipment->id,
                EquipmentSecretService::KEY_PRINTER_PASSWORD,
                $sentinelSecret,
                (int) Yii::$app->user->id
            );
            $this->assertTrue($saved, 'Sentinel secret must save inside transaction');
        }

        // 1. HTML passport
        $html = $this->controller->actionPassport((int) $equipment->id, 'html');
        $this->assertIsString($html);
        $this->assertStringContainsString('<svg', $html, 'HTML passport must contain inline SVG barcode');
        $this->assertStringContainsString(
            htmlspecialchars(trim((string) $equipment->name), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            $html,
            'HTML passport must contain equipment title'
        );
        $this->assertStringNotContainsString(
            $sentinelSecret,
            $html,
            'HTML passport must NEVER contain printer_password value'
        );
        $this->assertStringNotContainsString(
            EquipmentSecretService::KEY_PRINTER_PASSWORD,
            $html,
            'HTML passport must not expose printer_password key'
        );

        $htmlWithoutXmlns = str_replace('xmlns="http://www.w3.org/2000/svg"', '', $html);
        $this->assertDoesNotMatchRegularExpression(
            '#https?://#i',
            $htmlWithoutXmlns,
            'HTML passport must contain zero external http(s) CDN URLs'
        );

        // 2. PDF passport
        Yii::$app->response->clear();
        $pdfResponse = $this->controller->actionPassport((int) $equipment->id, 'pdf');
        $this->assertInstanceOf(Response::class, $pdfResponse);
        $this->assertIsString($pdfResponse->content);
        $this->assertStringStartsWith('%PDF-', $pdfResponse->content);
        $this->assertGreaterThan(2048, strlen($pdfResponse->content), 'Equipment passport PDF must be > 2 KB');
        $this->assertStringNotContainsString($sentinelSecret, $pdfResponse->content);
    }

    private function findAdminUser(): ?Users
    {
        return Users::find()
            ->alias('u')
            ->innerJoin('user_roles ur', 'ur.user_id = u.id AND ur.is_active = true AND ur.revoked_at IS NULL')
            ->innerJoin('roles r', 'r.id = ur.role_id AND r.role_code = :code', [':code' => 'admin'])
            ->where(['u.is_active' => true, 'u.is_deleted' => false])
            ->orderBy(['u.id' => SORT_ASC])
            ->one();
    }
}
