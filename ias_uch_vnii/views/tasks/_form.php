<?php

use app\models\entities\Equipment;
use yii\helpers\Html;
use yii\helpers\Url;
use yii\widgets\ActiveForm;

/* @var $this yii\web\View */
/* @var $model app\models\entities\Tasks */
/* @var $form yii\widgets\ActiveForm */
/* @var bool $isUpdate */
/* @var bool $canEditExecutorComment */
/* @var bool|null $isModal */

$isUpdate = !empty($isUpdate);
$canEditExecutorComment = !empty($canEditExecutorComment);
$actionId = (Yii::$app->controller && Yii::$app->controller->action) ? (string) Yii::$app->controller->action->id : '';
$isModal = isset($isModal)
    ? (bool) $isModal
    : (Yii::$app->request->isAjax || in_array($actionId, ['create-modal', 'update-modal'], true));

$userEquipment = [];
if (!Yii::$app->user->isGuest) {
    $userEquipment = Equipment::find()
        ->where([
            'responsible_user_id' => (int) Yii::$app->user->id,
            'is_deleted' => false,
            'is_archived' => false,
        ])
        ->orderBy(['name' => SORT_ASC, 'inventory_number' => SORT_ASC])
        ->all();
}
$selectedEquipmentIds = is_array($model->equipment_ids) ? array_map('intval', $model->equipment_ids) : [];
$userEquipmentIds = array_map(static fn (Equipment $eq): int => (int) $eq->id, $userEquipment);
$preservedEquipmentIds = array_values(array_diff($selectedEquipmentIds, $userEquipmentIds));
?>

<div class="tasks-create-form-wrap">
    <?php $form = ActiveForm::begin([
        'options' => [
            'enctype' => 'multipart/form-data',
            'id' => 'task-form',
            'class' => 'task-create-form tasks-create-form',
        ],
    ]); ?>

    <div class="tasks-create-form__section">
        <label class="tasks-create-form__label" for="tasks-request_category">
            <i class="fas fa-tags" aria-hidden="true"></i>
            Категория заявки
        </label>
        <?= $form->field($model, 'request_category', ['options' => ['class' => 'mb-0']])->dropDownList(
            [
                '' => 'Общая заявка',
                \app\models\entities\Tasks::CATEGORY_PHONE_DIRECTORY_UPDATE => 'Актуализация телефонного справочника',
            ],
            [
                'id' => 'tasks-request_category',
                'class' => 'form-select',
            ]
        )->label(false) ?>
        <p class="tasks-create-form__hint">Выберите «Актуализация телефонного справочника», если нужно исправить номер или данные сотрудника</p>
    </div>

    <div class="tasks-create-form__section">
        <label class="tasks-create-form__label" for="tasks-description">
            <i class="fas fa-align-left" aria-hidden="true"></i>
            Описание <span class="text-danger">*</span>
        </label>
        <?= $form->field($model, 'description', ['options' => ['class' => 'mb-0']])->textarea([
            'rows' => 5,
            'id' => 'tasks-description',
            'class' => 'form-control tasks-create-form__textarea',
            'placeholder' => 'Например: не включается монитор на рабочем месте, нужна диагностика…',
        ])->label(false) ?>
        <p class="tasks-create-form__hint">Чем подробнее описание, тем быстрее смогут помочь</p>
    </div>

    <div class="tasks-create-form__section">
        <label class="tasks-create-form__label" for="tasks-contact_phone">
            <i class="fas fa-phone" aria-hidden="true"></i>
            Телефон для обратной связи <span class="tasks-create-form__optional">(необязательно)</span>
        </label>
        <?= $form->field($model, 'contact_phone', ['options' => ['class' => 'mb-0']])->textInput([
            'id' => 'tasks-contact_phone',
            'class' => 'form-control',
            'type' => 'tel',
            'maxlength' => true,
            'placeholder' => '+7 (999) 123-45-67',
            'autocomplete' => 'tel',
        ])->label(false) ?>
        <p class="tasks-create-form__hint">Номер для связи по заявке (можно городской или мобильный). Внутренний номер справочника задаётся в профиле.</p>
    </div>

    <div class="tasks-create-form__section">
        <label class="tasks-create-form__label" for="tasks-room_number">
            <i class="fas fa-door-open" aria-hidden="true"></i>
            Номер помещения <span class="tasks-create-form__optional">(необязательно)</span>
        </label>
        <?= $form->field($model, 'room_number', ['options' => ['class' => 'mb-0']])->textInput([
            'id' => 'tasks-room_number',
            'class' => 'form-control',
            'maxlength' => true,
            'placeholder' => 'Например: 303',
            'autocomplete' => 'off',
        ])->label(false) ?>
        <p class="tasks-create-form__hint">Кабинет или помещение, где находится техника</p>
    </div>

    <?php if ($userEquipment !== []): ?>
    <div class="tasks-create-form__section">
        <label class="tasks-create-form__label">
            <i class="fas fa-desktop" aria-hidden="true"></i>
            Связанная техника <span class="tasks-create-form__optional">(необязательно)</span>
        </label>
        <input type="hidden" name="Tasks[equipment_ids]" value="">
        <?php foreach ($preservedEquipmentIds as $preservedId): ?>
            <?php if ($preservedId > 0): ?>
            <input type="hidden" name="Tasks[equipment_ids][]" value="<?= (int) $preservedId ?>">
            <?php endif; ?>
        <?php endforeach; ?>
        <div class="d-flex flex-column gap-2 p-2 border rounded" style="background: var(--bg-subtle, #f8fafc); border-color: var(--border-default, #e2e8f0) !important; max-height: 180px; overflow-y: auto;">
            <?php foreach ($userEquipment as $eq):
                $eqId = (int) $eq->id;
                $eqName = trim((string) $eq->name);
                $eqInv = trim((string) $eq->inventory_number);
                $eqLabel = $eqName !== '' ? $eqName : ('Оборудование #' . $eqId);
                if ($eqInv !== '') {
                    $eqLabel .= ' (инв. № ' . $eqInv . ')';
                }
                $isChecked = in_array($eqId, $selectedEquipmentIds, true);
                $checkboxId = 'tasks-equipment-' . $eqId;
            ?>
            <div class="form-check mb-0">
                <input class="form-check-input"
                       type="checkbox"
                       name="Tasks[equipment_ids][]"
                       value="<?= $eqId ?>"
                       id="<?= Html::encode($checkboxId) ?>"<?= $isChecked ? ' checked' : '' ?>>
                <label class="form-check-label" for="<?= Html::encode($checkboxId) ?>">
                    <?= Html::encode($eqLabel) ?>
                </label>
            </div>
            <?php endforeach; ?>
        </div>
        <p class="tasks-create-form__hint">Выберите закреплённую за вами технику, если поломка связана с вашим оборудованием</p>
    </div>
    <?php endif; ?>

    <?= $this->render('_form_attachments', [
        'form' => $form,
        'model' => $model,
        'inputName' => 'Tasks[uploadFiles][]',
        'inputId' => 'file-input-tasks',
    ]) ?>

    <?php if ($isUpdate && $canEditExecutorComment): ?>
    <div class="tasks-create-form__section">
        <label class="tasks-create-form__label" for="tasks-comment">
            <i class="fas fa-comment-dots" aria-hidden="true"></i>
            Комментарий исполнителя <span class="tasks-create-form__optional">(необязательно)</span>
        </label>
        <?= $form->field($model, 'comment', ['options' => ['class' => 'mb-0']])->textarea([
            'rows' => 4,
            'id' => 'tasks-comment',
            'class' => 'form-control tasks-create-form__textarea',
            'placeholder' => 'Результат работ, что сделано, рекомендации для автора заявки…',
        ])->label(false) ?>
        <p class="tasks-create-form__hint">Доступно сотрудникам технической поддержки. Виден автору заявки в карточке.</p>
    </div>
    <?php endif; ?>

    <div class="tasks-create-form__footer">
        <?php if ($isModal): ?>
        <button type="button" class="btn btn-outline-secondary tasks-tool-btn btn-cancel" data-bs-dismiss="modal">
            Отмена
        </button>
        <?php else: ?>
        <a href="<?= Html::encode(Url::to(['/tasks/index'])) ?>" class="btn btn-secondary tasks-tool-btn">
            Отмена
        </a>
        <?php endif; ?>
        <?= Html::submitButton(
            $isUpdate
                ? '<i class="fas fa-check" aria-hidden="true"></i> Сохранить'
                : '<i class="fas fa-paper-plane" aria-hidden="true"></i> Отправить заявку',
            [
                'class' => 'btn btn-primary tasks-tool-btn',
                'id' => 'submit-task-btn',
            ]
        ) ?>
    </div>

    <?php ActiveForm::end(); ?>
</div>
