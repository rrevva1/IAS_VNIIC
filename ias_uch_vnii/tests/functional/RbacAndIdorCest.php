<?php

use app\components\EquipmentSecretService;
use app\models\dictionaries\Roles;
use app\models\entities\Equipment;
use app\models\entities\Tasks;
use app\models\entities\Users;
use yii\helpers\Url;

/**
 * Функциональные тесты RBAC и защиты от IDOR для ролей Гость, Пользователь и Администратор.
 */
class RbacAndIdorCest
{
    private function findAdminUser(): Users
    {
        /** @var Users|null $admin */
        $admin = Users::find()
            ->alias('u')
            ->innerJoin('user_roles ur', 'ur.user_id = u.id AND ur.is_active = true AND ur.revoked_at IS NULL')
            ->innerJoin('roles r', 'r.id = ur.role_id')
            ->where([
                'u.is_active' => true,
                'u.is_deleted' => false,
                'u.is_locked' => false,
                'r.role_code' => 'admin',
            ])
            ->andWhere(['or', ['u.lock_until' => null], ['<=', 'u.lock_until', new \yii\db\Expression('NOW()')]])
            ->orderBy(['u.id' => SORT_ASC])
            ->one();

        if ($admin === null) {
            throw new \RuntimeException('В тестовой БД не найден активный администратор (role_code=admin).');
        }

        return $admin;
    }

    /**
     * Возвращает активного обычного пользователя (role_code=user и без ролей admin/operator).
     */
    private function findOrCreateRegularUser(): Users
    {
        /** @var Users[] $candidates */
        $candidates = Users::find()
            ->alias('u')
            ->innerJoin('user_roles ur', 'ur.user_id = u.id AND ur.is_active = true AND ur.revoked_at IS NULL')
            ->innerJoin('roles r', 'r.id = ur.role_id')
            ->where([
                'u.is_active' => true,
                'u.is_deleted' => false,
                'u.is_locked' => false,
                'r.role_code' => 'user',
            ])
            ->andWhere(['or', ['u.lock_until' => null], ['<=', 'u.lock_until', new \yii\db\Expression('NOW()')]])
            ->orderBy(['u.id' => SORT_ASC])
            ->limit(20)
            ->all();

        foreach ($candidates as $candidate) {
            if ($candidate->isRegularUser() && !$candidate->isAdministrator() && !$candidate->isSupportStaff()) {
                return $candidate;
            }
        }

        // Резервный вариант внутри откатываемой транзакции Codeception
        $userRole = Roles::findOne(['role_code' => 'user']);
        if ($userRole === null) {
            throw new \RuntimeException('В справочнике roles не найдена роль user.');
        }

        $temp = new Users();
        $temp->full_name = 'Тестовый Пользователь RBAC';
        $temp->username = 'test_rbac_user_' . bin2hex(random_bytes(4));
        $temp->email = $temp->username . '@example.local';
        $temp->setPassword('TempPass123!');
        $temp->is_active = true;
        $temp->is_locked = false;
        $temp->is_deleted = false;
        if (!$temp->save(false)) {
            throw new \RuntimeException('Не удалось создать временного обычного пользователя.');
        }
        $temp->assignRole((int) $userRole->id);

        return $temp;
    }

    public function guestCannotAccessProtectedRoutes(FunctionalTester $I): void
    {
        // Главная страница перенаправляет гостя на форму входа
        $I->stopFollowingRedirects();
        try {
            $I->amOnRoute('site/index');
            $I->seeResponseCodeIsRedirection();
            $I->dontSeeResponseCodeIs(200);

            // Защищённые разделы: гость никогда не получает 200 OK с защищёнными данными (403 или 302 на login)
            $protectedRoutes = [
                'arm/index',
                'audit/index',
                'inventory/index',
                'delivery/index',
                'users/index',
            ];

            foreach ($protectedRoutes as $route) {
                $I->amOnRoute($route);
                $I->dontSeeResponseCodeIs(200);
                $statusCode = Yii::$app->response->statusCode;
                $I->assertContains(
                    $statusCode,
                    [302, 403],
                    "Гость на маршруте '{$route}' должен получить 302 или 403, получено {$statusCode}."
                );
            }
        } finally {
            $I->startFollowingRedirects();
        }
    }

    public function regularUserIsDeniedAdminAndSupportRoutes(FunctionalTester $I): void
    {
        $regularUser = $this->findOrCreateRegularUser();
        $I->assertTrue($regularUser->isRegularUser());
        $I->assertFalse($regularUser->isAdministrator());
        $I->assertFalse($regularUser->isSupportStaff());

        $I->amLoggedInAs($regularUser);

        $forbiddenGetRoutes = [
            'audit/index',
            'audit/export-xlsx',
            'audit/export-csv',
            'users/index',
            'inventory/index',
            'delivery/index',
            'arm/export-fleet-summary',
        ];

        foreach ($forbiddenGetRoutes as $route) {
            $I->amOnRoute($route);
            $I->seeResponseCodeIs(403);
        }
    }

    public function regularUserCannotAccessOtherUsersEquipmentOrSecretsIdor(FunctionalTester $I): void
    {
        $regularUser = $this->findOrCreateRegularUser();
        $I->amLoggedInAs($regularUser);

        /** @var Equipment|null $otherEquipment */
        $otherEquipment = Equipment::find()
            ->where(['is_deleted' => false])
            ->andWhere([
                'or',
                ['responsible_user_id' => null],
                ['!=', 'responsible_user_id', (int) $regularUser->id],
            ])
            ->orderBy(['id' => SORT_ASC])
            ->one();

        $I->assertNotNull($otherEquipment, 'В БД должна существовать единица техники другого пользователя.');

        // IDOR на паспорт чужого оборудования
        $I->amOnRoute('arm/passport', ['id' => (int) $otherEquipment->id, 'format' => 'html']);
        $I->seeResponseCodeIs(403);

        // Попытка раскрытия секрета оборудования обычным пользователем (POST)
        $I->sendAjaxPostRequest(Url::to(['arm/reveal-secret', 'id' => (int) $otherEquipment->id]));
        $I->seeResponseCodeIs(403);
    }

    public function regularUserCannotViewOtherUsersTaskIdor(FunctionalTester $I): void
    {
        $regularUser = $this->findOrCreateRegularUser();
        $I->amLoggedInAs($regularUser);

        /** @var Tasks|null $otherTask */
        $otherTask = Tasks::find()
            ->where(['!=', 'requester_id', (int) $regularUser->id])
            ->orderBy(['id' => SORT_ASC])
            ->one();

        if ($otherTask === null) {
            // Все заявки принадлежат этому пользователю — пропускаем только при отсутствии чужих заявок
            return;
        }

        $I->amOnRoute('tasks/view-modal', ['id' => (int) $otherTask->id]);
        $I->seeResponseCodeIs(403);
    }

    public function administratorCanAccessCorePagesAndExportsWithoutSecretLeak(FunctionalTester $I): void
    {
        $admin = $this->findAdminUser();
        $I->assertTrue($admin->isAdministrator());
        $I->amLoggedInAs($admin);

        $allowedRoutes = [
            'site/index',
            'arm/index',
            'audit/index',
            'inventory/index',
            'delivery/index',
            'software/index',
        ];

        foreach ($allowedRoutes as $route) {
            $I->amOnRoute($route);
            $I->seeResponseCodeIs(200);
        }

        // Проверяем паспорт ТС: 200 OK и отсутствие утечки зашифрованного printer_password
        /** @var Equipment|null $equipment */
        $equipment = Equipment::find()
            ->where(['is_deleted' => false])
            ->orderBy(['id' => SORT_ASC])
            ->one();
        $I->assertNotNull($equipment);

        $secretSentinel = 'TOP_SECRET_PRINTER_PASS_' . bin2hex(random_bytes(4));
        $secretService = new EquipmentSecretService();
        $I->assertTrue($secretService->setSecret(
            (int) $equipment->id,
            EquipmentSecretService::KEY_PRINTER_PASSWORD,
            $secretSentinel,
            (int) $admin->id
        ));

        $I->amOnRoute('arm/passport', ['id' => (int) $equipment->id, 'format' => 'html']);
        $I->seeResponseCodeIs(200);
        $passportHtml = $I->grabPageSource();
        $I->assertStringNotContainsString(
            $secretSentinel,
            $passportHtml,
            'Паспорт ТС не должен содержать открытый printer_password!'
        );

        // Проверяем сводный отчёт по парку ТС (HTML)
        $I->amOnRoute('arm/export-fleet-summary', ['format' => 'html']);
        $I->seeResponseCodeIs(200);
    }
}
