<?php
/**
 * Журнал аудита: список событий в AG Grid.
 */

use app\assets\AuditGridAsset;
use app\models\entities\AuditEvent;
use yii\helpers\Html;
use yii\helpers\Json;
use yii\helpers\Url;

/** @var yii\web\View $this */
/** @var array $users [id => full_name] */

AuditGridAsset::register($this);

$req = Yii::$app->request;
$filterFrom = (string) $req->get('from', '');
$filterTo = (string) $req->get('to', '');
$filterActorId = $req->get('actor_id', '');
$filterActionType = (string) $req->get('action_type', '');
$filterObjectType = (string) $req->get('object_type', '');

$actionTypeGroups = [
    'Авторизация' => [
        'auth.login_success' => 'Вход в систему (успешно)',
        'auth.login_failed' => 'Неудачная попытка входа',
        'auth.logout' => 'Выход из системы',
    ],
    'Технические средства (ТС)' => [
        'equipment.create' => 'Создание ТС',
        'equipment.update' => 'Изменение ТС',
        'equipment.delete' => 'Удаление ТС',
        'equipment.reassign' => 'Переназначение ТС',
        'equipment.secret_reveal' => 'Просмотр пароля ТС',
        'equipment.move_to_warehouse' => 'Перемещение ТС на склад',
        'equipment.issue_from_warehouse' => 'Выдача ТС со склада',
        'equipment.issue_kit' => 'Выдача комплекта ТС',
        'equipment.replace_from_warehouse' => 'Замена ТС со склада',
        'equipment.delivery_post' => 'Оприходование ТС из поставки',
    ],
    'Карточки и поставки' => [
        'card.sign' => 'Подпись карточки закрепления',
        'delivery.post' => 'Проведение поставки',
    ],
    'Заявки' => [
        'task.create' => 'Создание заявки',
        'task.update' => 'Обновление заявки',
        'task.delete' => 'Удаление заявки',
        'task.change_status' => 'Изменение статуса заявки',
        'task.assign_executor' => 'Назначение исполнителя заявки',
        'task.update_comment' => 'Изменение комментария заявки',
        'attachment.delete' => 'Удаление вложения',
    ],
    'Внутренние задачи' => [
        'work_task.create' => 'Создание задачи',
        'work_task.transition' => 'Смена статуса задачи',
        'work_task.assign' => 'Назначение задачи',
        'work_task.add_executor' => 'Добавление исполнителя задачи',
        'work_task.remove_executor' => 'Снятие исполнителя задачи',
        'work_task.comment' => 'Комментарий к задаче',
        'work_task.bulk_confirm' => 'Массовое подтверждение задач',
        'work_task.delete' => 'Удаление задачи',
    ],
    'Пользователи' => [
        'user.create' => 'Создание пользователя',
        'user.update' => 'Изменение пользователя',
        'user.delete' => 'Удаление пользователя',
        'user.profile_update' => 'Обновление профиля',
        'user.reset_password' => 'Сброс пароля пользователя',
    ],
    'ПО, лицензии и справочник' => [
        'software.create' => 'Добавление ПО',
        'software.update' => 'Изменение ПО',
        'software.delete' => 'Удаление ПО',
        'license.create' => 'Добавление лицензии',
        'license.update' => 'Изменение лицензии',
        'license.delete' => 'Удаление лицензии',
        'equipment_software.create' => 'Установка ПО на ТС',
        'equipment_software.delete' => 'Удаление ПО с ТС',
        'phone_directory.create' => 'Добавление контакта справочника',
        'phone_directory.update' => 'Изменение контакта справочника',
        'phone_directory.delete' => 'Удаление контакта справочника',
        'phone_directory.sync_from_users' => 'Синхронизация справочника',
    ],
];

$knownActionTypes = [];
$flatActionLabels = [];
foreach ($actionTypeGroups as $groupItems) {
    foreach ($groupItems as $code => $label) {
        $knownActionTypes[$code] = true;
        $flatActionLabels[$code] = $label;
    }
}
$flatActionLabels['user.password_reset'] = 'Сброс пароля пользователя';

$objectTypeLabels = [
    'task' => 'Заявка',
    'work_task' => 'Задача',
    'user' => 'Пользователь',
    'attachment' => 'Вложение',
    'equipment' => 'Актив',
    'software' => 'ПО',
    'license' => 'Лицензия',
    'equipment_software' => 'ПО на технике',
    'phone_directory' => 'Телефонный справочник',
    'card' => 'Карточка закрепления',
    'delivery' => 'Поставка',
    'auth' => 'Авторизация',
    'inventory' => 'Инвентаризация',
];

$auditLabels = [
    'actions' => $flatActionLabels,
    'objects' => $objectTypeLabels + [
        'reference' => 'НСИ',
        'system' => 'Система',
    ],
    'statuses' => [
        'success' => 'Успешно',
        'ok' => 'Успешно',
        'error' => 'Ошибка',
        'failed' => 'Ошибка',
        'fail' => 'Ошибка',
        'denied' => 'Отказано',
        'forbidden' => 'Отказано',
        'warning' => 'Предупреждение',
    ],
];

$extraActionTypes = [];
try {
    $dbActionTypes = AuditEvent::find()
        ->select('action_type')
        ->distinct()
        ->where(['not', ['action_type' => null]])
        ->andWhere(['<>', 'action_type', ''])
        ->orderBy(['action_type' => SORT_ASC])
        ->column();
    foreach ($dbActionTypes as $code) {
        $code = (string) $code;
        if ($code !== '' && !isset($knownActionTypes[$code])) {
            $extraActionTypes[$code] = $code;
        }
    }
} catch (\Throwable $e) {
    // Оставляем базовый справочник операций при недоступности выборки distinct.
}

if ($filterActionType !== '' && !isset($knownActionTypes[$filterActionType]) && !isset($extraActionTypes[$filterActionType])) {
    $extraActionTypes[$filterActionType] = $filterActionType;
}

$actionTypeOptions = ['' => 'Все операции'] + $actionTypeGroups;
if ($extraActionTypes !== []) {
    $actionTypeOptions['Прочие операции'] = $extraActionTypes;
}

$this->title = 'Журнал аудита';
$this->params['breadcrumbs'] = [];
?>
<div class="arm-page audit-page">
    <header class="arm-page__header">
        <div class="arm-page__heading">
            <h1 class="arm-page__title"><?= Html::encode($this->title) ?></h1>
        </div>
    </header>

    <div class="arm-command-bar audit-command-bar" role="region" aria-label="Поиск и фильтры">
        <div class="audit-command-bar__top">
            <div class="arm-search">
                <label class="visually-hidden" for="auditQuickFilter">Поиск по таблице</label>
                <i class="fas fa-search arm-search__icon" aria-hidden="true"></i>
                <input type="search" id="auditQuickFilter" class="form-control arm-search__input"
                       placeholder="Поиск" autocomplete="off">
                <button type="button" class="arm-search__clear" id="auditQuickFilterClear"
                        aria-label="Очистить поиск" title="Очистить поиск" hidden>×</button>
            </div>

            <div class="arm-command-bar__tools">
                <?= Html::button('<i class="fas fa-filter" aria-hidden="true"></i><span class="arm-btn-label">Применить</span>', [
                    'class' => 'btn btn-primary arm-tool-btn',
                    'type' => 'button',
                    'id' => 'auditApplyFilters',
                    'title' => 'Применить фильтры',
                ]) ?>
                <?= Html::a('<i class="fas fa-rotate-left" aria-hidden="true"></i><span class="arm-btn-label">Сбросить</span>', ['index'], [
                    'class' => 'btn btn-outline-secondary arm-tool-btn',
                    'title' => 'Сбросить все фильтры',
                ]) ?>
                <?= Html::button('<i class="fas fa-arrows-rotate" aria-hidden="true"></i><span class="arm-btn-label">Обновить</span>', [
                    'class' => 'btn btn-outline-secondary arm-tool-btn',
                    'type' => 'button',
                    'id' => 'auditRefreshGrid',
                    'title' => 'Перезагрузить данные',
                ]) ?>
            </div>
        </div>

        <form id="audit-filter-form" class="audit-filters" method="get" action="<?= Html::encode(Url::to(['index'])) ?>">
            <div class="audit-filters__field">
                <label class="audit-filters__label" for="audit-filter-from">С</label>
                <input type="date" name="from" id="audit-filter-from" class="form-control form-control-sm"
                       value="<?= Html::encode($filterFrom) ?>">
            </div>
            <div class="audit-filters__field">
                <label class="audit-filters__label" for="audit-filter-to">По</label>
                <input type="date" name="to" id="audit-filter-to" class="form-control form-control-sm"
                       value="<?= Html::encode($filterTo) ?>">
            </div>
            <div class="audit-filters__field audit-filters__field--wide">
                <label class="audit-filters__label" for="audit-filter-actor">Пользователь</label>
                <?= Html::dropDownList('actor_id', $filterActorId, ['' => '— все —'] + ($users ?? []), [
                    'class' => 'form-select form-select-sm js-user-select-search',
                    'id' => 'audit-filter-actor',
                    'data-placeholder' => '— все —',
                ]) ?>
            </div>
            <div class="audit-filters__field audit-filters__field--wide">
                <label class="audit-filters__label" for="audit-filter-action">Тип операции</label>
                <?= Html::dropDownList('action_type', $filterActionType, $actionTypeOptions, [
                    'class' => 'form-select form-select-sm',
                    'id' => 'audit-filter-action',
                ]) ?>
            </div>
            <div class="audit-filters__field">
                <label class="audit-filters__label" for="audit-filter-object">Тип объекта</label>
                <?= Html::dropDownList('object_type', $filterObjectType, ['' => '— все —'] + $objectTypeLabels, [
                    'class' => 'form-select form-select-sm',
                    'id' => 'audit-filter-object',
                ]) ?>
            </div>
        </form>
    </div>

    <div class="arm-grid-card">
        <div id="agGridAuditContainer" class="ag-theme-quartz arm-grid-loading">
            <div class="arm-grid-loading__inner">
                <i class="fas fa-circle-notch fa-spin" aria-hidden="true"></i>
                <p>Загрузка таблицы…</p>
            </div>
        </div>
    </div>
</div>
<?php
$this->registerJs(
    'window.agGridAuditDataUrl = ' . Json::htmlEncode(Url::to(['audit/get-grid-data'])) . ';' . "\n"
    . 'window.AuditLabels = ' . Json::htmlEncode($auditLabels) . ';',
    \yii\web\View::POS_HEAD
);
?>
