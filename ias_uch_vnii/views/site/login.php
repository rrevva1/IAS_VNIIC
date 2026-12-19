<?php

/** @var yii\web\View $this */
/** @var yii\bootstrap5\ActiveForm $form */
/** @var app\models\forms\LoginForm $model */

use yii\bootstrap5\ActiveForm;
use yii\bootstrap5\Html;

$this->title = 'Вход в систему';

$emailHasError = $model->hasErrors('email');
$passwordHasError = $model->hasErrors('password');
?>

<div class="login-page">
    <div class="login-card">
        <div class="login-card__brand">
            <div class="login-card__logo" aria-hidden="true">
                <i class="fas fa-desktop"></i>
            </div>
            <p class="login-card__app-name"><?= Html::encode(Yii::$app->name) ?></p>
        </div>

        <div class="login-card__body">
            <h1 class="login-card__heading">Вход в систему</h1>

            <?php $form = ActiveForm::begin([
                'id' => 'login-form',
                'options' => ['class' => 'login-form'],
                'fieldConfig' => [
                    'template' => "{label}\n{input}\n{error}",
                    'labelOptions' => ['class' => 'form-label'],
                    'inputOptions' => ['class' => 'form-control'],
                    'errorOptions' => ['class' => 'invalid-feedback d-block'],
                ],
            ]); ?>

            <?= $form->field($model, 'email', [
                'template' => "{label}\n<div class=\"input-group\"><span class=\"input-group-text\"><i class=\"fas fa-user\" aria-hidden=\"true\"></i></span>{input}</div>\n{error}",
                'errorOptions' => [
                    'id' => 'loginform-email-error',
                    'class' => 'invalid-feedback d-block',
                    'role' => 'alert',
                    'aria-live' => 'polite',
                ],
            ])->textInput([
                'autofocus' => true,
                'autocomplete' => 'username',
                'placeholder' => 'Например: ivanov или user@vnii.ru',
                'aria-describedby' => 'loginform-email-error',
                'aria-invalid' => $emailHasError ? 'true' : 'false',
            ]) ?>

            <?= $form->field($model, 'password', [
                'template' => "{label}\n<div class=\"input-group\">"
                    . "<span class=\"input-group-text\"><i class=\"fas fa-lock\" aria-hidden=\"true\"></i></span>"
                    . "{input}"
                    . "<button type=\"button\" class=\"btn btn-outline-secondary login-password-toggle\" id=\"loginPasswordToggle\" aria-label=\"Показать пароль\" aria-pressed=\"false\" title=\"Показать пароль\">"
                    . "<i class=\"fas fa-eye\" aria-hidden=\"true\"></i>"
                    . "</button>"
                    . "</div>\n{error}",
                'errorOptions' => [
                    'id' => 'loginform-password-error',
                    'class' => 'invalid-feedback d-block',
                    'role' => 'alert',
                    'aria-live' => 'polite',
                ],
            ])->passwordInput([
                'id' => 'loginform-password',
                'autocomplete' => 'current-password',
                'placeholder' => 'Введите пароль',
                'aria-describedby' => 'loginform-password-error',
                'aria-invalid' => $passwordHasError ? 'true' : 'false',
            ]) ?>

            <?= $form->field($model, 'rememberMe')->checkbox([
                'template' => "<div class=\"form-check mt-2\">{input} {label}</div>\n{error}",
                'labelOptions' => ['class' => 'form-check-label'],
            ]) ?>

            <div class="d-grid">
                <?= Html::submitButton('<i class="fas fa-sign-in-alt me-2" aria-hidden="true"></i>Войти', [
                    'class' => 'btn btn-primary login-form__submit',
                    'name' => 'login-button',
                    'encode' => false,
                ]) ?>
            </div>

            <?php ActiveForm::end(); ?>
        </div>
    </div>
</div>

<?php
$this->registerJs(<<<'JS'
(function () {
    'use strict';

    var toggleBtn = document.getElementById('loginPasswordToggle');
    var passwordInput = document.getElementById('loginform-password');

    if (toggleBtn && passwordInput) {
        toggleBtn.addEventListener('click', function () {
            var isHidden = passwordInput.type === 'password';
            passwordInput.type = isHidden ? 'text' : 'password';

            var label = isHidden ? 'Скрыть пароль' : 'Показать пароль';
            toggleBtn.setAttribute('aria-label', label);
            toggleBtn.setAttribute('title', label);
            toggleBtn.setAttribute('aria-pressed', isHidden ? 'true' : 'false');

            var icon = toggleBtn.querySelector('i');
            if (icon) {
                icon.className = isHidden ? 'fas fa-eye-slash' : 'fas fa-eye';
            }
        });
    }

    // Синхронизация aria-invalid при клиентской валидации ActiveForm
    if (window.jQuery) {
        window.jQuery('#login-form').on('afterValidateAttribute', function (event, attribute, messages) {
            if (!attribute || !attribute.input) {
                return;
            }
            var inputEl = document.querySelector(attribute.input);
            if (inputEl) {
                inputEl.setAttribute('aria-invalid', messages && messages.length > 0 ? 'true' : 'false');
            }
        });
    }
})();
JS);
?>
