<?php

use app\assets\UserEquipmentCardsGridAsset;
use yii\helpers\Html;
use yii\helpers\Url;

/** @var yii\web\View $this */
/** @var string $tab */
/** @var string|null $q */

UserEquipmentCardsGridAsset::register($this);

$tab = $tab ?? 'all';
$q = $q ?? '';

$this->title = 'Карточки пользователей';
$this->params['breadcrumbs'] = [];
?>
<div class="arm-page user-equipment-cards-page">
    <header class="arm-page__header">
        <div class="arm-page__heading">
            <h1 class="arm-page__title"><?= Html::encode($this->title) ?></h1>
        </div>
    </header>

    <div class="arm-command-bar" role="region" aria-label="Поиск и фильтры">
        <div class="arm-search">
            <label class="visually-hidden" for="uecQuickFilter">Поиск по таблице</label>
            <i class="fas fa-search arm-search__icon" aria-hidden="true"></i>
            <input type="search" id="uecQuickFilter" class="form-control arm-search__input"
                   placeholder="Поиск" autocomplete="off"
                   value="<?= Html::encode($q) ?>">
            <button type="button" class="arm-search__clear" id="uecQuickFilterClear"
                    aria-label="Очистить поиск" title="Очистить поиск"<?= $q === '' ? ' hidden' : '' ?>>×</button>
        </div>

        <div class="arm-command-bar__tabs" role="tablist" aria-label="Фильтр карточек">
            <ul class="nav nav-tabs arm-type-tabs">
                <li class="nav-item">
                    <a class="nav-link arm-type-tab uec-type-tab<?= $tab === 'all' ? ' active' : '' ?>"
                       href="#" role="tab" data-tab="all"
                       aria-selected="<?= $tab === 'all' ? 'true' : 'false' ?>">Все карточки</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link arm-type-tab uec-type-tab<?= $tab === 'unsigned' ? ' active' : '' ?>"
                       href="#" role="tab" data-tab="unsigned"
                       aria-selected="<?= $tab === 'unsigned' ? 'true' : 'false' ?>">Неподписанные</a>
                </li>
            </ul>
        </div>

        <div class="arm-command-bar__tools">
            <?= Html::button('<i class="fas fa-arrows-rotate" aria-hidden="true"></i><span class="arm-btn-label">Обновить</span>', [
                'class' => 'btn btn-outline-secondary arm-tool-btn',
                'type' => 'button',
                'id' => 'uecRefreshGrid',
                'title' => 'Перезагрузить данные',
            ]) ?>
        </div>
    </div>

    <div id="uecGridErrorBanner" class="alert alert-danger d-flex align-items-center justify-content-between gap-2 mb-2" role="alert" hidden>
        <span id="uecGridErrorText">Не удалось загрузить данные карточек.</span>
        <button type="button" class="btn btn-sm btn-outline-danger" id="uecRetryLoad">Повторить</button>
    </div>

    <div class="arm-grid-card">
        <div id="agGridUserEquipmentCardsContainer" class="ag-theme-quartz arm-grid-loading">
            <div class="arm-grid-loading__inner">
                <i class="fas fa-circle-notch fa-spin" aria-hidden="true"></i>
                <p>Загрузка таблицы…</p>
            </div>
        </div>
    </div>
</div>

<?= $this->render('_user_equipment_modal') ?>

<?php
$this->registerJs(
    'window.userEquipmentCardsDataUrl = ' . \yii\helpers\Json::htmlEncode(Url::to(['user-equipment-cards/get-grid-data'])) . ';'
    . 'window.userEquipmentCardsUserEquipmentUrl = ' . \yii\helpers\Json::htmlEncode(Url::to(['user-equipment-cards/user-equipment', 'userId' => '__ID__'])) . ';'
    . 'window.userEquipmentCardsDownloadUrlTemplate = ' . \yii\helpers\Json::htmlEncode(Url::to(['user-equipment-cards/download', 'userId' => '__ID__'])) . ';'
    . 'window.userEquipmentCardsMarkSignedUrlTemplate = ' . \yii\helpers\Json::htmlEncode(Url::to(['user-equipment-cards/mark-signed', 'id' => '__ID__'])) . ';'
    . 'window.agGridArmViewModalUrlTemplate = ' . \yii\helpers\Json::htmlEncode(Url::to(['arm/view-modal', 'id' => '__ID__'])) . ';'
    . 'window.uecArmRegistryUrlTemplate = ' . \yii\helpers\Json::htmlEncode(Url::to(['/arm/index', 'equipment' => '__ID__'])) . ';'
    . 'window.uecArmEditUrlTemplate = ' . \yii\helpers\Json::htmlEncode(Url::to(['/arm/index', 'edit' => '__ID__'])) . ';'
    . 'window.userEquipmentCardsTab = ' . \yii\helpers\Json::htmlEncode((string) $tab) . ';'
    . 'window.userEquipmentCardsSearch = ' . \yii\helpers\Json::htmlEncode((string) $q) . ';'
    . 'window.userEquipmentCardsDefaultLimit = 20;'
    . 'window.userEquipmentCardsCsrfParam = ' . \yii\helpers\Json::htmlEncode(Yii::$app->request->csrfParam) . ';'
    . 'window.userEquipmentCardsCsrfToken = ' . \yii\helpers\Json::htmlEncode(Yii::$app->request->csrfToken) . ';',
    \yii\web\View::POS_HEAD
);
?>
