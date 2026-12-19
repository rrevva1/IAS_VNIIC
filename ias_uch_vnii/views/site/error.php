<?php

/** @var yii\web\View $this */
/** @var string $name */
/** @var string $message */
/** @var Exception $exception */

use yii\helpers\Html;
use yii\helpers\Url;

$statusCode = null;
if (isset($exception) && $exception instanceof \yii\web\HttpException) {
    $statusCode = (int) $exception->statusCode;
}

$this->title = $statusCode !== null ? ('Ошибка ' . $statusCode) : ($name ?: 'Ошибка');
$this->params['breadcrumbs'] = [$this->title];

$homeUrl = (!Yii::$app->user->isGuest && Yii::$app->user->identity)
    ? Yii::$app->user->identity->getHomeUrl()
    : ['/site/index'];
?>
<div class="site-error py-4">
    <div class="site-error__card">
        <div class="site-error__icon" aria-hidden="true">
            <i class="fas fa-triangle-exclamation"></i>
        </div>

        <h1 class="site-error__title mb-2">
            <?= Html::encode($this->title) ?>
        </h1>

        <?php if ($name && $name !== $this->title): ?>
            <p class="text-muted mb-3"><?= Html::encode($name) ?></p>
        <?php endif; ?>

        <div class="alert alert-danger" role="alert">
            <?= nl2br(Html::encode($message ?: 'Произошла непредвиденная ошибка при обработке запроса.')) ?>
        </div>

        <p class="text-muted mb-2">
            Во время обработки вашего запроса на сервере произошла ошибка.
        </p>
        <p class="text-muted mb-4">
            Попробуйте вернуться на предыдущую страницу или перейти на главную. Если проблема повторяется, обратитесь в службу технической поддержки.
        </p>

        <div class="d-flex flex-wrap gap-2">
            <?= Html::a(
                '<i class="fas fa-house me-1" aria-hidden="true"></i>На главную',
                $homeUrl,
                ['class' => 'btn btn-primary', 'encode' => false]
            ) ?>
            <button type="button"
                    class="btn btn-outline-secondary"
                    id="siteErrorBackBtn"
                    data-fallback-url="<?= Html::encode(Url::to($homeUrl)) ?>">
                <i class="fas fa-arrow-left me-1" aria-hidden="true"></i>Назад
            </button>
        </div>
    </div>
</div>
<?php
$this->registerJs(<<<'JS'
(function () {
    var backBtn = document.getElementById('siteErrorBackBtn');
    if (!backBtn) return;
    backBtn.addEventListener('click', function () {
        if (window.history.length > 1) {
            window.history.back();
        } else {
            window.location.href = backBtn.getAttribute('data-fallback-url') || '/';
        }
    });
})();
JS);
?>
