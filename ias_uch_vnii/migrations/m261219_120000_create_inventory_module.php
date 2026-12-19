<?php

use yii\db\Migration;

/**
 * Модуль инвентаризации ИАС УТС:
 * - asset_code и accounting_category в tech_accounting.equipment
 * - таблицы tech_accounting.inventory_campaigns и tech_accounting.inventory_items
 */
class m261219_120000_create_inventory_module extends Migration
{
    private const EQUIPMENT_TABLE = 'tech_accounting.equipment';
    private const CAMPAIGNS_TABLE = 'tech_accounting.inventory_campaigns';
    private const ITEMS_TABLE = 'tech_accounting.inventory_items';

    public function safeUp()
    {
        $equipmentSchema = $this->db->getTableSchema('equipment', true);
        if ($equipmentSchema !== null) {
            if (!isset($equipmentSchema->columns['asset_code'])) {
                $this->addColumn(self::EQUIPMENT_TABLE, 'asset_code', $this->string(32)->null());
            }

            if (!isset($equipmentSchema->columns['accounting_category'])) {
                $this->addColumn(
                    self::EQUIPMENT_TABLE,
                    'accounting_category',
                    $this->string(20)->notNull()->defaultValue('os')
                );
            }

            $this->execute(<<<'SQL'
UPDATE tech_accounting.equipment
SET asset_code = CASE
    WHEN UPPER(COALESCE(inventory_number, '')) LIKE 'МЦ%'
      OR UPPER(COALESCE(inventory_number, '')) LIKE 'MC%'
    THEN 'MC04-' || LPAD(id::text, 6, '0')
    ELSE 'UTS-' || LPAD(id::text, 6, '0')
END
WHERE asset_code IS NULL OR BTRIM(asset_code) = ''
SQL
            );

            $this->execute('ALTER TABLE tech_accounting.equipment ALTER COLUMN asset_code SET NOT NULL');
            $this->execute(
                'CREATE UNIQUE INDEX IF NOT EXISTS uq_equipment_asset_code ON tech_accounting.equipment (asset_code)'
            );

            $this->execute(<<<'SQL'
UPDATE tech_accounting.equipment
SET accounting_category = 'mc04'
WHERE UPPER(COALESCE(inventory_number, '')) LIKE 'МЦ%'
   OR UPPER(COALESCE(inventory_number, '')) LIKE 'MC%'
SQL
            );
        }

        if ($this->db->getTableSchema('inventory_campaigns', true) === null) {
            $this->createTable(self::CAMPAIGNS_TABLE, [
                'id' => $this->bigPrimaryKey(),
                'code' => $this->string(64)->notNull()->unique(),
                'title' => $this->string(255)->notNull(),
                'scope_type' => $this->string(32)->notNull()->defaultValue('all'),
                'scope_location_id' => $this->bigInteger()->null(),
                'order_number' => $this->string(100)->null(),
                'order_date' => $this->date()->null(),
                'status' => $this->string(32)->notNull()->defaultValue('active'),
                'notes' => $this->text()->null(),
                'created_by' => $this->bigInteger()->null(),
                'created_at' => 'TIMESTAMPTZ NOT NULL DEFAULT NOW()',
                'closed_at' => 'TIMESTAMPTZ NULL',
            ]);

            $this->addForeignKey(
                'fk_inventory_campaigns_scope_location',
                self::CAMPAIGNS_TABLE,
                'scope_location_id',
                'tech_accounting.locations',
                'id',
                'SET NULL',
                'CASCADE'
            );

            $this->addForeignKey(
                'fk_inventory_campaigns_created_by',
                self::CAMPAIGNS_TABLE,
                'created_by',
                'tech_accounting.users',
                'id',
                'SET NULL',
                'CASCADE'
            );
        }

        if ($this->db->getTableSchema('inventory_items', true) === null) {
            $this->createTable(self::ITEMS_TABLE, [
                'id' => $this->bigPrimaryKey(),
                'campaign_id' => $this->bigInteger()->notNull(),
                'equipment_id' => $this->bigInteger()->null(),
                'scanned_code' => $this->string(64)->null(),
                'expected_location_id' => $this->bigInteger()->null(),
                'expected_user_id' => $this->bigInteger()->null(),
                'actual_location_id' => $this->bigInteger()->null(),
                'actual_user_id' => $this->bigInteger()->null(),
                'reconciliation_status' => $this->string(32)->notNull()->defaultValue('pending'),
                'scan_method' => $this->string(20)->null(),
                'scanned_by' => $this->bigInteger()->null(),
                'scanned_at' => 'TIMESTAMPTZ NULL',
                'note' => $this->text()->null(),
            ]);

            $this->addForeignKey(
                'fk_inventory_items_campaign',
                self::ITEMS_TABLE,
                'campaign_id',
                self::CAMPAIGNS_TABLE,
                'id',
                'CASCADE',
                'CASCADE'
            );

            $this->addForeignKey(
                'fk_inventory_items_equipment',
                self::ITEMS_TABLE,
                'equipment_id',
                self::EQUIPMENT_TABLE,
                'id',
                'SET NULL',
                'CASCADE'
            );

            $this->addForeignKey(
                'fk_inventory_items_expected_location',
                self::ITEMS_TABLE,
                'expected_location_id',
                'tech_accounting.locations',
                'id',
                'SET NULL',
                'CASCADE'
            );

            $this->addForeignKey(
                'fk_inventory_items_expected_user',
                self::ITEMS_TABLE,
                'expected_user_id',
                'tech_accounting.users',
                'id',
                'SET NULL',
                'CASCADE'
            );

            $this->addForeignKey(
                'fk_inventory_items_actual_location',
                self::ITEMS_TABLE,
                'actual_location_id',
                'tech_accounting.locations',
                'id',
                'SET NULL',
                'CASCADE'
            );

            $this->addForeignKey(
                'fk_inventory_items_actual_user',
                self::ITEMS_TABLE,
                'actual_user_id',
                'tech_accounting.users',
                'id',
                'SET NULL',
                'CASCADE'
            );

            $this->addForeignKey(
                'fk_inventory_items_scanned_by',
                self::ITEMS_TABLE,
                'scanned_by',
                'tech_accounting.users',
                'id',
                'SET NULL',
                'CASCADE'
            );

            $this->execute(<<<'SQL'
CREATE UNIQUE INDEX IF NOT EXISTS uq_inventory_items_campaign_equipment
ON tech_accounting.inventory_items (campaign_id, equipment_id)
WHERE equipment_id IS NOT NULL
SQL
            );

            $this->execute(<<<'SQL'
CREATE INDEX IF NOT EXISTS idx_inventory_items_campaign_status
ON tech_accounting.inventory_items (campaign_id, reconciliation_status)
SQL
            );

            $this->execute(<<<'SQL'
CREATE INDEX IF NOT EXISTS idx_inventory_items_campaign_code
ON tech_accounting.inventory_items (campaign_id, scanned_code)
SQL
            );
        }
    }

    public function safeDown()
    {
        if ($this->db->getTableSchema('inventory_items', true) !== null) {
            $this->dropTable(self::ITEMS_TABLE);
        }

        if ($this->db->getTableSchema('inventory_campaigns', true) !== null) {
            $this->dropTable(self::CAMPAIGNS_TABLE);
        }

        $equipmentSchema = $this->db->getTableSchema('equipment', true);
        if ($equipmentSchema !== null) {
            $this->execute('DROP INDEX IF EXISTS tech_accounting.uq_equipment_asset_code');

            if (isset($equipmentSchema->columns['accounting_category'])) {
                $this->dropColumn(self::EQUIPMENT_TABLE, 'accounting_category');
            }

            if (isset($equipmentSchema->columns['asset_code'])) {
                $this->dropColumn(self::EQUIPMENT_TABLE, 'asset_code');
            }
        }
    }
}
