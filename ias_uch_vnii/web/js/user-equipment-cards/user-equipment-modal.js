/**
 * Панель закреплённой техники пользователя и просмотр карточки ТС (раздел «Карточки ТС»).
 * Использует window.IASDrawer (без вложенных модалок); при отсутствии Drawer — fallback на #uecUserEquipmentModal.
 */
(function() {
    'use strict';

    var modalEl = document.getElementById('uecUserEquipmentModal');
    var bodyEl = document.getElementById('uecUserEquipmentModalBody');
    var subtitleEl = document.getElementById('uecUserEquipmentModalSubtitle');
    var modalInstance = null;
    var loadingHtml = bodyEl ? bodyEl.innerHTML : '';
    var lastUserContext = null;

    function escapeAttr(str) {
        if (typeof window.escapeHtml === 'function') {
            return window.escapeHtml(str);
        }
        return String(str == null ? '' : str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function hasDrawer() {
        return !!(window.IASDrawer && typeof window.IASDrawer.open === 'function');
    }

    function getModal() {
        if (!modalEl) {
            return null;
        }
        if (!modalInstance && typeof bootstrap !== 'undefined') {
            modalInstance = bootstrap.Modal.getOrCreateInstance(modalEl);
        }
        return modalInstance;
    }

    function hideFallbackModal() {
        if (!modalEl || typeof bootstrap === 'undefined') {
            return;
        }
        var inst = bootstrap.Modal.getInstance(modalEl);
        if (inst) {
            inst.hide();
        }
    }

    function buildUserEquipmentUrl(userId) {
        var tpl = window.userEquipmentCardsUserEquipmentUrl
            || '/index.php?r=user-equipment-cards/user-equipment&userId=__ID__';
        return tpl.replace('__ID__', encodeURIComponent(String(userId)));
    }

    function buildDownloadUrl(userId) {
        var tpl = window.userEquipmentCardsDownloadUrlTemplate
            || '/index.php?r=user-equipment-cards/download&userId=__ID__';
        return tpl.replace('__ID__', encodeURIComponent(String(userId)));
    }

    function buildArmViewModalUrl(equipmentId) {
        var tpl = window.agGridArmViewModalUrlTemplate
            || '/index.php?r=arm/view-modal&id=__ID__';
        return tpl.replace('__ID__', encodeURIComponent(String(equipmentId)));
    }

    function buildArmRegistryUrl(equipmentId) {
        var tpl = window.uecArmRegistryUrlTemplate
            || '/index.php?r=arm/index&equipment=__ID__';
        return tpl.replace('__ID__', encodeURIComponent(String(equipmentId)));
    }

    function buildArmEditUrl(equipmentId) {
        var tpl = window.uecArmEditUrlTemplate
            || '/index.php?r=arm/index&edit=__ID__';
        return tpl.replace('__ID__', encodeURIComponent(String(equipmentId)));
    }

    function setLoading() {
        if (bodyEl) {
            bodyEl.innerHTML = loadingHtml;
        }
    }

    function setSubtitle(userName) {
        if (!subtitleEl) {
            return;
        }
        subtitleEl.textContent = userName
            ? 'Список техники, закреплённой за пользователем'
            : '—';
    }

    function isPlainLeftClick(event) {
        return !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey && event.button === 0;
    }

    function buildUserFooterHtml(userId, hasEquipment) {
        var html = '';
        if (hasEquipment && userId) {
            html += '<a class="btn btn-sm btn-outline-primary me-auto" href="' + escapeAttr(buildDownloadUrl(userId)) + '">'
                + '<i class="fas fa-file-word me-1" aria-hidden="true"></i>Скачать DOCX'
                + '</a>';
        }
        html += '<button type="button" class="btn btn-sm btn-outline-secondary" data-uec-drawer-close>Закрыть</button>';
        return html;
    }

    function buildEquipmentFooterHtml(equipmentId, userContext) {
        var html = '';
        if (userContext && userContext.userId) {
            html += '<button type="button" class="btn btn-sm btn-outline-secondary me-auto" data-uec-drawer-back>'
                + '<i class="fas fa-arrow-left me-1" aria-hidden="true"></i>К списку МОЛ'
                + '</button>';
        }
        html += '<a class="btn btn-sm btn-outline-primary" href="' + escapeAttr(buildArmRegistryUrl(equipmentId)) + '">'
            + '<i class="fas fa-arrow-up-right-from-square me-1" aria-hidden="true"></i>Открыть в Реестре ТС'
            + '</a>';
        html += '<button type="button" class="btn btn-sm btn-outline-secondary" data-uec-drawer-close>Закрыть</button>';
        return html;
    }

    function bindDrawerFooter() {
        // Кнопки [data-uec-drawer-close] и [data-uec-drawer-back] обрабатываются единым делегированным обработчиком.
    }

    document.addEventListener('click', function(e) {
        var closeBtn = e.target && e.target.closest ? e.target.closest('.ias-drawer__footer [data-uec-drawer-close]') : null;
        if (closeBtn) {
            e.preventDefault();
            if (window.IASDrawer && typeof window.IASDrawer.close === 'function') {
                window.IASDrawer.close();
            }
            return;
        }
        var backBtn = e.target && e.target.closest ? e.target.closest('.ias-drawer__footer [data-uec-drawer-back]') : null;
        if (backBtn && lastUserContext && lastUserContext.userId) {
            e.preventDefault();
            open(lastUserContext.userId, lastUserContext.userName || '');
        }
    });

    function enhanceArmViewInDrawer(payload, equipmentId, userContext) {
        var drawerBody = payload && payload.body ? payload.body : null;
        var drawerFooter = payload && payload.footer ? payload.footer : null;
        bindDrawerFooter(drawerFooter, userContext);

        if (!drawerBody) {
            return;
        }

        // Синхронизируем заголовок Drawer с фактическим названием ТС
        var titleNode = drawerBody.querySelector('.arm-view__title');
        if (titleNode && titleNode.textContent.trim() && typeof window.IASDrawer.setTitle === 'function') {
            window.IASDrawer.setTitle(
                titleNode.textContent.trim(),
                userContext && userContext.userName
                    ? ('Ответственный: ' + userContext.userName)
                    : 'Просмотр карточки техники'
            );
        }

        // Преобразуем кнопку «Редактировать» в рабочую ссылку перехода в Реестр ТС (&edit=<id>)
        drawerBody.querySelectorAll('[data-arm-edit]').forEach(function(editBtn) {
            var editId = parseInt(editBtn.getAttribute('data-arm-edit'), 10) || equipmentId;
            if (!editId) {
                return;
            }
            var link = document.createElement('a');
            link.href = buildArmEditUrl(editId);
            link.className = editBtn.className || 'btn arm-tool-btn arm-view-btn arm-view-btn--edit';
            link.innerHTML = editBtn.innerHTML;
            link.title = 'Редактировать в Реестре ТС';
            if (editBtn.parentNode) {
                editBtn.parentNode.replaceChild(link, editBtn);
            }
        });

        // Убираем кнопку закрытия Bootstrap-модалки внутри Drawer и добавляем прямую ссылку в Реестр ТС
        var actionsBar = drawerBody.querySelector('.arm-view__actions');
        if (actionsBar) {
            actionsBar.querySelectorAll('[data-bs-dismiss="modal"]').forEach(function(dismissBtn) {
                if (dismissBtn.parentNode) {
                    dismissBtn.parentNode.removeChild(dismissBtn);
                }
            });
            var registryLink = document.createElement('a');
            registryLink.href = buildArmRegistryUrl(equipmentId);
            registryLink.className = 'btn arm-tool-btn arm-view-btn arm-view-btn--close';
            registryLink.innerHTML = '<i class="fas fa-arrow-up-right-from-square" aria-hidden="true"></i> Открыть в Реестре ТС';
            actionsBar.appendChild(registryLink);
        }

        // Перехватываем клики по привязанной технике (монитор, ИБП и т.п.) — открываем в том же Drawer
        drawerBody.querySelectorAll('[data-arm-view]').forEach(function(linkedEl) {
            linkedEl.addEventListener('click', function(e) {
                if (!isPlainLeftClick(e)) {
                    return;
                }
                var linkedId = parseInt(linkedEl.getAttribute('data-arm-view'), 10);
                if (!linkedId) {
                    return;
                }
                e.preventDefault();
                e.stopPropagation();
                openEquipmentInDrawer(linkedId, linkedEl.textContent.trim(), userContext);
            });
        });

        // Рабочий просмотр фотографий (без зависимости от arm-attachments.js / #armPhotoPreviewModal)
        drawerBody.querySelectorAll('.arm-photos-gallery__thumb-btn').forEach(function(thumbBtn) {
            thumbBtn.addEventListener('click', function(e) {
                e.preventDefault();
                e.stopPropagation();
                var previewUrl = thumbBtn.getAttribute('data-arm-photo-preview')
                    || thumbBtn.getAttribute('data-arm-photo-download');
                if (previewUrl) {
                    window.open(previewUrl, '_blank', 'noopener');
                }
            });
        });
    }

    function openEquipmentInDrawer(equipmentId, equipmentTitle, userContext) {
        var id = parseInt(equipmentId, 10);
        if (!id) {
            return;
        }
        if (userContext && userContext.userId) {
            lastUserContext = userContext;
        }
        if (!hasDrawer()) {
            window.location.href = buildArmRegistryUrl(id);
            return;
        }
        hideFallbackModal();
        window.IASDrawer.open({
            title: equipmentTitle || ('Карточка техники #' + id),
            subtitle: userContext && userContext.userName
                ? ('Ответственный: ' + userContext.userName)
                : 'Просмотр карточки техники',
            width: 720,
            url: buildArmViewModalUrl(id),
            footerHtml: buildEquipmentFooterHtml(id, userContext),
            onLoaded: function(payload) {
                enhanceArmViewInDrawer(payload, id, userContext);
            },
        });
    }

    function bindUserEquipmentList(container, userContext) {
        if (!container) {
            return;
        }
        container.querySelectorAll('[data-uec-arm-view]').forEach(function(link) {
            link.addEventListener('click', function(e) {
                if (!isPlainLeftClick(e) || !hasDrawer()) {
                    return;
                }
                var eqId = parseInt(link.getAttribute('data-uec-arm-view'), 10);
                if (!eqId) {
                    return;
                }
                e.preventDefault();
                e.stopPropagation();
                var eqTitle = link.getAttribute('data-uec-arm-title') || link.textContent.trim();
                openEquipmentInDrawer(eqId, eqTitle, userContext);
            });
        });
    }

    function openInFallbackModal(id, userName) {
        if (!modalEl || !bodyEl) {
            return;
        }
        setLoading();
        setSubtitle(userName || '');

        var modal = getModal();
        if (modal) {
            modal.show();
        }

        fetch(buildUserEquipmentUrl(id), {
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                Accept: 'text/html',
            },
            credentials: 'same-origin',
        })
            .then(function(response) {
                if (!response.ok) {
                    var err = new Error('load failed');
                    err.status = response.status;
                    throw err;
                }
                return response.text();
            })
            .then(function(html) {
                bodyEl.innerHTML = html;
                bindUserEquipmentList(bodyEl, { userId: id, userName: userName || '' });
            })
            .catch(function(err) {
                var msg = 'Не удалось загрузить список техники.';
                if (err && err.status === 404) {
                    msg = 'Пользователь не найден.';
                } else if (err && err.status === 403) {
                    msg = 'Нет доступа к данным пользователя.';
                }
                bodyEl.innerHTML = '<p class="text-danger mb-0">' + msg + '</p>';
            });
    }

    function open(userId, userName) {
        var id = parseInt(userId, 10);
        if (!id) {
            return;
        }

        var userContext = { userId: id, userName: userName || '' };
        lastUserContext = userContext;

        if (hasDrawer()) {
            hideFallbackModal();
            window.IASDrawer.open({
                title: userName || 'Закреплённая техника',
                subtitle: 'Список техники, закреплённой за пользователем',
                width: 680,
                url: buildUserEquipmentUrl(id),
                footerHtml: buildUserFooterHtml(id, false),
                onLoaded: function(payload) {
                    var drawerBody = payload && payload.body ? payload.body : null;
                    var hasEquipment = !!(drawerBody && drawerBody.querySelector('.uec-equipment-card'));
                    if (typeof window.IASDrawer.setFooter === 'function') {
                        window.IASDrawer.setFooter(buildUserFooterHtml(id, hasEquipment));
                    }
                    bindDrawerFooter(payload && payload.footer ? payload.footer : null, null);
                    bindUserEquipmentList(drawerBody, userContext);
                },
            });
            return;
        }

        openInFallbackModal(id, userName);
    }

    window.openUserEquipmentModal = open;
    window.openUecEquipmentDrawer = openEquipmentInDrawer;

    if (modalEl) {
        modalEl.addEventListener('hidden.bs.modal', function() {
            setLoading();
            setSubtitle('—');
        });
    }
})();
