/**
 * AG Grid для страницы «Карточки пользователей».
 */
(function() {
    'use strict';

    var gridApi;
    var activeLoadController = null;
    var loadRequestSeq = 0;

    function escapeHtml(str) {
        var div = document.createElement('div');
        div.textContent = str == null ? '' : String(str);
        return div.innerHTML;
    }

    function notify(message, type) {
        if (!message) {
            return;
        }
        if (typeof window.IASNotify === 'function') {
            window.IASNotify(message, type || 'info');
            return;
        }
        if (type === 'danger' || type === 'error') {
            window.alert(message);
        }
    }

    function confirmAction(options) {
        if (typeof window.IASConfirm === 'function') {
            return window.IASConfirm(options);
        }
        var text = options.message || options.title || 'Подтвердить действие?';
        if (options.details) {
            text += '\n\n' + options.details;
        }
        return Promise.resolve(window.confirm(text));
    }

    function setErrorBanner(message) {
        var banner = document.getElementById('uecGridErrorBanner');
        var textEl = document.getElementById('uecGridErrorText');
        if (!banner) {
            return;
        }
        if (message) {
            if (textEl) {
                textEl.textContent = message;
            }
            banner.classList.remove('d-none');
            banner.classList.add('d-flex');
            banner.hidden = false;
        } else {
            banner.classList.remove('d-flex');
            banner.classList.add('d-none');
            banner.hidden = true;
        }
    }

    function markSignedUrl(cardId) {
        var tpl = window.userEquipmentCardsMarkSignedUrlTemplate || '/index.php?r=user-equipment-cards/mark-signed&id=__ID__';
        return tpl.replace('__ID__', encodeURIComponent(String(cardId)));
    }

    function buildDataUrl(limit, offset, sortModel) {
        var base = window.userEquipmentCardsDataUrl || '/index.php?r=user-equipment-cards/get-grid-data';
        var sep = base.indexOf('?') >= 0 ? '&' : '?';
        var query = [
            'limit=' + encodeURIComponent(limit),
            'offset=' + encodeURIComponent(offset),
            'tab=' + encodeURIComponent(window.userEquipmentCardsTab || 'all'),
            'q=' + encodeURIComponent(window.userEquipmentCardsSearch || ''),
        ];
        if (Array.isArray(sortModel) && sortModel.length > 0) {
            query.push('sortModel=' + encodeURIComponent(JSON.stringify(sortModel)));
        }
        return base + sep + query.join('&');
    }

    function statusRenderer(params) {
        var isSigned = !!params.value;
        var tone = isSigned ? 'green' : 'yellow';
        var text = isSigned ? 'Подписана' : 'Не подписана';
        return '<span class="uec-status-badge uec-status-badge--' + tone + '">' + text + '</span>';
    }

    function actionsRenderer(params) {
        if (!params.data || !params.data.id) {
            return '';
        }
        var row = params.data;
        var cardId = Number(row.id);
        var userId = Number(row.user_id);
        var downloadUrl = '/index.php?r=user-equipment-cards/download&userId=' + encodeURIComponent(userId);

        var html = ''
            + '<div class="ag-actions">'
            + '<a class="btn btn-sm btn-outline-secondary" href="' + downloadUrl + '"'
            + ' title="Скачать DOCX" aria-label="Скачать DOCX">'
            + '<i class="fas fa-file-word" aria-hidden="true"></i></a>';
        if (!row.is_signed) {
            var versionNo = row.version_no != null ? String(row.version_no) : '';
            var eqCount = row.equipment_count != null ? String(row.equipment_count) : '0';
            html += '<button type="button" class="btn btn-sm btn-outline-primary js-card-sign"'
                + ' data-card-id="' + cardId + '"'
                + ' data-version-no="' + escapeHtml(versionNo) + '"'
                + ' data-user-name="' + escapeHtml(row.user_name || '—') + '"'
                + ' data-equipment-count="' + escapeHtml(eqCount) + '"'
                + ' title="Подтвердить подписание карточки" aria-label="Подтвердить подписание карточки">'
                + '<i class="fas fa-check" aria-hidden="true"></i></button>';
        }
        html += '</div>';
        return html;
    }

    function userNameRenderer(params) {
        if (!params.data || !params.data.user_id) {
            return escapeHtml(params.value || '');
        }
        var name = params.value || '—';
        return '<button type="button" class="uec-grid-user-link" data-uec-user-id="'
            + encodeURIComponent(params.data.user_id) + '" data-uec-user-name="'
            + encodeURIComponent(name) + '" title="Закреплённая техника">'
            + escapeHtml(name) + '</button>';
    }

    function getColumnDefs() {
        return [
            { headerName: '#', field: 'id', width: 80, filter: 'agNumberColumnFilter' },
            { headerName: 'Пользователь', field: 'user_name', flex: 1, minWidth: 220, filter: 'agTextColumnFilter', cellRenderer: userNameRenderer },
            { headerName: 'Кабинет', field: 'location_name', width: 150, minWidth: 120, filter: 'agTextColumnFilter' },
            { headerName: 'Кол-во ТС', field: 'equipment_count', width: 115, minWidth: 96, filter: 'agNumberColumnFilter' },
            { headerName: 'Статус подписи', field: 'is_signed', width: 150, filter: false, sortable: false, cellRenderer: statusRenderer },
            { headerName: 'Кто подтвердил', field: 'signed_by_admin', width: 175, filter: 'agTextColumnFilter' },
            { headerName: 'Обновлено', field: 'updated_at', width: 175, filter: 'agTextColumnFilter' },
            { headerName: 'Действия', field: 'actions', width: 120, minWidth: 110, maxWidth: 140, filter: false, sortable: false, cellRenderer: actionsRenderer },
        ];
    }

    function loadGridData() {
        if (!gridApi) {
            return;
        }
        if (activeLoadController && typeof activeLoadController.abort === 'function') {
            activeLoadController.abort();
        }
        activeLoadController = typeof AbortController === 'function' ? new AbortController() : null;
        var seq = ++loadRequestSeq;
        setErrorBanner('');

        var fetchOpts = {
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        };
        if (activeLoadController) {
            fetchOpts.signal = activeLoadController.signal;
        }

        fetch(buildDataUrl(50000, 0, []), fetchOpts)
            .then(function(r) { return r.ok ? r.json() : Promise.reject(new Error('HTTP ' + r.status)); })
            .then(function(result) {
                if (seq !== loadRequestSeq) {
                    return;
                }
                if (!result || !result.success || !Array.isArray(result.data)) {
                    return Promise.reject(new Error((result && result.message) || 'Некорректный ответ сервера'));
                }
                setErrorBanner('');
                gridApi.setGridOption('rowData', result.data);
            })
            .catch(function(err) {
                if (seq !== loadRequestSeq || (err && err.name === 'AbortError')) {
                    return;
                }
                console.error('AG Grid (Карточки): ошибка загрузки', err);
                var msg = 'Не удалось загрузить список карточек' + (err && err.message ? ' (' + err.message + ')' : '') + '.';
                setErrorBanner(msg);
                notify(msg, 'danger');
            });
    }

    function reloadGrid(resetPage) {
        loadGridData(resetPage);
    }

    window.refreshUserEquipmentCardsGrid = function() {
        reloadGrid(true);
    };

    function setActiveTab(tab) {
        document.querySelectorAll('.uec-type-tab').forEach(function(link) {
            var isActive = link.getAttribute('data-tab') === tab;
            link.classList.toggle('active', isActive);
            link.setAttribute('aria-selected', isActive ? 'true' : 'false');
        });
    }

    function bindCommandBar() {
        var searchInput = document.getElementById('uecQuickFilter');
        var searchClear = document.getElementById('uecQuickFilterClear');
        var refreshBtn = document.getElementById('uecRefreshGrid');
        var debounceTimer;

        if (searchInput) {
            searchInput.addEventListener('input', function() {
                var value = searchInput.value.trim();
                if (searchClear) {
                    searchClear.hidden = value === '';
                }
                clearTimeout(debounceTimer);
                debounceTimer = setTimeout(function() {
                    window.userEquipmentCardsSearch = value;
                    reloadGrid(true);
                }, 300);
            });
        }

        if (searchClear && searchInput) {
            searchClear.addEventListener('click', function() {
                searchInput.value = '';
                searchClear.hidden = true;
                window.userEquipmentCardsSearch = '';
                reloadGrid(true);
                searchInput.focus();
            });
        }

        document.querySelectorAll('.uec-type-tab').forEach(function(link) {
            link.addEventListener('click', function(e) {
                e.preventDefault();
                var tab = link.getAttribute('data-tab') || 'all';
                window.userEquipmentCardsTab = tab;
                setActiveTab(tab);
                reloadGrid(true);
            });
        });

        if (refreshBtn) {
            refreshBtn.addEventListener('click', function() {
                reloadGrid(true);
            });
        }

        var retryBtn = document.getElementById('uecRetryLoad');
        if (retryBtn) {
            retryBtn.addEventListener('click', function() {
                reloadGrid(true);
            });
        }
    }

    function bindActions(container) {
        container.addEventListener('click', function(e) {
            var userBtn = e.target.closest && e.target.closest('.uec-grid-user-link');
            if (userBtn) {
                e.preventDefault();
                var userId = userBtn.getAttribute('data-uec-user-id');
                var userName = userBtn.getAttribute('data-uec-user-name') || '';
                try {
                    userName = decodeURIComponent(userName);
                } catch (err) {
                    userName = userBtn.textContent || '';
                }
                if (typeof window.openUserEquipmentModal === 'function') {
                    window.openUserEquipmentModal(userId, userName);
                }
                return;
            }

            var btn = e.target.closest && e.target.closest('.js-card-sign');
            if (!btn) {
                return;
            }
            e.preventDefault();

            var cardId = btn.getAttribute('data-card-id');
            if (!cardId) {
                return;
            }
            var versionNo = btn.getAttribute('data-version-no') || '';
            var signUserName = btn.getAttribute('data-user-name') || 'пользователя';
            var eqCount = btn.getAttribute('data-equipment-count') || '0';

            confirmAction({
                title: 'Подтверждение подписания карточки',
                message: 'Подтвердить, что ' + signUserName + ' подписал(а) актуальную карточку закрепления ТС?',
                details: 'Закреплено единиц ТС: ' + eqCount + (versionNo ? ' · Версия карточки: ' + versionNo : '') + '. Отметка будет зафиксирована в журнале аудита.',
                confirmText: 'Подтвердить подпись',
                cancelText: 'Отмена',
                variant: 'primary',
            }).then(function(confirmed) {
                if (!confirmed) {
                    return;
                }
                btn.disabled = true;
                var bodyParts = [
                    encodeURIComponent(window.userEquipmentCardsCsrfParam || '_csrf') + '=' + encodeURIComponent(window.userEquipmentCardsCsrfToken || ''),
                ];
                if (versionNo !== '') {
                    bodyParts.push('version_no=' + encodeURIComponent(versionNo));
                }

                fetch(markSignedUrl(cardId), {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: bodyParts.join('&'),
                })
                    .then(function(r) {
                        return r.text().then(function(text) {
                            var payload = null;
                            if (text) {
                                try {
                                    payload = JSON.parse(text);
                                } catch (parseErr) {
                                    payload = null;
                                }
                            }
                            if (!r.ok || (payload && payload.success === false)) {
                                var err = new Error((payload && payload.message) || ('HTTP ' + r.status));
                                err.status = r.status;
                                throw err;
                            }
                            return payload || { success: true };
                        });
                    })
                    .then(function() {
                        notify('Подписание карточки подтверждено.', 'success');
                        reloadGrid(false);
                    })
                    .catch(function(err) {
                        console.error('Подписание карточки: ошибка', err);
                        var msg = (err && err.message) ? err.message : 'Не удалось подтвердить подпись. Обновите страницу и попробуйте снова.';
                        notify(msg, 'danger');
                        if (err && err.status === 409) {
                            reloadGrid(false);
                        } else {
                            btn.disabled = false;
                        }
                    });
            });
        });
    }

    function init() {
        var container = document.getElementById('agGridUserEquipmentCardsContainer');
        if (!container || typeof agGrid === 'undefined') {
            return;
        }

        var gridOptions = {
            columnDefs: getColumnDefs(),
            defaultColDef: { sortable: true, filter: true, resizable: true },
            animateRows: true,
            rowData: [],
            pagination: false,
            getRowHeight: function() { return 42; },
            getRowId: function(params) {
                if (!params || !params.data || params.data.id == null) {
                    return undefined;
                }
                return String(params.data.id);
            },
            localeText: {
                page: 'Страница', to: 'до', of: 'из', next: 'След.', last: 'Последняя',
                first: 'Первая', previous: 'Пред.', loadingOoo: 'Загрузка...',
                noRowsToShow: 'Нет данных', filterOoo: 'Фильтр...', pageSizeSelectorLabel: 'Строк:',
            },
            onGridReady: function(params) {
                gridApi = params.api;
                container.classList.remove('arm-grid-loading');
                loadGridData(true);
                bindActions(container);
                bindCommandBar();
            },
        };

        var createGrid = window.iasCreateGrid || (window.AgGridFilter && window.AgGridFilter.iasCreateGrid);
        (typeof createGrid === 'function' ? createGrid : agGrid.createGrid.bind(agGrid))(container, gridOptions);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function() { setTimeout(init, 100); });
    } else {
        setTimeout(init, 100);
    }
})();
