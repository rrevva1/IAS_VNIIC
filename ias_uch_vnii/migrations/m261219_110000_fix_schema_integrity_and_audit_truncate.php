<?php

use yii\db\Migration;

/**
 * Восстановление целостности схемы tech_accounting:
 * 1) Дедупликация и добавление PRIMARY KEY / UNIQUE(name) / sequence для equipment_types.
 * 2) Защита таблицы audit_events от очистки через TRUNCATE (BEFORE TRUNCATE trigger).
 */
class m261219_110000_fix_schema_integrity_and_audit_truncate extends Migration
{
    private const EQUIPMENT_TYPES_TABLE = 'tech_accounting.equipment_types';
    private const EQUIPMENT_TYPES_SEQ = 'tech_accounting.equipment_types_id_seq';
    private const AUDIT_EVENTS_TABLE = 'tech_accounting.audit_events';

    public function safeUp()
    {
        $this->fixEquipmentTypesIntegrity();
        $this->protectAuditEventsFromTruncate();
    }

    public function safeDown()
    {
        if ($this->tableExists('equipment_types')) {
            // PRIMARY KEY и исправленные ID в equipment_types намеренно сохраняются при откате,
            // чтобы не нарушать целостность справочника.
        }

        if ($this->tableExists('audit_events')) {
            $this->execute(
                'DROP TRIGGER IF EXISTS trg_audit_events_no_truncate ON ' . self::AUDIT_EVENTS_TABLE
            );
        }
    }

    private function fixEquipmentTypesIntegrity(): void
    {
        if (!$this->tableExists('equipment_types')) {
            echo "    > Таблица tech_accounting.equipment_types не найдена, шаг пропущен.\n";
            return;
        }

        $hasPrimaryKey = (bool) $this->db->createCommand(
            "SELECT EXISTS (
                SELECT 1
                FROM pg_constraint
                WHERE conrelid = 'tech_accounting.equipment_types'::regclass
                  AND contype = 'p'
            )"
        )->queryScalar();

        if (!$hasPrimaryKey) {
            // 1. Удаляем точные дубликаты по name (оставляя наиболее раннюю запись по id, ctid).
            $this->deduplicateEquipmentTypeNames();

            // 2. Перенумеровываем дублирующиеся и NULL id с MAX(id) + 1, не теряя ни одного типа техники.
            $this->execute(
                "WITH max_id AS (
                    SELECT COALESCE(MAX(id), 0) AS val
                    FROM " . self::EQUIPMENT_TYPES_TABLE . "
                ),
                ranked AS (
                    SELECT ctid,
                           id,
                           CASE
                               WHEN id IS NULL THEN 2
                               ELSE ROW_NUMBER() OVER (PARTITION BY id ORDER BY ctid)
                           END AS rn
                    FROM " . self::EQUIPMENT_TYPES_TABLE . "
                ),
                to_fix AS (
                    SELECT ctid,
                           (SELECT val FROM max_id)
                               + ROW_NUMBER() OVER (ORDER BY id NULLS LAST, ctid) AS new_id
                    FROM ranked
                    WHERE rn > 1
                )
                UPDATE " . self::EQUIPMENT_TYPES_TABLE . " AS et
                SET id = to_fix.new_id
                FROM to_fix
                WHERE et.ctid = to_fix.ctid"
            );

            // 3. Фиксируем NOT NULL и PRIMARY KEY (id).
            $this->execute(
                'ALTER TABLE ' . self::EQUIPMENT_TYPES_TABLE . ' ALTER COLUMN id SET NOT NULL'
            );
            $this->execute(
                'ALTER TABLE ' . self::EQUIPMENT_TYPES_TABLE . ' ADD CONSTRAINT equipment_types_pkey PRIMARY KEY (id)'
            );
        }

        // 4. Гарантируем наличие sequence, привязку к столбцу id и синхронизацию с MAX(id).
        $this->execute('CREATE SEQUENCE IF NOT EXISTS ' . self::EQUIPMENT_TYPES_SEQ);
        $this->execute(
            'ALTER TABLE ' . self::EQUIPMENT_TYPES_TABLE
            . " ALTER COLUMN id SET DEFAULT nextval('" . self::EQUIPMENT_TYPES_SEQ . "'::regclass)"
        );
        $this->execute(
            'ALTER SEQUENCE ' . self::EQUIPMENT_TYPES_SEQ
            . ' OWNED BY ' . self::EQUIPMENT_TYPES_TABLE . '.id'
        );
        $this->execute(
            "SELECT setval(
                '" . self::EQUIPMENT_TYPES_SEQ . "',
                GREATEST(COALESCE((SELECT MAX(id) FROM " . self::EQUIPMENT_TYPES_TABLE . "), 1), 1),
                (SELECT COUNT(*) > 0 FROM " . self::EQUIPMENT_TYPES_TABLE . ")
            )"
        );

        // 5. Добавляем UNIQUE (name) (uq_equipment_types_name), если уникального ограничения на name ещё нет.
        $hasUniqueName = (bool) $this->db->createCommand(
            "SELECT EXISTS (
                SELECT 1
                FROM pg_constraint c
                WHERE c.conrelid = 'tech_accounting.equipment_types'::regclass
                  AND c.contype = 'u'
                  AND (
                      c.conname = 'uq_equipment_types_name'
                      OR pg_get_constraintdef(c.oid) = 'UNIQUE (name)'
                  )
            ) OR EXISTS (
                SELECT 1
                FROM pg_class i
                JOIN pg_namespace n ON n.oid = i.relnamespace
                WHERE n.nspname = 'tech_accounting'
                  AND i.relkind = 'i'
                  AND i.relname = 'uq_equipment_types_name'
            )"
        )->queryScalar();

        if (!$hasUniqueName) {
            $this->deduplicateEquipmentTypeNames();
            $this->execute(
                'ALTER TABLE ' . self::EQUIPMENT_TYPES_TABLE
                . ' ADD CONSTRAINT uq_equipment_types_name UNIQUE (name)'
            );
        }
    }

    private function deduplicateEquipmentTypeNames(): void
    {
        $this->execute(
            "DELETE FROM " . self::EQUIPMENT_TYPES_TABLE . " AS et
            USING (
                SELECT ctid,
                       ROW_NUMBER() OVER (PARTITION BY name ORDER BY id NULLS LAST, ctid) AS rn
                FROM " . self::EQUIPMENT_TYPES_TABLE . "
                WHERE name IS NOT NULL
            ) AS dup
            WHERE et.ctid = dup.ctid
              AND dup.rn > 1"
        );
    }

    private function protectAuditEventsFromTruncate(): void
    {
        if (!$this->tableExists('audit_events')) {
            echo "    > Таблица tech_accounting.audit_events не найдена, триггер не создан.\n";
            return;
        }

        $funcExists = (bool) $this->db->createCommand(
            "SELECT EXISTS (
                SELECT 1
                FROM pg_proc p
                JOIN pg_namespace n ON n.oid = p.pronamespace
                WHERE n.nspname = 'tech_accounting'
                  AND p.proname = 'prevent_update_delete'
                  AND pg_get_function_identity_arguments(p.oid) = ''
            )"
        )->queryScalar();

        if (!$funcExists) {
            echo "    > Функция tech_accounting.prevent_update_delete() не найдена, триггер TRUNCATE пропущен.\n";
            return;
        }

        $this->execute(
            'DROP TRIGGER IF EXISTS trg_audit_events_no_truncate ON ' . self::AUDIT_EVENTS_TABLE
        );
        $this->execute(
            'CREATE TRIGGER trg_audit_events_no_truncate'
            . ' BEFORE TRUNCATE ON ' . self::AUDIT_EVENTS_TABLE
            . ' FOR EACH STATEMENT EXECUTE FUNCTION tech_accounting.prevent_update_delete()'
        );
    }

    private function tableExists(string $tableName): bool
    {
        return (bool) $this->db->createCommand(
            "SELECT to_regclass(:table) IS NOT NULL",
            [':table' => 'tech_accounting.' . $tableName]
        )->queryScalar();
    }
}
