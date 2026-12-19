<?php

namespace tests\unit\models;

use app\models\entities\Users;
use app\models\forms\LoginForm;
use Yii;

class LoginFormTest extends \Codeception\Test\Unit
{
    private ?LoginForm $model = null;

    protected function _before()
    {
        Yii::$app->user->logout();
        if (Yii::$app->has('cache') && Yii::$app->cache !== null) {
            Yii::$app->cache->flush();
        }
    }

    protected function _after()
    {
        Yii::$app->user->logout();
        if (Yii::$app->has('cache') && Yii::$app->cache !== null) {
            Yii::$app->cache->flush();
        }
    }

    private function createTestUser(string $plainPassword): Users
    {
        $suffix = bin2hex(random_bytes(5));
        $user = new Users();
        $user->full_name = 'Пользователь Тест Входа';
        $user->username = 'login_test_' . $suffix;
        $user->email = 'login_test_' . $suffix . '@vniic.local';
        $user->is_active = true;
        $user->is_locked = false;
        $user->is_deleted = false;
        $user->failed_login_attempts = 0;
        $user->password_hash = Yii::$app->security->generatePasswordHash($plainPassword);

        verify($user->save(false))->true();

        return $user;
    }

    public function testLoginEmptyCredentialsFailsValidation()
    {
        $this->model = new LoginForm([
            'email' => '',
            'password' => '',
        ]);

        verify($this->model->login())->false();
        verify(Yii::$app->user->isGuest)->true();
        verify($this->model->errors)->arrayHasKey('email');
        verify($this->model->errors)->arrayHasKey('password');
    }

    public function testLoginNonexistentUserFails()
    {
        $this->model = new LoginForm([
            'email' => 'not_existing_' . bin2hex(random_bytes(4)),
            'password' => 'SomePassword!2026',
            'rememberMe' => false,
        ]);

        verify($this->model->login())->false();
        verify(Yii::$app->user->isGuest)->true();
        verify($this->model->errors)->arrayHasKey('password');
    }

    public function testLoginWrongPasswordFailsAndRecordsFailedAttempt()
    {
        $user = $this->createTestUser('CorrectPass!2026');

        $this->model = new LoginForm([
            'email' => $user->username,
            'password' => 'WrongPass!999',
            'rememberMe' => false,
        ]);

        verify($this->model->login())->false();
        verify(Yii::$app->user->isGuest)->true();
        verify($this->model->errors)->arrayHasKey('password');

        $reloaded = Users::findOne($user->id);
        verify($reloaded)->notEmpty();
        verify((int) $reloaded->failed_login_attempts)->greaterThanOrEqual(1);
    }

    public function testLoginValidCredentialsByUsernameAuthenticatesUser()
    {
        $plain = 'ValidLogin!2026';
        $user = $this->createTestUser($plain);
        $user->failed_login_attempts = 2;
        verify($user->save(false))->true();

        $this->model = new LoginForm([
            'email' => $user->username,
            'password' => $plain,
            'rememberMe' => false,
        ]);

        verify($this->model->login())->true();
        verify(Yii::$app->user->isGuest)->false();
        verify(Yii::$app->user->id)->equals($user->id);
        verify($this->model->errors)->arrayHasNotKey('password');

        $reloaded = Users::findOne($user->id);
        verify((int) $reloaded->failed_login_attempts)->equals(0);
    }

    public function testLoginValidCredentialsByEmailAuthenticatesUser()
    {
        $plain = 'EmailLogin!2026';
        $user = $this->createTestUser($plain);

        $this->model = new LoginForm([
            'email' => $user->email,
            'password' => $plain,
            'rememberMe' => false,
        ]);

        verify($this->model->login())->true();
        verify(Yii::$app->user->isGuest)->false();
        verify(Yii::$app->user->id)->equals($user->id);
    }
}
