<?php

namespace tests\unit\security;

use app\models\entities\DeskAttachments;
use app\models\entities\Equipment;
use app\models\entities\EquipmentDelivery;
use app\models\entities\Tasks;
use app\models\entities\Users;
use Codeception\Test\Unit;
use InvalidArgumentException;
use Yii;

/**
 * Тесты защиты от Path Traversal (DeskAttachments) и Mass Assignment / валидации моделей
 * (Users, EquipmentDelivery, Tasks, Equipment).
 */
class AttachmentAndModelSecurityTest extends Unit
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function maliciousAttachmentPathsProvider(): array
    {
        return [
            'unix_relative_traversal' => ['../../etc/passwd'],
            'windows_relative_traversal' => ['..\\config\\db.php'],
            'uploads_prefix_unix_traversal' => ['/uploads/tasks/../../config/db.php'],
            'uploads_prefix_windows_traversal' => ['/uploads/tasks/..\\..\\config\\db.php'],
            'null_byte_injection' => ["/uploads/tasks/report.pdf\0.png"],
            'outside_uploads_unix' => ['/etc/passwd'],
            'outside_uploads_windows_drive' => ['C:\\Windows\\win.ini'],
            'colon_inside_relative_path' => ['/uploads/C:/evil.txt'],
            'dot_segment' => ['/uploads/tasks/./secret.txt'],
            'double_dot_segment' => ['/uploads/tasks/..'],
            'empty_path' => [''],
        ];
    }

    /**
     * @dataProvider maliciousAttachmentPathsProvider
     */
    public function testDeskAttachmentsRejectsPathTraversalAndUnsafePaths(string $maliciousPath): void
    {
        $thrown = false;
        try {
            DeskAttachments::resolveStoragePath($maliciousPath);
        } catch (InvalidArgumentException $e) {
            $thrown = true;
        }

        $this->assertTrue(
            $thrown,
            'DeskAttachments::resolveStoragePath() должен отклонять небезопасный путь: ' . $maliciousPath
        );

        $attachment = new DeskAttachments();
        $attachment->storage_path = $maliciousPath;
        $this->assertFalse(
            $attachment->fileExists(),
            'DeskAttachments::fileExists() должен безопасно возвращать false для пути обхода каталогов.'
        );
        $this->assertFalse(
            $attachment->deleteFile(),
            'DeskAttachments::deleteFile() должен безопасно возвращать false для пути обхода каталогов.'
        );
    }

    public function testDeskAttachmentsAcceptsSafePathInsideUploadsAndRejectsBadCategory(): void
    {
        $resolved = DeskAttachments::resolveStoragePath('/uploads/safe_security_check.txt');
        $uploadsReal = realpath(Yii::getAlias('@uploads'));

        $this->assertNotFalse($uploadsReal);
        $this->assertStringStartsWith(
            strtolower(rtrim($uploadsReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR),
            strtolower($resolved),
            'Разрешённый путь должен находиться строго внутри каталога @uploads.'
        );

        foreach (['../config', 'tasks/../../etc', 'bad\\cat', ''] as $badCategory) {
            $thrown = false;
            try {
                DeskAttachments::ensureUploadDirectory($badCategory);
            } catch (InvalidArgumentException $e) {
                $thrown = true;
            }
            $this->assertTrue($thrown, 'ensureUploadDirectory должен отклонять небезопасную категорию: ' . $badCategory);
        }
    }

    public function testUsersModelProtectsPrivilegedAndInternalAttributesFromMassAssignment(): void
    {
        // Сценарий ownProfile: пользователь НЕ может повысить роль, сменить password_hash или флаги блокировки
        $ownProfileUser = new Users();
        $ownProfileUser->setScenario('ownProfile');
        $ownProfileUser->username = 'regular_user';
        $ownProfileUser->full_name = 'Иванов Иван Иванович';
        $ownProfileUser->password_hash = '$2y$13$existingHashValue';
        $ownProfileUser->is_active = true;
        $ownProfileUser->is_locked = false;
        $ownProfileUser->is_deleted = false;

        $ownSafe = $ownProfileUser->safeAttributes();
        $this->assertSame(['phone', 'room', 'password_plain', 'password_confirm'], $ownSafe);
        $this->assertNotContains('role_id', $ownSafe);
        $this->assertNotContains('roles_id', $ownSafe);
        $this->assertNotContains('password_hash', $ownSafe);
        $this->assertNotContains('auth_key', $ownSafe);
        $this->assertNotContains('is_locked', $ownSafe);
        $this->assertNotContains('is_deleted', $ownSafe);

        $ownProfileUser->load([
            'role_id' => 1,
            'roles_id' => 1,
            'password_hash' => '$2y$13$hijackedHash',
            'auth_key' => 'hijacked_key',
            'is_locked' => true,
            'is_deleted' => true,
            'username' => 'admin_hijack',
            'full_name' => 'Подмена ФИО',
            'phone' => '4-12',
            'room' => '305',
        ], '');

        $this->assertNull($ownProfileUser->role_id, 'В сценарии ownProfile role_id не должен назначаться массово.');
        $this->assertSame('$2y$13$existingHashValue', $ownProfileUser->password_hash);
        $this->assertFalse((bool) $ownProfileUser->is_locked);
        $this->assertFalse((bool) $ownProfileUser->is_deleted);
        $this->assertSame('regular_user', $ownProfileUser->username);
        $this->assertSame('4-12', $ownProfileUser->phone);
        $this->assertSame('305', $ownProfileUser->room);

        // В сценариях create/update (админских) внутренние атрибуты всё равно защищены от массового присвоения
        foreach ([Users::SCENARIO_DEFAULT, 'create', 'update'] as $scenario) {
            $user = new Users();
            $user->setScenario($scenario);
            $safe = $user->safeAttributes();
            $this->assertNotContains('password_hash', $safe, "password_hash не должен быть safe в сценарии {$scenario}");
            $this->assertNotContains('auth_key', $safe, "auth_key не должен быть safe в сценарии {$scenario}");
            $this->assertNotContains('roles_id', $safe, "roles_id не должен быть safe в сценарии {$scenario}");
            $this->assertNotContains('failed_login_attempts', $safe, "failed_login_attempts не должен быть safe в сценарии {$scenario}");
            $this->assertNotContains('lock_until', $safe, "lock_until не должен быть safe в сценарии {$scenario}");

            $user->password_hash = '$2y$13$untouchedHash';
            $user->load([
                'password_hash' => '$2y$13$overwrittenHash',
                'roles_id' => 1,
                'auth_key' => 'evil_key',
                'failed_login_attempts' => 999,
            ], '');
            $this->assertSame('$2y$13$untouchedHash', $user->password_hash);
        }
    }

    public function testEquipmentDeliveryProtectsStatusAndAuditFieldsFromMassAssignment(): void
    {
        $delivery = new EquipmentDelivery();
        $delivery->setScenario(EquipmentDelivery::SCENARIO_HEADER);
        $delivery->status = EquipmentDelivery::STATUS_DRAFT;

        $headerSafe = $delivery->safeAttributes();
        $this->assertSame(['name', 'supplier', 'delivery_date', 'warehouse_location_id', 'notes'], $headerSafe);
        $this->assertNotContains('status', $headerSafe);
        $this->assertNotContains('posted_at', $headerSafe);
        $this->assertNotContains('created_by', $headerSafe);

        $delivery->load([
            'name' => 'Поставка ПК №1',
            'delivery_date' => '2026-04-15',
            'status' => EquipmentDelivery::STATUS_POSTED,
            'posted_at' => '2026-04-15 12:00:00',
            'created_by' => 1,
        ], '');

        $this->assertSame('Поставка ПК №1', $delivery->name);
        $this->assertSame(
            EquipmentDelivery::STATUS_DRAFT,
            $delivery->status,
            'В сценарии header поле status не должно переводиться в posted через load().'
        );
        $this->assertNull($delivery->created_by, 'В сценарии header created_by не должен назначаться массово.');

        // Проверка валидации формата даты и допустимого статуса
        $invalidDelivery = new EquipmentDelivery();
        $invalidDelivery->load([
            'name' => '',
            'delivery_date' => '15/04/2026',
            'status' => 'arbitrary_status',
        ], '');
        $this->assertFalse($invalidDelivery->validate());
        $this->assertTrue($invalidDelivery->hasErrors('name'));
        $this->assertTrue($invalidDelivery->hasErrors('delivery_date'));
        $this->assertTrue($invalidDelivery->hasErrors('status'));
    }

    public function testTasksAndEquipmentMassAssignmentAndValidationRules(): void
    {
        // Tasks: пользовательский сценарий запрещает массовое присвоение status_id, requester_id, executor_id, priority, comment
        $task = new Tasks();
        $task->setScenario(Tasks::SCENARIO_USER_CREATE);
        $userSafe = $task->safeAttributes();
        $this->assertNotContains('status_id', $userSafe);
        $this->assertNotContains('requester_id', $userSafe);
        $this->assertNotContains('executor_id', $userSafe);
        $this->assertNotContains('priority', $userSafe);
        $this->assertNotContains('comment', $userSafe);
        $this->assertNotContains('closed_at', $userSafe);

        $task->load([
            'title' => 'Не работает принтер',
            'description' => 'Замятие бумаги',
            'status_id' => 99,
            'requester_id' => 1,
            'executor_id' => 1,
            'priority' => 'critical',
            'comment' => 'Поддельный комментарий исполнителя',
        ], '');

        $this->assertSame('Не работает принтер', $task->title);
        $this->assertNull($task->status_id);
        $this->assertNull($task->requester_id);
        $this->assertNull($task->executor_id);
        $this->assertNull($task->priority);
        $this->assertNull($task->comment);

        // Tasks: валидация обязательных полей и недопустимых значений
        $invalidTask = new Tasks();
        $invalidTask->load([
            'status_id' => 'not-an-int',
            'requester_id' => 'abc',
            'priority' => 'ultra_critical',
            'request_category' => 'unknown_category',
            'equipment_ids' => ['not-int'],
        ], '');
        $this->assertFalse($invalidTask->validate());
        $this->assertTrue($invalidTask->hasErrors('description'));
        $this->assertTrue($invalidTask->hasErrors('status_id'));
        $this->assertTrue($invalidTask->hasErrors('requester_id'));
        $this->assertTrue($invalidTask->hasErrors('priority'));
        $this->assertTrue($invalidTask->hasErrors('request_category'));
        $this->assertTrue($invalidTask->hasErrors('equipment_ids'));

        // Equipment: обязательные поля, типы и диапазоны
        $invalidEq = new Equipment();
        $this->assertNotContains('id', $invalidEq->safeAttributes());
        $invalidEq->load([
            'id' => 999999,
            'name' => '',
            'status_id' => 'invalid_int',
            'warranty_years' => -5,
            'accounting_category' => 'invalid_category',
        ], '');
        $this->assertNull($invalidEq->id, 'Первичный ключ id не должен назначаться массово.');
        $this->assertFalse($invalidEq->validate());
        $this->assertTrue($invalidEq->hasErrors('name'));
        $this->assertTrue($invalidEq->hasErrors('status_id'));
        $this->assertTrue($invalidEq->hasErrors('inventory_number'));
        $this->assertTrue($invalidEq->hasErrors('location_name'));
        $this->assertTrue($invalidEq->hasErrors('warranty_years'));
        $this->assertTrue($invalidEq->hasErrors('accounting_category'));
    }
}
