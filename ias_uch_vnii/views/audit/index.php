<?php
/**
 * Журнал аудита: список событий в AG Grid, фильтры, быстрые периоды и экспорт XLSX/CSV.
 */

use app\assets\AuditGridAsset;
use app\controllers\AuditController;
use app\models\entities\AuditEvent;
use yii\helpers\Html;
use yii\helpers\Json;
use yii\helpers\Url;

/** @var yii\web\View $this */
/** @var array $users [id => full_name] */

AuditGridAsset::register($this);

$req = Yii::$app->request;
$filterFrom = trim((string) $req->get('from', ''));
$filterTo = trim((string) $req->get('to', ''));
$filterActorId = $req->get('actor_id', '');
$filterActionType = trim((string) $req->get('action_type', ''));
$filterObjectType = trim((string) $req->get('object_type', ''));
$filterResultStatusRaw = strtolower(trim((string) $req->get('result_status', '')));
$statusAliasNormalize = [
    'ok' => 'success',
    'fail' => 'error',
    'failed' => 'error',
    'forbidden' => 'denied',
];
$filterResultStatus = $statusAliasNormalize[$filterResultStatusRaw] ?? $filterResultStatusRaw;
$filterObjectId = trim((string) $req->get('object_id', ''));

$actionTypeGroups = AuditController::getActionTypeGroups();
$knownActionTypes = [];
foreach ($actionTypeGroups as $groupItems) {
    foreach ($groupItems as $code => $label) {
        $knownActionTypes[$code] = true;
    }
}

$auditLabels = AuditController::getAuditLabels();
$objectTypeFilterOptions = $auditLabels['objects'];
unset($objectTypeFilterOptions['equipment_deliveries']);

$statusFilterOptions = [
    '' => 'Все',
    'success' => 'Успешно',
    'error' => 'Ошибка',
    'denied' => 'Отказано',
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
            $extraActionTypes[$code] = $auditLabels['actions'][$code] ?? $code;
        }
    }
} catch (\Throwable $e) {
    // Оставляем базовый справочник операций при недоступности выборки distinct.
}

if ($filterActionType !== '' && !isset($knownActionTypes[$filterActionType]) && !isset($extraActionTypes[$filterActionType])) {
    $extraActionTypes[$filterActionType] = $auditLabels['actions'][$filterActionType] ?? $filterActionType;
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
        <div class="arm-page__heading audit-page__heading">
            <h1 class="arm-page__title"><?= Html::encode($this->title) ?></h1>
            <span id="auditTotalBadge"
                  class="ias-badge ias-badge--neutral audit-total-badge tabular-nums"
                  aria-live="polite"
                  title="Всего событий по текущим фильтрам">Событий: —</span>
        </div>
    </header>

    <div class="arm-command-bar audit-command-bar" role="region" aria-label="Поиск и фильтры">
        <div class="audit-command-bar__top">
            <div class="audit-command-bar__left">
                <div class="arm-search">
                    <label class="visually-hidden" for="auditQuickFilter">Поиск по таблице</label>
                    <i class="fas fa-search arm-search__icon" aria-hidden="true"></i>
                    <input type="search" id="auditQuickFilter" class="form-control arm-search__input"
                           placeholder="Поиск" autocomplete="off">
                    <button type="button" class="arm-search__clear" id="auditQuickFilterClear"
                            aria-label="Очистить поиск" title="Очистить поиск" hidden>×</button>
                </div>

                <div class="audit-period-presets" role="group" aria-label="Быстрый выбор периода">
                    <button type="button" class="audit-preset-btn" data-audit-preset="today" aria-pressed="false">Сегодня</button>
                    <button type="button" class="audit-preset-btn" data-audit-preset="7d" aria-pressed="false">7 дней</button>
                    <button type="button" class="audit-preset-btn" data-audit-preset="30d" aria-pressed="false">30 дней</button>
                    <button type="button" class="audit-preset-btn" data-audit-preset="all" aria-pressed="false">Всё время</button>
                </div>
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
                <div class="dropdown audit-export-dropdown">
                    <button class="btn btn-outline-secondary arm-tool-btn dropdown-toggle"
                            type="button"
                            id="auditExportDropdown"
                            data-bs-toggle="dropdown"
                            aria-expanded="false"
                            title="Экспорт отфильтрованных событий">
                        <i class="fas fa-file-export" aria-hidden="true"></i><span class="arm-btn-label">Экспорт</span>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end" aria-labelledby="auditExportDropdown">
                        <li>
                            <a class="dropdown-item d-flex align-items-center gap-2"
                               href="<?= Html::encode(Url::to(['audit/export-xlsx'])) ?>"
                               id="auditExportXlsx">
                                <i class="fas fa-file-excel text-success" aria-hidden="true"></i>
                                <span>Excel (.xlsx)</span>
                            </a>
                        </li>
                        <li>
                            <a class="dropdown-item d-flex align-items-center gap-2"
                               href="<?= Html::encode(Url::to(['audit/export-csv'])) ?>"
                               id="auditExportCsv">
                                <i class="fas fa-file-csv text-primary" aria-hidden="true"></i>
                                <span>CSV (.csv)</span>
                            </a>
                        </li>
                    </ul>
                </div>
            </div>
        </div>

        <form id="audit-filter-form" class="audit-filters" method="get" action="<?= Html::encode(Url::to(['index'])) ?>">
            <div class="audit-filters__field audit-filters__field--date">
                <label class="audit-filters__label" for="audit-filter-from">С</label>
                <input type="date" name="from" id="audit-filter-from" class="form-control form-control-sm tabular-nums"
                       value="<?= Html::encode($filterFrom) ?>">
            </div>
            <div class="audit-filters__field audit-filters__field--date">
                <label class="audit-filters__label" for="audit-filter-to">По</label>
                <input type="date" name="to" id="audit-filter-to" class="form-control form-control-sm tabular-nums"
                       value="<?= Html::encode($filterTo) ?>">
            </div>
            <div class="audit-filters__field audit-filters__field--actor">
                <label class="audit-filters__label" for="audit-filter-actor">Пользователь</label>
                <?= Html::dropDownList('actor_id', $filterActorId, ['' => '— все —'] + ($users ?? []), [
                    'class' => 'form-select form-select-sm js-user-select-search',
                    'id' => 'audit-filter-actor',
                    'data-placeholder' => '— все —',
                ]) ?>
            </div>
            <div class="audit-filters__field audit-filters__field--action">
                <label class="audit-filters__label" for="audit-filter-action">Тип операции</label>
                <?= Html::dropDownList('action_type', $filterActionType, $actionTypeOptions, [
                    'class' => 'form-select form-select-sm',
                    'id' => 'audit-filter-action',
                ]) ?>
            </div>
            <div class="audit-filters__field audit-filters__field--object">
                <label class="audit-filters__label" for="audit-filter-object">Тип объекта</label>
                <?= Html::dropDownList('object_type', $filterObjectType, ['' => '— все —'] + $objectTypeFilterOptions, [
                    'class' => 'form-select form-select-sm',
                    'id' => 'audit-filter-object',
                ]) ?>
            </div>
            <div class="audit-filters__field audit-filters__field--status">
                <label class="audit-filters__label" for="audit-filter-status">Статус</label>
                <?= Html::dropDownList('result_status', $filterResultStatus, $statusFilterOptions, [
                    'class' => 'form-select form-select-sm',
                    'id' => 'audit-filter-status',
                ]) ?>
            </div>
            <div class="audit-filters__field audit-filters__field--object-id">
                <label class="audit-filters__label" for="audit-filter-object-id">ID объекта</label>
                <input type="text" name="object_id" id="audit-filter-object-id"
                       class="form-control form-control-sm tabular-nums"
                       value="<?= Html::encode($filterObjectId) ?>"
                       placeholder="Напр. 42"
                       autocomplete="off">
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
    . 'window.agGridAuditExportXlsxUrl = ' . Json::htmlEncode(Url::to(['audit/export-xlsx'])) . ';' . "\n"
    . 'window.agGridAuditExportCsvUrl = ' . Json::htmlEncode(Url::to(['audit/export-csv'])) . ';' . "\n"
    . 'window.AuditLabels = ' . Json::htmlEncode($auditLabels) . ';',
    \yii\web\View::POS_HEAD
);
?>
