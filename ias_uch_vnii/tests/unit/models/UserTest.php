<?php

namespace tests\unit\models;

use app\models\dictionaries\Roles;
use app\models\entities\Users;
use Yii;

class UserTest extends \Codeception\Test\Unit
{
    /**
     * Создаёт транзакционного пользователя с заданной ролью (откатывается после теста).
     */
    private function createTestUser(string $roleCode = 'user', string $plainPassword = 'Str0ng!Pass2026', array $overrides = []): Users
    {
        $suffix = bin2hex(random_bytes(5));
        $user = new Users();
        $user->full_name = $overrides['full_name'] ?? 'Тестов Тест Тестович';
        $user->username = $overrides['username'] ?? ('utest_' . $suffix);
        $user->email = $overrides['email'] ?? ('utest_' . $suffix . '@vniic.local');
        $user->is_active = $overrides['is_active'] ?? true;
        $user->is_locked = $overrides['is_locked'] ?? false;
        $user->is_deleted = $overrides['is_deleted'] ?? false;
        $user->setPassword($plainPassword);

        verify($user->save(false))->true();

        $role = Roles::findOne(['role_code' => $roleCode]);
        verify($role)->notEmpty();
        verify($user->assignRole((int) $role->id))->true();

        return $user;
    }

    public function testFindIdentityAndFindByUsernameAndEmail()
    {
        $user = $this->createTestUser('user');

        $byId = Users::findIdentity($user->id);
        verify($byId)->notEmpty();
        verify($byId->id)->equals($user->id);
        verify($byId->username)->equals($user->username);
        verify(Users::findIdentity(999999999))->empty();

        $byUsername = Users::findByUsername($user->username);
        verify($byUsername)->notEmpty();
        verify($byUsername->id)->equals($user->id);

        $byUsernameUsingEmail = Users::findByUsername($user->email);
        verify($byUsernameUsingEmail)->notEmpty();
        verify($byUsernameUsingEmail->id)->equals($user->id);

        $byEmail = Users::findByEmail($user->email);
        verify($byEmail)->notEmpty();
        verify($byEmail->id)->equals($user->id);

        verify(Users::findByUsername('nonexistent_user_' . bin2hex(random_bytes(4))))->empty();
        verify(Users::findByEmail('nonexistent_' . bin2hex(random_bytes(4)) . '@vniic.local'))->empty();
        verify(Users::findIdentityByAccessToken('any-token'))->empty();
    }

    public function testInactiveLockedAndDeletedUsersAreExcludedFromIdentityLookup()
    {
        $inactive = $this->createTestUser('user', 'Str0ng!Pass2026', ['is_active' => false]);
        verify(Users::findIdentity($inactive->id))->empty();
        verify(Users::findByUsername($inactive->username))->empty();
        verify(Users::findByEmail($inactive->email))->empty();

        $locked = $this->createTestUser('user', 'Str0ng!Pass2026', ['is_locked' => true]);
        verify(Users::findIdentity($locked->id))->empty();
        verify(Users::findByUsername($locked->username))->empty();

        $deleted = $this->createTestUser('user', 'Str0ng!Pass2026', ['is_deleted' => true]);
        verify(Users::findIdentity($deleted->id))->empty();
        verify(Users::findByUsername($deleted->username))->empty();
    }

    public function testValidatePasswordWithGeneratedBcryptHash()
    {
        $plain = 'Vniic#TestPass2026';
        $user = new Users();
        $user->password_hash = Yii::$app->security->generatePasswordHash($plain);

        verify($user->password_hash)->notEmpty();
        verify($user->password_hash)->stringNotContainsString($plain);

        verify($user->validatePassword($plain))->true();
        verify($user->validatePassword('WrongPass2026'))->false();
        verify($user->validatePassword(''))->false();

        $emptyHashUser = new Users();
        $emptyHashUser->password_hash = null;
        verify($emptyHashUser->validatePassword($plain))->false();
    }

    public function testRoleHelpersForAdministrator()
    {
        $admin = $this->createTestUser('admin');
        $fresh = Users::findIdentity($admin->id);

        verify($fresh)->notEmpty();
        verify($fresh->isAdministrator())->true();
        verify($fresh->isAdmin())->true();
        verify($fresh->isSupportStaff())->true();
        verify($fresh->canAccessArm())->true();
        verify($fresh->isOperator())->false();
        verify($fresh->isRegularUser())->false();
    }

    public function testRoleHelpersForOperator()
    {
        $operator = $this->createTestUser('operator');
        $fresh = Users::findIdentity($operator->id);

        verify($fresh)->notEmpty();
        verify($fresh->isAdministrator())->false();
        verify($fresh->isOperator())->true();
        verify($fresh->isSupportStaff())->true();
        verify($fresh->canAccessArm())->true();
        verify($fresh->isRegularUser())->false();
    }

    public function testRoleHelpersForRegularUser()
    {
        $regular = $this->createTestUser('user');
        $fresh = Users::findIdentity($regular->id);

        verify($fresh)->notEmpty();
        verify($fresh->isAdministrator())->false();
        verify($fresh->isOperator())->false();
        verify($fresh->isSupportStaff())->false();
        verify($fresh->canAccessArm())->false();
        verify($fresh->isRegularUser())->true();
        verify($fresh->isUser())->true();
    }

    public function testFormatSurnameWithInitials()
    {
        verify(Users::formatSurnameWithInitials('Кулаков Дмитрий Дмитриевич'))->equals('Кулаков Д.Д.');
        verify(Users::formatSurnameWithInitials('Иванов Иван'))->equals('Иванов И.');
        verify(Users::formatSurnameWithInitials('Петров'))->equals('Петров');
        verify(Users::formatSurnameWithInitials(''))->equals('');
        verify(Users::formatSurnameWithInitials(null))->equals('');
    }
}
