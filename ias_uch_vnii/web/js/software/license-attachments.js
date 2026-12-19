/**
 * Документы лицензии: загрузка и удаление вложений.
 */
(function() {
    'use strict';

    function csrfToken() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.content : '';
    }

    function csrfParam() {
        var meta = document.querySelector('meta[name="csrf-param"]');
        return meta ? meta.getAttribute('content') : '_csrf';
    }

    function apiUrl(action, licenseId) {
        return '/index.php?r=software/' + action + '&id=' + encodeURIComponent(licenseId);
    }

    function escapeHtml(str) {
        var div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    function renderList(listEl, items, licenseId, canEdit) {
        if (!listEl) {
            return;
        }
        if (!items || items.length === 0) {
            listEl.innerHTML = '<li class="text-muted small software-license-attachments__empty">Документы не прикреплены.</li>';
            return;
        }
        var html = '';
        items.forEach(function(item) {
            var id = item.id;
            var name = escapeHtml(item.original_name || '');
            var size = escapeHtml(item.size_label || '');
            var icon = escapeHtml(item.icon || 'fa-file');
            var href = apiUrl('download-license-attachment', licenseId) + '&attachmentId=' + encodeURIComponent(id);
            var target = item.is_preview ? ' target="_blank" rel="noopener"' : '';
            html += '<li class="software-license-attachments__item" data-attachment-id="' + id + '">'
                + '<i class="fas ' + icon + '" aria-hidden="true"></i> '
                + '<a href="' + href + '" class="software-license-attachments__link"' + target + '>' + name + '</a> '
                + '<span class="text-muted small">' + size + '</span>';
            if (canEdit) {
                html += ' <button type="button" class="btn btn-link btn-sm text-danger p-0 software-license-attachments__delete"'
                    + ' data-license-attachment-delete="' + id + '" title="Удалить файл">'
                    + '<i class="fas fa-trash" aria-hidden="true"></i></button>';
            }
            html += '</li>';
        });
        listEl.innerHTML = html;
    }

    function postFormData(url, formData) {
        var token = csrfToken();
        var param = csrfParam();
        if (token && param) {
            formData.append(param, token);
        }
        return fetch(url, {
            method: 'POST',
            body: formData,
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        }).then(function(r) { return r.json(); });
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

    function bindLicenseEquipmentCounter(root) {
        var scope = root || document;
        var picker = scope.querySelector('[data-license-equipment-picker]');
        if (!picker || picker.dataset.licenseCounterBound === '1') {
            return;
        }
        picker.dataset.licenseCounterBound = '1';

        var countEl = picker.querySelector('[data-license-equipment-count]');
        var warnEl = picker.querySelector('[data-license-equipment-warning]');
        var warnTextEl = picker.querySelector('[data-license-equipment-warning-text]');
        var form = picker.closest('form') || scope;
        var seatsInput = form ? form.querySelector('[name="License[seats]"]') : null;

        function updateCounter() {
            var checked = picker.querySelectorAll('input[name="equipment_ids[]"]:checked').length;
            var seatsVal = seatsInput ? parseInt(seatsInput.value, 10) : NaN;
            var hasSeats = isFinite(seatsVal) && seatsVal > 0;
            var isOverLimit = hasSeats && checked > seatsVal;

            if (countEl) {
                countEl.textContent = 'Выбрано: ' + checked;
                countEl.classList.remove('bg-secondary', 'bg-primary', 'bg-warning', 'text-dark');
                if (isOverLimit) {
                    countEl.classList.add('bg-warning', 'text-dark');
                } else if (checked > 0) {
                    countEl.classList.add('bg-primary');
                } else {
                    countEl.classList.add('bg-secondary');
                }
            }

            if (warnEl) {
                warnEl.hidden = !isOverLimit;
                if (isOverLimit && warnTextEl) {
                    warnTextEl.textContent = 'Превышен лимит лицензий (' + checked + ' из ' + seatsVal + ')';
                }
            }
        }

        picker.addEventListener('change', function(e) {
            if (e.target && e.target.matches('input[name="equipment_ids[]"]')) {
                updateCounter();
            }
        });

        if (seatsInput) {
            seatsInput.addEventListener('input', updateCounter);
            seatsInput.addEventListener('change', updateCounter);
        }

        updateCounter();
    }

    window.bindLicenseEquipmentCounter = bindLicenseEquipmentCounter;

    window.bindLicenseAttachments = function(root) {
        root = root || document;
        bindLicenseEquipmentCounter(root);
        var block = root.querySelector('[data-license-attachments-root]');
        if (!block || block.dataset.licenseAttachmentsBound === '1') {
            return;
        }
        block.dataset.licenseAttachmentsBound = '1';

        var licenseId = block.getAttribute('data-license-id');
        var canEdit = block.getAttribute('data-can-edit') === '1';
        var listEl = block.querySelector('[data-license-attachments-list]');
        var inputEl = block.querySelector('[data-license-attachment-input]');
        var uploadBtn = block.querySelector('[data-license-attachment-upload]');

        if (uploadBtn && inputEl && licenseId) {
            uploadBtn.addEventListener('click', function() {
                if (!inputEl.files || inputEl.files.length === 0) {
                    return;
                }
                var formData = new FormData();
                Array.prototype.forEach.call(inputEl.files, function(file) {
                    formData.append('uploadFiles[]', file);
                });
                uploadBtn.disabled = true;
                postFormData(apiUrl('upload-license-attachment', licenseId), formData)
                    .then(function(res) {
                        if (res && res.success) {
                            renderList(listEl, res.attachments || [], licenseId, canEdit);
                            inputEl.value = '';
                            notify(res.message || 'Файлы загружены.', 'success');
                        } else {
                            notify((res && res.message) || 'Не удалось загрузить файлы.', 'danger');
                        }
                    })
                    .catch(function() {
                        notify('Ошибка загрузки файлов.', 'danger');
                    })
                    .finally(function() {
                        uploadBtn.disabled = false;
                    });
            });
        }

        block.addEventListener('click', function(e) {
            var deleteBtn = e.target.closest('[data-license-attachment-delete]');
            if (!deleteBtn || !licenseId) {
                return;
            }
            e.preventDefault();
            var attachmentId = deleteBtn.getAttribute('data-license-attachment-delete');
            if (!attachmentId) {
                return;
            }
            confirmAction({
                title: 'Удаление файла',
                message: 'Удалить прикреплённый документ?',
                confirmText: 'Удалить',
                cancelText: 'Отмена',
                variant: 'danger',
            }).then(function(confirmed) {
                if (!confirmed) {
                    return;
                }
                var formData = new FormData();
                formData.append('attachment_id', attachmentId);
                postFormData(apiUrl('delete-license-attachment', licenseId), formData)
                    .then(function(res) {
                        if (res && res.success) {
                            renderList(listEl, res.attachments || [], licenseId, canEdit);
                            notify(res.message || 'Файл удалён.', 'success');
                        } else {
                            notify((res && res.message) || 'Не удалось удалить файл.', 'danger');
                        }
                    })
                    .catch(function() {
                        notify('Ошибка удаления файла.', 'danger');
                    });
            });
        });
    };
})();
