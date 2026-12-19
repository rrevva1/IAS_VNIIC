<?php

use yii\db\Migration;

/**
 * Зашифрованное хранилище секретов оборудования (пароли веб-интерфейсов принтеров/МФУ и др.).
 */
class m261219_100000_create_equipment_secrets_table extends Migration
{
    private const TABLE = 'tech_accounting.equipment_secrets';

    public function safeUp()
    {
        if ($this->db->getTableSchema('equipment_secrets', true) !== null) {
            return;
        }

        $this->createTable(self::TABLE, [
            'id' => $this->bigPrimaryKey(),
            'equipment_id' => $this->bigInteger()->notNull(),
            'secret_key' => $this->string(64)->notNull(),
            'ciphertext' => $this->text()->notNull(),
            'updated_by' => $this->bigInteger()->null(),
            'updated_at' => 'TIMESTAMPTZ NOT NULL DEFAULT NOW()',
        ]);

        $this->createIndex(
            'uq_equipment_secrets_equipment_key',
            self::TABLE,
            ['equipment_id', 'secret_key'],
            true
        );

        $this->addForeignKey(
            'fk_equipment_secrets_equipment',
            self::TABLE,
            'equipment_id',
            'tech_accounting.equipment',
            'id',
            'CASCADE',
            'CASCADE'
        );

        $this->addForeignKey(
            'fk_equipment_secrets_updated_by',
            self::TABLE,
            'updated_by',
            'tech_accounting.users',
            'id',
            'SET NULL',
            'CASCADE'
        );
    }

    public function safeDown()
    {
        if ($this->db->getTableSchema('equipment_secrets', true) === null) {
            return;
        }

        $this->dropForeignKey('fk_equipment_secrets_updated_by', self::TABLE);
        $this->dropForeignKey('fk_equipment_secrets_equipment', self::TABLE);
        $this->dropTable(self::TABLE);
    }
}
