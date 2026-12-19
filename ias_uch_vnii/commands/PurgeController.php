<?php

namespace app\commands;

use Yii;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\helpers\Console;

/**
 * Очистка операционных данных БД с сохранением учётной записи администратора.
 */
class PurgeController extends Controller
{
    /** @var bool Подтверждение выполнения (без флага команда только предупреждает). */
    public $force = false;

    /** @var string|null Логин сохраняемого администратора */
    public $adminUsername = 'admin';

    public function options($actionID)
    {
        return array_merge(parent::options($actionID), ['force', 'adminUsername']);
    }

    public function optionAliases()
    {
        return ['f' => 'force'];
    }

    public function beforeAction($action)
    {
        if (!defined('YII_ENV_DEV') || !YII_ENV_DEV) {
            throw new \yii\console\Exception('Команда purge запрещена вне окружения dev (YII_ENV_DEV).');
        }

        return parent::beforeAction($action);
    }

    /**
     * Удаляет все операционные данные, кроме учётной записи администратора, журнала аудита и справочников.
     *
     * php yii purge/keep-admin --force=1
     */
    public function actionKeepAdmin(): int
    {
        if (!defined('YII_ENV_DEV') || !YII_ENV_DEV) {
            $this->stderr("Команда purge/keep-admin запрещена вне окружения dev (YII_ENV_DEV).\n", Console::FG_RED);
            return ExitCode::UNAVAILABLE;
        }

        if (!$this->force) {
            $this->stdout("ВНИМАНИЕ: будут удалены все пользователи (кроме администратора),\n", Console::FG_YELLOW);
            $this->stdout("оборудование, заявки, карточки и прочие операционные данные.\n", Console::FG_YELLOW);
            $this->stdout("Журнал аудита (audit_events) и справочники (роли, статусы, типы техники и т.п.) сохраняются.\n\n");
            $this->stdout("Для запуска:\n  php yii purge/keep-admin --force=1\n");
            return ExitCode::OK;
        }

        $db = Yii::$app->db;
        $adminId = $this->resolveAdminUserId();
        if ($adminId === null) {
            $this->stdout("Администратор не найден. Создаём учётную запись admin...\n", Console::FG_YELLOW);
            $adminId = $this->createInitialAdmin();
            if ($adminId === null) {
                $this->stderr("Не удалось создать администратора. Проверьте наличие роли admin в таблице roles.\n", Console::FG_RED);
                return ExitCode::DATAERR;
            }
        }

        $transaction = $db->beginTransaction();
        try {
            $deleted = $this->purgeOperationalTables();

            $usersRemoved = $db->createCommand(
                'DELETE FROM {{%user_roles}} WHERE user_id <> :id',
                [':id' => $adminId]
            )->execute();
            $usersRemoved += $db->createCommand(
                'DELETE FROM {{%users}} WHERE id <> :id',
                [':id' => $adminId]
            )->execute();

            $this->ensureAdminRole($adminId);
            $this->resetSequences();

            $transaction->commit();

            $this->stdout("Готово.\n", Console::FG_GREEN);
            $this->stdout("Сохранён пользователь id={$adminId} (логин: {$this->adminUsername}).\n");
            $this->stdout("Очищено таблиц: " . count($deleted) . ", удалено прочих пользователей/связей: {$usersRemoved}.\n");
            return ExitCode::OK;
        } catch (\Throwable $e) {
            $transaction->rollBack();
            $this->stderr('Ошибка: ' . $e->getMessage() . "\n", Console::FG_RED);
            return ExitCode::UNSPECIFIED_ERROR;
        }
    }

    private function resolveAdminUserId(): ?int
    {
        $db = Yii::$app->db;
        $username = trim((string) $this->adminUsername);
        if ($username !== '') {
            $id = $db->createCommand(
                'SELECT id FROM {{%users}} WHERE username = :u AND COALESCE(is_deleted, false) = false LIMIT 1',
                [':u' => $username]
            )->queryScalar();
            if ($id) {
                return (int) $id;
            }
        }

        $id = $db->createCommand(
            "SELECT u.id
             FROM {{%users}} u
             INNER JOIN {{%user_roles}} ur ON ur.user_id = u.id AND ur.is_active = true AND ur.revoked_at IS NULL
             INNER JOIN {{%roles}} r ON r.id = ur.role_id AND r.role_code = 'admin'
             WHERE COALESCE(u.is_deleted, false) = false
             ORDER BY u.id
             LIMIT 1"
        )->queryScalar();
        if ($id) {
            return (int) $id;
        }

        $id = $db->createCommand(
            "SELECT id FROM {{%users}}
             WHERE lower(trim(full_name)) IN ('администратор', 'administrator')
               AND COALESCE(is_deleted, false) = false
             ORDER BY id
             LIMIT 1"
        )->queryScalar();

        return $id ? (int) $id : null;
    }

    private function createInitialAdmin(): ?int
    {
        $db = Yii::$app->db;
        $envPassword = getenv('INITIAL_ADMIN_PASSWORD');
        $isGenerated = ($envPassword === false || $envPassword === '');
        $initialPassword = $isGenerated
            ? Yii::$app->security->generateRandomString(16)
            : (string) $envPassword;

        $passwordHash = Yii::$app->security->generatePasswordHash($initialPassword);
        $db->createCommand()->insert('{{%users}}', [
            'username' => 'admin',
            'full_name' => 'Администратор',
            'email' => 'admin@local',
            'password_hash' => $passwordHash,
            'is_active' => true,
            'is_locked' => false,
            'is_deleted' => false,
        ])->execute();

        $adminId = (int) $db->getLastInsertID('users_id_seq');
        $this->adminUsername = 'admin';
        $this->ensureAdminRole($adminId);

        if ($isGenerated) {
            $this->stdout("Создан администратор admin. Сгенерированный пароль: {$initialPassword}\n", Console::FG_YELLOW);
            $this->stdout("Немедленно смените пароль после первого входа.\n", Console::FG_YELLOW);
        } else {
            $this->stdout("Создан администратор admin (пароль задан через INITIAL_ADMIN_PASSWORD).\n", Console::FG_YELLOW);
        }

        return $adminId;
    }

    private function ensureAdminRole(int $adminId): void
    {
        $db = Yii::$app->db;
        $roleId = $db->createCommand(
            "SELECT id FROM {{%roles}} WHERE role_code = 'admin' LIMIT 1"
        )->queryScalar();
        if (!$roleId) {
            return;
        }

        $hasRole = $db->createCommand(
            'SELECT 1 FROM {{%user_roles}}
             WHERE user_id = :uid AND role_id = :rid AND is_active = true AND revoked_at IS NULL
             LIMIT 1',
            [':uid' => $adminId, ':rid' => $roleId]
        )->queryScalar();
        if ($hasRole) {
            return;
        }

        $db->createCommand()->insert('{{%user_roles}}', [
            'user_id' => $adminId,
            'role_id' => (int) $roleId,
            'is_active' => true,
            'assigned_at' => date('Y-m-d H:i:s'),
        ])->execute();
    }

    /**
     * @return array<string, int> table => rows before purge
     */
    private function purgeOperationalTables(): array
    {
        $db = Yii::$app->db;
        $tables = [
            'import_errors',
            'import_runs',
            'equipment_import_logs',
            'task_attachments',
            'task_equipment',
            'task_history',
            'equip_history',
            'part_char_values',
            'equipment_links',
            'equipment_software',
            'licenses',
            'user_equipment_cards',
            'tasks',
            'desk_attachments',
            'nsi_change_log',
            'equipment',
            'locations',
            'software',
        ];

        $result = [];
        $existing = [];
        foreach ($tables as $table) {
            if ($db->getTableSchema($table, true) === null) {
                continue;
            }
            $count = (int) $db->createCommand("SELECT COUNT(*) FROM {{%{$table}}}")->queryScalar();
            if ($count > 0) {
                $result[$table] = $count;
                $existing[] = '{{%' . $table . '}}';
            }
        }

        if ($existing !== []) {
            $sql = 'TRUNCATE TABLE ' . implode(', ', $existing) . ' RESTART IDENTITY CASCADE';
            $db->createCommand($sql)->execute();
        }

        return $result;
    }

    private function resetSequences(): void
    {
        $db = Yii::$app->db;
        $tables = [
            'users',
            'equipment',
            'tasks',
            'locations',
            'desk_attachments',
            'part_char_values',
            'equip_history',
            'task_history',
            'task_equipment',
            'task_attachments',
            'import_runs',
            'import_errors',
            'software',
            'licenses',
            'user_equipment_cards',
            'equipment_links',
            'equipment_import_logs',
        ];

        foreach ($tables as $table) {
            if ($db->getTableSchema($table, true) === null) {
                continue;
            }
            $seq = $db->createCommand("SELECT pg_get_serial_sequence(:t, 'id')", [':t' => 'tech_accounting.' . $table])->queryScalar();
            if (!$seq) {
                continue;
            }
            $maxId = (int) $db->createCommand("SELECT COALESCE(MAX(id), 0) FROM {{%{$table}}}")->queryScalar();
            $next = $maxId > 0 ? $maxId : 1;
            $db->createCommand("SELECT setval(:seq, :next, :isCalled)", [
                ':seq' => $seq,
                ':next' => $next,
                ':isCalled' => $maxId > 0,
            ])->execute();
        }
    }
}
