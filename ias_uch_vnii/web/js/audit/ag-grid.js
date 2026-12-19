/**
 * AG Grid для страницы «Журнал аудита».
 */
(function() {
    'use strict';

    var gridApi;
    var quickFilterTimer;

    var DEFAULT_ACTION_LABELS = {
        'auth.login_success': 'Вход в систему (успешно)',
        'auth.login_failed': 'Неудачная попытка входа',
        'auth.logout': 'Выход из системы',

        'equipment.create': 'Создание ТС',
        'equipment.update': 'Изменение ТС',
        'equipment.delete': 'Удаление ТС',
        'equipment.reassign': 'Переназначение ТС',
        'equipment.secret_reveal': 'Просмотр пароля ТС',
        'equipment.move_to_warehouse': 'Перемещение ТС на склад',
        'equipment.issue_from_warehouse': 'Выдача ТС со склада',
        'equipment.issue_kit': 'Выдача комплекта ТС',
        'equipment.replace_from_warehouse': 'Замена ТС со склада',
        'equipment.delivery_post': 'Оприходование ТС из поставки',
        'equipment.passport': 'Печать паспорта ТС',
        'equipment.export_fleet_summary': 'Экспорт сводного отчёта по парку ТС',

        'card.sign': 'Подпись карточки закрепления',
        'delivery.post': 'Проведение поставки',
        'delivery.export_act': 'Экспорт акта поставки',
        'inventory.export_act_pdf': 'Экспорт акта инвентаризации (PDF/HTML)',

        'task.create': 'Создание заявки',
        'task.update': 'Обновление заявки',
        'task.delete': 'Удаление заявки',
        'task.change_status': 'Изменение статуса заявки',
        'task.assign_executor': 'Назначение исполнителя заявки',
        'task.update_comment': 'Изменение комментария заявки',
        'attachment.delete': 'Удаление вложения',

        'work_task.create': 'Создание задачи',
        'work_task.transition': 'Смена статуса задачи',
        'work_task.assign': 'Назначение задачи',
        'work_task.add_executor': 'Добавление исполнителя задачи',
        'work_task.remove_executor': 'Снятие исполнителя задачи',
        'work_task.comment': 'Комментарий к задаче',
        'work_task.bulk_confirm': 'Массовое подтверждение задач',
        'work_task.delete': 'Удаление задачи',

        'user.create': 'Создание пользователя',
        'user.update': 'Изменение пользователя',
        'user.delete': 'Удаление пользователя',
        'user.profile_update': 'Обновление профиля',
        'user.reset_password': 'Сброс пароля пользователя',
        'user.password_reset': 'Сброс пароля пользователя',

        'software.create': 'Добавление ПО',
        'software.update': 'Изменение ПО',
        'software.delete': 'Удаление ПО',
        'license.create': 'Добавление лицензии',
        'license.update': 'Изменение лицензии',
        'license.delete': 'Удаление лицензии',
        'equipment_software.create': 'Установка ПО на ТС',
        'equipment_software.delete': 'Удаление ПО с ТС',

        'phone_directory.create': 'Добавление контакта справочника',
        'phone_directory.update': 'Изменение контакта справочника',
        'phone_directory.delete': 'Удаление контакта справочника',
        'phone_directory.sync_from_users': 'Синхронизация справочника',

        'audit.export': 'Экспорт журнала аудита',
    };

    var DEFAULT_OBJECT_LABELS = {
        task: 'Заявка',
        work_task: 'Задача',
        user: 'Пользователь',
        attachment: 'Вложение',
        equipment: 'Актив',
        software: 'ПО',
        license: 'Лицензия',
        equipment_software: 'ПО на технике',
        delivery: 'Поставка',
        equipment_deliveries: 'Поставка',
        card: 'Карточка',
        phone_directory: 'Справочник',
        inventory: 'Инвентаризация',
        reference: 'НСИ',
        auth: 'Авторизация',
        system: 'Система',
    };

    var DEFAULT_STATUS_META = {
        success: { label: 'Успешно', badge: 'ias-badge--ok' },
        ok: { label: 'Успешно', badge: 'ias-badge--ok' },
        error: { label: 'Ошибка', badge: 'ias-badge--danger' },
        failed: { label: 'Ошибка', badge: 'ias-badge--danger' },
        fail: { label: 'Ошибка', badge: 'ias-badge--danger' },
        denied: { label: 'Отказано', badge: 'ias-badge--warn' },
        forbidden: { label: 'Отказано', badge: 'ias-badge--warn' },
        warning: { label: 'Предупреждение', badge: 'ias-badge--warn' },
    };

    function escapeText(value) {
        if (typeof window.escapeHtml === 'function') {
            return window.escapeHtml(value);
        }
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function formatNumber(num) {
        var n = Number(num);
        if (!isFinite(n)) {
            return '0';
        }
        try {
            return n.toLocaleString('ru-RU');
        } catch (e) {
            return String(n);
        }
    }

    function formatLocalIsoDate(date) {
        var y = date.getFullYear();
        var m = String(date.getMonth() + 1).padStart(2, '0');
        var d = String(date.getDate()).padStart(2, '0');
        return y + '-' + m + '-' + d;
    }

    function computePresetRange(preset) {
        var today = new Date();
        today.setHours(0, 0, 0, 0);
        if (preset === 'today') {
            var iso = formatLocalIsoDate(today);
            return { from: iso, to: iso };
        }
        if (preset === '7d') {
            var start7 = new Date(today.getTime());
            start7.setDate(start7.getDate() - 7);
            return { from: formatLocalIsoDate(start7), to: formatLocalIsoDate(today) };
        }
        if (preset === '30d') {
            var start30 = new Date(today.getTime());
            start30.setDate(start30.getDate() - 30);
            return { from: formatLocalIsoDate(start30), to: formatLocalIsoDate(today) };
        }
        return { from: '', to: '' };
    }

    function getExternalLabels(kind) {
        var ext = window.AuditLabels;
        if (!ext || typeof ext !== 'object') {
            return {};
        }
        if (kind === 'action') {
            return ext.actions || ext.actionTypes || ext.action_type || {};
        }
        if (kind === 'object') {
            return ext.objects || ext.objectTypes || ext.object_type || {};
        }
        if (kind === 'status') {
            return ext.statuses || ext.resultStatuses || ext.result_status || {};
        }
        return {};
    }

    function resolveActionLabel(code) {
        if (!code) {
            return '—';
        }
        var key = String(code);
        var ext = getExternalLabels('action');
        return ext[key] || DEFAULT_ACTION_LABELS[key] || key;
    }

    function resolveObjectLabel(code) {
        if (!code) {
            return '—';
        }
        var key = String(code);
        var ext = getExternalLabels('object');
        return ext[key] || DEFAULT_OBJECT_LABELS[key] || key;
    }

    function resolveStatusMeta(status) {
        var key = String(status || '').trim().toLowerCase();
        var ext = getExternalLabels('status');
        var base = DEFAULT_STATUS_META[key] || null;
        var customLabel = ext[key] || ext[status];
        if (typeof customLabel === 'string' && customLabel) {
            return {
                label: customLabel,
                badge: base ? base.badge : 'ias-badge--neutral',
            };
        }
        if (base) {
            return base;
        }
        return {
            label: status ? String(status) : '—',
            badge: 'ias-badge--neutral',
        };
    }

    function renderStatusBadge(status) {
        var meta = resolveStatusMeta(status);
        var titleAttr = status ? ' title="' + escapeText(status) + '"' : '';
        return '<span class="ias-badge ' + meta.badge + '"' + titleAttr + '>' + escapeText(meta.label) + '</span>';
    }

    function parsePayload(rawPayload) {
        if (rawPayload == null || rawPayload === '') {
            return { isEmpty: true, formatted: '', parsed: null };
        }
        if (typeof rawPayload === 'object') {
            return {
                isEmpty: false,
                formatted: JSON.stringify(rawPayload, null, 2),
                parsed: rawPayload,
            };
        }
        var text = String(rawPayload).trim();
        if (!text) {
            return { isEmpty: true, formatted: '', parsed: null };
        }
        try {
            var parsed = JSON.parse(text);
            return {
                isEmpty: false,
                formatted: JSON.stringify(parsed, null, 2),
                parsed: parsed,
            };
        } catch (e) {
            return {
                isEmpty: false,
                formatted: text,
                parsed: null,
            };
        }
    }

    function extractIpAddress(data, parsedPayload) {
        if (data) {
            if (data.ip_address) {
                return String(data.ip_address);
            }
            if (data.ip) {
                return String(data.ip);
            }
        }
        if (parsedPayload && typeof parsedPayload === 'object') {
            var candidate = parsedPayload.ip_address || parsedPayload.ip || parsedPayload.remote_ip || parsedPayload.client_ip;
            if (candidate) {
                return String(candidate);
            }
        }
        return '—';
    }

    function openAuditDrawer(data) {
        if (!data) {
            return;
        }
        if (!window.IASDrawer || typeof window.IASDrawer.open !== 'function') {
            console.warn('IASDrawer недоступен для отображения деталей аудита');
            return;
        }

        var actionLabel = resolveActionLabel(data.action_type);
        var objectLabel = resolveObjectLabel(data.object_type);
        var payloadInfo = parsePayload(data.payload);
        var ipAddress = extractIpAddress(data, payloadInfo.parsed);
        var errorMessage = data.error_message ? String(data.error_message).trim() : '';

        var subtitleParts = [];
        if (data.id != null && data.id !== '') {
            subtitleParts.push('Событие #' + data.id);
        }
        if (data.event_time) {
            subtitleParts.push(String(data.event_time));
        }

        var objectIdText = (data.object_id != null && data.object_id !== '')
            ? '#' + escapeText(data.object_id)
            : '—';

        var html = '<div class="ias-audit-card">';
        html += '<dl class="ias-audit-meta">';
        html += '<div class="ias-audit-meta__item">'
            + '<dt class="ias-audit-meta__label">Время</dt>'
            + '<dd class="ias-audit-meta__value tabular-nums">' + escapeText(data.event_time || '—') + '</dd>'
            + '</div>';
        html += '<div class="ias-audit-meta__item">'
            + '<dt class="ias-audit-meta__label">Статус</dt>'
            + '<dd class="ias-audit-meta__value">' + renderStatusBadge(data.result_status) + '</dd>'
            + '</div>';
        html += '<div class="ias-audit-meta__item">'
            + '<dt class="ias-audit-meta__label">Пользователь</dt>'
            + '<dd class="ias-audit-meta__value">' + escapeText(data.actor_name || '—') + '</dd>'
            + '</div>';
        html += '<div class="ias-audit-meta__item">'
            + '<dt class="ias-audit-meta__label">IP-адрес</dt>'
            + '<dd class="ias-audit-meta__value tabular-nums">' + escapeText(ipAddress) + '</dd>'
            + '</div>';
        html += '<div class="ias-audit-meta__item ias-audit-meta__item--full">'
            + '<dt class="ias-audit-meta__label">Операция</dt>'
            + '<dd class="ias-audit-meta__value">'
            + '<span>' + escapeText(actionLabel) + '</span>'
            + (data.action_type ? '<code class="ias-audit-code">' + escapeText(data.action_type) + '</code>' : '')
            + '</dd>'
            + '</div>';
        html += '<div class="ias-audit-meta__item">'
            + '<dt class="ias-audit-meta__label">Объект</dt>'
            + '<dd class="ias-audit-meta__value">'
            + '<span>' + escapeText(objectLabel) + '</span>'
            + (data.object_type ? '<code class="ias-audit-code">' + escapeText(data.object_type) + '</code>' : '')
            + '</dd>'
            + '</div>';
        html += '<div class="ias-audit-meta__item">'
            + '<dt class="ias-audit-meta__label">ID объекта</dt>'
            + '<dd class="ias-audit-meta__value tabular-nums">' + objectIdText + '</dd>'
            + '</div>';
        html += '</dl>';

        if (errorMessage) {
            html += '<section class="ias-audit-section">'
                + '<div class="ias-audit-section__header">'
                + '<h3 class="ias-audit-section__title"><i class="fas fa-circle-exclamation text-danger me-1" aria-hidden="true"></i>Сообщение об ошибке</h3>'
                + '</div>'
                + '<div class="ias-audit-error" role="alert">' + escapeText(errorMessage) + '</div>'
                + '</section>';
        }

        html += '<section class="ias-audit-section">'
            + '<div class="ias-audit-section__header">'
            + '<h3 class="ias-audit-section__title">Данные события (payload)</h3>'
            + (!payloadInfo.isEmpty
                ? '<button type="button" class="btn btn-sm btn-outline-secondary" data-ias-audit-copy-json>'
                    + '<i class="fas fa-copy me-1" aria-hidden="true"></i>Копировать JSON'
                    + '</button>'
                : '')
            + '</div>';

        if (payloadInfo.isEmpty) {
            html += '<div class="ias-audit-json ias-audit-json--empty">Дополнительные данные отсутствуют.</div>';
        } else {
            html += '<pre class="ias-audit-json">' + escapeText(payloadInfo.formatted) + '</pre>';
        }
        html += '</section>';
        html += '</div>';

        window.IASDrawer.open({
            title: actionLabel !== '—' ? actionLabel : 'Событие аудита',
            subtitle: subtitleParts.join(' · '),
            width: '620px',
            html: html,
            footerHtml: '<button type="button" class="btn btn-outline-secondary" data-ias-audit-drawer-close>Закрыть</button>',
            onLoaded: function (ctx) {
                if (!ctx || !ctx.drawer) {
                    return;
                }
                var closeBtn = ctx.drawer.querySelector('[data-ias-audit-drawer-close]');
                if (closeBtn) {
                    closeBtn.addEventListener('click', function () {
                        window.IASDrawer.close();
                    });
                }
                var copyBtn = ctx.drawer.querySelector('[data-ias-audit-copy-json]');
                if (copyBtn && !payloadInfo.isEmpty) {
                    copyBtn.addEventListener('click', function () {
                        if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
                            navigator.clipboard.writeText(payloadInfo.formatted).then(function () {
                                copyBtn.innerHTML = '<i class="fas fa-check me-1" aria-hidden="true"></i>Скопировано';
                                setTimeout(function () {
                                    copyBtn.innerHTML = '<i class="fas fa-copy me-1" aria-hidden="true"></i>Копировать JSON';
                                }, 1600);
                            }).catch(function () {});
                        }
                    });
                }
            },
        });
    }

    function getColumnDefs() {
        return [
            { headerName: 'ID', field: 'id', width: 80, filter: 'agNumberColumnFilter', hide: true },
            { headerName: 'Время', field: 'event_time', width: 165, filter: 'agTextColumnFilter' },
            { headerName: 'Пользователь', field: 'actor_name', flex: 1, minWidth: 150, filter: 'agTextColumnFilter' },
            {
                headerName: 'Операция',
                field: 'action_type',
                flex: 1,
                minWidth: 190,
                filter: 'agTextColumnFilter',
                cellRenderer: function(params) {
                    if (!params.value) {
                        return '—';
                    }
                    var label = resolveActionLabel(params.value);
                    return '<span title="' + escapeText(params.value) + '">' + escapeText(label) + '</span>';
                },
                getQuickFilterText: function(params) {
                    return params.value ? (resolveActionLabel(params.value) + ' ' + params.value) : '';
                },
            },
            {
                headerName: 'Объект',
                field: 'object_type',
                width: 145,
                filter: 'agTextColumnFilter',
                cellRenderer: function(params) {
                    if (!params.value) {
                        return '—';
                    }
                    var label = resolveObjectLabel(params.value);
                    return '<span class="ias-badge ias-badge--neutral" title="' + escapeText(params.value) + '">'
                        + escapeText(label) + '</span>';
                },
                getQuickFilterText: function(params) {
                    return params.value ? (resolveObjectLabel(params.value) + ' ' + params.value) : '';
                },
            },
            { headerName: 'ID объекта', field: 'object_id', width: 110, filter: 'agTextColumnFilter' },
            {
                headerName: 'Результат',
                field: 'result_status',
                width: 130,
                filter: 'agTextColumnFilter',
                cellRenderer: function(params) {
                    return renderStatusBadge(params.value);
                },
                getQuickFilterText: function(params) {
                    var meta = resolveStatusMeta(params.value);
                    return meta.label + ' ' + (params.value || '');
                },
            },
            { headerName: 'Доп. данные', field: 'payload', flex: 1, minWidth: 120, filter: 'agTextColumnFilter', tooltipField: 'payload', hide: true },
            { headerName: 'Ошибка', field: 'error_message', width: 180, filter: 'agTextColumnFilter', tooltipField: 'error_message', hide: true },
            {
                headerName: 'Детали',
                width: 108,
                sortable: false,
                filter: false,
                resizable: false,
                cellRenderer: function(params) {
                    if (!params.data) {
                        return '';
                    }
                    var hasError = params.data.error_message && String(params.data.error_message).trim() !== '';
                    var cls = hasError ? 'btn-outline-danger' : 'btn-outline-secondary';
                    return '<button type="button" class="btn btn-sm ' + cls + ' ias-audit-detail-btn" data-audit-detail="1">Детали</button>';
                },
            },
        ];
    }

    var localeTextRu = {
        page: 'Страница', to: 'до', of: 'из', next: 'След.', last: 'Последняя',
        first: 'Первая', previous: 'Пред.', loadingOoo: 'Загрузка...',
        noRowsToShow: 'Нет данных', filterOoo: 'Фильтр...', pageSizeSelectorLabel: 'Строк:',
        applyFilter: 'Применить', resetFilter: 'Сбросить', clearFilter: 'Очистить',
        equals: 'Равно', notEqual: 'Не равно', contains: 'Содержит', notContains: 'Не содержит',
        startsWith: 'Начинается с', endsWith: 'Заканчивается на', blank: 'Пусто', notBlank: 'Не пусто',
        filterPlaceholder: 'Введите значение...', searchOoo: 'Поиск...',
        selectAll: 'Выбрать все', unselectAll: 'Снять выбор',
        pinned: 'Закреплено', pinLeft: 'Закрепить слева', pinRight: 'Закрепить справа', noPin: 'Снять закрепление',
        autosizeThisColumn: 'Автоширина этой колонки', autosizeAllColumns: 'Автоширина всех колонок',
        resetColumns: 'Сбросить колонки', expandAll: 'Развернуть все', collapseAll: 'Свернуть все',
        copy: 'Копировать', copyWithHeaders: 'Копировать с заголовками',
        paste: 'Вставить', export: 'Экспорт',
        columns: 'Колонки', pivotMode: 'Режим сводной таблицы',
    };

    function getActiveFilterParams() {
        var params = [];
        var form = document.getElementById('audit-filter-form');
        if (!form) {
            return params;
        }
        var fields = ['from', 'to', 'actor_id', 'action_type', 'object_type', 'result_status', 'object_id'];
        for (var i = 0; i < fields.length; i++) {
            var name = fields[i];
            var el = form.querySelector('[name="' + name + '"]');
            var val = el ? String(el.value || '').trim() : '';
            if (val !== '') {
                params.push(name + '=' + encodeURIComponent(val));
            }
        }
        return params;
    }

    function buildUrlWithFilters(baseUrl) {
        var params = getActiveFilterParams();
        if (!params.length) {
            return baseUrl;
        }
        return baseUrl + (baseUrl.indexOf('?') >= 0 ? '&' : '?') + params.join('&');
    }

    function getDataUrl() {
        var base = window.agGridAuditDataUrl || '/index.php?r=audit/get-grid-data';
        return buildUrlWithFilters(base);
    }

    function syncExportLinks() {
        var xlsxLink = document.getElementById('auditExportXlsx');
        var csvLink = document.getElementById('auditExportCsv');
        if (xlsxLink) {
            var xlsxBase = window.agGridAuditExportXlsxUrl || '/index.php?r=audit/export-xlsx';
            xlsxLink.setAttribute('href', buildUrlWithFilters(xlsxBase));
        }
        if (csvLink) {
            var csvBase = window.agGridAuditExportCsvUrl || '/index.php?r=audit/export-csv';
            csvLink.setAttribute('href', buildUrlWithFilters(csvBase));
        }
    }

    function updateTotalBadge(state, result) {
        var badge = document.getElementById('auditTotalBadge');
        if (!badge) {
            return;
        }
        badge.classList.remove('ias-badge--neutral', 'ias-badge--warn', 'ias-badge--danger');

        if (state === 'loading') {
            badge.classList.add('ias-badge--neutral');
            badge.textContent = 'Событий: …';
            badge.title = 'Загрузка событий…';
            return;
        }

        if (state === 'error' || !result || !result.success) {
            badge.classList.add('ias-badge--danger');
            badge.textContent = 'Ошибка загрузки';
            badge.title = (result && result.message) ? String(result.message) : 'Не удалось загрузить события аудита';
            return;
        }

        var shown = typeof result.total === 'number' ? result.total : (result.data ? result.data.length : 0);
        var matched = typeof result.total_matched === 'number' ? result.total_matched : shown;
        var truncated = Boolean(result.truncated) || matched > shown;

        if (truncated) {
            badge.classList.add('ias-badge--warn');
            badge.textContent = 'Событий: ' + formatNumber(shown) + ' из ' + formatNumber(matched);
            badge.title = 'Показаны последние ' + formatNumber(shown) + ' из ' + formatNumber(matched)
                + ' записей. Уточните фильтры или выгрузите данные в Excel/CSV.';
        } else {
            badge.classList.add('ias-badge--neutral');
            badge.textContent = 'Событий: ' + formatNumber(matched);
            badge.title = 'Всего событий по текущим фильтрам';
        }
    }

    function syncPresetActiveState() {
        var fromInput = document.getElementById('audit-filter-from');
        var toInput = document.getElementById('audit-filter-to');
        var fromVal = fromInput ? String(fromInput.value || '').trim() : '';
        var toVal = toInput ? String(toInput.value || '').trim() : '';
        var buttons = document.querySelectorAll('[data-audit-preset]');

        for (var i = 0; i < buttons.length; i++) {
            var btn = buttons[i];
            var preset = btn.getAttribute('data-audit-preset');
            var range = computePresetRange(preset);
            var isMatch = (fromVal === range.from && toVal === range.to);
            btn.classList.toggle('is-active', isMatch);
            btn.setAttribute('aria-pressed', isMatch ? 'true' : 'false');
        }
    }

    function loadGridData() {
        if (!gridApi) {
            return;
        }
        syncExportLinks();
        updateTotalBadge('loading');
        fetch(getDataUrl())
            .then(function(r) { return r.ok ? r.json() : Promise.reject(new Error('HTTP ' + r.status)); })
            .then(function(result) {
                if (result && result.success && result.data) {
                    gridApi.setGridOption('rowData', result.data);
                    updateTotalBadge('ok', result);
                } else {
                    updateTotalBadge('error', result);
                }
            })
            .catch(function(err) {
                console.error('AG Grid (Журнал аудита): ошибка загрузки', err);
                updateTotalBadge('error', { message: err && err.message ? err.message : '' });
            });
    }

    function setQuickFilter(value) {
        if (!gridApi) {
            return;
        }
        if (typeof gridApi.setGridOption === 'function') {
            gridApi.setGridOption('quickFilterText', value);
        } else if (typeof gridApi.setQuickFilter === 'function') {
            gridApi.setQuickFilter(value);
        }
    }

    function bindCommandBar() {
        var form = document.getElementById('audit-filter-form');
        var searchInput = document.getElementById('auditQuickFilter');
        var searchClear = document.getElementById('auditQuickFilterClear');
        var applyBtn = document.getElementById('auditApplyFilters');
        var refreshBtn = document.getElementById('auditRefreshGrid');
        var fromInput = document.getElementById('audit-filter-from');
        var toInput = document.getElementById('audit-filter-to');
        var exportDropdown = document.getElementById('auditExportDropdown');
        var exportXlsx = document.getElementById('auditExportXlsx');
        var exportCsv = document.getElementById('auditExportCsv');

        if (form) {
            form.addEventListener('submit', function(e) {
                e.preventDefault();
                loadGridData();
            });
            form.addEventListener('change', function() {
                syncExportLinks();
                syncPresetActiveState();
            });
            form.addEventListener('input', function() {
                syncExportLinks();
            });
        }

        if (fromInput) {
            fromInput.addEventListener('change', syncPresetActiveState);
        }
        if (toInput) {
            toInput.addEventListener('change', syncPresetActiveState);
        }

        var presetButtons = document.querySelectorAll('[data-audit-preset]');
        for (var i = 0; i < presetButtons.length; i++) {
            presetButtons[i].addEventListener('click', function() {
                var preset = this.getAttribute('data-audit-preset');
                var range = computePresetRange(preset);
                if (fromInput) {
                    fromInput.value = range.from;
                }
                if (toInput) {
                    toInput.value = range.to;
                }
                syncPresetActiveState();
                loadGridData();
            });
        }

        if (applyBtn) {
            applyBtn.addEventListener('click', function() {
                loadGridData();
            });
        }

        if (refreshBtn) {
            refreshBtn.addEventListener('click', function() {
                loadGridData();
            });
        }

        if (exportDropdown) {
            exportDropdown.addEventListener('show.bs.dropdown', syncExportLinks);
            exportDropdown.addEventListener('click', syncExportLinks);
        }

        if (exportXlsx) {
            exportXlsx.addEventListener('click', function() {
                syncExportLinks();
            });
        }

        if (exportCsv) {
            exportCsv.addEventListener('click', function() {
                syncExportLinks();
            });
        }

        if (searchInput) {
            searchInput.addEventListener('input', function() {
                var value = searchInput.value.trim();
                if (searchClear) {
                    searchClear.hidden = value === '';
                }
                clearTimeout(quickFilterTimer);
                quickFilterTimer = setTimeout(function() {
                    setQuickFilter(value);
                }, 200);
            });
        }

        if (searchClear && searchInput) {
            searchClear.addEventListener('click', function() {
                searchInput.value = '';
                searchClear.hidden = true;
                setQuickFilter('');
                searchInput.focus();
            });
        }

        syncPresetActiveState();
        syncExportLinks();
    }

    function init() {
        var container = document.getElementById('agGridAuditContainer');
        if (container) {
            container.classList.remove('arm-grid-loading');
        }
        if (!container || typeof agGrid === 'undefined') {
            if (container) {
                container.innerHTML = '<p class="text-muted p-4">Загрузка таблицы…</p>';
            }
            return;
        }
        container.innerHTML = '';

        var gridOpts = {
            columnDefs: getColumnDefs(),
            theme: 'legacy',
            animateRows: true,
            defaultColDef: (window.AgGridWrap && window.AgGridWrap.mergeDefaultColDef)
                ? window.AgGridWrap.mergeDefaultColDef({ sortable: true, filter: true, resizable: true }, true)
                : { sortable: true, filter: true, resizable: true },
            pagination: false,
            domLayout: 'normal',
            rowStyle: { cursor: 'pointer' },
            localeText: localeTextRu,
            onRowClicked: function(params) {
                if (!params || !params.data) {
                    return;
                }
                var target = params.event && params.event.target ? params.event.target : null;
                var isDetailBtn = !!(target && target.closest && target.closest('[data-audit-detail]'));
                if (!isDetailBtn) {
                    var selection = window.getSelection ? String(window.getSelection()).trim() : '';
                    if (selection !== '') {
                        return;
                    }
                    if (target && target.closest && target.closest('a, input, select, textarea')) {
                        return;
                    }
                }
                openAuditDrawer(params.data);
            },
            onGridReady: function(params) {
                gridApi = params.api;
                container.classList.remove('arm-grid-loading');
                bindCommandBar();
                loadGridData();
            },
        };
        var createGrid = window.iasCreateGrid || (window.AgGridFilter && window.AgGridFilter.iasCreateGrid);
        (typeof createGrid === 'function' ? createGrid : agGrid.createGrid.bind(agGrid))(container, gridOpts);
    }

    window.refreshAuditGrid = function() {
        loadGridData();
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function() { setTimeout(init, 100); });
    } else {
        setTimeout(init, 100);
    }
})();
