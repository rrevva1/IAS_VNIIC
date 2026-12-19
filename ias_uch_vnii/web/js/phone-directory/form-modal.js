/**
 * Модальные формы создания/редактирования записей справочника (admin).
 */
(function() {
    'use strict';

    function getModal() {
        return document.getElementById('phoneDirectoryFormModal');
    }

    function getModalBody() {
        return document.getElementById('phoneDirectoryFormModalBody');
    }

    function getContainer() {
        return document.getElementById('agGridPhoneDirectoryContainer');
    }

    function showModal() {
        var modalEl = getModal();
        if (!modalEl || typeof bootstrap === 'undefined') {
            return;
        }
        var modal = bootstrap.Modal.getOrCreateInstance(modalEl);
        modal.show();
    }

    function hideModal() {
        var modalEl = getModal();
        if (!modalEl || typeof bootstrap === 'undefined') {
            return;
        }
        var modal = bootstrap.Modal.getOrCreateInstance(modalEl);
        modal.hide();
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

    function initUserSelects(root) {
        if (window.IasUserSelect && typeof window.IasUserSelect.init === 'function') {
            window.IasUserSelect.init(root, { force: true });
        }
    }

    function clearFormErrors(form) {
        if (!form) {
            return;
        }
        form.querySelectorAll('.is-invalid').forEach(function(el) {
            el.classList.remove('is-invalid');
        });
        form.querySelectorAll('.has-error').forEach(function(el) {
            el.classList.remove('has-error');
        });
        form.querySelectorAll('.pd-field-error').forEach(function(el) {
            el.remove();
        });
    }

    function displayFormErrors(form, errors) {
        if (!form || !errors || typeof errors !== 'object') {
            return;
        }
        clearFormErrors(form);
        Object.keys(errors).forEach(function(field) {
            var messages = errors[field];
            if (!messages || (Array.isArray(messages) && !messages.length)) {
                return;
            }
            var input = form.querySelector('#phonedirectory-' + field)
                || (field === 'internal_phone' ? form.querySelector('#pd-internal-phone') : null)
                || form.querySelector('[name="PhoneDirectory[' + field + ']"]');
            if (!input) {
                return;
            }
            var details = input.closest('details');
            if (details && !details.open) {
                details.open = true;
                initUserSelects(details);
            }
            input.classList.add('is-invalid');
            var group = input.closest('.field-phonedirectory-' + field + ', .mb-3, .form-group, .col-md-6, .col-12') || input.parentElement;
            if (group) {
                group.classList.add('has-error');
            }
            var errEl = document.createElement('div');
            errEl.className = 'invalid-feedback d-block pd-field-error';
            var list = Array.isArray(messages) ? messages : [messages];
            list.forEach(function(msg, idx) {
                if (idx > 0) {
                    errEl.appendChild(document.createElement('br'));
                }
                errEl.appendChild(document.createTextNode(msg == null ? '' : String(msg)));
            });
            var anchor = input.nextElementSibling && input.nextElementSibling.classList.contains('select2')
                ? input.nextElementSibling
                : input;
            anchor.insertAdjacentElement('afterend', errEl);
        });
    }

    function bindDetailsUserSelect(body) {
        var details = body.querySelector('[data-pd-advanced-details]');
        if (!details) {
            return;
        }
        details.addEventListener('toggle', function() {
            if (details.open) {
                initUserSelects(details);
            }
        });
    }

    function loadForm(url, title) {
        var body = getModalBody();
        var label = document.getElementById('phoneDirectoryFormModalLabel');
        if (!body) {
            return;
        }
        if (label && title) {
            label.textContent = title;
        }
        body.innerHTML = '<p class="text-muted mb-0">Загрузка…</p>';
        showModal();

        fetch(url, {
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        })
            .then(function(r) { return r.ok ? r.text() : Promise.reject(new Error('HTTP ' + r.status)); })
            .then(function(html) {
                body.innerHTML = html;
                bindForm(body);
                bindDetailsUserSelect(body);
                if (typeof window.initInternalPhoneSelects === 'function') {
                    window.initInternalPhoneSelects(body);
                }
                initUserSelects(body);
            })
            .catch(function() {
                body.innerHTML = '<p class="text-danger mb-0">Не удалось загрузить форму.</p>';
                notify('Не удалось загрузить форму.', 'danger');
            });
    }

    function bindForm(body) {
        var form = body.querySelector('#phone-directory-form');
        if (!form) {
            return;
        }

        form.addEventListener('submit', function(e) {
            e.preventDefault();
            clearFormErrors(form);
            var submitBtn = form.querySelector('#phone-directory-form-submit');
            if (submitBtn) {
                submitBtn.disabled = true;
            }

            var formData = new FormData(form);
            fetch(form.getAttribute('action'), {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: formData,
            })
                .then(function(r) { return r.json(); })
                .then(function(result) {
                    if (result && result.success) {
                        hideModal();
                        notify(result.message || 'Запись сохранена.', 'success');
                        if (typeof window.refreshPhoneDirectoryGrid === 'function') {
                            window.refreshPhoneDirectoryGrid();
                        }
                        return;
                    }
                    if (result && result.errors) {
                        displayFormErrors(form, result.errors);
                    }
                    notify((result && result.message) || 'Не удалось сохранить запись.', 'danger');
                })
                .catch(function() {
                    notify('Ошибка сохранения записи.', 'danger');
                })
                .finally(function() {
                    if (submitBtn) {
                        submitBtn.disabled = false;
                    }
                });
        });
    }

    var modalEl = getModal();
    if (modalEl) {
        modalEl.addEventListener('hidden.bs.modal', function() {
            var body = getModalBody();
            if (body && window.IasUserSelect && typeof window.IasUserSelect.destroy === 'function') {
                window.IasUserSelect.destroy(body);
            }
        });
    }

    window.openPhoneDirectoryCreateModal = function() {
        var container = getContainer();
        var url = (container && container.dataset.createModalUrl) || '/index.php?r=phone-directory/create-modal';
        loadForm(url, 'Новая запись справочника');
    };

    window.openPhoneDirectoryEditModal = function(id) {
        var container = getContainer();
        var template = (container && container.dataset.updateModalUrlTemplate)
            || '/index.php?r=phone-directory/update-modal&id=__ID__';
        var url = template.replace('__ID__', encodeURIComponent(id));
        loadForm(url, 'Редактирование записи');
    };
})();
