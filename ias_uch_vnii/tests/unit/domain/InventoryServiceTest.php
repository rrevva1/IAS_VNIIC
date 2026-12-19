<?php

namespace tests\unit\domain;

use app\components\InventoryService;
use app\models\entities\Equipment;
use app\models\entities\InventoryCampaign;
use app\models\entities\InventoryItem;
use app\models\entities\Location;
use app\models\entities\Users;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Yii;
use yii\db\Expression;
use yii\db\Query;

/**
 * Integration tests for InventoryService full campaign lifecycle, scanning, stats, closing and XLSX export.
 * All DB writes run inside Codeception's auto-rolled-back transaction (cleanup: true).
 */
class InventoryServiceTest extends \Codeception\Test\Unit
{
    /**
     * @var \UnitTester
     */
    protected $tester;

    protected function _after(): void
    {
        if (Yii::$app->has('user', true)) {
            Yii::$app->user->setIdentity(null);
        }
        parent::_after();
    }

    public function testCreateCampaignValidationRejectsInvalidInput(): void
    {
        $admin = $this->findAdminUser();
        $this->assertNotNull($admin, 'An active admin user must exist in DB');

        $this->expectException(\InvalidArgumentException::class);
        InventoryService::createCampaign([
            'title' => '   ',
            'scope_type' => InventoryCampaign::SCOPE_ALL,
        ], (int) $admin->id);
    }

    public function testFullInventoryCampaignLifecycleAndDiscrepancyXlsxExport(): void
    {
        $admin = $this->findAdminUser();
        $this->assertNotNull($admin, 'An active admin user must exist in DB');
        Yii::$app->user->setIdentity($admin);
        $adminId = (int) $admin->id;

        // Dynamically pick an existing location with >= 3 active items (or fallback >= 2)
        // Choosing the smallest qualifying location keeps snapshot & export fast.
        $targetLocRow = (new Query())
            ->select(['location_id', 'cnt' => new Expression('COUNT(*)')])
            ->from(Equipment::tableName())
            ->where(['is_deleted' => false, 'is_archived' => false])
            ->andWhere(['not', ['location_id' => null]])
            ->andWhere(['not', ['asset_code' => null]])
            ->andWhere(['<>', 'asset_code', ''])
            ->groupBy(['location_id'])
            ->having('COUNT(*) >= 3')
            ->orderBy(['cnt' => SORT_ASC, 'location_id' => SORT_ASC])
            ->one();

        if ($targetLocRow === false) {
            $targetLocRow = (new Query())
                ->select(['location_id', 'cnt' => new Expression('COUNT(*)')])
                ->from(Equipment::tableName())
                ->where(['is_deleted' => false, 'is_archived' => false])
                ->andWhere(['not', ['location_id' => null]])
                ->andWhere(['not', ['asset_code' => null]])
                ->andWhere(['<>', 'asset_code', ''])
                ->groupBy(['location_id'])
                ->having('COUNT(*) >= 2')
                ->orderBy(['cnt' => SORT_ASC, 'location_id' => SORT_ASC])
                ->one();
        }

        $this->assertNotFalse($targetLocRow, 'DB must contain a location with at least 2 active equipment items having asset_code');
        $targetLocationId = (int) $targetLocRow['location_id'];

        $otherLocation = Location::find()
            ->where(['<>', 'id', $targetLocationId])
            ->orderBy(['id' => SORT_ASC])
            ->one();
        $this->assertNotNull($otherLocation, 'DB must contain a second distinct location');
        $otherLocationId = (int) $otherLocation->id;

        /** @var Equipment[] $locationEquipments */
        $locationEquipments = Equipment::find()
            ->where([
                'location_id' => $targetLocationId,
                'is_deleted' => false,
                'is_archived' => false,
            ])
            ->orderBy(['id' => SORT_ASC])
            ->all();

        $expectedInitialCount = count($locationEquipments);
        $this->assertGreaterThanOrEqual(2, $expectedInitialCount);

        $firstEq = null;
        $secondEq = null;
        foreach ($locationEquipments as $eq) {
            if (trim((string) $eq->asset_code) === '') {
                continue;
            }
            if ($firstEq === null) {
                $firstEq = $eq;
            } elseif ($secondEq === null) {
                $secondEq = $eq;
                break;
            }
        }
        $this->assertNotNull($firstEq);
        $this->assertNotNull($secondEq);

        // 1. Create location-scoped campaign
        $campaign = InventoryService::createCampaign([
            'title' => 'Автотест инвентаризации (location)',
            'scope_type' => InventoryCampaign::SCOPE_LOCATION,
            'scope_location_id' => $targetLocationId,
            'order_number' => 'TEST-INV-001',
            'order_date' => date('Y-m-d'),
            'notes' => 'Создано в рамках автоматического интеграционного теста',
        ], $adminId);

        $this->assertGreaterThan(0, (int) $campaign->id);
        $this->assertSame(InventoryCampaign::STATUS_ACTIVE, $campaign->status);
        $this->assertSame(InventoryCampaign::SCOPE_LOCATION, $campaign->scope_type);
        $this->assertSame($targetLocationId, (int) $campaign->scope_location_id);

        // 2. Verify snapshot created InventoryItem rows in pending status
        $pendingCount = (int) InventoryItem::find()
            ->where([
                'campaign_id' => $campaign->id,
                'reconciliation_status' => InventoryItem::STATUS_PENDING,
            ])
            ->count();
        $this->assertSame($expectedInitialCount, $pendingCount);

        // 3. Scan first item in its expected location -> matched
        $scanMatched = InventoryService::scanCode(
            (int) $campaign->id,
            (string) $firstEq->asset_code,
            $targetLocationId,
            $adminId,
            'hid'
        );
        $this->assertTrue($scanMatched['success'], $scanMatched['message'] ?? '');
        $this->assertSame(InventoryItem::STATUS_MATCHED, $scanMatched['status']);
        $this->assertSame((int) $firstEq->id, (int) ($scanMatched['item']['equipment_id'] ?? 0));

        // 4. Scan second item in a DIFFERENT existing location -> moved_location
        $scanMoved = InventoryService::scanCode(
            (int) $campaign->id,
            (string) $secondEq->asset_code,
            $otherLocationId,
            $adminId,
            'manual',
            'Обнаружено в другом помещении'
        );
        $this->assertTrue($scanMoved['success'], $scanMoved['message'] ?? '');
        $this->assertSame(InventoryItem::STATUS_MOVED_LOCATION, $scanMoved['status']);
        $this->assertSame($otherLocationId, (int) ($scanMoved['item']['actual_location_id'] ?? 0));

        // 5. Scan nonexistent code -> surplus
        $surplusCode = 'UNKNOWN-SURPLUS-99999';
        $scanSurplus = InventoryService::scanCode(
            (int) $campaign->id,
            $surplusCode,
            $targetLocationId,
            $adminId,
            'manual'
        );
        $this->assertTrue($scanSurplus['success'], $scanSurplus['message'] ?? '');
        $this->assertSame(InventoryItem::STATUS_SURPLUS, $scanSurplus['status']);
        $this->assertNull($scanSurplus['item']['equipment_id']);
        $this->assertSame($surplusCode, $scanSurplus['item']['scanned_code']);

        // 6. Verify getCampaignStats() and getCampaignStatsBatch() match exact counts
        $stats = InventoryService::getCampaignStats((int) $campaign->id);
        $statsBatch = InventoryService::getCampaignStatsBatch([(int) $campaign->id]);

        $this->assertArrayHasKey((int) $campaign->id, $statsBatch);
        $this->assertSame($stats, $statsBatch[(int) $campaign->id]);

        $expectedPendingBeforeClose = $expectedInitialCount - 2;
        $this->assertSame($expectedInitialCount + 1, $stats['total']);
        $this->assertSame(1, $stats['matched']);
        $this->assertSame(1, $stats['moved_location']);
        $this->assertSame(1, $stats['surplus']);
        $this->assertSame($expectedPendingBeforeClose, $stats['pending']);
        $this->assertSame(3, $stats['checked']);

        // 7. Close campaign -> closed & remaining pending moved to shortage
        $closeResult = InventoryService::closeCampaign((int) $campaign->id, $adminId);
        $this->assertTrue($closeResult['success'], $closeResult['message'] ?? '');
        $this->assertSame($expectedPendingBeforeClose, $closeResult['auto_shortage']);

        $campaign->refresh();
        $this->assertSame(InventoryCampaign::STATUS_CLOSED, $campaign->status);
        $this->assertNotEmpty($campaign->closed_at);

        $closedStats = InventoryService::getCampaignStats((int) $campaign->id);
        $this->assertSame(0, $closedStats['pending']);
        $this->assertSame($expectedPendingBeforeClose, $closedStats['shortage']);
        $this->assertSame(1, $closedStats['matched']);
        $this->assertSame(1, $closedStats['moved_location']);
        $this->assertSame(1, $closedStats['surplus']);
        $this->assertSame($closedStats['total'], $closedStats['checked']);

        // Scanning a closed campaign must be rejected
        $scanAfterClose = InventoryService::scanCode(
            (int) $campaign->id,
            (string) $firstEq->asset_code,
            $targetLocationId,
            $adminId
        );
        $this->assertFalse($scanAfterClose['success']);

        // 8. Export discrepancy XLSX -> verify readable by PhpSpreadsheet & unlink in finally
        $xlsxPath = null;
        $spreadsheet = null;
        try {
            $xlsxPath = InventoryService::exportDiscrepancyXlsx($campaign);
            $this->assertFileExists($xlsxPath);
            $this->assertGreaterThan(1000, filesize($xlsxPath));

            $spreadsheet = IOFactory::load($xlsxPath);
            $this->assertSame(['Расхождения', 'Полная ведомость'], $spreadsheet->getSheetNames());

            $discrepancySheet = $spreadsheet->getSheetByName('Расхождения');
            $this->assertNotNull($discrepancySheet);
            $this->assertSame($campaign->code, (string) $discrepancySheet->getCell('B2')->getValue());

            $discrepancyText = '';
            foreach ($discrepancySheet->toArray() as $row) {
                $discrepancyText .= implode(' ', array_map('strval', $row)) . "\n";
            }
            $this->assertStringContainsString($surplusCode, $discrepancyText);
            $this->assertStringContainsString((string) $secondEq->asset_code, $discrepancyText);

            $fullSheet = $spreadsheet->getSheetByName('Полная ведомость');
            $this->assertNotNull($fullSheet);
            $this->assertSame($closedStats['total'] + 1, $fullSheet->getHighestDataRow());
        } finally {
            if ($spreadsheet !== null) {
                $spreadsheet->disconnectWorksheets();
                unset($spreadsheet);
            }
            if ($xlsxPath !== null && is_file($xlsxPath)) {
                @unlink($xlsxPath);
            }
        }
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
