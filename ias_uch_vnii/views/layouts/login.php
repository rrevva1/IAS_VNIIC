<?php
/** @var yii\web\View $this */
/** @var string $content */

use app\assets\LoginAsset;
use app\widgets\Alert;
use yii\bootstrap5\Html;

LoginAsset::register($this);

$this->registerCsrfMetaTags();
$this->registerMetaTag(['charset' => Yii::$app->charset], 'charset');
$this->registerMetaTag(['name' => 'viewport', 'content' => 'width=device-width, initial-scale=1, shrink-to-fit=no']);
$this->registerLinkTag(['rel' => 'icon', 'type' => 'image/x-icon', 'href' => Yii::getAlias('@web/favicon.ico')]);
$this->registerLinkTag([
    'rel' => 'stylesheet',
    'href' => Yii::$app->request->baseUrl . '/vendor/fontawesome/css/all.min.css',
]);
$this->registerCssFile('@web/css/common/tokens.css', ['depends' => [LoginAsset::class]]);
$this->registerCssFile('@web/css/common/theme-corporate.css', ['depends' => [LoginAsset::class]]);

$this->registerCss(<<<'CSS'
[data-theme="dark"] body.login-layout {
    background: radial-gradient(circle at top left, #162235 0%, #0b0f17 60%, #070b12 100%);
    color: var(--text-primary);
}
[data-theme="dark"] .login-card {
    background: var(--bg-surface);
    border: 1px solid var(--border-default);
    box-shadow: var(--shadow-lg);
}
[data-theme="dark"] .login-card__brand {
    background: var(--bg-subtle);
    border-bottom-color: var(--border-default);
}
[data-theme="dark"] .login-card__app-name,
[data-theme="dark"] .login-card__heading {
    color: var(--text-primary);
}
[data-theme="dark"] .login-card__subtitle,
[data-theme="dark"] .login-card__hint {
    color: var(--text-muted);
}
[data-theme="dark"] .login-form .form-label,
[data-theme="dark"] .login-form .form-check-label {
    color: var(--text-secondary);
}
[data-theme="dark"] .login-form .form-control {
    background-color: var(--bg-subtle);
    border-color: var(--border-strong);
    color: var(--text-primary);
}
[data-theme="dark"] .login-form .form-control::placeholder {
    color: var(--text-muted);
}
[data-theme="dark"] .login-form .form-control:focus {
    background-color: var(--bg-surface);
    border-color: var(--accent-primary);
    box-shadow: var(--focus-ring);
    color: var(--text-primary);
}
[data-theme="dark"] .login-form .input-group-text,
[data-theme="dark"] .login-form .login-password-toggle {
    background-color: var(--bg-elevated);
    border-color: var(--border-strong);
    color: var(--text-secondary);
}
[data-theme="dark"] .login-form .login-password-toggle:hover {
    background-color: var(--bg-subtle);
    color: var(--text-primary);
}
[data-theme="dark"] .login-form .form-check-input {
    background-color: var(--bg-subtle);
    border-color: var(--border-strong);
}
[data-theme="dark"] .login-form .form-check-input:checked {
    background-color: var(--accent-primary);
    border-color: var(--accent-primary);
}
[data-theme="dark"] .login-form__submit {
    background-color: var(--accent-primary);
    border-color: var(--accent-primary);
    color: var(--text-on-accent);
}
[data-theme="dark"] .login-form__submit:hover {
    background-color: var(--accent-hover);
    border-color: var(--accent-hover);
    color: var(--text-on-accent);
}
.login-form .login-password-toggle {
    border-color: #cbd5e1;
    background-color: #f8fafc;
    color: #475569;
    padding-left: 0.75rem;
    padding-right: 0.75rem;
}
.login-form .login-password-toggle:hover {
    background-color: #f1f5f9;
    color: #0f172a;
}
CSS
);
?>
<?php $this->beginPage() ?>
<!DOCTYPE html>
<html lang="ru" class="h-100">
<head>
    <title><?= Html::encode($this->title) ?></title>
    <script>
        (function () {
            try {
                var root = document.documentElement;
                var theme = window.localStorage ? window.localStorage.getItem('ias_theme') : null;
                var density = window.localStorage ? window.localStorage.getItem('ias_density') : null;
                root.setAttribute('data-theme', theme === 'dark' ? 'dark' : 'light');
                root.setAttribute('data-density', density === 'compact' ? 'compact' : 'comfortable');
            } catch (e) {
                document.documentElement.setAttribute('data-theme', 'light');
                document.documentElement.setAttribute('data-density', 'comfortable');
            }
        })();
    </script>
    <?php $this->head() ?>
</head>
<body class="login-layout">
<?php $this->beginBody() ?>

<main class="login-layout__main" role="main">
    <?= Alert::widget() ?>
    <?= $content ?>
</main>

<?php $this->endBody() ?>
</body>
</html>
<?php $this->endPage() ?>
