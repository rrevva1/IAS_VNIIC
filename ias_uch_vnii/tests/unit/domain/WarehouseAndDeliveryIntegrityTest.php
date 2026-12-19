<?php

namespace tests\unit\domain;

use app\components\DashboardAttentionService;
use app\components\DeliveryService;
use app\components\EquipmentKitHelper;
use app\components\KitIssuanceService;
use app\models\dictionaries\DicEquipmentStatus;
use app\models\entities\Equipment;
use app\models\entities\EquipmentDelivery;
use app\models\entities\EquipmentDeliveryUnit;
use app\models\entities\EquipmentLink;
use app\models\entities\EquipmentTypes;
use app\models\entities\Location;
use app\models\entities\Users;
use Yii;

/**
 * Transactional integrity & domain guard tests for DeliveryService, KitIssuanceService, and DashboardAttentionService.
 * All DB mutations run inside Codeception's auto-rolled-back transaction (cleanup: true).
 */
class WarehouseAndDeliveryIntegrityTest extends \Codeception\Test\Unit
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

    public function testDeliveryServiceEmptyDraftGuardAndIdempotentPost(): void
    {
        $admin = $this->findUserByRoleCode('admin');
        $this->assertNotNull($admin, 'Active admin user must exist');
        Yii::$app->user->setIdentity($admin);

        $warehouse = $this->findOrCreateWarehouseLocation();
        $this->assertNotNull($warehouse, 'Active warehouse location (location_type = склад) must be available');

        $service = new DeliveryService();

        // 1. Create empty draft delivery -> postDelivery must reject it
        $delivery = new EquipmentDelivery();
        $delivery->name = 'Тестовая поставка Integrity';
        $delivery->supplier = 'ООО ТестПоставщик';
        $delivery->delivery_date = date('Y-m-d');
        $delivery->warehouse_location_id = (int) $warehouse->id;
        $delivery->status = EquipmentDelivery::STATUS_DRAFT;
        $this->assertTrue($delivery->save(), 'Draft delivery must save: ' . json_encode($delivery->errors, JSON_UNESCAPED_UNICODE));

        $emptyPostResult = $service->postDelivery($delivery);
        $this->assertFalse($emptyPostResult['success'], 'Posting an empty draft delivery must be rejected');

        $delivery->refresh();
        $this->assertSame(EquipmentDelivery::STATUS_DRAFT, $delivery->status);

        // 2. Add a delivery line (quantity = 1 -> auto-syncs 1 unit with NUMBER_EMPTY so delivery stays posted)
        $equipmentType = $this->resolveAnyEquipmentTypeName();
        $lineResult = $service->saveLine($delivery, [
            'EquipmentDeliveryLine' => [
                'equipment_type' => $equipmentType,
                'name' => 'Тест Монитор Поставка 24"',
                'quantity' => 1,
                'warehouse_location_id' => (int) $warehouse->id,
                'warranty_years' => 2,
            ],
        ]);
        $this->assertTrue($lineResult['success'], $lineResult['message'] ?? '');
        $lineId = (int) ($lineResult['line_id'] ?? 0);
        $this->assertGreaterThan(0, $lineId);

        /** @var EquipmentDeliveryUnit|null $unit */
        $unit = EquipmentDeliveryUnit::find()->where(['line_id' => $lineId])->one();
        $this->assertNotNull($unit, 'saveLine must auto-create delivery unit');
        $this->assertNull($unit->equipment_id);

        // 3. Post delivery -> status becomes posted, equipment is created and linked on unit
        $postResult = $service->postDelivery($delivery);
        $this->assertTrue($postResult['success'], $postResult['message'] ?? '');
        $this->assertSame(1, (int) ($postResult['created'] ?? 0));

        $delivery->refresh();
        $this->assertSame(EquipmentDelivery::STATUS_POSTED, $delivery->status);

        $unit->refresh();
        $this->assertNotNull($unit->equipment_id);
        $createdEquipment = Equipment::findOne((int) $unit->equipment_id);
        $this->assertNotNull($createdEquipment);
        $this->assertSame((int) $delivery->id, (int) $createdEquipment->delivery_id);
        $this->assertSame((int) $unit->id, (int) $createdEquipment->delivery_unit_id);
        $this->assertSame((int) $warehouse->id, (int) $createdEquipment->location_id);
        $this->assertNull($createdEquipment->responsible_user_id);

        // 4. Double-post idempotency guard -> second postDelivery must fail cleanly with zero extra equipment
        $doublePostResult = $service->postDelivery($delivery);
        $this->assertFalse($doublePostResult['success'], 'Re-posting an already posted delivery must be rejected');

        $equipmentCountForDelivery = (int) Equipment::find()
            ->where(['delivery_id' => $delivery->id])
            ->count();
        $this->assertSame(1, $equipmentCountForDelivery, 'Double-post must not duplicate equipment rows');
    }

    public function testKitIssuanceGuardsRejectInvalidEquipmentWithoutPartialStateMutation(): void
    {
        $admin = $this->findUserByRoleCode('admin');
        $this->assertNotNull($admin, 'Active admin user must exist');
        Yii::$app->user->setIdentity($admin);

        $warehouse = $this->findOrCreateWarehouseLocation();
        $this->assertNotNull($warehouse, 'Warehouse location must be available');

        $officeLocation = Location::find()
            ->where(['<>', 'location_type', 'склад'])
            ->andWhere(['is_archived' => false])
            ->orderBy(['id' => SORT_ASC])
            ->one();
        $this->assertNotNull($officeLocation, 'Non-warehouse office location must exist');

        $targetUser = Users::find()
            ->where(['is_active' => true, 'is_deleted' => false])
            ->orderBy(['id' => SORT_ASC])
            ->one();
        $this->assertNotNull($targetUser);

        $kitService = new KitIssuanceService();

        // Case A: Issuing an already-assigned / non-warehouse equipment as host must fail with zero mutation
        /** @var Equipment|null $assignedEquipment */
        $assignedEquipment = Equipment::find()
            ->alias('e')
            ->innerJoin(['l' => Location::tableName()], 'l.id = e.location_id')
            ->where([
                'e.is_deleted' => false,
                'e.is_archived' => false,
            ])
            ->andWhere(['<>', 'l.location_type', 'склад'])
            ->andWhere(['not', ['e.responsible_user_id' => null]])
            ->orderBy(['e.id' => SORT_ASC])
            ->one();
        $this->assertNotNull($assignedEquipment, 'DB must contain at least one assigned non-warehouse equipment');

        $origUserId = $assignedEquipment->responsible_user_id;
        $origLocationId = $assignedEquipment->location_id;
        $origStatusId = $assignedEquipment->status_id;
        $linksBefore = (int) EquipmentLink::find()->count();

        $resAssigned = $kitService->issueKit(
            (int) $assignedEquipment->id,
            [],
            null,
            (int) $targetUser->id,
            (int) $officeLocation->id
        );
        $this->assertFalse($resAssigned['success'], 'Issuing non-warehouse / already-assigned host must fail');

        $assignedEquipment->refresh();
        $this->assertSame($origUserId, $assignedEquipment->responsible_user_id);
        $this->assertSame($origLocationId, $assignedEquipment->location_id);
        $this->assertSame($origStatusId, $assignedEquipment->status_id);
        $this->assertSame($linksBefore, (int) EquipmentLink::find()->count());

        // Case B: Issuing to a warehouse location must be rejected before any DB mutation
        $resToWarehouse = $kitService->issueKit(
            (int) $assignedEquipment->id,
            [],
            null,
            (int) $targetUser->id,
            (int) $warehouse->id
        );
        $this->assertFalse($resToWarehouse['success'], 'Target location cannot be a warehouse');

        // Case C: Valid warehouse host paired with a non-warehouse monitor must roll back cleanly
        // Create a temporary warehouse host via Equipment inside the test transaction
        $inStockStatusId = (int) DicEquipmentStatus::find()
            ->select('id')
            ->where(['status_code' => 'in_stock', 'is_final' => false])
            ->scalar();
        if ($inStockStatusId <= 0) {
            $inStockStatusId = (int) DicEquipmentStatus::getDefaultId();
        }

        $warehouseHost = new Equipment();
        $warehouseHost->loadDefaultValues();
        $warehouseHost->name = 'Тест Системный блок Склад';
        $warehouseHost->equipment_type = 'Системный блок';
        $warehouseHost->inventory_number = 'TEST-KIT-WH-' . uniqid();
        $warehouseHost->status_id = $inStockStatusId;
        $warehouseHost->location_id = (int) $warehouse->id;
        $warehouseHost->location_name = $warehouse->name;
        $warehouseHost->responsible_user_id = null;
        $this->assertTrue($warehouseHost->save(), 'Temporary warehouse host must save: ' . json_encode($warehouseHost->errors, JSON_UNESCAPED_UNICODE));
        $this->assertTrue(EquipmentKitHelper::isHostEquipment($warehouseHost));
        $this->assertTrue(EquipmentKitHelper::isEquipmentOnWarehouse($warehouseHost));

        // Attempt to issue this valid warehouse host together with a non-warehouse equipment as monitor
        $resMixed = $kitService->issueKit(
            (int) $warehouseHost->id,
            [(int) $assignedEquipment->id],
            null,
            (int) $targetUser->id,
            (int) $officeLocation->id
        );
        $this->assertFalse($resMixed['success'], 'Issuing kit with non-warehouse monitor must fail cleanly');

        // Verify ZERO partial mutation on the valid warehouse host
        $warehouseHost->refresh();
        $this->assertNull($warehouseHost->responsible_user_id, 'Warehouse host must remain unassigned after failed kit issuance');
        $this->assertSame((int) $warehouse->id, (int) $warehouseHost->location_id, 'Warehouse host must remain on warehouse');
        $this->assertSame($linksBefore, (int) EquipmentLink::find()->count(), 'No EquipmentLink may remain after failed kit issuance');

        // Case D: issueComponentToHost rejects non-warehouse component cleanly
        $resComp = $kitService->issueComponentToHost((int) $assignedEquipment->id, (int) $warehouseHost->id, 'monitor');
        $this->assertFalse($resComp['success'], 'Issuing a host unit as monitor component must fail');
        $this->assertSame($linksBefore, (int) EquipmentLink::find()->count());
    }

    public function testDashboardAttentionServiceBuildsValidStructureForAdminAndRegularUser(): void
    {
        $admin = $this->findUserByRoleCode('admin');
        $this->assertNotNull($admin, 'Active admin user must exist');

        $adminResult = (new DashboardAttentionService($admin))->build();
        $this->assertValidDashboardStructure($adminResult);
        $this->assertNotEmpty($adminResult['widgets'], 'Admin dashboard must contain visible widgets');

        $adminWidgetIds = array_column($adminResult['widgets'], 'id');
        $this->assertContains('delivery_drafts', $adminWidgetIds);
        $this->assertContains('equipment_in_repair', $adminWidgetIds);

        // Regular user (with 'user' role and WITHOUT 'admin'/'operator' roles)
        $regularUser = $this->findPureRegularUser();
        $this->assertNotNull($regularUser, 'Active regular user (role=user) must exist');

        $userResult = (new DashboardAttentionService($regularUser))->build();
        $this->assertValidDashboardStructure($userResult);

        $userWidgetIds = array_column($userResult['widgets'], 'id');
        $this->assertContains('my_open_tasks', $userWidgetIds);
        $this->assertNotContains('delivery_drafts', $userWidgetIds, 'Regular user must not see admin-only widgets');
        $this->assertNotContains('licenses_expired', $userWidgetIds, 'Regular user must not see admin-only widgets');
    }

    /**
     * @param array<string, mixed> $result
     */
    private function assertValidDashboardStructure(array $result): void
    {
        $this->assertArrayHasKey('summary', $result);
        $this->assertArrayHasKey('widgets', $result);
        $this->assertIsArray($result['summary']);
        $this->assertIsArray($result['widgets']);

        foreach (['critical', 'warning', 'info'] as $sev) {
            $this->assertArrayHasKey($sev, $result['summary']);
            $this->assertIsInt($result['summary'][$sev]);
            $this->assertGreaterThanOrEqual(0, $result['summary'][$sev]);
        }

        $recomputed = ['critical' => 0, 'warning' => 0, 'info' => 0];
        foreach ($result['widgets'] as $widget) {
            $this->assertIsArray($widget);
            $this->assertNotEmpty($widget['id'] ?? null);
            $this->assertNotEmpty($widget['title'] ?? null);
            $this->assertContains($widget['severity'] ?? '', ['critical', 'warning', 'info']);
            $this->assertIsInt($widget['count'] ?? null);
            $this->assertGreaterThanOrEqual(0, $widget['count']);
            $this->assertIsArray($widget['items'] ?? null);
            $this->assertTrue((bool) ($widget['visible'] ?? false));

            $recomputed[$widget['severity']] += $widget['count'];
        }

        $this->assertSame($recomputed, $result['summary'], 'Summary totals must equal sum of widget counts by severity');
    }

    private function findOrCreateWarehouseLocation(): Location
    {
        $existing = Location::find()
            ->where(['location_type' => 'склад', 'is_archived' => false])
            ->orderBy(['id' => SORT_ASC])
            ->one();
        if ($existing !== null) {
            return $existing;
        }

        $warehouse = new Location();
        $warehouse->name = 'Тестовый склад (автотест)';
        $warehouse->location_type = 'склад';
        $warehouse->is_archived = false;
        $this->assertTrue(
            $warehouse->save(),
            'Temporary warehouse location must save inside transaction: ' . json_encode($warehouse->errors, JSON_UNESCAPED_UNICODE)
        );

        return $warehouse;
    }

    private function resolveAnyEquipmentTypeName(): string
    {
        if (EquipmentTypes::usesDictionary()) {
            $name = EquipmentTypes::find()->select('name')->orderBy(['id' => SORT_ASC])->scalar();
            if ($name !== false && trim((string) $name) !== '') {
                return (string) $name;
            }
        }

        return 'Монитор';
    }

    private function findUserByRoleCode(string $roleCode): ?Users
    {
        return Users::find()
            ->alias('u')
            ->innerJoin('user_roles ur', 'ur.user_id = u.id AND ur.is_active = true AND ur.revoked_at IS NULL')
            ->innerJoin('roles r', 'r.id = ur.role_id AND r.role_code = :code', [':code' => $roleCode])
            ->where(['u.is_active' => true, 'u.is_deleted' => false])
            ->orderBy(['u.id' => SORT_ASC])
            ->one();
    }

    private function findPureRegularUser(): ?Users
    {
        $candidates = Users::find()
            ->alias('u')
            ->innerJoin('user_roles ur', 'ur.user_id = u.id AND ur.is_active = true AND ur.revoked_at IS NULL')
            ->innerJoin('roles r', 'r.id = ur.role_id AND r.role_code = :code', [':code' => 'user'])
            ->where(['u.is_active' => true, 'u.is_deleted' => false])
            ->orderBy(['u.id' => SORT_ASC])
            ->limit(25)
            ->all();

        foreach ($candidates as $candidate) {
            if ($candidate->isRegularUser() && !$candidate->isAdministrator() && !$candidate->isOperator()) {
                return $candidate;
            }
        }

        return null;
    }
}
