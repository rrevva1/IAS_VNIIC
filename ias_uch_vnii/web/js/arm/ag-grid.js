/**
 * AG Grid для страницы «Учет ТС».
 * Колонки в порядке Основного учёта; данные из arm/get-grid-data.
 * Вкладки по типам техники, модальное «Переместить/Переназначить», пагинация «все», русская локаль.
 */
(function() {
    'use strict';

    let gridApi;
    let armQuickSearchText = '';
    let armQuickFilterTimer = null;
    const ARM_CLIENT_DATA_LIMIT = 50000;
    const ARM_COLUMNS_STORAGE_PREFIX = 'arm-columns:v7:';
    let armFitColumnsTimer = null;
    /** Не сбрасывать ширину после ручного изменения столбца мышью. */
    let armSuppressFitUntil = 0;

    function shouldSkipFitArmColumns() {
        return Date.now() < armSuppressFitUntil;
    }

    function markArmColumnUserResize() {
        armSuppressFitUntil = Date.now() + 2500;
    }

    function scheduleArmGridRowHeights() {
        if (window.AgGridWrap && gridApi) {
            window.AgGridWrap.scheduleResetRowHeights(gridApi);
        }
    }

    /** Высота строки: база и шаг — в CSS (#agGridArmContainer, --arm-grid-row-*). */
    function getArmGridRowHeight(lines) {
        var el = document.getElementById('agGridArmContainer');
        var style = el ? getComputedStyle(el) : null;
        var base = style ? parseFloat(style.getPropertyValue('--arm-grid-row-base')) : NaN;
        var step = style ? parseFloat(style.getPropertyValue('--arm-grid-row-step')) : NaN;
        var max = style ? parseFloat(style.getPropertyValue('--arm-grid-row-max')) : NaN;
        if (!Number.isFinite(base)) {
            base = 18;
        }
        if (!Number.isFinite(step)) {
            step = 12;
        }
        if (!Number.isFinite(max)) {
            max = 84;
        }
        var n = Math.max(1, Math.min(6, lines || 1));
        return Math.min(max, base + n * step);
    }

    /** Подгонка ширины видимых колонок под область таблицы. */
    function scheduleFitArmColumns(force) {
        clearTimeout(armFitColumnsTimer);
        armFitColumnsTimer = setTimeout(function() {
            if (!force && shouldSkipFitArmColumns()) {
                return;
            }
            if (!gridApi || typeof gridApi.sizeColumnsToFit !== 'function') {
                return;
            }
            var container = document.getElementById('agGridArmContainer');
            if (!container || container.clientWidth < 80) {
                return;
            }
            try {
                gridApi.sizeColumnsToFit();
            } catch (e) {
                console.warn('AG Grid (Учет ТС): sizeColumnsToFit', e);
            }
            scheduleArmGridRowHeights();
        }, 50);
    }

    const COLUMN_PRESETS = {
        /** Вся техника */
        all: ['user_name', 'location_name', 'status_name', 'cpu', 'ram', 'disk', 'system_block', 'inventory_number', 'purchase_date', 'monitor', 'ups', 'hostname', 'ip', 'os', 'other_tech'],
        /** Устаревшие типы «АРМ»/«ПК» — как системный блок */
        arm: ['user_name', 'location_name', 'status_name', 'cpu', 'ram', 'disk', 'system_block', 'inventory_number', 'purchase_date', 'monitor', 'ups', 'hostname', 'ip', 'os'],
        /** Вкладка «Системные блоки» */
        systemBlock: ['user_name', 'location_name', 'status_name', 'cpu', 'ram', 'disk', 'system_block', 'inventory_number', 'purchase_date', 'monitor', 'ups', 'hostname', 'ip', 'os'],
        /** Ноутбуки: конфигурация и сеть; без колонок «Монитор» и «ИБП» */
        laptop: ['user_name', 'location_name', 'status_name', 'cpu', 'ram', 'disk', 'system_block', 'inventory_number', 'purchase_date', 'screen_diagonal', 'hostname', 'ip', 'os'],
        /** Моноблоки: встроенный экран — без колонки «Монитор» и «ИБП» */
        monoblock: ['user_name', 'location_name', 'status_name', 'cpu', 'ram', 'disk', 'system_block', 'inventory_number', 'purchase_date', 'screen_diagonal', 'hostname', 'ip', 'os'],
        /** Прочие хосты (сервер и т.п.) */
        host: ['user_name', 'location_name', 'status_name', 'cpu', 'ram', 'disk', 'system_block', 'inventory_number', 'purchase_date', 'monitor', 'hostname', 'ip', 'os'],
        monitor: ['user_name', 'location_name', 'status_name', 'system_block', 'inventory_number', 'purchase_date', 'screen_diagonal', 'other_tech'],
        upsType: ['user_name', 'location_name', 'status_name', 'system_block', 'inventory_number', 'purchase_date', 'other_tech'],
        print: ['user_name', 'location_name', 'status_name', 'system_block', 'inventory_number', 'purchase_date', 'cartridge_procurement', 'ip', 'printer_login', 'printer_password', 'other_tech'],
        /** Сканеры — без «Закупка картриджей» */
        scanner: ['user_name', 'location_name', 'status_name', 'system_block', 'inventory_number', 'purchase_date', 'ip', 'other_tech'],
        /** Остальные вкладки — без колонки «ИБП» */
        generic: ['user_name', 'location_name', 'status_name', 'system_block', 'inventory_number', 'purchase_date', 'other_tech'],
        /** Прочая техника */
        misc: ['user_name', 'location_name', 'status_name', 'system_block', 'inventory_number', 'purchase_date', 'ip', 'other_tech'],
    };

    /** Резервный каталог столбцов (если window.agGridArmColumnCatalog не задан). */
    const FALLBACK_COLUMN_GROUPS = [
        {
            id: 'base',
            title: 'Основное',
            icon: 'fa-id-card',
            columns: ['user_name', 'previous_user_name', 'location_name', 'status_name', 'system_block', 'inventory_number', 'purchase_date'],
        },
        {
            id: 'config',
            title: 'Конфигурация',
            icon: 'fa-microchip',
            columns: ['cpu', 'cpu_count', 'ram', 'disk', 'screen_diagonal'],
        },
        {
            id: 'periphery',
            title: 'Периферия',
            icon: 'fa-plug',
            columns: ['monitor', 'monitor_inv', 'ups', 'ups_battery', 'ups_battery_replaced_at', 'ups_battery_service_life'],
        },
        {
            id: 'network',
            title: 'Сеть и ПО',
            icon: 'fa-network-wired',
            columns: ['hostname', 'ip', 'os'],
        },
        {
            id: 'printer',
            title: 'Принтер / МФУ',
            icon: 'fa-print',
            columns: ['paper_size_max', 'print_technology', 'print_color', 'connection_type', 'printer_wifi', 'printer_login', 'printer_password'],
        },
        {
            id: 'scanner',
            title: 'Сканер',
            icon: 'fa-barcode',
            columns: ['scanner_type'],
        },
        {
            id: 'extra',
            title: 'Дополнительно',
            icon: 'fa-comment-dots',
            columns: ['cartridge_procurement', 'other_tech'],
        },
    ];

    function getArmColumnCatalog() {
        return window.agGridArmColumnCatalog || null;
    }

    function getColumnGroups() {
        var catalog = getArmColumnCatalog();
        if (catalog && Array.isArray(catalog.groups) && catalog.groups.length) {
            return catalog.groups;
        }
        return FALLBACK_COLUMN_GROUPS;
    }

    function getAllGridColumnIds() {
        var ids = [];
        getColumnGroups().forEach(function(group) {
            (group.columns || []).forEach(function(colId) {
                if (ids.indexOf(colId) < 0) {
                    ids.push(colId);
                }
            });
        });
        return ids;
    }

    function appendCatalogColumnDefs(defs) {
        var catalog = getArmColumnCatalog();
        var labels = catalog && catalog.labels ? catalog.labels : {};
        var existing = {};
        defs.forEach(function(def) {
            if (def && def.field) {
                existing[def.field] = true;
            }
        });
        getAllGridColumnIds().forEach(function(field) {
            if (existing[field]) {
                return;
            }
            defs.push({
                headerName: labels[field] || field,
                field: field,
                minWidth: field === 'printer_password' || field === 'printer_login' ? 110 : 100,
                filter: 'agTextColumnFilter',
                hide: true,
            });
            existing[field] = true;
        });
        return defs;
    }

    function buildCardViewLink(id, innerHtml, extraClass, title) {
        var cls = 'arm-link-to-card';
        if (extraClass) {
            cls += ' ' + extraClass;
        }
        var tit = title ? ' title="' + escapeHtml(title) + '"' : '';
        return '<a href="#" class="' + cls + '" data-arm-view="' + encodeURIComponent(id) + '"' + tit + '>'
            + innerHtml + '</a>';
    }

    function formatLinkedItemLabel(item) {
        if (!item) {
            return '';
        }
        var name = String(item.name || '').trim();
        var inv = String(item.inventory_number || '').trim();
        return name || inv;
    }

    function formatMonitorItemLabel(item) {
        return formatLinkedItemLabel(item);
    }

    function formatUpsItemLabel(item) {
        return formatLinkedItemLabel(item);
    }

    function monitorLinkTitle(item) {
        var label = formatMonitorItemLabel(item);
        if (!label) {
            return 'Открыть карточку монитора';
        }
        return 'Открыть карточку монитора: ' + label;
    }

    function renderMonitorCell(params) {
        var data = params.data;
        if (!data) {
            return '';
        }
        var lines = [];
        var list = data.monitor_list;
        if (Array.isArray(list)) {
            list.forEach(function(m) {
                var label = formatMonitorItemLabel(m);
                if (!label) {
                    return;
                }
                if (m && m.id) {
                    lines.push(
                        buildCardViewLink(m.id, escapeHtml(label), 'arm-monitor-link', monitorLinkTitle(m))
                    );
                } else {
                    lines.push(escapeHtml(label));
                }
            });
        }
        if (!lines.length) {
            var charText = String(data.monitor_char || '').trim();
            var fallback = charText || String(params.value || '').trim();
            return fallback ? '<span class="arm-monitor-fallback">' + escapeHtml(fallback) + '</span>' : '';
        }
        return '<div class="arm-monitor-cell arm-cell-wrap">' + lines.join('<br>') + '</div>';
    }

    function countMonitorDisplayLines(data, params) {
        if (!data) {
            return 1;
        }
        var list = data.monitor_list;
        var wrap = window.AgGridWrap;
        var col = params && params.api && typeof params.api.getColumn === 'function'
            ? params.api.getColumn('monitor')
            : null;
        var colWidth = wrap && col ? wrap.getColumnWidth(col) : 120;

        if (Array.isArray(list) && list.length) {
            if (wrap && typeof wrap.estimateLines === 'function') {
                var total = 0;
                list.forEach(function(m) {
                    var label = formatMonitorItemLabel(m);
                    if (label) {
                        total += wrap.estimateLines(label, colWidth);
                    }
                });
                return Math.max(1, total);
            }
            return Math.max(1, list.length);
        }

        var fallback = String(data.monitor || '').trim();
        if (!fallback) {
            return 1;
        }
        if (wrap && typeof wrap.estimateLines === 'function') {
            return wrap.estimateLines(fallback, colWidth);
        }
        return Math.max(1, fallback.split(/,\s*/).length);
    }

    function upsLinkTitle(item) {
        var label = formatUpsItemLabel(item);
        if (!label) {
            return 'Открыть карточку ИБП';
        }
        return 'Открыть карточку ИБП: ' + label;
    }

    function renderUpsCell(params) {
        var data = params.data;
        if (!data) {
            return '';
        }
        var lines = [];
        var list = data.ups_list;
        if (Array.isArray(list)) {
            list.forEach(function(u) {
                var label = formatUpsItemLabel(u);
                if (!label) {
                    return;
                }
                if (u && u.id) {
                    lines.push(
                        buildCardViewLink(u.id, escapeHtml(label), 'arm-ups-link', upsLinkTitle(u))
                    );
                } else {
                    lines.push(escapeHtml(label));
                }
            });
        }
        if (!lines.length) {
            var fallback = String(data.ups || params.value || '').trim();
            return fallback ? '<span class="arm-ups-fallback">' + escapeHtml(fallback) + '</span>' : '';
        }
        return '<div class="arm-ups-cell arm-cell-wrap">' + lines.join('<br>') + '</div>';
    }

    function countUpsDisplayLines(data, params) {
        if (!data) {
            return 1;
        }
        var list = data.ups_list;
        var wrap = window.AgGridWrap;
        var col = params && params.api && typeof params.api.getColumn === 'function'
            ? params.api.getColumn('ups')
            : null;
        var colWidth = wrap && col ? wrap.getColumnWidth(col) : 120;

        if (Array.isArray(list) && list.length) {
            if (wrap && typeof wrap.estimateLines === 'function') {
                var total = 0;
                list.forEach(function(u) {
                    var label = formatUpsItemLabel(u);
                    if (label) {
                        total += wrap.estimateLines(label, colWidth);
                    }
                });
                return Math.max(1, total);
            }
            return Math.max(1, list.length);
        }

        var fallback = String(data.ups || '').trim();
        if (!fallback) {
            return 1;
        }
        if (wrap && typeof wrap.estimateLines === 'function') {
            return wrap.estimateLines(fallback, colWidth);
        }
        return Math.max(1, fallback.split(/,\s*/).length);
    }

    function splitDiskFallback(text) {
        return String(text || '')
            .split(/\s*[,;]\s*/)
            .map(function(s) { return s.trim(); })
            .filter(function(s) { return s !== ''; });
    }

    function countDiskDisplayLines(data, params) {
        if (!data) {
            return 1;
        }
        var wrap = window.AgGridWrap;
        var col = params && params.api && typeof params.api.getColumn === 'function'
            ? params.api.getColumn('disk')
            : null;
        var colWidth = wrap && col ? wrap.getColumnWidth(col) : 100;
        var list = data.disk_lines;

        if (Array.isArray(list) && list.length) {
            if (wrap && typeof wrap.estimateLines === 'function') {
                var total = 0;
                list.forEach(function(d) {
                    var label = String(d || '').trim();
                    if (label) {
                        total += wrap.estimateLines(label, colWidth);
                    }
                });
                return Math.max(1, total);
            }
            return Math.max(1, list.length);
        }

        var fallback = String(data.disk || '').trim();
        if (!fallback) {
            return 1;
        }
        if (wrap && typeof wrap.estimateLines === 'function') {
            return wrap.estimateLines(fallback, colWidth);
        }
        return Math.max(1, splitDiskFallback(fallback).length);
    }

    function countUserDisplayLines(data, params) {
        if (!data) {
            return 1;
        }
        var text = String(data.user_name || '').trim();
        if (!text) {
            return 1;
        }
        var wrap = window.AgGridWrap;
        var col = params && params.api && typeof params.api.getColumn === 'function'
            ? params.api.getColumn('user_name')
            : null;
        var colWidth = wrap && col ? wrap.getColumnWidth(col) : 140;
        if (wrap && typeof wrap.estimateLines === 'function') {
            return Math.max(1, wrap.estimateLines(text, colWidth));
        }
        return Math.max(1, text.split(/\s+/).length);
    }

    function countGenericDisplayLines(data, params, colId) {
        if (!data || !colId) {
            return 1;
        }
        var value = data[colId];
        if (value == null) {
            return 1;
        }
        var text = String(value).trim();
        if (!text) {
            return 1;
        }
        var wrap = window.AgGridWrap;
        var col = params && params.api && typeof params.api.getColumn === 'function'
            ? params.api.getColumn(colId)
            : null;
        var colWidth = wrap && col ? wrap.getColumnWidth(col) : 120;
        if (wrap && typeof wrap.estimateLines === 'function') {
            return Math.max(1, wrap.estimateLines(text, colWidth));
        }
        return Math.max(1, Math.ceil(text.length / 22));
    }

    function countLinesForColumn(data, params, colId) {
        switch (colId) {
            case 'user_name':
                return countUserDisplayLines(data, params);
            case 'monitor':
                return countMonitorDisplayLines(data, params);
            case 'ups':
                return countUpsDisplayLines(data, params);
            case 'disk':
                return countDiskDisplayLines(data, params);
            default:
                return countGenericDisplayLines(data, params, colId);
        }
    }

    function getRowDisplayLines(data, params) {
        if (!params || !params.api || typeof params.api.getAllDisplayedColumns !== 'function') {
            return Math.max(
                countUserDisplayLines(data, params),
                countMonitorDisplayLines(data, params),
                countUpsDisplayLines(data, params),
                countDiskDisplayLines(data, params)
            );
        }
        var displayed = params.api.getAllDisplayedColumns() || [];
        var maxLines = 1;
        displayed.forEach(function(col) {
            if (!col || typeof col.getColId !== 'function') {
                return;
            }
            var colId = col.getColId();
            if (!colId || colId === 'ag-Grid-SelectionColumn') {
                return;
            }
            maxLines = Math.max(maxLines, countLinesForColumn(data, params, colId));
        });
        return maxLines;
    }

    function renderDiskCell(params) {
        var data = params.data;
        if (!data) {
            return '';
        }
        var lines = [];
        var list = data.disk_lines;
        if (Array.isArray(list)) {
            list.forEach(function(d) {
                var label = String(d || '').trim();
                if (label) {
                    lines.push(escapeHtml(label));
                }
            });
        }
        if (!lines.length) {
            splitDiskFallback(params.value || data.disk).forEach(function(label) {
                lines.push(escapeHtml(label));
            });
        }
        if (!lines.length) {
            return '';
        }
        return '<div class="arm-disk-cell arm-cell-wrap">' + lines.join('<br>') + '</div>';
    }

    function getColumnDefs() {
        var defs = [
            {
                headerName: 'Пользователь',
                field: 'user_name',
                minWidth: 120,
                filter: 'agTextColumnFilter',
                wrapText: true,
                autoHeight: false,
                cellClass: 'ag-cell-wrap-text',
            },
            {
                headerName: 'Предыдущий пользователь',
                field: 'previous_user_name',
                minWidth: 140,
                filter: 'agTextColumnFilter',
                wrapText: true,
                autoHeight: false,
                cellClass: 'ag-cell-wrap-text',
            },
            {
                headerName: 'Помещение',
                field: 'location_name',
                minWidth: 100,
                wrapHeaderText: false,
                filter: 'agTextColumnFilter',
            },
            {
                headerName: 'Статус',
                field: 'status_name',
                minWidth: 120,
                filter: 'agTextColumnFilter',
                cellRenderer: renderStatusCell,
            },
            { headerName: 'ЦП', field: 'cpu', minWidth: 90, filter: 'agTextColumnFilter' },
            { headerName: 'ОЗУ', field: 'ram', minWidth: 64, filter: 'agTextColumnFilter' },
            {
                headerName: 'Диск',
                field: 'disk',
                minWidth: 100,
                filter: 'agTextColumnFilter',
                cellRenderer: renderDiskCell,
                tooltipValueGetter: function(params) {
                    if (!params.data) {
                        return '';
                    }
                    var list = params.data.disk_lines;
                    if (Array.isArray(list) && list.length) {
                        return list.map(function(d) { return String(d || '').trim(); }).filter(Boolean).join('\n');
                    }
                    return splitDiskFallback(params.value || '').join('\n');
                },
            },
            {
                headerName: 'Тип/Название техники',
                field: 'system_block',
                minWidth: 140,
                filter: 'agTextColumnFilter',
                cellRenderer: function(params) {
                    if (!params.data || params.data.id == null) return escapeHtml(params.value || '');
                    var text = params.value || '—';
                    return buildCardViewLink(params.data.id, escapeHtml(String(text)));
                },
                tooltipField: 'system_block',
            },
            {
                headerName: 'Инв. №',
                field: 'inventory_number',
                minWidth: 90,
                filter: 'agTextColumnFilter',
                cellRenderer: function(params) {
                    if (!params.data || params.data.id == null) return escapeHtml(params.value || '');
                    var text = params.value || '—';
                    return buildCardViewLink(params.data.id, escapeHtml(String(text)), '', 'Открыть карточку актива');
                },
            },
            {
                headerName: 'Дата закупки',
                field: 'purchase_date',
                minWidth: 110,
                filter: 'agTextColumnFilter',
            },
            {
                headerName: 'Диагональ экрана',
                field: 'screen_diagonal',
                minWidth: 110,
                filter: 'agTextColumnFilter',
                tooltipField: 'screen_diagonal',
            },
            {
                headerName: 'Монитор',
                field: 'monitor',
                minWidth: 120,
                filter: 'agTextColumnFilter',
                cellRenderer: renderMonitorCell,
                tooltipValueGetter: function(params) {
                    if (!params.data) {
                        return '';
                    }
                    var list = params.data.monitor_list;
                    if (Array.isArray(list) && list.length) {
                        return list.map(function(m) { return formatMonitorItemLabel(m); }).filter(Boolean).join('\n');
                    }
                    return params.value || '';
                },
            },
            {
                headerName: 'ИБП',
                field: 'ups',
                minWidth: 120,
                filter: 'agTextColumnFilter',
                cellRenderer: renderUpsCell,
                tooltipValueGetter: function(params) {
                    if (!params.data) {
                        return '';
                    }
                    var list = params.data.ups_list;
                    if (Array.isArray(list) && list.length) {
                        return list.map(function(u) { return formatUpsItemLabel(u); }).filter(Boolean).join('\n');
                    }
                    return params.value || '';
                },
            },
            { headerName: 'Имя ПК', field: 'hostname', minWidth: 100, filter: 'agTextColumnFilter' },
            { headerName: 'IP адрес', field: 'ip', minWidth: 100, filter: 'agTextColumnFilter' },
            { headerName: 'ОС', field: 'os', minWidth: 90, filter: 'agTextColumnFilter' },
            {
                headerName: 'Закупка картриджей',
                field: 'cartridge_procurement',
                minWidth: 140,
                filter: 'agTextColumnFilter',
                tooltipField: 'cartridge_procurement',
            },
            {
                headerName: 'Комментарий',
                field: 'other_tech',
                minWidth: 140,
                filter: 'agTextColumnFilter',
                wrapText: true,
                tooltipField: 'other_tech',
            },
        ];
        return appendCatalogColumnDefs(defs);
    }

    function escapeHtml(str) {
        if (typeof window.escapeHtml === 'function') {
            return window.escapeHtml(str);
        }
        if (str == null) {
            return '';
        }
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function getStatusTone(data) {
        return (data && data.status_color) ? String(data.status_color).replace(/[^a-z0-9_-]/gi, '') || 'gray' : 'gray';
    }

    function renderStatusCell(params) {
        var text = params.value != null ? String(params.value).trim() : '';
        if (!text) {
            return '';
        }
        var tone = getStatusTone(params.data);
        return '<span class="arm-status-badge arm-status-badge--' + tone + '">' + escapeHtml(text) + '</span>';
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

    var DEFAULT_GRID_SORT = [
        { colId: 'location_name', sort: 'asc' },
        { colId: 'user_name', sort: 'asc' },
    ];

    var WAREHOUSE_DEFAULT_GRID_SORT = [
        { colId: 'location_name', sort: 'asc' },
        { colId: 'previous_user_name', sort: 'asc' },
    ];

    function isWarehouseGrid() {
        return String(window.agGridArmLocationScope || '') === 'warehouse_only';
    }

    function isSystemBlockTypeId(typeId) {
        var raw = (typeId || '').toString().trim().toLowerCase();
        return raw === 'арм' || raw === 'пк' || (raw.indexOf('систем') >= 0 && raw.indexOf('блок') >= 0);
    }

    function filterPresetColumnsForScope(columns, typeId) {
        if (isWarehouseGrid()) {
            var filtered = columns.filter(function(colId) {
                return colId !== 'user_name'
                    && colId !== 'hostname'
                    && colId !== 'ip';
            });
            if (filtered.indexOf('previous_user_name') === -1) {
                filtered.unshift('previous_user_name');
            }
            if (isSystemBlockTypeId(typeId)) {
                filtered = filtered.filter(function(colId) {
                    return colId !== 'monitor' && colId !== 'ups';
                });
            }
            return filtered;
        }
        return columns.filter(function(colId) {
            return colId !== 'previous_user_name';
        });
    }

    /** Сортировка по умолчанию только на сервере — без стрелок и цифр в заголовках до ручного клика. */
    function getDefaultGridSort() {
        return isWarehouseGrid() ? WAREHOUSE_DEFAULT_GRID_SORT.slice() : DEFAULT_GRID_SORT.slice();
    }

    function buildSortModelFromColumnState(api) {
        if (!api || typeof api.getColumnState !== 'function') {
            return getDefaultGridSort();
        }
        var state = (api.getColumnState() || []).filter(function(c) { return c && c.sort; });
        if (!state.length) {
            return getDefaultGridSort();
        }
        state.sort(function(a, b) {
            var ai = a.sortIndex != null ? a.sortIndex : 0;
            var bi = b.sortIndex != null ? b.sortIndex : 0;
            return ai - bi;
        });
        return state.map(function(c) {
            return { colId: c.colId, sort: c.sort };
        });
    }

    function getDataUrl(limit, offset, filterModel, sortModel) {
        const base = window.agGridArmDataUrl || '/index.php?r=arm/get-grid-data';
        const sep = base.indexOf('?') >= 0 ? '&' : '?';
        const query = ['limit=' + encodeURIComponent(limit), 'offset=' + encodeURIComponent(offset)];
        const typeId = (window.agGridArmCurrentTypeId || '').toString().trim();
        if (typeId) {
            query.push('equipment_type=' + encodeURIComponent(typeId));
        }
        if (filterModel && Object.keys(filterModel).length > 0) {
            query.push('filterModel=' + encodeURIComponent(JSON.stringify(filterModel)));
        }
        if (sortModel && Array.isArray(sortModel) && sortModel.length > 0) {
            query.push('sortModel=' + encodeURIComponent(JSON.stringify(sortModel)));
        }
        if (armQuickSearchText) {
            query.push('quickSearch=' + encodeURIComponent(armQuickSearchText));
        }
        if (window.agGridArmLocationScope) {
            query.push('location_scope=' + encodeURIComponent(window.agGridArmLocationScope));
        }
        return base + sep + query.join('&');
    }

    function initQuickFilter() {
        var input = document.getElementById('armQuickFilter');
        if (!input) {
            return;
        }
        input.addEventListener('input', function() {
            clearTimeout(armQuickFilterTimer);
            armQuickFilterTimer = setTimeout(function() {
                var next = input.value.trim();
                if (next === armQuickSearchText) {
                    return;
                }
                armQuickSearchText = next;
                loadGridData(true);
                if (typeof window.armUpdatePageChrome === 'function') {
                    window.armUpdatePageChrome();
                }
            }, 300);
        });
        input.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                input.value = '';
                if (armQuickSearchText !== '') {
                    armQuickSearchText = '';
                    loadGridData(true);
                }
                if (typeof window.armUpdatePageChrome === 'function') {
                    window.armUpdatePageChrome();
                }
            }
        });
    }

    function createDataSource() {
        return {
            getRows: function(params) {
                var startRow = params.startRow || 0;
                var endRow = params.endRow || (startRow + currentPageSize);
                var limit = Math.max(1, endRow - startRow);
                var offset = Math.max(0, startRow);

                var sortModel = buildSortModelFromColumnState(gridApi);
                fetch(getDataUrl(limit, offset, params.filterModel || {}, sortModel))
                    .then(function(r) { return r.ok ? r.json() : Promise.reject(new Error('HTTP ' + r.status)); })
                    .then(function(result) {
                        if (!result || !result.success || !Array.isArray(result.data)) {
                            return Promise.reject(new Error((result && result.message) || 'Invalid response'));
                        }
                        params.successCallback(result.data, Number(result.total || 0));
                        setTimeout(function() {
                            scheduleFitArmColumns();
                            scheduleArmGridRowHeights();
                            syncSelectionChrome();
                        }, 0);
                    })
                    .catch(function(err) {
                        console.error('AG Grid (Учет ТС): ошибка загрузки', err);
                        params.failCallback();
                        setTimeout(syncSelectionChrome, 0);
                    });
            }
        };
    }

    function loadGridData(resetToFirstPage) {
        if (!gridApi) {
            console.warn('loadGridData: gridApi не инициализирован');
            return;
        }
        try {
            gridApi.deselectAll();
        } catch (e) {}
        fetch(getDataUrl(ARM_CLIENT_DATA_LIMIT, 0, {}, []))
            .then(function(r) { return r.ok ? r.json() : Promise.reject(new Error('HTTP ' + r.status)); })
            .then(function(result) {
                if (!result || !result.success || !Array.isArray(result.data)) {
                    return Promise.reject(new Error((result && result.message) || 'Invalid response'));
                }
                gridApi.setGridOption('rowData', result.data);
                setTimeout(function() {
                    scheduleFitArmColumns();
                    scheduleArmGridRowHeights();
                    syncSelectionChrome();
                }, 0);
            })
            .catch(function(err) {
                console.error('AG Grid (Учет ТС): ошибка загрузки', err);
                gridApi.setGridOption('rowData', []);
                setTimeout(syncSelectionChrome, 0);
            });
        syncSelectionChrome();
    }

    function syncSelectionChrome() {
        if (typeof window.armUpdatePageChrome === 'function') {
            window.armUpdatePageChrome();
        }
    }

    function initTabs() {
        document.querySelectorAll('.arm-type-tab').forEach(function(tab) {
            tab.addEventListener('click', function(e) {
                e.preventDefault();
                document.querySelectorAll('.arm-type-tab').forEach(function(t) {
                    t.classList.remove('active');
                    t.setAttribute('aria-selected', 'false');
                });
                this.classList.add('active');
                this.setAttribute('aria-selected', 'true');
                window.agGridArmCurrentTypeId = this.getAttribute('data-type-id') || '';
                applyColumnsForCurrentType();
                loadGridData(true);
                if (typeof window.armUpdatePageChrome === 'function') {
                    window.armUpdatePageChrome();
                }
            });
        });
    }

    function getColumnsStorageKey(typeId) {
        var normalized = (typeId || 'all').toString().trim();
        if (!normalized) normalized = 'all';
        return ARM_COLUMNS_STORAGE_PREFIX + normalized;
    }

    function getPresetColumns(typeId) {
        var raw = (typeId || '').toString().trim().toLowerCase();
        var preset;
        if (!raw) {
            preset = COLUMN_PRESETS.all;
        } else if (raw.indexOf('монитор') >= 0) {
            preset = COLUMN_PRESETS.monitor;
        } else if (raw === 'арм' || raw === 'пк' || (raw.indexOf('систем') >= 0 && raw.indexOf('блок') >= 0)) {
            preset = COLUMN_PRESETS.systemBlock;
        } else if (raw.indexOf('ноут') >= 0) {
            preset = COLUMN_PRESETS.laptop;
        } else if (raw.indexOf('моноблок') >= 0) {
            preset = COLUMN_PRESETS.monoblock;
        } else if (raw.indexOf('сервер') >= 0) {
            preset = COLUMN_PRESETS.host;
        } else if (raw.indexOf('ибп') >= 0 || raw === 'ups') {
            preset = COLUMN_PRESETS.upsType;
        } else if (raw.indexOf('скан') >= 0) {
            preset = COLUMN_PRESETS.scanner;
        } else if (raw.indexOf('мфу') >= 0 || raw.indexOf('принтер') >= 0) {
            preset = COLUMN_PRESETS.print;
        } else if (raw.indexOf('проч') >= 0) {
            preset = COLUMN_PRESETS.misc;
        } else {
            preset = COLUMN_PRESETS.generic;
        }
        return filterPresetColumnsForScope(preset, typeId);
    }

    function getColumnOptionsForType(typeId) {
        return filterPresetColumnsForScope(getAllGridColumnIds(), typeId);
    }

    function normalizeSavedColumnId(colId) {
        return LEGACY_COLUMN_ID_MAP[colId] || colId;
    }

    var LEGACY_COLUMN_ID_MAP = {
        misc_ip: 'ip',
        misc_description: 'other_tech',
    };

    function loadSavedColumnsByColId(typeId) {
        if (typeof window.localStorage === 'undefined') {
            return null;
        }
        try {
            var raw = window.localStorage.getItem(getColumnsStorageKey(typeId));
            if (!raw) {
                return null;
            }
            var parsed = JSON.parse(raw);
            if (!Array.isArray(parsed) || parsed.length === 0) {
                return null;
            }
            var map = {};
            parsed.forEach(function(item) {
                if (item && item.colId) {
                    var colId = normalizeSavedColumnId(item.colId);
                    if (!colId) {
                        return;
                    }
                    map[colId] = !!item.hide;
                }
            });
            return Object.keys(map).length > 0 ? map : null;
        } catch (e) {
            return null;
        }
    }

    function buildColumnVisibilityState(typeId, forcePreset) {
        var allowed = getPresetColumns(typeId);
        var optionsForType = getColumnOptionsForType(typeId);
        var savedByColId = forcePreset ? null : loadSavedColumnsByColId(typeId);
        var columns = gridApi.getColumns ? gridApi.getColumns() : [];
        var state = [];
        columns.forEach(function(col) {
            if (!col || !col.getColId || !col.getColDef) {
                return;
            }
            var def = col.getColDef() || {};
            var colId = col.getColId();
            if (!colId || !def.field) {
                return;
            }
            var hide;
            if (optionsForType.indexOf(colId) === -1) {
                hide = true;
            } else if (colId === 'user_name' && isWarehouseGrid()) {
                hide = true;
            } else if (colId === 'previous_user_name' && !isWarehouseGrid()) {
                hide = true;
            } else if (isWarehouseGrid() && isSystemBlockTypeId(typeId) && (colId === 'monitor' || colId === 'ups')) {
                hide = true;
            } else if (savedByColId && Object.prototype.hasOwnProperty.call(savedByColId, colId)) {
                hide = savedByColId[colId];
            } else {
                hide = allowed.indexOf(colId) === -1;
            }
            state.push({ colId: colId, hide: hide });
        });
        return state;
    }

    function saveCurrentColumnsStateForType(typeId) {
        if (!gridApi || typeof window.localStorage === 'undefined') return;
        var optionsForType = getColumnOptionsForType(typeId);
        var columns = gridApi.getColumns ? gridApi.getColumns() : [];
        var colById = {};
        columns.forEach(function(col) {
            if (!col || !col.getColId) {
                return;
            }
            colById[col.getColId()] = col;
        });
        var state = [];
        optionsForType.forEach(function(colId) {
            var col = colById[colId];
            if (!col || !col.getColDef) {
                return;
            }
            var def = col.getColDef() || {};
            if (!def.field) {
                return;
            }
            var visible = col.isVisible ? col.isVisible() : true;
            state.push({ colId: colId, hide: !visible });
        });
        window.localStorage.setItem(getColumnsStorageKey(typeId), JSON.stringify(state));
    }

    function applyColumnsForCurrentType(forcePreset) {
        if (!gridApi || !gridApi.applyColumnState) return;
        var typeId = (window.agGridArmCurrentTypeId || '').toString().trim();
        var state = buildColumnVisibilityState(typeId, !!forcePreset);
        if (state.length === 0) {
            return;
        }
        gridApi.applyColumnState({ state: state, applyOrder: false });
        armSuppressFitUntil = 0;
        scheduleFitArmColumns(true);
        scheduleArmGridRowHeights();
    }

    function initActions() {
        var exportBtn = document.getElementById('btnArmExportXlsx');
        if (exportBtn) {
            exportBtn.addEventListener('click', function() {
                var url = window.agGridArmExportUrl || '/index.php?r=arm/export-xlsx';
                var query = [];
                query.push('export_scope=' + encodeURIComponent('visible'));
                if (window.agGridArmLocationScope) {
                    query.push('location_scope=' + encodeURIComponent(window.agGridArmLocationScope));
                }
                var selectedRows = gridApi ? gridApi.getSelectedRows() : [];
                if (selectedRows.length > 0) {
                    var ids = selectedRows
                        .map(function(r) { return r && r.id != null ? String(r.id) : ''; })
                        .filter(function(v) { return v !== ''; });
                    if (ids.length > 0) {
                        query.push('ids=' + encodeURIComponent(ids.join(',')));
                    }
                }
                var typeId = (window.agGridArmCurrentTypeId || '').toString().trim();
                if (typeId) {
                    query.push('equipment_type=' + encodeURIComponent(typeId));
                }
                if (gridApi && typeof gridApi.getAllDisplayedColumns === 'function') {
                    var cols = gridApi.getAllDisplayedColumns()
                        .map(function(col) { return col && typeof col.getColId === 'function' ? col.getColId() : ''; })
                        .filter(function(v) { return v !== ''; });
                    if (cols.length > 0) {
                        query.push('cols=' + encodeURIComponent(cols.join(',')));
                    }
                }
                if (gridApi && typeof gridApi.getFilterModel === 'function') {
                    var fm = gridApi.getFilterModel();
                    if (fm && Object.keys(fm).length > 0) {
                        query.push('filterModel=' + encodeURIComponent(JSON.stringify(fm)));
                    }
                }
                var sm = buildSortModelFromColumnState(gridApi);
                if (sm.length > 0) {
                    query.push('sortModel=' + encodeURIComponent(JSON.stringify(sm)));
                }
                if (armQuickSearchText) {
                    query.push('quickSearch=' + encodeURIComponent(armQuickSearchText));
                }
                if (query.length > 0) {
                    url += '&' + query.join('&');
                }
                window.location.href = url;
            });
        }
        var templateBtn = document.getElementById('btnArmTemplateXlsx');
        if (templateBtn) {
            templateBtn.addEventListener('click', function() {
                window.location.href = '/index.php?r=arm/import-template-xlsx';
            });
        }
        var importBtn = document.getElementById('btnArmImportXlsx');
        var importInput = document.getElementById('armImportFileInput');
        if (importBtn && importInput) {
            function notifyImport(message, type) {
                if (!message) {
                    return;
                }
                if (typeof window.IASNotify === 'function') {
                    window.IASNotify(message, type === 'error' ? 'danger' : (type || 'info'));
                    return;
                }
                window.alert(message);
            }

            function confirmImport(options) {
                if (typeof window.IASConfirm === 'function') {
                    return window.IASConfirm(options);
                }
                var lines = [options.message || options.title || 'Выполнить импорт?'];
                if (Array.isArray(options.details) && options.details.length) {
                    lines = lines.concat(options.details);
                } else if (options.details) {
                    lines.push(String(options.details));
                }
                return Promise.resolve(window.confirm(lines.join('\n')));
            }

            function formatImportErrors(errorsList, limit) {
                var maxItems = limit || 5;
                var items = [];
                if (!Array.isArray(errorsList) || errorsList.length === 0) {
                    return items;
                }
                errorsList.slice(0, maxItems).forEach(function(errItem) {
                    if (errItem && typeof errItem === 'object') {
                        var rowPrefix = errItem.row != null ? ('Строка ' + errItem.row + ': ') : '';
                        items.push(rowPrefix + String(errItem.message || 'ошибка валидации'));
                    } else if (errItem != null && String(errItem).trim() !== '') {
                        items.push(String(errItem));
                    }
                });
                if (errorsList.length > maxItems) {
                    items.push('… и ещё ' + (errorsList.length - maxItems) + ' ошибок');
                }
                return items;
            }

            importBtn.addEventListener('click', function() {
                importInput.click();
            });
            importInput.addEventListener('change', function() {
                if (!importInput.files || !importInput.files.length) return;
                var fd = new FormData();
                fd.append(window.armReassignCsrf.param, window.armReassignCsrf.token);
                fd.append('import_file', importInput.files[0]);
                fetch(window.agGridArmImportPreviewUrl, {
                    method: 'POST',
                    body: fd,
                    credentials: 'same-origin',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                })
                    .then(function(r){ return r.ok ? r.json() : Promise.reject(new Error('HTTP ' + r.status)); })
                    .then(function(res){
                        if (!res || !res.success) {
                            throw new Error((res && res.message) || 'Не удалось выполнить предпросмотр импорта');
                        }
                        var rows = Array.isArray(res.rows) ? res.rows : [];
                        var errorsList = Array.isArray(res.errors) ? res.errors : [];
                        var valid = rows.length;
                        var errorsCount = errorsList.length;
                        var errorLines = formatImportErrors(errorsList, 5);

                        if (!valid) {
                            var emptyMsg = 'Нет валидных строк для импорта'
                                + (errorsCount > 0 ? ' (ошибок: ' + errorsCount + ').' : '.');
                            if (errorLines.length) {
                                emptyMsg += ' ' + errorLines.slice(0, 3).join('; ');
                            }
                            notifyImport(emptyMsg, 'danger');
                            return null;
                        }

                        var details = ['Валидных строк: ' + valid + ', ошибок: ' + errorsCount + '.'];
                        if (errorLines.length) {
                            details = details.concat(errorLines);
                        }

                        return confirmImport({
                            title: 'Предпросмотр импорта XLSX',
                            message: errorsCount > 0
                                ? ('Найдено валидных строк: ' + valid + ' (пропущено с ошибками: ' + errorsCount + '). Импортировать валидные строки?')
                                : ('Найдено валидных строк: ' + valid + '. Выполнить импорт?'),
                            details: details,
                            confirmText: 'Импортировать (' + valid + ')',
                            cancelText: 'Отмена',
                            variant: errorsCount > 0 ? 'warning' : 'primary',
                        }).then(function(ok) {
                            if (!ok) {
                                return null;
                            }
                            var fdApply = new FormData();
                            fdApply.append(window.armReassignCsrf.param, window.armReassignCsrf.token);
                            fdApply.append('rows', JSON.stringify(rows));
                            return fetch(window.agGridArmImportApplyUrl, {
                                method: 'POST',
                                body: fdApply,
                                credentials: 'same-origin',
                                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                            });
                        });
                    })
                    .then(function(r){
                        if (!r) return null;
                        return r.ok ? r.json() : Promise.reject(new Error('HTTP ' + r.status));
                    })
                    .then(function(res){
                        if (!res) return;
                        if (res.success) {
                            notifyImport('Импорт завершён. Загружено: ' + (res.imported || 0), 'success');
                            if (typeof window.refreshArmGrid === 'function') window.refreshArmGrid();
                        } else {
                            notifyImport('Ошибка импорта: ' + (res.message || 'неизвестная ошибка'), 'danger');
                        }
                    })
                    .catch(function(err){
                        notifyImport('Ошибка импорта: ' + (err && err.message ? err.message : 'неизвестная ошибка'), 'danger');
                    })
                    .finally(function(){
                        importInput.value = '';
                    });
            });
        }
    }

    function initColumnSettings() {
        var btn = document.getElementById('btnArmColumns');
        var modalEl = document.getElementById('armColumnsModal');
        var listEl = document.getElementById('armColumnsList');
        var applyBtn = document.getElementById('armColumnsApply');
        var resetBtn = document.getElementById('armColumnsReset');
        var searchEl = document.getElementById('armColumnsSearch');
        var selectAllBtn = document.getElementById('armColumnsSelectAll');
        var selectNoneBtn = document.getElementById('armColumnsSelectNone');
        var counterEl = document.getElementById('armColumnsCounter');
        var subtitleEl = document.getElementById('armColumnsModalSubtitle');
        if (!btn || !modalEl || !listEl || !applyBtn || !resetBtn) return;

        var modal = new bootstrap.Modal(modalEl);

        function getActiveTabLabel() {
            var activeTab = document.querySelector('.arm-type-tab.active');
            return activeTab ? String(activeTab.textContent || '').trim() : 'Вся техника';
        }

        function getColumnMetaById() {
            var cols = gridApi && gridApi.getColumns ? gridApi.getColumns() : [];
            var map = {};
            cols.forEach(function(col) {
                if (!col || !col.getColId || !col.getColDef) {
                    return;
                }
                var def = col.getColDef() || {};
                if (!def.field) {
                    return;
                }
                map[col.getColId()] = {
                    col: col,
                    label: (def.headerName != null ? String(def.headerName) : col.getColId()).trim(),
                };
            });
            return map;
        }

        function syncChipState(chip) {
            if (!chip) {
                return;
            }
            var input = chip.querySelector('.arm-col-check');
            chip.classList.toggle('is-checked', !!(input && input.checked));
        }

        function updateColumnsCounter() {
            if (!counterEl) {
                return;
            }
            var checks = listEl.querySelectorAll('.arm-col-check:not(:disabled)');
            var total = checks.length;
            var selected = 0;
            checks.forEach(function(ch) {
                if (ch.checked) {
                    selected += 1;
                }
            });
            counterEl.textContent = 'Выбрано: ' + selected + ' из ' + total;
        }

        function filterColumnsBySearch(query) {
            var q = String(query || '').trim().toLowerCase();
            var groups = listEl.querySelectorAll('.arm-columns-group');
            groups.forEach(function(group) {
                var visibleChips = 0;
                group.querySelectorAll('.arm-columns-chip').forEach(function(chip) {
                    var label = String(chip.getAttribute('data-label') || '').toLowerCase();
                    var match = !q || label.indexOf(q) >= 0;
                    chip.classList.toggle('is-hidden', !match);
                    if (match) {
                        visibleChips += 1;
                    }
                });
                group.classList.toggle('is-hidden', visibleChips === 0);
            });
        }

        function setAllColumnsChecked(checked) {
            listEl.querySelectorAll('.arm-col-check:not(:disabled)').forEach(function(ch) {
                ch.checked = !!checked;
                syncChipState(ch.closest('.arm-columns-chip'));
            });
            updateColumnsCounter();
        }

        function setGroupColumnsChecked(groupId, checked) {
            var group = listEl.querySelector('.arm-columns-group[data-group-id="' + groupId + '"]');
            if (!group) {
                return;
            }
            group.querySelectorAll('.arm-col-check:not(:disabled)').forEach(function(ch) {
                ch.checked = !!checked;
                syncChipState(ch.closest('.arm-columns-chip'));
            });
            updateColumnsCounter();
        }

        function renderColumnsList() {
            if (!gridApi) return;
            var typeId = (window.agGridArmCurrentTypeId || '').toString().trim();
            var options = getColumnOptionsForType(typeId);
            var optionSet = {};
            options.forEach(function(colId) {
                optionSet[colId] = true;
            });
            var metaById = getColumnMetaById();
            var html = '';

            getColumnGroups().forEach(function(group) {
                var groupItems = '';
                group.columns.forEach(function(colId) {
                    if (!optionSet[colId] || !metaById[colId]) {
                        return;
                    }
                    var meta = metaById[colId];
                    var col = meta.col;
                    var label = meta.label;
                    var checked = col.isVisible ? col.isVisible() : true;
                    groupItems += '<label class="arm-columns-chip' + (checked ? ' is-checked' : '') + '" data-label="' + escapeHtml(label) + '">';
                    groupItems += '<input class="arm-col-check" type="checkbox" id="arm-col-' + escapeHtml(colId) + '" data-col-id="' + escapeHtml(colId) + '"' + (checked ? ' checked' : '') + '>';
                    groupItems += '<span class="arm-columns-chip__label">' + escapeHtml(label) + '</span>';
                    groupItems += '</label>';
                });
                if (!groupItems) {
                    return;
                }
                html += '<section class="arm-columns-group" data-group-id="' + escapeHtml(group.id) + '">';
                html += '<header class="arm-columns-group__head">';
                html += '<div class="arm-columns-group__title"><i class="fas ' + escapeHtml(group.icon) + '" aria-hidden="true"></i><span>' + escapeHtml(group.title) + '</span></div>';
                html += '<div class="arm-columns-group__actions">';
                html += '<button type="button" class="arm-columns-group__btn" data-group-select="' + escapeHtml(group.id) + '">Все</button>';
                html += '<button type="button" class="arm-columns-group__btn" data-group-clear="' + escapeHtml(group.id) + '">Снять</button>';
                html += '</div></header>';
                html += '<div class="arm-columns-group__items">' + groupItems + '</div>';
                html += '</section>';
            });

            listEl.innerHTML = html || '<div class="arm-columns-modal__empty">Нет настраиваемых столбцов</div>';
            updateColumnsCounter();
            if (searchEl) {
                filterColumnsBySearch(searchEl.value);
            }
        }

        listEl.addEventListener('change', function(e) {
            var chip = e.target.closest('.arm-columns-chip');
            if (chip) {
                syncChipState(chip);
            }
            updateColumnsCounter();
        });

        listEl.addEventListener('click', function(e) {
            var selectBtn = e.target.closest('[data-group-select]');
            if (selectBtn) {
                setGroupColumnsChecked(selectBtn.getAttribute('data-group-select'), true);
                return;
            }
            var clearBtn = e.target.closest('[data-group-clear]');
            if (clearBtn) {
                setGroupColumnsChecked(clearBtn.getAttribute('data-group-clear'), false);
            }
        });

        if (searchEl) {
            searchEl.addEventListener('input', function() {
                filterColumnsBySearch(searchEl.value);
            });
        }

        if (selectAllBtn) {
            selectAllBtn.addEventListener('click', function() {
                setAllColumnsChecked(true);
            });
        }

        if (selectNoneBtn) {
            selectNoneBtn.addEventListener('click', function() {
                setAllColumnsChecked(false);
            });
        }

        btn.addEventListener('click', function() {
            if (subtitleEl) {
                subtitleEl.textContent = 'Вкладка «' + getActiveTabLabel() + '» · полный набор параметров конфигурации';
            }
            if (searchEl) {
                searchEl.value = '';
            }
            renderColumnsList();
            modal.show();
            if (searchEl) {
                setTimeout(function() { searchEl.focus(); }, 180);
            }
        });

        applyBtn.addEventListener('click', function() {
            if (!gridApi) return;
            var typeId = (window.agGridArmCurrentTypeId || '').toString().trim();
            var options = getColumnOptionsForType(typeId);
            var saved = loadSavedColumnsByColId(typeId) || {};
            options.forEach(function(colId) {
                var ch = listEl.querySelector('.arm-col-check[data-col-id="' + colId + '"]');
                if (!ch) {
                    return;
                }
                saved[colId] = !ch.checked;
            });
            if (typeof window.localStorage !== 'undefined') {
                var toStore = options.map(function(colId) {
                    return { colId: colId, hide: !!saved[colId] };
                });
                window.localStorage.setItem(getColumnsStorageKey(typeId), JSON.stringify(toStore));
            }
            applyColumnsForCurrentType(false);
            modal.hide();
        });

        resetBtn.addEventListener('click', function() {
            if (typeof window.localStorage !== 'undefined') {
                window.localStorage.removeItem(getColumnsStorageKey(window.agGridArmCurrentTypeId));
            }
            applyColumnsForCurrentType(true);
            renderColumnsList();
        });
    }

    function init() {
        var container = document.getElementById('agGridArmContainer');
        if (container) {
            container.classList.remove('arm-grid-loading');
        }
        if (!container || typeof agGrid === 'undefined') {
            if (container) container.innerHTML = '<p class="text-muted">Загрузка таблицы...</p>';
            return;
        }
        container.innerHTML = '';
        var gridOpts = {
            columnDefs: getColumnDefs(),
            theme: 'legacy',
            animateRows: true,
            defaultColDef: (window.AgGridWrap && window.AgGridWrap.mergeDefaultColDef)
                ? window.AgGridWrap.mergeDefaultColDef({
                    sortable: true,
                    filter: true,
                    resizable: true,
                    wrapText: true,
                    autoHeight: false,
                    cellClass: 'ag-cell-wrap-text',
                }, true)
                : {
                    sortable: true,
                    filter: true,
                    resizable: true,
                    wrapText: true,
                    autoHeight: false,
                    cellClass: 'ag-cell-wrap-text',
                },
            suppressHorizontalScroll: false,
            alwaysShowHorizontalScroll: true,
            alwaysShowVerticalScroll: true,
            scrollbarWidth: 12,
            rowData: [],
            rowSelection: {
                mode: 'multiRow',
                checkboxes: true,
                headerCheckbox: false,
                enableClickSelection: false,
            },
            selectionColumnDef: {
                pinned: 'left',
                width: 48,
                minWidth: 48,
                maxWidth: 48,
                resizable: false,
                sortable: false,
                filter: false,
                suppressHeaderMenuButton: true,
                headerTooltip: 'Выбор строк для перемещения и переназначения',
            },
            suppressCellFocus: true,
            pagination: false,
            domLayout: 'normal',
            getRowId: function(params) {
                if (!params || !params.data || params.data.id == null) {
                    return undefined;
                }
                return String(params.data.id);
            },
            getRowHeight: function(params) {
                return getArmGridRowHeight(getRowDisplayLines(params.data, params));
            },
            localeText: localeTextRu,
            sideBar: false,
            onFirstDataRendered: function() {
                scheduleFitArmColumns();
                scheduleArmGridRowHeights();
            },
            onGridReady: function(params) {
                gridApi = params.api;
                window.armGridApi = params.api;
                applyColumnsForCurrentType();
                loadGridData(true);
                initTabs();
                initActions();
                initColumnSettings();
                initQuickFilter();
                syncSelectionChrome();
            },
            onSelectionChanged: function() {
                syncSelectionChrome();
            },
            onDisplayedColumnsChanged: scheduleArmGridRowHeights,
            onColumnResized: function(event) {
                markArmColumnUserResize();
                if (event && event.finished) {
                    scheduleArmGridRowHeights();
                }
            },
            onGridSizeChanged: function() {
                scheduleArmGridRowHeights();
                if (shouldSkipFitArmColumns()) {
                    return;
                }
                var el = document.getElementById('agGridArmContainer');
                if (el && el.clientWidth >= 80) {
                    scheduleFitArmColumns();
                }
            },
        };
        var createGrid = window.iasCreateGrid || (window.AgGridFilter && window.AgGridFilter.iasCreateGrid);
        (typeof createGrid === 'function' ? createGrid : agGrid.createGrid.bind(agGrid))(container, gridOpts);
        window.addEventListener('resize', function() {
            armSuppressFitUntil = 0;
            scheduleFitArmColumns(true);
        });
        requestAnimationFrame(function() {
            requestAnimationFrame(scheduleFitArmColumns);
        });
    }

    window.refreshArmGrid = function() {
        console.log('refreshArmGrid вызван');
        loadGridData(true);
    };

    window.getArmSelectedHostId = function() {
        if (!gridApi || typeof gridApi.getSelectedRows !== 'function') {
            return null;
        }
        var rows = gridApi.getSelectedRows() || [];
        if (rows.length === 0) {
            return null;
        }
        for (var i = 0; i < rows.length; i++) {
            if (rows[i] && rows[i].is_host && rows[i].id != null) {
                return parseInt(rows[i].id, 10);
            }
        }
        if (rows.length === 1 && rows[0] && rows[0].id != null) {
            return parseInt(rows[0].id, 10);
        }
        return null;
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function() { setTimeout(init, 100); });
    } else {
        setTimeout(init, 100);
    }
})();
