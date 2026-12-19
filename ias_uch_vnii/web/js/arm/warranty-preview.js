/**
 * Подсказки по гарантии: title/placeholder + видимый компактный бейдж (.ias-warranty-badge).
 */
(function () {
    'use strict';

    var YEARS_DEFAULT_PLACEHOLDER = 'Например: 3';
    var DATE_WARRANTY_PLACEHOLDER = 'Для расчёта гарантии';

    function resolveBaseDate(purchaseEl) {
        return purchaseEl && purchaseEl.value ? purchaseEl.value.trim() : '';
    }

    function parseYears(value) {
        if (value === null || value === undefined) {
            return NaN;
        }
        var normalized = String(value).replace(',', '.').trim();
        if (normalized === '') {
            return NaN;
        }
        var years = parseFloat(normalized, 10);
        return Number.isFinite(years) && years > 0 ? years : NaN;
    }

    function calculateWarrantyInfo(baseDate, years) {
        if (!baseDate || !Number.isFinite(years) || years <= 0) {
            return null;
        }
        var parts = baseDate.split('-');
        if (parts.length !== 3) {
            return null;
        }
        var year = parseInt(parts[0], 10);
        var month = parseInt(parts[1], 10) - 1;
        var day = parseInt(parts[2], 10);
        if (!Number.isFinite(year) || !Number.isFinite(month) || !Number.isFinite(day)) {
            return null;
        }
        var dt = new Date(year, month, day);
        if (Number.isNaN(dt.getTime())) {
            return null;
        }
        var monthsToAdd = Math.round(years * 12);
        dt.setMonth(dt.getMonth() + monthsToAdd);
        var y = dt.getFullYear();
        var m = String(dt.getMonth() + 1).padStart(2, '0');
        var d = String(dt.getDate()).padStart(2, '0');
        var today = new Date();
        today.setHours(0, 0, 0, 0);
        var endOfDay = new Date(dt.getFullYear(), dt.getMonth(), dt.getDate());
        return {
            formatted: d + '.' + m + '.' + y,
            expired: endOfDay.getTime() < today.getTime(),
        };
    }

    function setDatePlaceholder(el, text) {
        if (!el) {
            return;
        }
        if (text) {
            el.setAttribute('placeholder', text);
        } else {
            el.removeAttribute('placeholder');
        }
    }

    function ensureBadge(yearsEl) {
        if (!yearsEl) {
            return null;
        }
        var container = yearsEl.closest('.arm-form-create__field, .mb-3, .form-group') || yearsEl.parentNode;
        if (!container) {
            return null;
        }
        var badge = container.querySelector('.ias-warranty-badge');
        if (!badge) {
            badge = document.createElement('div');
            badge.className = 'ias-warranty-badge badge rounded-pill mt-1 d-inline-flex align-items-center gap-1 fw-medium';
            badge.setAttribute('role', 'status');
            badge.setAttribute('aria-live', 'polite');
            badge.hidden = true;
            container.appendChild(badge);
        }
        return badge;
    }

    function renderBadge(badge, state, text) {
        if (!badge) {
            return;
        }
        if (!text) {
            badge.hidden = true;
            badge.textContent = '';
            return;
        }
        var toneClass = 'text-bg-light border text-secondary';
        var iconClass = 'fas fa-shield-halved';
        if (state === 'active') {
            toneClass = 'text-bg-primary bg-opacity-10 text-primary border border-primary-subtle';
            iconClass = 'fas fa-shield-halved';
        } else if (state === 'expired') {
            toneClass = 'text-bg-warning bg-opacity-25 text-dark border border-warning-subtle';
            iconClass = 'fas fa-triangle-exclamation';
        } else if (state === 'hint') {
            toneClass = 'text-bg-light border text-secondary';
            iconClass = 'fas fa-calendar-day';
        }
        badge.className = 'ias-warranty-badge badge rounded-pill mt-1 d-inline-flex align-items-center gap-1 fw-medium ' + toneClass;
        badge.textContent = '';
        var icon = document.createElement('i');
        icon.className = iconClass;
        icon.setAttribute('aria-hidden', 'true');
        var span = document.createElement('span');
        span.textContent = text;
        badge.appendChild(icon);
        badge.appendChild(span);
        badge.hidden = false;
    }

    function updatePreview() {
        var yearsEl = document.getElementById('equipment-warranty-years');
        var purchaseEl = document.getElementById('equipment-purchase-date');
        var badge = ensureBadge(yearsEl);
        var years = parseYears(yearsEl ? yearsEl.value : '');
        var baseDate = resolveBaseDate(purchaseEl);

        setDatePlaceholder(purchaseEl, '');

        if (yearsEl) {
            yearsEl.placeholder = YEARS_DEFAULT_PLACEHOLDER;
            yearsEl.title = '';
        }

        if (!Number.isFinite(years)) {
            renderBadge(badge, '', '');
            return;
        }

        if (!baseDate) {
            if (yearsEl) {
                yearsEl.title = 'Укажите дату закупки';
            }
            if (purchaseEl && !purchaseEl.value.trim()) {
                setDatePlaceholder(purchaseEl, DATE_WARRANTY_PLACEHOLDER);
            }
            renderBadge(badge, 'hint', 'Укажите дату закупки');
            return;
        }

        var info = calculateWarrantyInfo(baseDate, years);
        if (info && info.formatted) {
            var label = info.expired
                ? ('до ' + info.formatted + ' (истекла)')
                : ('до ' + info.formatted);
            if (yearsEl) {
                yearsEl.title = 'Гарантия ' + label;
            }
            renderBadge(badge, info.expired ? 'expired' : 'active', 'Гарантия ' + label);
        } else {
            if (yearsEl) {
                yearsEl.title = 'Не удалось рассчитать дату окончания гарантии';
            }
            renderBadge(badge, 'hint', 'Не удалось рассчитать дату');
        }
    }

    function bind() {
        var ids = ['equipment-warranty-years', 'equipment-purchase-date'];
        ids.forEach(function (id) {
            var el = document.getElementById(id);
            if (!el || el.dataset.warrantyPreviewBound === '1') {
                return;
            }
            el.dataset.warrantyPreviewBound = '1';
            el.addEventListener('input', updatePreview);
            el.addEventListener('change', updatePreview);
        });
        updatePreview();
    }

    window.armInitWarrantyPreview = bind;

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bind);
    } else {
        bind();
    }
})();
