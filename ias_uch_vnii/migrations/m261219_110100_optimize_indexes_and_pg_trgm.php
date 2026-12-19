<?php

use yii\db\Migration;

/**
 * Оптимизация индексов схемы tech_accounting и подключение pg_trgm для быстрого поиска:
 * 1) Удаление дублирующихся/избыточных индексов (с защитой от удаления constraint-индексов).
 * 2) Безопасное подключение расширения pg_trgm (через SAVEPOINT) и создание GIN-индексов при его наличии.
 * 3) Создание целевых составных, частичных и покрывающих (INCLUDE) индексов.
 */
class m261219_110100_optimize_indexes_and_pg_trgm extends Migration
{
    /**
     * Дублирующиеся и избыточные индексы для удаления.
     */
    private const REDUNDANT_INDEXES = [
        'idx_part_char_values_equipment',
        'idx_part_char_values_equipment_id',
        'idx_part_char_values_part_id',
        'idx_task_attachments_attachment',
        'idx_task_attachments_attachment_id',
        'idx_task_attachments_task',
        'idx_task_attachments_task_id',
        'idx_task_attachments_task_attachment',
        'idx_tasks_executor_id',
        'idx_tasks_requester_id',
        'idx_tasks_status_id',
        'idx_equipment_responsible_user_id',
        'idx_equipment_status_id',
        'idx_equipment_links_parent',
        'idx_equipment_attachments_equipment',
        'idx_equipment_delivery_attachments_delivery',
        'idx_task_equipment_task',
        'idx_work_task_attachments_task',
        'idx_work_task_comments_task',
        'idx_work_task_executors_task',
    ];

    /**
     * Все новые индексы, создаваемые данной миграцией (для безопасного отката в safeDown).
     */
    private const CREATED_INDEXES = [
        'idx_equipment_active_loc_type',
        'idx_equipment_active_warranty',
        'idx_equipment_name_trgm',
        'idx_equipment_inventory_number_trgm',
        'idx_equipment_description_trgm',
        'idx_equipment_links_child_type',
        'idx_equipment_links_parent_type',
        'idx_pcv_part_char_eq',
        'idx_pcv_value_trgm',
        'idx_audit_events_action_time',
        'idx_audit_events_object_time',
        'idx_work_tasks_active_status_updated',
        'idx_work_tasks_active_created',
        'idx_work_tasks_active_executor',
        'idx_work_task_history_task_changed',
        'idx_tasks_status_updated',
        'idx_tasks_requester_updated',
        'idx_licenses_active_valid_until',
        'idx_licenses_software_id',
        'idx_equip_history_type_changed',
        'idx_task_history_field_task',
        'idx_locations_type',
        'idx_equipment_software_license',
        'idx_equipment_software_equipment',
    ];

    public function safeUp()
    {
        // 1. Удаляем избыточные индексы (пропуская любые constraint-индексы).
        foreach (self::REDUNDANT_INDEXES as $indexName) {
            $this->dropIndexIfNotConstraint($indexName);
        }

        // 2. Пытаемся подключить pg_trgm (не прерывая миграцию при нехватке прав).
        $trgmSchema = $this->ensurePgTrgmSchema();

        // 3. Создаём целевые B-tree индексы с проверкой таблиц и колонок.
        $this->createBtreeIndexes();

        // 4. Создаём GIN-индексы pg_trgm только если расширение реально установлено.
        if ($trgmSchema !== null) {
            $this->createTrgmIndexes($trgmSchema);
        } else {
            echo "    > Расширение pg_trgm не установлено — GIN-индексы пропущены.\n";
        }
    }

    public function safeDown()
    {
        foreach (self::CREATED_INDEXES as $indexName) {
            $this->execute('DROP INDEX IF EXISTS tech_accounting.' . $this->db->quoteColumnName($indexName));
        }

        // Удалённые дублирующиеся индексы и расширение pg_trgm при откате не восстанавливаются / не удаляются.
    }

    private function createBtreeIndexes(): void
    {
        // equipment
        $this->createIndexIfReady(
            'equipment',
            ['location_id', 'equipment_type', 'id', 'is_deleted', 'is_archived'],
            'CREATE INDEX IF NOT EXISTS idx_equipment_active_loc_type'
            . ' ON tech_accounting.equipment (location_id, equipment_type, id)'
            . ' WHERE is_deleted = false AND is_archived = false'
        );
        $this->createIndexIfReady(
            'equipment',
            ['warranty_until', 'is_deleted', 'is_archived'],
            'CREATE INDEX IF NOT EXISTS idx_equipment_active_warranty'
            . ' ON tech_accounting.equipment (warranty_until)'
            . ' WHERE is_deleted = false AND is_archived = false AND warranty_until IS NOT NULL'
        );

        // equipment_links
        $this->createIndexIfReady(
            'equipment_links',
            ['child_equipment_id', 'link_type'],
            'CREATE INDEX IF NOT EXISTS idx_equipment_links_child_type'
            . ' ON tech_accounting.equipment_links (child_equipment_id, link_type)'
        );
        $this->createIndexIfReady(
            'equipment_links',
            ['parent_equipment_id', 'link_type', 'child_equipment_id'],
            'CREATE INDEX IF NOT EXISTS idx_equipment_links_parent_type'
            . ' ON tech_accounting.equipment_links (parent_equipment_id, link_type, child_equipment_id)'
        );

        // part_char_values
        $this->createIndexIfReady(
            'part_char_values',
            ['part_id', 'char_id', 'equipment_id', 'value_text', 'value_num'],
            'CREATE INDEX IF NOT EXISTS idx_pcv_part_char_eq'
            . ' ON tech_accounting.part_char_values (part_id, char_id, equipment_id)'
            . ' INCLUDE (value_text, value_num)'
        );

        // audit_events
        $this->createIndexIfReady(
            'audit_events',
            ['action_type', 'event_time'],
            'CREATE INDEX IF NOT EXISTS idx_audit_events_action_time'
            . ' ON tech_accounting.audit_events (action_type, event_time DESC)'
        );
        $this->createIndexIfReady(
            'audit_events',
            ['object_type', 'event_time'],
            'CREATE INDEX IF NOT EXISTS idx_audit_events_object_time'
            . ' ON tech_accounting.audit_events (object_type, event_time DESC)'
        );

        // work_tasks и work_task_history
        $this->createIndexIfReady(
            'work_tasks',
            ['status_id', 'updated_at', 'id', 'is_deleted'],
            'CREATE INDEX IF NOT EXISTS idx_work_tasks_active_status_updated'
            . ' ON tech_accounting.work_tasks (status_id, updated_at DESC, id DESC)'
            . ' WHERE is_deleted = false'
        );
        $this->createIndexIfReady(
            'work_tasks',
            ['created_at', 'is_deleted'],
            'CREATE INDEX IF NOT EXISTS idx_work_tasks_active_created'
            . ' ON tech_accounting.work_tasks (created_at DESC)'
            . ' WHERE is_deleted = false'
        );
        $this->createIndexIfReady(
            'work_tasks',
            ['executor_id', 'is_deleted'],
            'CREATE INDEX IF NOT EXISTS idx_work_tasks_active_executor'
            . ' ON tech_accounting.work_tasks (executor_id)'
            . ' WHERE is_deleted = false'
        );
        $this->createIndexIfReady(
            'work_task_history',
            ['work_task_id', 'changed_at', 'id'],
            'CREATE INDEX IF NOT EXISTS idx_work_task_history_task_changed'
            . ' ON tech_accounting.work_task_history (work_task_id, changed_at, id)'
        );

        // tasks
        $this->createIndexIfReady(
            'tasks',
            ['status_id', 'updated_at', 'id', 'is_deleted'],
            'CREATE INDEX IF NOT EXISTS idx_tasks_status_updated'
            . ' ON tech_accounting.tasks (status_id, updated_at DESC, id DESC)'
            . ' WHERE is_deleted = false'
        );
        $this->createIndexIfReady(
            'tasks',
            ['requester_id', 'updated_at', 'id', 'is_deleted'],
            'CREATE INDEX IF NOT EXISTS idx_tasks_requester_updated'
            . ' ON tech_accounting.tasks (requester_id, updated_at DESC, id DESC)'
            . ' WHERE is_deleted = false'
        );

        // licenses
        $this->createIndexIfReady(
            'licenses',
            ['valid_until', 'software_id', 'is_perpetual'],
            'CREATE INDEX IF NOT EXISTS idx_licenses_active_valid_until'
            . ' ON tech_accounting.licenses (valid_until, software_id)'
            . ' WHERE is_perpetual = false AND valid_until IS NOT NULL'
        );
        $this->createIndexIfReady(
            'licenses',
            ['software_id'],
            'CREATE INDEX IF NOT EXISTS idx_licenses_software_id'
            . ' ON tech_accounting.licenses (software_id)'
        );

        // equip_history
        $this->createIndexIfReady(
            'equip_history',
            ['event_type', 'changed_at', 'id'],
            'CREATE INDEX IF NOT EXISTS idx_equip_history_type_changed'
            . ' ON tech_accounting.equip_history (event_type, changed_at DESC, id DESC)'
        );

        // task_history
        $this->createIndexIfReady(
            'task_history',
            ['field_name', 'task_id', 'changed_at', 'new_value'],
            'CREATE INDEX IF NOT EXISTS idx_task_history_field_task'
            . ' ON tech_accounting.task_history (field_name, task_id, changed_at)'
            . ' INCLUDE (new_value)'
        );

        // locations
        $this->createIndexIfReady(
            'locations',
            ['location_type'],
            'CREATE INDEX IF NOT EXISTS idx_locations_type'
            . ' ON tech_accounting.locations (location_type)'
        );

        // equipment_software
        $this->createIndexIfReady(
            'equipment_software',
            ['license_id'],
            'CREATE INDEX IF NOT EXISTS idx_equipment_software_license'
            . ' ON tech_accounting.equipment_software (license_id)'
        );
        $this->createIndexIfReady(
            'equipment_software',
            ['equipment_id'],
            'CREATE INDEX IF NOT EXISTS idx_equipment_software_equipment'
            . ' ON tech_accounting.equipment_software (equipment_id)'
        );
    }

    private function createTrgmIndexes(string $trgmSchema): void
    {
        $opclass = $this->db->getSchema()->quoteSimpleTableName($trgmSchema) . '.gin_trgm_ops';

        $this->createIndexIfReady(
            'equipment',
            ['name'],
            'CREATE INDEX IF NOT EXISTS idx_equipment_name_trgm'
            . " ON tech_accounting.equipment USING gin (name {$opclass})"
        );
        $this->createIndexIfReady(
            'equipment',
            ['inventory_number'],
            'CREATE INDEX IF NOT EXISTS idx_equipment_inventory_number_trgm'
            . " ON tech_accounting.equipment USING gin (inventory_number {$opclass})"
        );
        $this->createIndexIfReady(
            'equipment',
            ['description'],
            'CREATE INDEX IF NOT EXISTS idx_equipment_description_trgm'
            . " ON tech_accounting.equipment USING gin (description {$opclass})"
        );
        $this->createIndexIfReady(
            'part_char_values',
            ['value_text', 'value_num'],
            'CREATE INDEX IF NOT EXISTS idx_pcv_value_trgm'
            . " ON tech_accounting.part_char_values USING gin ((COALESCE(value_text, value_num::text)) {$opclass})"
        );
    }

    private function ensurePgTrgmSchema(): ?string
    {
        $schema = $this->findPgTrgmSchema();
        if ($schema !== null) {
            return $schema;
        }

        $inTransaction = $this->db->getTransaction() !== null;
        try {
            if ($inTransaction) {
                $this->db->createCommand('SAVEPOINT sp_create_pg_trgm')->execute();
            }
            $this->execute('CREATE EXTENSION IF NOT EXISTS pg_trgm');
            if ($inTransaction) {
                $this->db->createCommand('RELEASE SAVEPOINT sp_create_pg_trgm')->execute();
            }
        } catch (\Throwable $e) {
            if ($inTransaction) {
                try {
                    $this->db->createCommand('ROLLBACK TO SAVEPOINT sp_create_pg_trgm')->execute();
                    $this->db->createCommand('RELEASE SAVEPOINT sp_create_pg_trgm')->execute();
                } catch (\Throwable $rollbackError) {
                    // Игнорируем вторичную ошибку отката savepoint.
                }
            }
            echo '    > Предупреждение: не удалось подключить расширение pg_trgm: ' . $e->getMessage() . "\n";
        }

        return $this->findPgTrgmSchema();
    }

    private function findPgTrgmSchema(): ?string
    {
        $schema = $this->db->createCommand(
            "SELECT n.nspname
            FROM pg_extension e
            JOIN pg_namespace n ON n.oid = e.extnamespace
            WHERE e.extname = 'pg_trgm'
            LIMIT 1"
        )->queryScalar();

        return is_string($schema) && $schema !== '' ? $schema : null;
    }

    private function dropIndexIfNotConstraint(string $indexName): void
    {
        $isConstraintIndex = (bool) $this->db->createCommand(
            "SELECT EXISTS (
                SELECT 1
                FROM pg_class c
                JOIN pg_namespace n ON n.oid = c.relnamespace
                LEFT JOIN pg_constraint con ON con.conindid = c.oid
                LEFT JOIN pg_index idx ON idx.indexrelid = c.oid
                WHERE n.nspname = 'tech_accounting'
                  AND c.relkind = 'i'
                  AND c.relname = :name
                  AND (con.oid IS NOT NULL OR COALESCE(idx.indisprimary, false))
            )",
            [':name' => $indexName]
        )->queryScalar();

        if ($isConstraintIndex) {
            echo "    > Пропуск удаления индекса tech_accounting.{$indexName}: привязан к CONSTRAINT/PK.\n";
            return;
        }

        $this->execute('DROP INDEX IF EXISTS tech_accounting.' . $this->db->quoteColumnName($indexName));
    }

    /**
     * @param string[] $requiredColumns
     */
    private function createIndexIfReady(string $tableName, array $requiredColumns, string $sql): void
    {
        $schema = $this->db->getTableSchema('tech_accounting.' . $tableName, true);
        if ($schema === null) {
            echo "    > Таблица tech_accounting.{$tableName} не найдена, индекс пропущен.\n";
            return;
        }

        foreach ($requiredColumns as $column) {
            if (!isset($schema->columns[$column])) {
                echo "    > Столбец tech_accounting.{$tableName}.{$column} не найден, индекс пропущен.\n";
                return;
            }
        }

        $this->execute($sql);
    }
}
