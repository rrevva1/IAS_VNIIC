<?php
/**
 * Карточка актива (просмотр).
 *
 * @var yii\web\View $this
 * @var app\models\entities\Equipment $model
 * @var array $chars Характеристики из part_char_values
 * @var app\models\entities\EquipHistory[] $history
 * @var list<array{user_id: int|null, user_name: string, from: string|null, to: string|null, is_current: bool}> $responsibleHistory
 * @var bool $isModal
 * @var bool $isHost
 * @var array{monitor?: array, disk?: array, ups?: array} $linkedComponents
 * @var list<array{type_label: string, icon_class: string, id: ?int, label: string, inventory_number: string}> $linkedComponentRows
 * @var array<int, array<string, mixed>> $photos
 */

use app\components\EquipmentCharCatalog;
use yii\helpers\Html;
use yii\helpers\Url;

$isModal = !empty($isModal);

$isOrgTech = EquipmentCharCatalog::isPrinterOrMfuType($model->resolveEquipmentTypeName());
$isMiscEquipment = EquipmentCharCatalog::isMiscType($model->resolveEquipmentTypeName());
$cartridgeStatus = $isOrgTech
    ? EquipmentCharCatalog::formatCartridgeProcurementStatus($model->description)
    : '';
$printerComment = $isOrgTech
    ? EquipmentCharCatalog::formatPrinterComment($model->description)
    : '';
$equipmentTypeName = $model->resolveEquipmentTypeName() ?: '—';
$status = $model->equipmentStatus;
$statusCode = $status ? (string) $status->status_code : '';
$statusBadgeMap = [
    'in_use' => 'arm-view-status--in-use',
    'in_stock' => 'arm-view-status--stock',
    'in_repair' => 'arm-view-status--repair',
    'faulty' => 'arm-view-status--faulty',
    'writeoff' => 'arm-view-status--writeoff',
];
$statusBadgeClass = $statusBadgeMap[$statusCode] ?? 'arm-view-status--stock';

$headerIconClass = EquipmentCharCatalog::resolveEquipmentTypeIconClass(
    $equipmentTypeName,
    $model->inventory_number
);

$canEdit = Yii::$app->user->identity
    && (Yii::$app->user->identity->isAdministrator() || (int) $model->responsible_user_id === (int) Yii::$app->user->id);
$isAdmin = Yii::$app->user->identity && Yii::$app->user->identity->isAdministrator();
$canAccessArm = Yii::$app->user->identity && Yii::$app->user->identity->canAccessArm();
$assetCode = $model->hasAttribute('asset_code') ? trim((string) ($model->getAttribute('asset_code') ?? '')) : '';

$displayTitle = trim((string) ($model->name ?: ''));
if ($displayTitle === '') {
    $displayTitle = trim((string) ($model->inventory_number ?: 'Техника'));
}

if (!$isModal) {
    $this->title = $displayTitle;
    $this->params['breadcrumbs'][] = $this->title;
}

$formatDate = static function (?string $date): string {
    if ($date === null || trim($date) === '') {
        return '';
    }
    try {
        return (new \DateTimeImmutable(trim($date)))->format('d.m.Y');
    } catch (\Exception $e) {
        return trim($date);
    }
};

$formatDateTime = static function (?string $date): string {
    if ($date === null || trim($date) === '') {
        return '';
    }
    try {
        return (new \DateTimeImmutable(trim($date)))->format('d.m.Y H:i');
    } catch (\Exception $e) {
        return trim($date);
    }
};

$renderValue = static function ($value, bool $allowEmpty = true): string {
    if ($value === null || $value === '') {
        return $allowEmpty ? '<span class="arm-view-dl__value arm-view-dl__value--empty">—</span>' : '';
    }
    if (is_bool($value)) {
        return Html::tag('span', $value ? 'Да' : 'Нет', ['class' => 'arm-view-dl__value']);
    }

    return Html::tag('span', Html::encode((string) $value), ['class' => 'arm-view-dl__value']);
};

$warrantySummary = '—';
if ($model->warranty_years !== null && $model->warranty_years !== '') {
    $years = (float) $model->warranty_years;
    $yearsLabel = $years == 1 ? '1 год' : (($years >= 2 && $years <= 4) ? $years . ' года' : $years . ' лет');
    $until = $model->getWarrantyUntilDisplay();
    $warrantySummary = $yearsLabel . ($until !== '' ? ', до ' . $until : '');
} elseif ($model->getWarrantyUntilDisplay() !== '') {
    $warrantySummary = 'до ' . $model->getWarrantyUntilDisplay();
}

$charLabels = array_merge([
    'cpu' => 'Процессор',
    'ram' => 'Оперативная память',
    'disk' => 'Накопители',
    'monitor' => 'Монитор',
    'screen_diagonal' => 'Диагональ экрана',
    'monitor_inv' => '№ монитора',
    'hostname' => 'Имя компьютера',
    'ip' => 'IP-адрес',
    'os' => 'Операционная система',
    'ups_battery' => 'Модель аккумулятора',
    'ups_battery_replaced_at' => 'Дата замены аккумулятора',
    'ups_battery_service_life' => 'Срок службы аккумулятора',
], array_merge(
    EquipmentCharCatalog::getPrinterMfuCharDisplayLabels(),
    EquipmentCharCatalog::getScannerCharDisplayLabels(),
    EquipmentCharCatalog::getServerCharDisplayLabels(),
    EquipmentCharCatalog::getMiscCharDisplayLabels()
));
$isMonitorEquipment = str_contains(mb_strtolower(trim($equipmentTypeName)), 'монитор');
$isHost = !empty($isHost);
$linkedComponentRows = $linkedComponentRows ?? [];
$visibleChars = [];
foreach ($charLabels as $key => $label) {
    if ($isMiscEquipment && $key === 'misc_description') {
        continue;
    }
    if ($key === 'monitor_inv' && $isMonitorEquipment) {
        continue;
    }
    if ($isHost && in_array($key, ['monitor', 'monitor_inv'], true)) {
        continue;
    }
    if (!empty($chars[$key])) {
        $displayValue = $chars[$key];
        if ($key === 'ups_battery_replaced_at') {
            $displayValue = EquipmentCharCatalog::formatPartCharDateDisplay($displayValue);
        } elseif ($key === 'ups_battery_service_life') {
            $displayValue = EquipmentCharCatalog::formatUpsBatteryServiceLifeDisplay($displayValue);
        }
        $visibleChars[$key] = ['label' => $label, 'value' => $displayValue];
    }
}

$eventTypeLabels = [
    'create' => 'Создание записи',
    'update' => 'Изменение данных',
    'move' => 'Перемещение',
    'assign' => 'Назначение ответственного',
    'unassign' => 'Снятие ответственного',
    'status_change' => 'Изменение статуса',
    'maintenance' => 'Обслуживание',
    'writeoff' => 'Списание',
    'archive' => 'Архивация',
    'restore' => 'Восстановление из архива',
];

$relatedTasks = $model->getTasks()->with('status')->orderBy(['created_at' => SORT_DESC])->limit(20)->all();
?>

<div class="arm-view"
     data-equipment-id="<?= (int) $model->id ?>"
     data-can-edit-photos="0">
    <div id="armViewHeaderSlot">
    <header class="arm-view__header">
        <div class="arm-view__header-layout">
            <div class="arm-view__header-icon" aria-hidden="true">
                <i class="fas <?= Html::encode($headerIconClass) ?>"></i>
            </div>
            <div class="arm-view__header-content">
                <div class="arm-view__header-top">
                    <span class="arm-view__type"><?= Html::encode($equipmentTypeName) ?></span>
                </div>
                <div class="arm-view__title-row">
                    <h1 class="arm-view__title"><?= Html::encode($displayTitle) ?></h1>
                    <?php if ($status || $cartridgeStatus !== ''): ?>
                    <div class="arm-view__badges">
                        <?php if ($status): ?>
                            <span class="arm-view-badge-status <?= Html::encode($statusBadgeClass) ?>">
                                <?= Html::encode($status->status_name) ?>
                            </span>
                        <?php endif; ?>
                        <?php if ($cartridgeStatus === EquipmentCharCatalog::CARTRIDGE_ACCOUNTED_LABEL): ?>
                            <span class="arm-view-badge-status arm-view-badge--cartridge-ok"><?= Html::encode($cartridgeStatus) ?></span>
                        <?php elseif ($cartridgeStatus === EquipmentCharCatalog::CARTRIDGE_NOT_ACCOUNTED_LABEL): ?>
                            <span class="arm-view-badge-status arm-view-badge--cartridge-no"><?= Html::encode($cartridgeStatus) ?></span>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>
                <?php if ($assetCode !== '' || trim((string) $model->inventory_number) !== '' || trim((string) $model->serial_number) !== ''): ?>
                <ul class="arm-view__meta" role="list">
                    <?php if ($assetCode !== ''): ?>
                    <li class="arm-view__meta-chip">
                        <span class="arm-view__meta-label">Код актива</span>
                        <span class="arm-view__meta-value font-monospace"><?= Html::encode($assetCode) ?></span>
                    </li>
                    <?php endif; ?>
                    <?php if (trim((string) $model->inventory_number) !== ''): ?>
                    <li class="arm-view__meta-chip">
                        <span class="arm-view__meta-label">Инв. №</span>
                        <span class="arm-view__meta-value"><?= Html::encode($model->inventory_number) ?></span>
                    </li>
                    <?php endif; ?>
                    <?php if (trim((string) $model->serial_number) !== ''): ?>
                    <li class="arm-view__meta-chip">
                        <span class="arm-view__meta-label">Серийный №</span>
                        <span class="arm-view__meta-value"><?= Html::encode($model->serial_number) ?></span>
                    </li>
                    <?php endif; ?>
                </ul>
                <?php endif; ?>
            </div>
        </div>
    </header>
    </div>

    <div class="arm-view__actions">
        <?php if ($canEdit): ?>
            <?= Html::button('<i class="fas fa-pen" aria-hidden="true"></i> Редактировать', [
                'class' => 'btn arm-tool-btn arm-view-btn arm-view-btn--edit',
                'type' => 'button',
                'data-arm-edit' => (int) $model->id,
            ]) ?>
        <?php endif; ?>
        <div class="dropdown d-inline-block">
            <button class="btn arm-tool-btn arm-view-btn arm-view-btn--close dropdown-toggle"
                    type="button"
                    id="armViewPassportDropdown-<?= (int) $model->id ?>"
                    data-bs-toggle="dropdown"
                    aria-expanded="false">
                <i class="fas fa-id-card" aria-hidden="true"></i> Паспорт
            </button>
            <ul class="dropdown-menu" aria-labelledby="armViewPassportDropdown-<?= (int) $model->id ?>">
                <li>
                    <?= Html::a(
                        '<i class="fas fa-print me-2" aria-hidden="true"></i>Печать / HTML',
                        ['/arm/passport', 'id' => (int) $model->id, 'format' => 'html'],
                        [
                            'class' => 'dropdown-item',
                            'target' => '_blank',
                            'rel' => 'noopener',
                        ]
                    ) ?>
                </li>
                <li>
                    <?= Html::a(
                        '<i class="fas fa-file-pdf me-2" aria-hidden="true"></i>Скачать PDF',
                        ['/arm/passport', 'id' => (int) $model->id, 'format' => 'pdf'],
                        [
                            'class' => 'dropdown-item',
                        ]
                    ) ?>
                </li>
            </ul>
        </div>
        <?php if ($canAccessArm): ?>
            <?= Html::a(
                '<i class="fas fa-barcode" aria-hidden="true"></i> Наклейка А4',
                ['/inventory/print-labels', 'ids' => (int) $model->id, 'layout' => '3x8', 'format' => 'html'],
                [
                    'class' => 'btn arm-tool-btn arm-view-btn arm-view-btn--close',
                    'target' => '_blank',
                    'rel' => 'noopener',
                    'title' => 'Печать штрихкод-наклейки А4',
                ]
            ) ?>
        <?php endif; ?>
        <?php if ($isModal): ?>
            <?= Html::button('<i class="fas fa-xmark" aria-hidden="true"></i> Закрыть', [
                'class' => 'btn arm-tool-btn arm-view-btn arm-view-btn--close',
                'type' => 'button',
                'data-bs-dismiss' => 'modal',
            ]) ?>
        <?php else: ?>
            <?= Html::a('<i class="fas fa-arrow-left" aria-hidden="true"></i> К списку', ['index'], [
                'class' => 'btn arm-tool-btn arm-view-btn arm-view-btn--close',
            ]) ?>
        <?php endif; ?>
    </div>

    <div class="arm-view__grid">
        <section class="arm-view-card" aria-labelledby="arm-view-section-assignment">
            <h2 id="arm-view-section-assignment" class="arm-view-card__title">Закрепление</h2>
            <div class="arm-view-card__body">
                <dl class="arm-view-dl">
                    <div class="arm-view-dl__row">
                        <dt class="arm-view-dl__label">Ответственный</dt>
                        <dd><?= $renderValue($model->responsibleUser ? $model->responsibleUser->getDisplayName() : null) ?></dd>
                    </div>
                    <div class="arm-view-dl__row">
                        <dt class="arm-view-dl__label">Местоположение</dt>
                        <dd><?= $renderValue($model->location ? $model->location->name : null) ?></dd>
                    </div>
                </dl>
            </div>
        </section>

        <section class="arm-view-card" aria-labelledby="arm-view-section-purchase">
            <h2 id="arm-view-section-purchase" class="arm-view-card__title">Закупка и гарантия</h2>
            <div class="arm-view-card__body">
                <dl class="arm-view-dl">
                    <div class="arm-view-dl__row">
                        <dt class="arm-view-dl__label">Поставщик</dt>
                        <dd><?= $renderValue($model->supplier) ?></dd>
                    </div>
                    <div class="arm-view-dl__row">
                        <dt class="arm-view-dl__label">Дата закупки</dt>
                        <dd><?= $renderValue($formatDate($model->purchase_date) ?: null) ?></dd>
                    </div>
                    <div class="arm-view-dl__row">
                        <dt class="arm-view-dl__label">Гарантия</dt>
                        <dd><?= $renderValue($warrantySummary === '—' ? null : $warrantySummary) ?></dd>
                    </div>
                    <?php if ($isOrgTech && $cartridgeStatus !== ''): ?>
                    <div class="arm-view-dl__row">
                        <dt class="arm-view-dl__label">Закупка картриджей</dt>
                        <dd><?= $renderValue($cartridgeStatus) ?></dd>
                    </div>
                    <?php endif; ?>
                </dl>
            </div>
        </section>
    </div>

    <?php if (!empty($linkedComponentRows)): ?>
    <section class="arm-view-section" aria-labelledby="arm-view-linked-title">
        <h2 id="arm-view-linked-title" class="arm-view-section__title">Привязанная техника</h2>
        <ul class="arm-view-linked-list">
            <?php foreach ($linkedComponentRows as $linkedRow): ?>
            <li class="arm-view-linked-list__item">
                <span class="arm-view-linked-list__type" title="<?= Html::encode($linkedRow['type_label']) ?>">
                    <i class="fas <?= Html::encode($linkedRow['icon_class']) ?>" aria-hidden="true"></i>
                    <span class="arm-view-linked-list__type-text"><?= Html::encode($linkedRow['type_label']) ?></span>
                </span>
                <div class="arm-view-linked-list__body">
                    <?php if (!empty($linkedRow['id'])): ?>
                        <?= Html::button(Html::encode($linkedRow['label']), [
                            'class' => 'btn btn-link p-0 arm-view-linked-list__link',
                            'type' => 'button',
                            'data-arm-view' => (int) $linkedRow['id'],
                            'title' => 'Открыть карточку: ' . $linkedRow['label'],
                        ]) ?>
                    <?php else: ?>
                        <span class="arm-view-linked-list__label"><?= Html::encode($linkedRow['label']) ?></span>
                    <?php endif; ?>
                    <?php
                    $linkedInv = trim((string) ($linkedRow['inventory_number'] ?? ''));
                    if ($linkedInv !== '' && $linkedInv !== trim((string) $linkedRow['label'])):
                    ?>
                        <span class="arm-view-linked-list__inv text-muted">Инв. № <?= Html::encode($linkedInv) ?></span>
                    <?php endif; ?>
                </div>
            </li>
            <?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>

    <?php if (!empty($visibleChars)): ?>
    <section class="arm-view-section" aria-labelledby="arm-view-config-title">
        <h2 id="arm-view-config-title" class="arm-view-section__title">Конфигурация</h2>
        <div class="arm-view-card">
            <div class="arm-view-specs">
                <?php foreach ($visibleChars as $specKey => $spec): ?>
                <div class="arm-view-spec">
                    <span class="arm-view-spec__label"><?= Html::encode($spec['label']) ?></span>
                    <?php if ($specKey === 'printer_password'): ?>
                    <span class="arm-view-spec__value d-inline-flex align-items-center flex-wrap gap-2">
                        <span class="arm-secret-value font-monospace" data-masked="••••••••">••••••••</span>
                        <?php if ($isAdmin): ?>
                            <?php
                            $revealUrl = Url::to(['/arm/reveal-secret', 'id' => (int) $model->id]);
                            $csrfParam = Yii::$app->request->csrfParam;
                            $csrfToken = Yii::$app->request->getCsrfToken();
                            $revealOnClick = <<<'JS'
(function(btn){
    var wrap = btn.closest('.arm-view-spec__value');
    var valEl = wrap ? wrap.querySelector('.arm-secret-value') : null;
    var copyBtn = wrap ? wrap.querySelector('.arm-secret-copy-btn') : null;
    var countdownEl = wrap ? wrap.querySelector('.arm-secret-countdown') : null;
    if (!valEl) return;
    var notify = function(msg, type){
        if (typeof window.IASNotify === 'function') {
            window.IASNotify(msg, type || 'info');
        }
    };
    var hideSecret = function(){
        if (btn._countdownInterval) {
            clearInterval(btn._countdownInterval);
            btn._countdownInterval = null;
        }
        valEl.textContent = valEl.getAttribute('data-masked') || '••••••••';
        valEl.dataset.secretValue = '';
        btn.dataset.revealed = '0';
        btn.textContent = 'Показать (с записью в аудит)';
        if (copyBtn) {
            copyBtn.hidden = true;
        }
        if (countdownEl) {
            countdownEl.hidden = true;
            countdownEl.textContent = '';
        }
    };
    if (btn.dataset.revealed === '1') {
        hideSecret();
        return;
    }
    var url = btn.getAttribute('data-reveal-url') || '';
    var csrfMetaParam = document.querySelector('meta[name="csrf-param"]');
    var csrfMetaToken = document.querySelector('meta[name="csrf-token"]');
    var csrfParam = (csrfMetaParam && csrfMetaParam.content) || btn.getAttribute('data-csrf-param') || '_csrf';
    var csrfToken = (csrfMetaToken && csrfMetaToken.content) || btn.getAttribute('data-csrf-token') || '';
    btn.disabled = true;
    fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
            'X-Requested-With': 'XMLHttpRequest'
        },
        body: encodeURIComponent(csrfParam) + '=' + encodeURIComponent(csrfToken)
    })
    .then(function(r){ return r.ok ? r.json() : Promise.reject(new Error('HTTP ' + r.status)); })
    .then(function(data){
        if (!data || !data.success || typeof data.value !== 'string') {
            notify((data && data.message) || 'Не удалось получить пароль.', 'danger');
            return;
        }
        valEl.textContent = data.value;
        valEl.dataset.secretValue = data.value;
        btn.dataset.revealed = '1';
        btn.textContent = 'Скрыть';
        if (copyBtn) {
            copyBtn.hidden = false;
        }
        var remaining = 30;
        if (countdownEl) {
            countdownEl.textContent = 'Скроется через ' + remaining + ' с';
            countdownEl.hidden = false;
        }
        if (btn._countdownInterval) {
            clearInterval(btn._countdownInterval);
        }
        btn._countdownInterval = setInterval(function(){
            if (!document.body.contains(valEl)) {
                clearInterval(btn._countdownInterval);
                btn._countdownInterval = null;
                return;
            }
            remaining -= 1;
            if (remaining <= 0) {
                hideSecret();
                return;
            }
            if (countdownEl) {
                countdownEl.textContent = 'Скроется через ' + remaining + ' с';
            }
        }, 1000);
    })
    .catch(function(){
        notify('Не удалось получить пароль.', 'danger');
    })
    .finally(function(){
        btn.disabled = false;
    });
})(this);
JS;
                            $copyOnClick = <<<'JS'
(function(copyBtn){
    var wrap = copyBtn.closest('.arm-view-spec__value');
    var valEl = wrap ? wrap.querySelector('.arm-secret-value') : null;
    var secret = valEl ? (valEl.dataset.secretValue || '') : '';
    if (!secret) return;
    var notify = function(msg, type){
        if (typeof window.IASNotify === 'function') {
            window.IASNotify(msg, type || 'info');
        }
    };
    var markCopied = function(){
        var labelEl = copyBtn.querySelector('span');
        if (labelEl) {
            labelEl.textContent = 'Скопировано';
            if (copyBtn._copiedTimer) { clearTimeout(copyBtn._copiedTimer); }
            copyBtn._copiedTimer = setTimeout(function(){
                if (labelEl) { labelEl.textContent = 'Копировать'; }
                copyBtn._copiedTimer = null;
            }, 2000);
        }
        notify('Пароль скопирован в буфер обмена', 'success');
    };
    var fallbackCopy = function(text){
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', '');
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        var ok = false;
        try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
        document.body.removeChild(ta);
        if (ok) {
            markCopied();
        } else {
            notify('Не удалось скопировать пароль.', 'danger');
        }
    };
    if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
        navigator.clipboard.writeText(secret).then(markCopied).catch(function(){ fallbackCopy(secret); });
    } else {
        fallbackCopy(secret);
    }
})(this);
JS;
                            ?>
                            <?= Html::button('Показать (с записью в аудит)', [
                                'type' => 'button',
                                'class' => 'btn btn-sm btn-outline-secondary',
                                'data-reveal-url' => $revealUrl,
                                'data-csrf-param' => $csrfParam,
                                'data-csrf-token' => $csrfToken,
                                'onclick' => preg_replace('/\s+/', ' ', trim($revealOnClick)),
                            ]) ?>
                            <?= Html::button('<i class="fas fa-copy me-1" aria-hidden="true"></i><span>Копировать</span>', [
                                'type' => 'button',
                                'class' => 'btn btn-sm btn-outline-primary arm-secret-copy-btn',
                                'hidden' => true,
                                'aria-label' => 'Скопировать пароль',
                                'title' => 'Скопировать пароль',
                                'onclick' => preg_replace('/\s+/', ' ', trim($copyOnClick)),
                            ]) ?>
                            <span class="arm-secret-countdown badge text-bg-light border text-secondary fw-normal" hidden aria-live="polite"></span>
                        <?php endif; ?>
                    </span>
                    <?php else: ?>
                    <span class="arm-view-spec__value"><?= nl2br(Html::encode($spec['value'])) ?></span>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <?= $this->render('_view_photos', [
        'photos' => $photos ?? [],
    ]) ?>

    <?php
    if ($isMiscEquipment) {
        $noteText = EquipmentCharCatalog::normalizeEquipmentComment($chars['misc_description'] ?? '');
        if ($noteText === '') {
            $noteText = EquipmentCharCatalog::normalizeEquipmentComment($model->description);
        }
    } else {
        $noteText = $isOrgTech
            ? $printerComment
            : EquipmentCharCatalog::normalizeEquipmentComment($model->description);
    }
    if ($noteText !== ''):
    ?>
    <section class="arm-view-section" aria-labelledby="arm-view-note-title">
        <h2 id="arm-view-note-title" class="arm-view-section__title"><?= $isOrgTech ? 'Комментарий' : 'Примечание' ?></h2>
        <div class="arm-view-card">
            <div class="arm-view-card__body" style="padding: 1rem;">
                <p class="mb-0 arm-view-dl__value arm-view-dl__value--pre"><?= nl2br(Html::encode($noteText)) ?></p>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <?php if (!empty($relatedTasks)): ?>
    <section class="arm-view-section" aria-labelledby="arm-view-tasks-title">
        <h2 id="arm-view-tasks-title" class="arm-view-section__title">Связанные заявки</h2>
        <ul class="arm-view-list">
            <?php foreach ($relatedTasks as $t): ?>
            <li class="arm-view-list__item">
                <div>
                    <strong>№<?= (int) $t->id ?></strong>
                    — <?= Html::encode($t->title ?: mb_substr((string) $t->description, 0, 80)) ?>
                    <?php if ($t->status): ?>
                        <span class="badge bg-light text-dark ms-1"><?= Html::encode($t->status->status_name) ?></span>
                    <?php endif; ?>
                    <div class="text-muted small"><?= Html::encode($formatDate($t->created_at)) ?></div>
                </div>
                <?= Html::a('Открыть', ['/tasks/index', 'task' => $t->id], [
                    'class' => 'btn btn-sm arm-view-btn arm-view-btn--link',
                    'target' => '_blank',
                    'rel' => 'noopener',
                ]) ?>
            </li>
            <?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>

    <?php
    $responsibleHistory = $responsibleHistory ?? [];
    $formatPeriod = static function (?string $from, ?string $to, bool $isCurrent) use ($formatDate): string {
        $fromLabel = $from ? $formatDate($from) : '—';
        if ($isCurrent || $to === null || trim((string) $to) === '') {
            return $fromLabel . ' — н.в.';
        }

        return $fromLabel . ' — ' . $formatDate($to);
    };
    ?>

    <?php if ($responsibleHistory !== []): ?>
    <section class="arm-view-section" aria-labelledby="arm-view-users-history-title">
        <details class="arm-view-history">
            <summary id="arm-view-users-history-title" class="arm-view-history__summary">
                История пользователей
                <span class="arm-view-history__count"><?= count($responsibleHistory) ?></span>
            </summary>
            <ul class="arm-view-history-list">
                <?php foreach ($responsibleHistory as $period): ?>
                <li class="arm-view-history-list__item<?= !empty($period['is_current']) ? ' is-current' : '' ?>">
                    <div class="arm-view-history-list__user">
                        <?= Html::encode($period['user_name'] ?: 'не назначен') ?>
                        <?php if (!empty($period['is_current'])): ?>
                            <span class="arm-view-history-list__badge">сейчас</span>
                        <?php endif; ?>
                    </div>
                    <div class="arm-view-history-list__period">
                        <?= Html::encode($formatPeriod(
                            $period['from'] ?? null,
                            $period['to'] ?? null,
                            !empty($period['is_current'])
                        )) ?>
                    </div>
                </li>
                <?php endforeach; ?>
            </ul>
        </details>
    </section>
    <?php endif; ?>

    <?php if (!empty($history)): ?>
    <section class="arm-view-section" aria-labelledby="arm-view-history-title">
        <details class="arm-view-history">
            <summary id="arm-view-history-title" class="arm-view-history__summary">
                История перемещений и изменений
                <span class="arm-view-history__count"><?= count($history) ?></span>
            </summary>
            <ul class="arm-view-timeline">
            <?php foreach ($history as $h): ?>
            <?php
                $details = trim($h->getFormattedDetails());
                $commentLabel = $h->getCommentLabel();
                $actorName = $h->changedByUser
                    ? trim((string) ($h->changedByUser->full_name ?: $h->changedByUser->email ?: ''))
                    : '';
            ?>
            <li class="arm-view-timeline__item">
                <div class="arm-view-timeline__date"><?= Html::encode($formatDateTime($h->changed_at)) ?></div>
                <div class="arm-view-timeline__event">
                    <?= Html::encode($eventTypeLabels[$h->event_type] ?? $h->event_type) ?>
                </div>
                <?php if ($details !== ''): ?>
                    <div class="arm-view-timeline__detail"><?= Html::encode($details) ?></div>
                <?php endif; ?>
                <?php if ($actorName !== ''): ?>
                    <div class="arm-view-timeline__actor">Выполнил: <?= Html::encode($actorName) ?></div>
                <?php endif; ?>
                <?php if ($commentLabel !== null): ?>
                    <div class="arm-view-timeline__comment"><?= Html::encode($commentLabel) ?></div>
                <?php endif; ?>
            </li>
            <?php endforeach; ?>
            </ul>
        </details>
    </section>
    <?php endif; ?>

    <details class="arm-view-service">
        <summary>Служебная информация</summary>
        <div class="arm-view-card mt-2">
            <div class="arm-view-card__body">
                <dl class="arm-view-dl">
                    <div class="arm-view-dl__row">
                        <dt class="arm-view-dl__label">ID в системе</dt>
                        <dd><?= $renderValue($model->id) ?></dd>
                    </div>
                    <div class="arm-view-dl__row">
                        <dt class="arm-view-dl__label">Создано</dt>
                        <dd><?= $renderValue($formatDateTime($model->created_at) ?: null) ?></dd>
                    </div>
                    <div class="arm-view-dl__row">
                        <dt class="arm-view-dl__label">Обновлено</dt>
                        <dd><?= $renderValue($formatDateTime($model->updated_at) ?: null) ?></dd>
                    </div>
                </dl>
            </div>
        </div>
    </details>
</div>
