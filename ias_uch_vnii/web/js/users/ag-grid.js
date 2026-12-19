/**
 * AG Grid для страницы «Пользователи» (оформление как «Учёт ТС» / «Заявки»).
 */
(function() {
    'use strict';

    var gridApi;
    var usersFitColumnsTimer = null;
    /** Не пересчитывать ширину сразу после ручного изменения столбца. */
    var usersSuppressFitUntil = 0;

    function buildUrl(baseUrl, id) {
        if (!baseUrl) {
            return '';
        }
        var sep = baseUrl.indexOf('?') === -1 ? '?' : '&';
        return baseUrl + sep + 'id=' + encodeURIComponent(id);
    }

    function escapeHtml(text) {
        if (typeof window.escapeHtml === 'function') {
            return window.escapeHtml(text);
        }
        if (text == null) {
            return '';
        }
        return String(text)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function fullNameRenderer(params) {
        if (!params.data || !params.data.id) {
            return escapeHtml(params.value || '');
        }
        var name = params.value || '—';
        return '<button type="button" class="users-grid-link" data-users-view="'
            + escapeHtml(params.data.id) + '" title="Открыть карточку">'
            + escapeHtml(name) + '</button>';
    }

    function emailRenderer(params) {
        var value = params.value;
        if (!value) {
            return '';
        }
        return '<a href="mailto:' + escapeHtml(value) + '">' + escapeHtml(value) + '</a>';
    }

    function phoneRenderer(params) {
        var value = params.value;
        if (!value) {
            return '<span class="users-grid-empty">—</span>';
        }
        var tel = String(value).replace(/[^\d+]/g, '');
        if (tel === '') {
            return escapeHtml(value);
        }
        return '<a href="tel:' + escapeHtml(tel) + '">' + escapeHtml(value) + '</a>';
    }

    function notify(message, type) {
        if (!message) {
            return;
        }
        if (typeof window.IASNotify === 'function') {
            window.IASNotify(message, type === 'error' ? 'danger' : (type || 'info'));
            return;
        }
        if (typeof window.showNotification === 'function') {
            window.showNotification(type === 'danger' ? 'error' : (type || 'info'), message);
        }
    }

    function confirmAction(options) {
        if (typeof window.IASConfirm === 'function') {
            return window.IASConfirm(options);
        }
        return Promise.resolve(window.confirm((options && options.message) || 'Подтвердить действие?'));
    }

    function submitPostWithCsrf(url) {
        if (!url) {
            return;
        }
        var form = document.createElement('form');
        form.method = 'POST';
        form.action = url;
        form.style.display = 'none';
        var csrfParamMeta = document.querySelector('meta[name="csrf-param"]');
        var csrfTokenMeta = document.querySelector('meta[name="csrf-token"]');
        var param = csrfParamMeta ? csrfParamMeta.getAttribute('content') : '_csrf';
        var token = csrfTokenMeta ? csrfTokenMeta.getAttribute('content') : '';
        if (token && param) {
            var input = document.createElement('input');
            input.type = 'hidden';
            input.name = param;
            input.value = token;
            form.appendChild(input);
        }
        document.body.appendChild(form);
        form.submit();
    }

    function bindConfirmPostActions() {
        if (window.__usersConfirmPostBound) {
            return;
        }
        window.__usersConfirmPostBound = true;
        document.addEventListener('click', function(e) {
            var deleteBtn = e.target.closest('[data-users-delete]');
            if (deleteBtn) {
                e.preventDefault();
                var deleteUrl = deleteBtn.getAttribute('data-users-delete-url');
                var userName = deleteBtn.getAttribute('data-users-name') || '';
                if (!deleteUrl) {
                    return;
                }
                confirmAction({
                    title: 'Удаление пользователя',
                    message: userName
                        ? ('Удалить пользователя «' + userName + '»?')
                        : 'Удалить пользователя?',
                    confirmText: 'Удалить',
                    cancelText: 'Отмена',
                    variant: 'danger',
                }).then(function(confirmed) {
                    if (confirmed) {
                        submitPostWithCsrf(deleteUrl);
                    }
                });
                return;
            }

            var actionBtn = e.target.closest('[data-users-confirm-post]');
            if (!actionBtn) {
                return;
            }
            e.preventDefault();
            var actionUrl = actionBtn.getAttribute('data-action-url');
            if (!actionUrl) {
                return;
            }
            confirmAction({
                title: actionBtn.getAttribute('data-confirm-title') || 'Подтверждение действия',
                message: actionBtn.getAttribute('data-confirm-message') || 'Вы уверены?',
                confirmText: actionBtn.getAttribute('data-confirm-text') || 'Подтвердить',
                cancelText: 'Отмена',
                variant: actionBtn.getAttribute('data-confirm-variant') || 'primary',
            }).then(function(confirmed) {
                if (confirmed) {
                    submitPostWithCsrf(actionUrl);
                }
            });
        });
    }

    function actionsRenderer(params) {
        if (!params.data || !params.data.id) {
            return '';
        }
        var id = escapeHtml(params.data.id);
        var fullName = escapeHtml(params.data.full_name || '');
        var deleteHref = escapeHtml(buildUrl(params.context.deleteUrl, params.data.id));

        return ''
            + '<div class="ag-actions">'
            + '<button type="button" class="btn btn-sm btn-outline-secondary" data-users-view="' + id + '"'
            + ' title="Профиль" aria-label="Профиль"><i class="fas fa-user" aria-hidden="true"></i></button>'
            + '<button type="button" class="btn btn-sm btn-outline-primary" data-users-edit="' + id + '"'
            + ' title="Редактировать" aria-label="Редактировать"><i class="fas fa-pen" aria-hidden="true"></i></button>'
            + '<button type="button" class="btn btn-sm btn-outline-danger" data-users-delete="' + id + '"'
            + ' data-users-delete-url="' + deleteHref + '" data-users-name="' + fullName + '"'
            + ' title="Удалить" aria-label="Удалить"><i class="fas fa-xmark" aria-hidden="true"></i></button>'
            + '</div>';
    }

    function getColumnDefs() {
        return [
            { headerName: 'ID', field: 'id', minWidth: 64, maxWidth: 120, filter: 'agNumberColumnFilter' },
            {
                headerName: 'ФИО',
                field: 'full_name',
                minWidth: 120,
                filter: 'agTextColumnFilter',
                cellRenderer: fullNameRenderer,
            },
            {
                headerName: 'Электронная почта',
                field: 'email',
                minWidth: 140,
                filter: 'agTextColumnFilter',
                cellRenderer: emailRenderer,
            },
            {
                headerName: 'Номер телефона',
                field: 'phone',
                minWidth: 120,
                filter: 'agTextColumnFilter',
                cellRenderer: phoneRenderer,
            },
            {
                headerName: 'Роль',
                field: 'role_name',
                minWidth: 120,
                filter: 'agTextColumnFilter',
                cellRenderer: function(params) {
                    var roleName = (params && params.value != null) ? String(params.value) : '';
                    var roleCode = params && params.data && params.data.role_code ? String(params.data.role_code) : '';
                    var cls = 'users-role-badge';
                    if (roleCode === 'admin') {
                        cls += ' users-role-badge--admin';
                    } else if (roleCode === 'operator' || roleCode === 'support') {
                        cls += ' users-role-badge--operator';
                    } else if (roleCode === 'user') {
                        cls += ' users-role-badge--user';
                    } else {
                        cls += ' users-role-badge--other';
                    }
                    var text = roleName || '—';
                    return '<span class="' + cls + '">' + escapeHtml(text) + '</span>';
                },
            },
            {
                headerName: 'Действия',
                field: 'actions',
                minWidth: 110,
                maxWidth: 140,
                pinned: 'right',
                sortable: false,
                filter: false,
                suppressHeaderMenuButton: true,
                cellRenderer: actionsRenderer,
            },
        ];
    }

    function shouldSkipFitUsersColumns() {
        return Date.now() < usersSuppressFitUntil;
    }

    function markUsersColumnUserResize() {
        usersSuppressFitUntil = Date.now() + 3000;
    }

    function hideGridLoading(container) {
        if (container) {
            container.classList.remove('users-grid-loading');
        }
    }

    /**
     * 1) autoSize — ширина по содержимому (заголовок + ячейки);
     * 2) sizeColumnsToFit — растянуть на всю ширину таблицы с сохранением пропорций.
     */
    function fitUsersGridColumns(force) {
        clearTimeout(usersFitColumnsTimer);
        usersFitColumnsTimer = setTimeout(function() {
            if (!force && shouldSkipFitUsersColumns()) {
                return;
            }
            if (!gridApi) {
                return;
            }
            var container = document.getElementById('agGridUsersContainer');
            if (!container || container.clientWidth < 80) {
                return;
            }

            var colIds = [];
            if (typeof gridApi.getColumns === 'function') {
                gridApi.getColumns().forEach(function(col) {
                    colIds.push(col.getColId());
                });
            }

            if (colIds.length && typeof gridApi.autoSizeColumns === 'function') {
                gridApi.autoSizeColumns(colIds, false);
            } else if (typeof gridApi.autoSizeAllColumns === 'function') {
                gridApi.autoSizeAllColumns(false);
            }

            if (typeof gridApi.sizeColumnsToFit === 'function') {
                try {
                    gridApi.sizeColumnsToFit();
                } catch (e) {
                    console.warn('AG Grid (Пользователи): sizeColumnsToFit', e);
                }
            }
        }, 50);
    }

    function loadGridData(url) {
        if (!gridApi || !url) {
            return;
        }
        fetch(url)
            .then(function(r) { return r.ok ? r.json() : Promise.reject(new Error('HTTP ' + r.status)); })
            .then(function(result) {
                if (result && result.success && result.data) {
                    gridApi.setGridOption('rowData', result.data);
                } else {
                    gridApi.setGridOption('rowData', []);
                }
                fitUsersGridColumns(true);
            })
            .catch(function(err) {
                console.error('AG Grid (Пользователи): ошибка загрузки', err);
                gridApi.setGridOption('rowData', []);
                notify('Не удалось загрузить список пользователей.', 'danger');
            });
    }

    function init() {
        var container = document.getElementById('agGridUsersContainer');
        if (!container || typeof agGrid === 'undefined') {
            if (container) {
                container.innerHTML = '<p class="text-muted p-4">Не удалось загрузить таблицу. Обновите страницу.</p>';
            }
            return;
        }

        var viewUrl = container.dataset.viewUrl || '/index.php?r=users/view';
        var updateUrl = container.dataset.updateUrl || '/index.php?r=users/update';
        var deleteUrl = container.dataset.deleteUrl || '/index.php?r=users/delete';

        var gridOptions = {
            columnDefs: getColumnDefs(),
            animateRows: true,
            defaultColDef: {
                sortable: true,
                filter: true,
                resizable: true,
                wrapText: false,
                autoHeight: false,
            },
            suppressHorizontalScroll: false,
            alwaysShowHorizontalScroll: true,
            alwaysShowVerticalScroll: true,
            scrollbarWidth: 12,
            suppressCellFocus: true,
            initialState: {
                sort: {
                    sortModel: [{ colId: 'full_name', sort: 'asc' }],
                },
            },
            pagination: false,
            domLayout: 'normal',
            localeText: {
                page: 'Страница',
                to: 'до',
                of: 'из',
                next: 'След.',
                last: 'Последняя',
                first: 'Первая',
                previous: 'Пред.',
                loadingOoo: 'Загрузка…',
                noRowsToShow: 'Нет пользователей',
                filterOoo: 'Фильтр…',
                pageSizeSelectorLabel: 'Строк на странице:',
            },
            context: {
                viewUrl: viewUrl,
                updateUrl: updateUrl,
                deleteUrl: deleteUrl,
            },
            onGridReady: function(params) {
                gridApi = params.api;
                window.usersGridApi = gridApi;
                hideGridLoading(container);
                var dataUrl = typeof window.buildUsersDataUrl === 'function'
                    ? window.buildUsersDataUrl()
                    : (container.dataset.url || '/index.php?r=users/get-grid-data');
                loadGridData(dataUrl);
            },
            onFirstDataRendered: function() {
                fitUsersGridColumns(true);
            },
            onGridSizeChanged: function() {
                fitUsersGridColumns();
            },
            onColumnResized: function(event) {
                if (event && event.finished) {
                    markUsersColumnUserResize();
                }
            },
        };

        var createGrid = (window.iasCreateGrid || (window.AgGridFilter && window.AgGridFilter.iasCreateGrid));
        if (typeof createGrid === 'function') {
            createGrid(container, gridOptions);
        } else {
            agGrid.createGrid(container, gridOptions);
        }

        bindConfirmPostActions();

        window.addEventListener('resize', function() {
            usersSuppressFitUntil = 0;
            fitUsersGridColumns(true);
        });
    }

    window.refreshUsersGrid = function() {
        if (!gridApi) {
            return;
        }
        var dataUrl = typeof window.buildUsersDataUrl === 'function'
            ? window.buildUsersDataUrl()
            : '/index.php?r=users/get-grid-data';
        loadGridData(dataUrl);
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function() { setTimeout(init, 100); });
    } else {
        setTimeout(init, 100);
    }
})();
