<?php

use app\models\dictionaries\Roles;
use app\models\entities\Users;

class LoginFormCest
{
    public function _before(\FunctionalTester $I)
    {
        if (\Yii::$app->has('cache') && \Yii::$app->cache !== null) {
            \Yii::$app->cache->flush();
        }
    }

    private function createTestUser(string $roleCode = 'admin', string $plainPassword = 'FuncLogin!2026'): Users
    {
        $suffix = bin2hex(random_bytes(5));
        $user = new Users();
        $user->full_name = 'Функциональный Тест Администратор';
        $user->username = 'ftest_' . $suffix;
        $user->email = 'ftest_' . $suffix . '@vniic.local';
        $user->is_active = true;
        $user->is_locked = false;
        $user->is_deleted = false;
        $user->password_hash = \Yii::$app->security->generatePasswordHash($plainPassword);
        $user->save(false);

        $role = Roles::findOne(['role_code' => $roleCode]);
        if ($role !== null) {
            $user->assignRole((int) $role->id);
        }

        return $user;
    }

    public function openLoginPage(\FunctionalTester $I)
    {
        $I->amOnRoute('site/login');
        $I->seeResponseCodeIs(200);
        $I->see('Вход в систему', 'h1');
        $I->seeElement('form#login-form');
        $I->see('Email или логин');
        $I->see('Пароль');
        $I->see('Войти');
    }

    public function loginWithEmptyCredentials(\FunctionalTester $I)
    {
        $I->amOnRoute('site/login');
        $I->submitForm('#login-form', [
            'LoginForm[email]' => '',
            'LoginForm[password]' => '',
        ]);
        $I->see('Заполните поле «Email или логин».');
        $I->see('Заполните поле «Пароль».');
        $I->seeElement('form#login-form');
    }

    public function loginWithWrongCredentials(\FunctionalTester $I)
    {
        $I->amOnRoute('site/login');
        $I->submitForm('#login-form', [
            'LoginForm[email]' => 'nonexistent_user_' . bin2hex(random_bytes(3)),
            'LoginForm[password]' => 'wrong_password',
        ]);
        $I->see('Неверный логин или пароль.');
        $I->seeElement('form#login-form');
    }

    public function loginSuccessfullyWithForm(\FunctionalTester $I)
    {
        $plain = 'ValidFunc!2026';
        $admin = $this->createTestUser('admin', $plain);

        $I->amOnRoute('site/login');
        $I->submitForm('#login-form', [
            'LoginForm[email]' => $admin->username,
            'LoginForm[password]' => $plain,
            'LoginForm[rememberMe]' => '0',
        ]);

        $I->dontSeeElement('form#login-form');
        $I->see('Требует внимания', 'h1');
        $I->seeElement('#sidebar');
    }

    public function authenticatedAdminSeesDashboardAndSidebar(\FunctionalTester $I)
    {
        $admin = $this->createTestUser('admin');
        $I->amLoggedInAs($admin);
        $I->amOnRoute('site/index');

        $I->seeResponseCodeIs(200);
        $I->dontSeeElement('form#login-form');
        $I->see('Требует внимания', 'h1');
        $I->seeElement('#sidebar');
        $I->see('Реестр ТС');
        $I->see('Журнал аудита');
        $I->see('Пользователи');
    }
}
