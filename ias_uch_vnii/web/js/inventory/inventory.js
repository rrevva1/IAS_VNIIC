/**
 * ИАС УТС — Модуль инвентаризации ТС и печати штрихкод-наклеек А4.
 * Поддерживает потоковое сканирование USB HID-сканером, ручную сверку
 * и расчёт листов А4 в конструкторе наклеек.
 */
(function () {
    'use strict';

    function esc(value) {
        if (typeof window.escapeHtml === 'function') {
            return window.escapeHtml(value);
        }
        if (value === null || value === undefined) {
            return '';
        }
        return String(value).replace(/[&<>"']/g, function (ch) {
            return {
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#39;'
            }[ch] || ch;
        });
    }

    function getCsrfToken() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') || '' : '';
    }

    function notify(message, type) {
        if (!message) {
            return;
        }
        var normalizedType = type === 'error' ? 'danger' : (type || 'info');
        if (typeof window.IASNotify === 'function') {
            window.IASNotify(String(message), normalizedType);
            return;
        }
        var fallback = document.getElementById('invInlineFallbackNotice');
        if (!fallback) {
            fallback = document.createElement('div');
            fallback.id = 'invInlineFallbackNotice';
            fallback.className = 'alert alert-' + normalizedType + ' position-fixed bottom-0 end-0 m-3 shadow';
            fallback.style.zIndex = '2000';
            fallback.setAttribute('role', 'status');
            fallback.setAttribute('aria-live', 'polite');
            document.body.appendChild(fallback);
        } else {
            fallback.className = 'alert alert-' + normalizedType + ' position-fixed bottom-0 end-0 m-3 shadow';
        }
        fallback.textContent = String(message);
        fallback.hidden = false;
        window.clearTimeout(fallback._hideTimer);
        fallback._hideTimer = window.setTimeout(function () {
            fallback.hidden = true;
        }, 4500);
    }

    function confirmAction(options) {
        if (typeof window.IASConfirm === 'function') {
            return window.IASConfirm(options);
        }
        return new Promise(function (resolve) {
            var opts = options || {};
            var backdrop = document.createElement('div');
            backdrop.style.cssText = 'position:fixed;inset:0;z-index:2050;background:rgba(16,24,40,0.5);display:flex;align-items:center;justify-content:center;padding:1rem;';

            var card = document.createElement('div');
            card.className = 'card shadow-lg';
            card.style.cssText = 'max-width:440px;width:100%;';
            card.setAttribute('role', 'dialog');
            card.setAttribute('aria-modal', 'true');

            var header = document.createElement('div');
            header.className = 'card-header fw-semibold';
            header.textContent = String(opts.title || 'Подтверждение действия');

            var body = document.createElement('div');
            body.className = 'card-body';
            var p = document.createElement('p');
            p.className = 'mb-0';
            p.textContent = String(opts.message || 'Вы уверены, что хотите продолжить?');
            body.appendChild(p);

            var footer = document.createElement('div');
            footer.className = 'card-footer d-flex justify-content-end gap-2';

            var btnCancel = document.createElement('button');
            btnCancel.type = 'button';
            btnCancel.className = 'btn btn-outline-secondary';
            btnCancel.textContent = String(opts.cancelText || 'Отмена');

            var btnOk = document.createElement('button');
            btnOk.type = 'button';
            btnOk.className = opts.variant === 'danger' ? 'btn btn-danger' : 'btn btn-primary';
            btnOk.textContent = String(opts.confirmText || 'Подтвердить');

            footer.appendChild(btnCancel);
            footer.appendChild(btnOk);
            card.appendChild(header);
            card.appendChild(body);
            card.appendChild(footer);
            backdrop.appendChild(card);
            document.body.appendChild(backdrop);

            function done(val) {
                if (backdrop.parentNode) {
                    backdrop.parentNode.removeChild(backdrop);
                }
                resolve(!!val);
            }

            btnCancel.addEventListener('click', function () { done(false); });
            btnOk.addEventListener('click', function () { done(true); });
            backdrop.addEventListener('click', function (ev) {
                if (ev.target === backdrop) {
                    done(false);
                }
            });
            btnCancel.focus();
        });
    }

    /* ======================================================================
       Офлайн звуковой отклик через Web Audio API (для USB HID-сканера)
       ====================================================================== */
    var audioCtx = null;

    function playBeep(level) {
        var toggle = document.getElementById('invScanSoundToggle');
        if (toggle && !toggle.checked) {
            return;
        }
        try {
            var Ctx = window.AudioContext || window.webkitAudioContext;
            if (!Ctx) {
                return;
            }
            if (!audioCtx) {
                audioCtx = new Ctx();
            }
            if (audioCtx.state === 'suspended') {
                audioCtx.resume();
            }

            var now = audioCtx.currentTime;
            var playTone = function (freq, startOffset, duration, gainVal, type) {
                var osc = audioCtx.createOscillator();
                var gain = audioCtx.createGain();
                osc.type = type || 'sine';
                osc.frequency.setValueAtTime(freq, now + startOffset);
                gain.gain.setValueAtTime(gainVal, now + startOffset);
                gain.gain.exponentialRampToValueAtTime(0.001, now + startOffset + duration);
                osc.connect(gain);
                gain.connect(audioCtx.destination);
                osc.start(now + startOffset);
                osc.stop(now + startOffset + duration);
            };

            if (level === 'ok') {
                playTone(920, 0, 0.09, 0.12, 'sine');
            } else if (level === 'warn') {
                playTone(620, 0, 0.09, 0.12, 'triangle');
                playTone(480, 0.11, 0.11, 0.12, 'triangle');
            } else {
                playTone(250, 0, 0.22, 0.16, 'sawtooth');
            }
        } catch (e) {
            // Браузер может блокировать автозапуск звука до первого взаимодействия
        }
    }

    function statusToLevel(status) {
        if (status === 'matched') {
            return 'ok';
        }
        if (status === 'moved_location' || status === 'moved_user' || status === 'faulty') {
            return 'warn';
        }
        if (status === 'shortage' || status === 'surplus') {
            return 'danger';
        }
        return 'neutral';
    }

    function statusToBadgeClass(status) {
        var level = statusToLevel(status);
        if (level === 'ok') return 'ias-badge ias-badge--ok';
        if (level === 'warn') return 'ias-badge ias-badge--warn';
        if (level === 'danger') return 'ias-badge ias-badge--danger';
        return 'ias-badge ias-badge--neutral';
    }

    function formatDisplayTime(raw) {
        if (!raw) {
            var now = new Date();
            return now.toLocaleTimeString('ru-RU', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
        }
        var d = new Date(raw);
        if (!isNaN(d.getTime())) {
            return d.toLocaleString('ru-RU', {
                day: '2-digit',
                month: '2-digit',
                year: 'numeric',
                hour: '2-digit',
                minute: '2-digit'
            });
        }
        return String(raw);
    }

    /* ======================================================================
       1. Страница списка кампаний (views/inventory/index.php)
       ====================================================================== */
    function initIndexPage() {
        var scopeSelect = document.getElementById('invCreateScopeType');
        var locWrap = document.getElementById('invCreateLocationWrap');
        var locSelect = document.getElementById('invCreateScopeLocation');
        var createForm = document.getElementById('inventoryCreateForm');
        var createModal = document.getElementById('inventoryCreateModal');

        function syncScopeVisibility() {
            if (!scopeSelect || !locWrap || !locSelect) {
                return;
            }
            var isLocation = scopeSelect.value === 'location';
            locWrap.hidden = !isLocation;
            locSelect.disabled = !isLocation;
            locSelect.required = isLocation;
            if (!isLocation) {
                locSelect.value = '';
            }
        }

        if (scopeSelect) {
            scopeSelect.addEventListener('change', syncScopeVisibility);
            syncScopeVisibility();
        }

        if (createModal) {
            createModal.addEventListener('shown.bs.modal', function () {
                var titleInput = document.getElementById('invCreateTitle');
                if (titleInput) {
                    titleInput.focus();
                }
            });
        }

        if (createForm) {
            createForm.addEventListener('submit', function (event) {
                var titleInput = document.getElementById('invCreateTitle');
                if (titleInput && !titleInput.value.trim()) {
                    event.preventDefault();
                    notify('Укажите наименование кампании инвентаризации.', 'warning');
                    titleInput.focus();
                    return;
                }
                if (scopeSelect && scopeSelect.value === 'location' && locSelect && !locSelect.value) {
                    event.preventDefault();
                    notify('Выберите помещение для локальной инвентаризации.', 'warning');
                    locSelect.focus();
                }
            });
        }
    }

    /* ======================================================================
       2. Страница кампании и USB HID-сканирования (views/inventory/view.php)
       ====================================================================== */
    function initViewPage(root) {
        var campaignId = root.getAttribute('data-campaign-id') || '';
        var isActive = root.getAttribute('data-campaign-active') === '1';
        var scanUrl = root.getAttribute('data-scan-url') || '';
        var updateItemUrl = root.getAttribute('data-update-item-url') || '';

        var statusLabels = {};
        try {
            statusLabels = JSON.parse(root.getAttribute('data-status-labels') || '{}') || {};
        } catch (e) {
            statusLabels = {};
        }

        var scanForm = document.getElementById('invScanForm');
        var scanInput = document.getElementById('invScanInput');
        var scanLocation = document.getElementById('invScanLocation');
        var scanNote = document.getElementById('invScanNote');
        var scanSubmitBtn = document.getElementById('invScanSubmitBtn');
        var feedbackBox = document.getElementById('invScanFeedback');
        var feedbackIcon = document.getElementById('invScanFeedbackIcon');
        var feedbackTitle = document.getElementById('invScanFeedbackTitle');
        var feedbackMeta = document.getElementById('invScanFeedbackMeta');
        var sessionCounterEl = document.querySelector('#invScanSessionCounter strong');
        var tbody = document.getElementById('invItemsTbody');
        var closeForm = document.getElementById('invCloseCampaignForm');
        var closeBtn = document.getElementById('invCloseCampaignBtn');

        var sessionScanCount = 0;
        var isScanning = false;
        var lastKeyTime = 0;
        var fastKeyCount = 0;

        // Восстановление выбранного кабинета сканирования в рамках сессии
        var storageLocKey = 'ias_inv_scan_loc_' + campaignId;
        if (scanLocation) {
            try {
                var savedLoc = window.sessionStorage ? window.sessionStorage.getItem(storageLocKey) : null;
                if (savedLoc !== null && scanLocation.value === '' && scanLocation.querySelector('option[value="' + savedLoc + '"]')) {
                    scanLocation.value = savedLoc;
                }
            } catch (e) {
                // Игнорируем ограничения sessionStorage
            }
            scanLocation.addEventListener('change', function () {
                try {
                    if (window.sessionStorage) {
                        window.sessionStorage.setItem(storageLocKey, scanLocation.value);
                    }
                } catch (e) {
                    // noop
                }
                if (scanInput) {
                    scanInput.focus();
                }
            });
        }

        function focusScanInput() {
            if (!scanInput || !isActive) {
                return;
            }
            window.requestAnimationFrame(function () {
                scanInput.focus();
                if (typeof scanInput.select === 'function' && scanInput.value) {
                    scanInput.select();
                }
            });
        }

        if (scanInput && isActive) {
            focusScanInput();

            scanInput.addEventListener('keydown', function (event) {
                var now = Date.now();
                if (event.key && event.key.length === 1) {
                    if (lastKeyTime > 0 && (now - lastKeyTime) < 45) {
                        fastKeyCount++;
                    } else {
                        fastKeyCount = 0;
                    }
                    lastKeyTime = now;
                }
            });
        }

        function updateStatsUI(stats) {
            if (!stats || typeof stats !== 'object') {
                return;
            }
            var total = Number(stats.total || 0);
            var checked = Number(stats.checked || 0);
            var percent = total > 0 ? Math.min(100, Math.round((checked / total) * 100)) : 0;

            var values = {
                total: total,
                pending: Number(stats.pending || 0),
                matched: Number(stats.matched || 0),
                moved_location: Number(stats.moved_location || 0),
                shortage: Number(stats.shortage || 0),
                surplus: Number(stats.surplus || 0),
                faulty: Number(stats.faulty || 0),
                checked: checked,
                percent: percent
            };

            Object.keys(values).forEach(function (key) {
                var nodes = root.querySelectorAll('[data-inv-stat="' + key + '"]');
                for (var i = 0; i < nodes.length; i++) {
                    nodes[i].textContent = String(values[key]);
                }
            });

            var progressBar = document.getElementById('invProgressBar');
            var progressFill = document.getElementById('invProgressFill');
            if (progressBar) {
                progressBar.setAttribute('aria-valuenow', String(percent));
            }
            if (progressFill) {
                progressFill.style.width = percent + '%';
            }
            if (closeBtn) {
                closeBtn.setAttribute('data-pending-count', String(values.pending));
            }
        }

        function showScanFeedback(level, title, meta) {
            if (!feedbackBox || !feedbackTitle || !feedbackMeta || !feedbackIcon) {
                return;
            }
            feedbackBox.hidden = false;
            feedbackBox.className = 'inv-scan-feedback inv-scan-feedback--' + level;
            void feedbackBox.offsetWidth;
            feedbackBox.classList.add('inv-scan-feedback--pulse');

            var iconClass = level === 'ok'
                ? 'fas fa-circle-check'
                : (level === 'warn' ? 'fas fa-triangle-exclamation' : 'fas fa-circle-xmark');
            feedbackIcon.innerHTML = '<i class="' + iconClass + '"></i>';
            feedbackTitle.textContent = String(title || '');
            feedbackMeta.textContent = String(meta || '');
        }

        function buildLocationCellHtml(item) {
            var expected = item.expected_location_name || '—';
            var actual = item.actual_location_name || '';
            var hasMismatch = item.expected_location_id && item.actual_location_id
                && String(item.expected_location_id) !== String(item.actual_location_id);

            var html = '<div>' + esc(expected) + '</div>';
            if (actual) {
                html += '<div class="' + (hasMismatch ? 'inv-loc-diff' : 'text-muted') + '">'
                    + '<i class="fas fa-arrow-right" aria-hidden="true"></i> '
                    + '<span>' + esc(actual) + '</span></div>';
            }
            return html;
        }

        function buildScanCellHtml(item) {
            var parts = [];
            if (item.scanned_at) {
                parts.push('<div class="tabular-nums">' + esc(formatDisplayTime(item.scanned_at)) + '</div>');
            }
            if (item.scanned_by_name) {
                parts.push('<div class="text-muted">' + esc(item.scanned_by_name) + '</div>');
            }
            if (item.note) {
                parts.push('<div class="text-muted mt-1"><i class="fas fa-comment-dots me-1" aria-hidden="true"></i>' + esc(item.note) + '</div>');
            }
            return parts.length ? parts.join('') : '<span class="text-muted">—</span>';
        }

        function upsertTableRow(item, fallbackStatus) {
            if (!tbody || !item || !item.id) {
                return;
            }
            var itemId = String(item.id);
            var status = String(item.reconciliation_status || fallbackStatus || 'pending');
            var label = item.status_label || statusLabels[status] || status;
            var displayCode = item.asset_code || item.scanned_code || '—';
            var eqName = item.equipment_name || 'Неучтённое ТС (излишек)';

            var emptyRow = document.getElementById('invEmptyRow');
            if (emptyRow && emptyRow.parentNode) {
                emptyRow.parentNode.removeChild(emptyRow);
            }

            var row = tbody.querySelector('tr[data-item-id="' + itemId + '"]');
            if (!row) {
                row = document.createElement('tr');
                row.setAttribute('data-item-id', itemId);
                row.setAttribute('data-equipment-id', item.equipment_id ? String(item.equipment_id) : '');
                row.setAttribute('data-status', status);

                var invDisplay = item.inventory_number ? esc(item.inventory_number) : '<span class="text-muted">—</span>';
                var snDisplay = item.serial_number ? '<div class="text-muted">S/N: ' + esc(item.serial_number) + '</div>' : '';

                var statusOptionsHtml = '';
                var manualOrder = ['matched', 'moved_location', 'faulty', 'shortage', 'pending'];
                if (manualOrder.indexOf(status) === -1) {
                    statusOptionsHtml += '<option value="' + esc(status) + '" selected>' + esc(label) + '</option>';
                }
                manualOrder.forEach(function (key) {
                    var optLabel = statusLabels[key] || key;
                    statusOptionsHtml += '<option value="' + esc(key) + '"' + (status === key ? ' selected' : '') + '>' + esc(optLabel) + '</option>';
                });

                row.innerHTML = ''
                    + '<td><span class="inv-code js-item-code">' + esc(displayCode) + '</span></td>'
                    + '<td class="tabular-nums small"><div>' + invDisplay + '</div>' + snDisplay + '</td>'
                    + '<td><div class="fw-medium">' + esc(eqName) + '</div></td>'
                    + '<td class="small js-item-location">' + buildLocationCellHtml(item) + '</td>'
                    + '<td class="small">' + esc(item.expected_user_name || '—') + '</td>'
                    + '<td class="js-item-status-cell"><span class="' + statusToBadgeClass(status) + '">' + esc(label) + '</span></td>'
                    + '<td class="small js-item-scan-cell">' + buildScanCellHtml(item) + '</td>'
                    + (isActive
                        ? '<td class="text-end text-nowrap"><div class="d-inline-flex align-items-center gap-1">'
                            + '<select class="form-select form-select-sm inv-status-select js-inv-item-status" data-item-id="' + esc(itemId) + '" data-prev-status="' + esc(status) + '" aria-label="Изменить статус позиции ' + esc(displayCode) + '">'
                            + statusOptionsHtml
                            + '</select>'
                            + '<button type="button" class="btn btn-sm btn-outline-secondary js-inv-item-edit-btn" title="Указать кабинет или примечание"'
                            + ' data-item-id="' + esc(itemId) + '"'
                            + ' data-item-code="' + esc(displayCode) + '"'
                            + ' data-item-name="' + esc(eqName) + '"'
                            + ' data-item-status="' + esc(status) + '"'
                            + ' data-item-actual-location="' + esc(item.actual_location_id || '') + '"'
                            + ' data-item-note="' + esc(item.note || '') + '">'
                            + '<i class="fas fa-pen" aria-hidden="true"></i></button>'
                            + '</div></td>'
                        : '');

                tbody.insertBefore(row, tbody.firstChild);
            } else {
                row.setAttribute('data-status', status);

                var statusCell = row.querySelector('.js-item-status-cell');
                if (statusCell) {
                    statusCell.innerHTML = '<span class="' + statusToBadgeClass(status) + '">' + esc(label) + '</span>';
                }

                var locCell = row.querySelector('.js-item-location');
                if (locCell && (item.expected_location_name || item.actual_location_name)) {
                    locCell.innerHTML = buildLocationCellHtml(item);
                }

                var scanCell = row.querySelector('.js-item-scan-cell');
                if (scanCell) {
                    scanCell.innerHTML = buildScanCellHtml(item);
                }

                var selectEl = row.querySelector('.js-inv-item-status');
                if (selectEl) {
                    if (!selectEl.querySelector('option[value="' + status + '"]')) {
                        var extraOpt = document.createElement('option');
                        extraOpt.value = status;
                        extraOpt.textContent = label;
                        selectEl.insertBefore(extraOpt, selectEl.firstChild);
                    }
                    selectEl.value = status;
                    selectEl.setAttribute('data-prev-status', status);
                }

                var editBtn = row.querySelector('.js-inv-item-edit-btn');
                if (editBtn) {
                    editBtn.setAttribute('data-item-status', status);
                    if (item.actual_location_id !== undefined && item.actual_location_id !== null) {
                        editBtn.setAttribute('data-item-actual-location', String(item.actual_location_id));
                    }
                    if (item.note !== undefined && item.note !== null) {
                        editBtn.setAttribute('data-item-note', String(item.note));
                    }
                }
            }

            row.classList.remove('inv-row--highlight');
            void row.offsetWidth;
            row.classList.add('inv-row--highlight');
            window.setTimeout(function () {
                row.classList.remove('inv-row--highlight');
            }, 1500);
        }

        function postJson(url, bodyObj) {
            return fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-Token': getCsrfToken()
                },
                body: JSON.stringify(bodyObj)
            }).then(function (response) {
                return response.json().catch(function () {
                    return { success: false, message: 'Ошибка ответа сервера (HTTP ' + response.status + ').' };
                }).then(function (data) {
                    if (!response.ok && data && data.success !== false) {
                        data.success = false;
                        data.message = data.message || ('Ошибка HTTP ' + response.status);
                    }
                    return data;
                });
            });
        }

        if (scanForm && scanInput && isActive) {
            scanForm.addEventListener('submit', function (event) {
                event.preventDefault();
                if (isScanning) {
                    return;
                }

                var rawCode = scanInput.value.trim();
                if (!rawCode) {
                    showScanFeedback('danger', 'Пустой код', 'Отсканируйте штрихкод или введите инвентарный номер.');
                    playBeep('danger');
                    focusScanInput();
                    return;
                }

                var detectedMethod = fastKeyCount >= 3 ? 'hid' : 'manual';
                var actualLoc = scanLocation && scanLocation.value ? parseInt(scanLocation.value, 10) : null;
                var noteVal = scanNote ? scanNote.value.trim() : '';

                isScanning = true;
                if (scanSubmitBtn) {
                    scanSubmitBtn.disabled = true;
                }

                postJson(scanUrl, {
                    code: rawCode,
                    actual_location_id: actualLoc,
                    scan_method: detectedMethod,
                    note: noteVal || null
                }).then(function (data) {
                    if (data && data.stats) {
                        updateStatsUI(data.stats);
                    }

                    if (!data || !data.success) {
                        var errMsg = (data && data.message) ? data.message : 'Не удалось обработать сканирование.';
                        showScanFeedback('danger', 'Ошибка сканирования (' + rawCode + ')', errMsg);
                        playBeep('danger');
                        notify(errMsg, 'danger');
                        return;
                    }

                    sessionScanCount++;
                    if (sessionCounterEl) {
                        sessionCounterEl.textContent = String(sessionScanCount);
                    }

                    var item = data.item || null;
                    var resultStatus = String(data.status || (item && item.reconciliation_status) || 'matched');
                    var level = statusToLevel(resultStatus);
                    if (level === 'neutral') {
                        level = 'ok';
                    }
                    var statusText = (item && item.status_label) || statusLabels[resultStatus] || resultStatus;

                    var metaParts = ['Код: ' + ((item && (item.asset_code || item.scanned_code)) || rawCode)];
                    if (item && item.equipment_name) {
                        metaParts.push(item.equipment_name);
                    }
                    if (item && item.inventory_number) {
                        metaParts.push('Инв. № ' + item.inventory_number);
                    }
                    if (item && item.actual_location_name) {
                        metaParts.push('Факт: ' + item.actual_location_name);
                    }
                    metaParts.push(formatDisplayTime(item && item.scanned_at));

                    showScanFeedback(
                        level,
                        data.message || ('Статус: ' + statusText),
                        metaParts.join(' • ')
                    );
                    playBeep(level);

                    if (item) {
                        upsertTableRow(item, resultStatus);
                    }
                }).catch(function () {
                    var msg = 'Сетевая ошибка при отправке скана. Проверьте подключение.';
                    showScanFeedback('danger', 'Ошибка сети', msg);
                    playBeep('danger');
                    notify(msg, 'danger');
                }).finally(function () {
                    isScanning = false;
                    fastKeyCount = 0;
                    lastKeyTime = 0;
                    if (scanSubmitBtn) {
                        scanSubmitBtn.disabled = false;
                    }
                    scanInput.value = '';
                    if (scanNote) {
                        scanNote.value = '';
                    }
                    focusScanInput();
                });
            });
        }

        // Быстрая смена статуса позиции в таблице
        if (tbody && isActive) {
            tbody.addEventListener('change', function (event) {
                var select = event.target.closest('.js-inv-item-status');
                if (!select) {
                    return;
                }
                var itemId = parseInt(select.getAttribute('data-item-id') || '0', 10);
                var prevStatus = select.getAttribute('data-prev-status') || 'pending';
                var nextStatus = select.value;
                if (!itemId || !nextStatus) {
                    return;
                }

                select.disabled = true;
                var actualLoc = scanLocation && scanLocation.value ? parseInt(scanLocation.value, 10) : null;

                postJson(updateItemUrl, {
                    item_id: itemId,
                    status: nextStatus,
                    actual_location_id: actualLoc
                }).then(function (data) {
                    if (!data || !data.success) {
                        select.value = prevStatus;
                        notify((data && data.message) || 'Не удалось изменить статус позиции.', 'danger');
                        return;
                    }
                    if (data.stats) {
                        updateStatsUI(data.stats);
                    }
                    if (data.item) {
                        upsertTableRow(data.item, nextStatus);
                    } else {
                        select.setAttribute('data-prev-status', nextStatus);
                        var row = select.closest('tr');
                        if (row) {
                            row.setAttribute('data-status', nextStatus);
                            var cell = row.querySelector('.js-item-status-cell');
                            if (cell) {
                                cell.innerHTML = '<span class="' + statusToBadgeClass(nextStatus) + '">'
                                    + esc(statusLabels[nextStatus] || nextStatus) + '</span>';
                            }
                        }
                    }
                    notify(data.message || 'Статус позиции обновлён.', 'success');
                }).catch(function () {
                    select.value = prevStatus;
                    notify('Ошибка сети при обновлении статуса.', 'danger');
                }).finally(function () {
                    select.disabled = false;
                });
            });

            // Модалка уточнения кабинета и примечания по позиции
            var editModalEl = document.getElementById('invItemEditModal');
            var editForm = document.getElementById('invItemEditForm');
            var editIdInput = document.getElementById('invEditItemId');
            var editSummaryEl = document.getElementById('invEditItemSummary');
            var editStatusEl = document.getElementById('invEditItemStatus');
            var editLocEl = document.getElementById('invEditItemLocation');
            var editNoteEl = document.getElementById('invEditItemNote');
            var editSaveBtn = document.getElementById('invEditItemSaveBtn');
            var editModalInstance = null;

            tbody.addEventListener('click', function (event) {
                var btn = event.target.closest('.js-inv-item-edit-btn');
                if (!btn || !editModalEl) {
                    return;
                }
                if (editIdInput) editIdInput.value = btn.getAttribute('data-item-id') || '';
                if (editSummaryEl) {
                    editSummaryEl.textContent = (btn.getAttribute('data-item-code') || '') + ' — ' + (btn.getAttribute('data-item-name') || '');
                }
                if (editStatusEl) editStatusEl.value = btn.getAttribute('data-item-status') || 'pending';
                if (editLocEl) editLocEl.value = btn.getAttribute('data-item-actual-location') || '';
                if (editNoteEl) editNoteEl.value = btn.getAttribute('data-item-note') || '';

                if (window.bootstrap && window.bootstrap.Modal) {
                    editModalInstance = window.bootstrap.Modal.getOrCreateInstance(editModalEl);
                    editModalInstance.show();
                }
            });

            if (editForm) {
                editForm.addEventListener('submit', function (event) {
                    event.preventDefault();
                    var itemId = parseInt((editIdInput && editIdInput.value) || '0', 10);
                    var nextStatus = editStatusEl ? editStatusEl.value : '';
                    var actualLoc = editLocEl && editLocEl.value ? parseInt(editLocEl.value, 10) : null;
                    var noteText = editNoteEl ? editNoteEl.value.trim() : '';

                    if (!itemId || !nextStatus) {
                        return;
                    }
                    if (editSaveBtn) {
                        editSaveBtn.disabled = true;
                    }

                    postJson(updateItemUrl, {
                        item_id: itemId,
                        status: nextStatus,
                        actual_location_id: actualLoc,
                        note: noteText
                    }).then(function (data) {
                        if (!data || !data.success) {
                            notify((data && data.message) || 'Не удалось сохранить изменения.', 'danger');
                            return;
                        }
                        if (data.stats) {
                            updateStatsUI(data.stats);
                        }
                        if (data.item) {
                            upsertTableRow(data.item, nextStatus);
                        }
                        if (editModalInstance) {
                            editModalInstance.hide();
                        }
                        notify(data.message || 'Позиция обновлена.', 'success');
                        focusScanInput();
                    }).catch(function () {
                        notify('Сетевая ошибка при сохранении позиции.', 'danger');
                    }).finally(function () {
                        if (editSaveBtn) {
                            editSaveBtn.disabled = false;
                        }
                    });
                });
            }
        }

        // Подтверждение закрытия кампании через window.IASConfirm (без native confirm)
        if (closeForm && closeBtn) {
            closeForm.addEventListener('submit', function (event) {
                if (closeForm.getAttribute('data-confirmed') === '1') {
                    return;
                }
                event.preventDefault();

                var title = closeBtn.getAttribute('data-campaign-title') || '';
                var pendingCount = parseInt(closeBtn.getAttribute('data-pending-count') || '0', 10);

                var details = [
                    'Кампания: ' + title,
                    'Непроверенных позиций («Ожидает»): ' + pendingCount
                ];
                if (pendingCount > 0) {
                    details.push('Все непроверенные позиции будут автоматически переведены в статус «Недостача».');
                }
                details.push('После закрытия сканирование и редактирование позиций станут недоступны.');

                confirmAction({
                    title: 'Закрыть кампанию инвентаризации?',
                    message: 'Завершить проверку и зафиксировать итоговые расхождения?',
                    details: details,
                    confirmText: 'Закрыть кампанию',
                    cancelText: 'Отмена',
                    variant: 'danger'
                }).then(function (ok) {
                    if (ok) {
                        closeForm.setAttribute('data-confirmed', '1');
                        closeForm.submit();
                    }
                });
            });
        }
    }

    /* ======================================================================
       3. Страница конструктора печати наклеек А4 (views/inventory/labels.php)
       ====================================================================== */
    function initLabelsPage(root) {
        var maxLimit = parseInt(root.getAttribute('data-max-limit') || '500', 10) || 500;
        var totalMatched = parseInt(root.getAttribute('data-total-matched') || '0', 10) || 0;

        var form = document.getElementById('invLabelsPrintForm');
        var formatInput = document.getElementById('invLabelsFormatInput');
        var printAllInput = document.getElementById('invLabelsPrintAllInput');
        var layoutSelect = document.getElementById('invLabelsLayout');
        var selectAllCheckbox = document.getElementById('invLabelsSelectAll');
        var selectedCountEl = document.getElementById('invLabelsSelectedCount');
        var sheetsCountEl = document.getElementById('invLabelsSheetsCount');
        var perSheetHintEl = document.getElementById('invLabelsPerSheetHint');
        var btnHtml = document.getElementById('invLabelsPrintHtmlBtn');
        var btnPdf = document.getElementById('invLabelsPrintPdfBtn');
        var btnPrintAllHtml = document.getElementById('invLabelsPrintAllHtmlBtn');
        var table = document.getElementById('invLabelsTable');

        function getCheckboxes() {
            return table ? Array.prototype.slice.call(table.querySelectorAll('.js-inv-label-check')) : [];
        }

        function getPerSheet() {
            if (!layoutSelect) {
                return 24;
            }
            var opt = layoutSelect.options[layoutSelect.selectedIndex];
            var val = opt ? parseInt(opt.getAttribute('data-per-sheet') || '24', 10) : 24;
            return val > 0 ? val : 24;
        }

        function updateSelectionSummary() {
            var checks = getCheckboxes();
            var checkedCount = 0;

            for (var i = 0; i < checks.length; i++) {
                var cb = checks[i];
                var row = cb.closest('tr');
                if (cb.checked) {
                    checkedCount++;
                    if (row) row.classList.add('inv-labels-row-selected');
                } else if (row) {
                    row.classList.remove('inv-labels-row-selected');
                }
            }

            var perSheet = getPerSheet();
            var sheets = checkedCount > 0 ? Math.ceil(checkedCount / perSheet) : 0;

            if (selectedCountEl) selectedCountEl.textContent = String(checkedCount);
            if (sheetsCountEl) sheetsCountEl.textContent = String(sheets);
            if (perSheetHintEl) perSheetHintEl.textContent = String(perSheet);

            if (selectAllCheckbox) {
                selectAllCheckbox.checked = checks.length > 0 && checkedCount === checks.length;
                selectAllCheckbox.indeterminate = checkedCount > 0 && checkedCount < checks.length;
            }

            if (btnHtml) btnHtml.disabled = checkedCount === 0;
            if (btnPdf) btnPdf.disabled = checkedCount === 0;
        }

        if (selectAllCheckbox) {
            selectAllCheckbox.addEventListener('change', function () {
                var checks = getCheckboxes();
                var targetState = selectAllCheckbox.checked;
                var selectedNow = 0;

                for (var i = 0; i < checks.length; i++) {
                    if (targetState) {
                        if (selectedNow < maxLimit) {
                            checks[i].checked = true;
                            selectedNow++;
                        } else {
                            checks[i].checked = false;
                        }
                    } else {
                        checks[i].checked = false;
                    }
                }

                if (targetState && checks.length > maxLimit) {
                    notify('Выбраны первые ' + maxLimit + ' ТС (лимит одной печати).', 'warning');
                }
                updateSelectionSummary();
            });
        }

        if (table) {
            table.addEventListener('change', function (event) {
                var cb = event.target.closest('.js-inv-label-check');
                if (!cb) {
                    return;
                }
                if (cb.checked) {
                    var count = getCheckboxes().filter(function (item) { return item.checked; }).length;
                    if (count > maxLimit) {
                        cb.checked = false;
                        notify('За один раз можно распечатать не более ' + maxLimit + ' наклеек.', 'warning');
                    }
                }
                updateSelectionSummary();
            });
        }

        if (layoutSelect) {
            layoutSelect.addEventListener('change', updateSelectionSummary);
        }

        function submitPrint(format, printAll) {
            if (!form || !formatInput || !printAllInput) {
                return;
            }
            if (!printAll) {
                var selected = getCheckboxes().filter(function (item) { return item.checked; }).length;
                if (selected === 0) {
                    notify('Выберите хотя бы одно ТС для формирования наклеек.', 'warning');
                    return;
                }
            }

            formatInput.value = format === 'pdf' ? 'pdf' : 'html';
            printAllInput.value = printAll ? '1' : '0';
            form.target = format === 'html' ? '_blank' : '_self';
            form.submit();

            // Сбрасываем print_all после отправки
            window.setTimeout(function () {
                printAllInput.value = '0';
            }, 250);
        }

        if (btnHtml) {
            btnHtml.addEventListener('click', function () {
                submitPrint('html', false);
            });
        }

        if (btnPdf) {
            btnPdf.addEventListener('click', function () {
                submitPrint('pdf', false);
            });
        }

        if (btnPrintAllHtml) {
            btnPrintAllHtml.addEventListener('click', function () {
                var countToPrint = Math.min(totalMatched, maxLimit);
                if (countToPrint <= 0) {
                    notify('Нет технических средств для печати.', 'warning');
                    return;
                }
                var perSheet = getPerSheet();
                var sheets = Math.ceil(countToPrint / perSheet);
                confirmAction({
                    title: 'Сформировать наклейки для всех отфильтрованных ТС?',
                    message: 'Будут подготовлены наклейки А4 по текущим фильтрам.',
                    details: [
                        'Количество наклеек: ' + countToPrint + ' шт.' + (totalMatched > maxLimit ? ' (применён лимит ' + maxLimit + ' шт.)' : ''),
                        'Расчётное количество листов А4: ' + sheets
                    ],
                    confirmText: 'Открыть А4 для печати',
                    cancelText: 'Отмена',
                    variant: 'primary'
                }).then(function (ok) {
                    if (ok) {
                        submitPrint('html', true);
                    }
                });
            });
        }

        updateSelectionSummary();
    }

    document.addEventListener('DOMContentLoaded', function () {
        var indexRoot = document.querySelector('[data-inventory-page="index"]');
        if (indexRoot) {
            initIndexPage(indexRoot);
        }

        var viewRoot = document.querySelector('[data-inventory-page="view"]');
        if (viewRoot) {
            initViewPage(viewRoot);
        }

        var labelsRoot = document.querySelector('[data-inventory-page="labels"]');
        if (labelsRoot) {
            initLabelsPage(labelsRoot);
        }
    });
})();
