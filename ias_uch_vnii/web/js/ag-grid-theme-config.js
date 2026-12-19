/**
 * Тема AG Grid: legacy + видимая сетка + русская локализация фильтров.
 */
(function () {
    'use strict';

    if (typeof agGrid === 'undefined' || !agGrid.provideGlobalGridOptions) {
        return;
    }

    var wrapDef = (typeof window.AgGridWrap !== 'undefined' && window.AgGridWrap.defaultColDefInfinite)
        ? window.AgGridWrap.defaultColDefInfinite
        : {
            wrapText: true,
            autoHeight: false,
            wrapHeaderText: true,
            autoHeaderHeight: true,
            cellClass: 'ag-cell-wrap-text',
        };

    var filterExtras = (typeof window.AgGridFilter !== 'undefined' && window.AgGridFilter.defaultColDefExtras)
        ? window.AgGridFilter.defaultColDefExtras
        : { floatingFilter: false };

    var globalOpts = {
        theme: 'legacy',
        defaultColDef: Object.assign({}, wrapDef, filterExtras),
        suppressHorizontalScroll: false,
        /** Включаем клавиатурную навигацию по ячейкам и копирование текста */
        suppressCellFocus: false,
        enableCellTextSelection: true,
        getRowHeight: function (params) {
            if (params && params.api && typeof params.api.getColumns === 'function') {
                var cols = params.api.getColumns();
                if (cols && cols.some(function (col) {
                    var def = col && typeof col.getColDef === 'function' ? col.getColDef() : null;
                    return !!(def && def.autoHeight === true);
                })) {
                    return undefined;
                }
            }
            return document.documentElement.getAttribute('data-density') === 'compact' ? 34 : 44;
        },
    };

    if (typeof window.AgGridFilter !== 'undefined') {
        globalOpts.localeText = window.AgGridFilter.mergeLocaleText();
        globalOpts.getLocaleText = window.AgGridFilter.getLocaleText;
    }

    agGrid.provideGlobalGridOptions(globalOpts, 'deep');
})();
