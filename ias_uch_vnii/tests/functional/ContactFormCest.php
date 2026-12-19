<?php

use app\models\dictionaries\Roles;
use app\models\entities\Users;

class ContactFormCest
{
    private function createTestUser(): Users
    {
        $suffix = bin2hex(random_bytes(5));
        $user = new Users();
        $user->full_name = 'Тест Обратной Связи';
        $user->username = 'contact_test_' . $suffix;
        $user->email = 'contact_test_' . $suffix . '@vniic.local';
        $user->is_active = true;
        $user->is_locked = false;
        $user->is_deleted = false;
        $user->password_hash = \Yii::$app->security->generatePasswordHash('ContactPass!2026');
        $user->save(false);

        $role = Roles::findOne(['role_code' => 'user']);
        if ($role !== null) {
            $user->assignRole((int) $role->id);
        }

        return $user;
    }

    public function guestIsRedirectedToLogin(\FunctionalTester $I)
    {
        $I->amOnRoute('site/contact');
        $I->see('Вход в систему', 'h1');
        $I->seeElement('form#login-form');
    }

    public function openContactPage(\FunctionalTester $I)
    {
        $I->amLoggedInAs($this->createTestUser());
        $I->amOnRoute('site/contact');
        $I->seeResponseCodeIs(200);
        $I->see('Контакты', 'h1');
        $I->seeElement('#contact-form');
    }

    public function submitEmptyForm(\FunctionalTester $I)
    {
        $I->amLoggedInAs($this->createTestUser());
        $I->amOnRoute('site/contact');
        $I->submitForm('#contact-form', []);
        $I->see('Контакты', 'h1');
        $I->see('Необходимо заполнить «Name».');
        $I->see('Необходимо заполнить «Email».');
        $I->see('Необходимо заполнить «Subject».');
        $I->see('Необходимо заполнить «Body».');
        $I->see('Неправильный проверочный код.');
    }

    public function submitFormWithIncorrectEmail(\FunctionalTester $I)
    {
        $I->amLoggedInAs($this->createTestUser());
        $I->amOnRoute('site/contact');
        $I->submitForm('#contact-form', [
            'ContactForm[name]' => 'tester',
            'ContactForm[email]' => 'tester.email',
            'ContactForm[subject]' => 'test subject',
            'ContactForm[body]' => 'test content',
            'ContactForm[verifyCode]' => 'testme',
        ]);
        $I->see('Значение «Email» не является правильным email адресом.');
        $I->seeElement('#contact-form');
    }

    public function submitFormSuccessfully(\FunctionalTester $I)
    {
        $I->amLoggedInAs($this->createTestUser());
        $I->amOnRoute('site/contact');
        $I->submitForm('#contact-form', [
            'ContactForm[name]' => 'tester',
            'ContactForm[email]' => 'tester@example.com',
            'ContactForm[subject]' => 'test subject',
            'ContactForm[body]' => 'test content',
            'ContactForm[verifyCode]' => 'testme',
        ]);
        $I->seeEmailIsSent();
        $I->dontSeeElement('#contact-form');
        $I->see('Спасибо за обращение. Ответ будет направлен в ближайшее время.');
    }
}
