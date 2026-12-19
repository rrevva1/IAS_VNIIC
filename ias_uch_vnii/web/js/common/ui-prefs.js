/**
 * ИАС УТС — Управление пользовательскими настройками UI (тема, плотность),
 * единый доступный диалог подтверждения window.IASConfirm и глобальный шорткат `/`.
 */
(function () {
    'use strict';

    var THEME_KEY = 'ias_theme';
    var DENSITY_KEY = 'ias_density';

    function safeGetStorage(key) {
        try {
            return window.localStorage ? window.localStorage.getItem(key) : null;
        } catch (e) {
            return null;
        }
    }

    function safeSetStorage(key, value) {
        try {
            if (window.localStorage) {
                window.localStorage.setItem(key, value);
            }
        } catch (e) {
            // Игнорируем ограничения приватного режима/квоты
        }
    }

    function normalizeTheme(value) {
        return value === 'dark' ? 'dark' : 'light';
    }

    function normalizeDensity(value) {
        return value === 'compact' ? 'compact' : 'comfortable';
    }

    function getTheme() {
        var attr = document.documentElement.getAttribute('data-theme');
        if (attr === 'dark' || attr === 'light') {
            return attr;
        }
        return normalizeTheme(safeGetStorage(THEME_KEY));
    }

    function getDensity() {
        var attr = document.documentElement.getAttribute('data-density');
        if (attr === 'compact' || attr === 'comfortable') {
            return attr;
        }
        return normalizeDensity(safeGetStorage(DENSITY_KEY));
    }

    function getRowHeight(density) {
        return normalizeDensity(density || getDensity()) === 'compact' ? 34 : 44;
    }

    function updateSidebarControls(theme, density) {
        var isDark = theme === 'dark';
        var isCompact = density === 'compact';

        var themeBtns = document.querySelectorAll('[data-ias-toggle-theme]');
        for (var i = 0; i < themeBtns.length; i++) {
            var tBtn = themeBtns[i];
            tBtn.setAttribute('aria-pressed', isDark ? 'true' : 'false');
            tBtn.setAttribute(
                'title',
                isDark ? 'Тема: Тёмная (переключить на светлую)' : 'Тема: Светлая (переключить на тёмную)'
            );
            tBtn.setAttribute(
                'aria-label',
                isDark ? 'Переключить на светлую тему' : 'Переключить на тёмную тему'
            );

            var tIcon = tBtn.querySelector('[data-ias-theme-icon]');
            if (tIcon) {
                tIcon.className = isDark ? 'fas fa-sun' : 'fas fa-moon';
            }
            var tLabel = tBtn.querySelector('[data-ias-theme-label]');
            if (tLabel) {
                tLabel.textContent = isDark ? 'Тёмная' : 'Светлая';
            }
        }

        var densityBtns = document.querySelectorAll('[data-ias-toggle-density]');
        for (var j = 0; j < densityBtns.length; j++) {
            var dBtn = densityBtns[j];
            dBtn.setAttribute('aria-pressed', isCompact ? 'true' : 'false');
            dBtn.setAttribute(
                'title',
                isCompact ? 'Плотность: Компактно (переключить на комфортную)' : 'Плотность: Комфортно (переключить на компактную)'
            );
            dBtn.setAttribute(
                'aria-label',
                isCompact ? 'Переключить на комфортную плотность' : 'Переключить на компактную плотность'
            );

            var dIcon = dBtn.querySelector('[data-ias-density-icon]');
            if (dIcon) {
                dIcon.className = isCompact ? 'fas fa-expand-alt' : 'fas fa-compress-alt';
            }
            var dLabel = dBtn.querySelector('[data-ias-density-label]');
            if (dLabel) {
                dLabel.textContent = isCompact ? 'Компактно' : 'Комфортно';
            }
        }
    }

    function recalcAgGridRowHeights() {
        var apis = window.__iasAgGridApis;
        if (!Array.isArray(apis) || !apis.length) {
            return;
        }
        for (var i = apis.length - 1; i >= 0; i--) {
            var api = apis[i];
            if (!api || (typeof api.isDestroyed === 'function' && api.isDestroyed())) {
                apis.splice(i, 1);
                continue;
            }
            try {
                if (window.AgGridWrap && typeof window.AgGridWrap.scheduleResetRowHeights === 'function') {
                    window.AgGridWrap.scheduleResetRowHeights(api);
                } else if (typeof api.resetRowHeights === 'function') {
                    api.resetRowHeights();
                }
            } catch (e) {
                // Не прерываем обновление других гридов
            }
        }
    }

    function dispatchPrefsChanged(theme, density, changed) {
        var detail = {
            theme: theme,
            density: density,
            rowHeight: getRowHeight(density),
            changed: changed || 'all'
        };
        try {
            var winEvent = new CustomEvent('ias:prefs-changed', { detail: detail });
            window.dispatchEvent(winEvent);
            var docEvent = new CustomEvent('ias:prefs-changed', { detail: detail, bubbles: true });
            document.dispatchEvent(docEvent);
        } catch (e) {
            // Fallback для очень старых браузеров
        }
    }

    function applyPrefs(theme, density, options) {
        var opts = options || {};
        var nextTheme = normalizeTheme(theme);
        var nextDensity = normalizeDensity(density);
        var root = document.documentElement;

        root.setAttribute('data-theme', nextTheme);
        root.setAttribute('data-density', nextDensity);

        if (opts.persist !== false) {
            safeSetStorage(THEME_KEY, nextTheme);
            safeSetStorage(DENSITY_KEY, nextDensity);
        }

        updateSidebarControls(nextTheme, nextDensity);

        if (opts.notify !== false) {
            if (opts.changed === 'density' || opts.changed === 'all') {
                recalcAgGridRowHeights();
            }
            dispatchPrefsChanged(nextTheme, nextDensity, opts.changed || 'all');
        }
    }

    function setTheme(theme) {
        applyPrefs(theme, getDensity(), { persist: true, notify: true, changed: 'theme' });
        return getTheme();
    }

    function toggleTheme() {
        return setTheme(getTheme() === 'dark' ? 'light' : 'dark');
    }

    function setDensity(density) {
        applyPrefs(getTheme(), density, { persist: true, notify: true, changed: 'density' });
        return getDensity();
    }

    function toggleDensity() {
        return setDensity(getDensity() === 'compact' ? 'comfortable' : 'compact');
    }

    window.IASPrefs = {
        getTheme: getTheme,
        setTheme: setTheme,
        toggleTheme: toggleTheme,
        getDensity: getDensity,
        setDensity: setDensity,
        toggleDensity: toggleDensity,
        getRowHeight: getRowHeight,
        apply: function () {
            applyPrefs(
                normalizeTheme(safeGetStorage(THEME_KEY)),
                normalizeDensity(safeGetStorage(DENSITY_KEY)),
                { persist: false, notify: false }
            );
        }
    };

    /* ======================================================================
       Единый доступный асинхронный диалог подтверждения window.IASConfirm
       ====================================================================== */
    var activeConfirmCleanup = null;

    function getFocusableElements(container) {
        var selector = 'button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';
        return Array.prototype.slice.call(container.querySelectorAll(selector)).filter(function (el) {
            return el.offsetParent !== null;
        });
    }

    window.IASConfirm = function (options) {
        var opts = (typeof options === 'string')
            ? { message: options }
            : (options && typeof options === 'object' ? options : {});

        if (typeof activeConfirmCleanup === 'function') {
            activeConfirmCleanup(false);
        }

        var variant = String(opts.variant || 'primary').toLowerCase();
        if (variant !== 'danger' && variant !== 'warning' && variant !== 'primary') {
            variant = 'primary';
        }

        var title = opts.title || (variant === 'danger' ? 'Подтвердите удаление' : 'Подтверждение действия');
        var message = opts.message || 'Вы уверены, что хотите продолжить?';
        var details = opts.details || null;
        var confirmText = opts.confirmText || 'Подтвердить';
        var cancelText = opts.cancelText || 'Отмена';

        var iconClass = variant === 'danger'
            ? 'fas fa-triangle-exclamation'
            : (variant === 'warning' ? 'fas fa-circle-exclamation' : 'fas fa-circle-question');

        var confirmBtnClass = variant === 'danger'
            ? 'btn btn-danger'
            : (variant === 'warning' ? 'btn btn-warning' : 'btn btn-primary');

        return new Promise(function (resolve) {
            var previouslyFocused = document.activeElement;
            var uid = 'iasConfirm_' + Date.now() + '_' + Math.floor(Math.random() * 10000);
            var titleId = uid + '_title';
            var msgId = uid + '_msg';

            var backdrop = document.createElement('div');
            backdrop.className = 'ias-confirm-backdrop';
            backdrop.setAttribute('role', 'presentation');

            var dialog = document.createElement('div');
            dialog.className = 'ias-confirm-modal ias-confirm-modal--' + variant;
            dialog.setAttribute('role', 'dialog');
            dialog.setAttribute('aria-modal', 'true');
            dialog.setAttribute('aria-labelledby', titleId);
            dialog.setAttribute('aria-describedby', msgId);

            var header = document.createElement('div');
            header.className = 'ias-confirm-modal__header';

            var iconWrap = document.createElement('span');
            iconWrap.className = 'ias-confirm-modal__icon';
            iconWrap.setAttribute('aria-hidden', 'true');
            var iconEl = document.createElement('i');
            iconEl.className = iconClass;
            iconWrap.appendChild(iconEl);

            var titleEl = document.createElement('h2');
            titleEl.className = 'ias-confirm-modal__title';
            titleEl.id = titleId;
            titleEl.textContent = String(title);

            header.appendChild(iconWrap);
            header.appendChild(titleEl);

            var body = document.createElement('div');
            body.className = 'ias-confirm-modal__body';

            var msgEl = document.createElement('p');
            msgEl.className = 'ias-confirm-modal__message';
            msgEl.id = msgId;
            msgEl.textContent = String(message);
            body.appendChild(msgEl);

            if (details) {
                var detailsBox = document.createElement('div');
                detailsBox.className = 'ias-confirm-modal__details';
                if (Array.isArray(details)) {
                    var ul = document.createElement('ul');
                    for (var i = 0; i < details.length; i++) {
                        var li = document.createElement('li');
                        li.textContent = String(details[i]);
                        ul.appendChild(li);
                    }
                    detailsBox.appendChild(ul);
                } else {
                    detailsBox.textContent = String(details);
                }
                body.appendChild(detailsBox);
            }

            var footer = document.createElement('div');
            footer.className = 'ias-confirm-modal__footer';

            var cancelBtn = document.createElement('button');
            cancelBtn.type = 'button';
            cancelBtn.className = 'btn btn-outline-secondary';
            cancelBtn.textContent = String(cancelText);

            var confirmBtn = document.createElement('button');
            confirmBtn.type = 'button';
            confirmBtn.className = confirmBtnClass;
            confirmBtn.textContent = String(confirmText);

            footer.appendChild(cancelBtn);
            footer.appendChild(confirmBtn);

            dialog.appendChild(header);
            dialog.appendChild(body);
            dialog.appendChild(footer);
            backdrop.appendChild(dialog);
            document.body.appendChild(backdrop);

            var settled = false;

            function onKeyDown(event) {
                if (event.key === 'Escape') {
                    event.preventDefault();
                    event.stopPropagation();
                    finish(false);
                    return;
                }
                if (event.key === 'Tab') {
                    var focusables = getFocusableElements(dialog);
                    if (!focusables.length) {
                        event.preventDefault();
                        return;
                    }
                    var first = focusables[0];
                    var last = focusables[focusables.length - 1];
                    if (event.shiftKey) {
                        if (document.activeElement === first || !dialog.contains(document.activeElement)) {
                            event.preventDefault();
                            last.focus();
                        }
                    } else if (document.activeElement === last || !dialog.contains(document.activeElement)) {
                        event.preventDefault();
                        first.focus();
                    }
                }
            }

            function finish(result) {
                if (settled) {
                    return;
                }
                settled = true;
                activeConfirmCleanup = null;
                document.removeEventListener('keydown', onKeyDown, true);
                if (backdrop && backdrop.parentNode) {
                    backdrop.parentNode.removeChild(backdrop);
                }
                if (previouslyFocused && typeof previouslyFocused.focus === 'function') {
                    try {
                        previouslyFocused.focus();
                    } catch (e) {
                        // Элемент мог быть удалён из DOM
                    }
                }
                resolve(!!result);
            }

            activeConfirmCleanup = finish;

            cancelBtn.addEventListener('click', function () {
                finish(false);
            });
            confirmBtn.addEventListener('click', function () {
                finish(true);
            });
            backdrop.addEventListener('click', function (event) {
                if (event.target === backdrop) {
                    finish(false);
                }
            });

            document.addEventListener('keydown', onKeyDown, true);

            window.requestAnimationFrame(function () {
                // Для разрушительных действий фокусируем «Отмена» во избежание случайного Enter
                if (variant === 'danger') {
                    cancelBtn.focus();
                } else {
                    confirmBtn.focus();
                }
            });
        });
    };

    /* ======================================================================
       Глобальный шорткат `/` — фокус в видимое поле поиска
       ====================================================================== */
    function isEditableElement(el) {
        if (!el) {
            return false;
        }
        var tag = el.tagName ? el.tagName.toUpperCase() : '';
        if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') {
            return true;
        }
        if (el.isContentEditable) {
            return true;
        }
        if (typeof el.closest === 'function' && el.closest('[contenteditable="true"], .select2-search__field')) {
            return true;
        }
        return false;
    }

    function isElementVisible(el) {
        if (!el || el.disabled) {
            return false;
        }
        var style = window.getComputedStyle(el);
        if (style.display === 'none' || style.visibility === 'hidden' || style.opacity === '0') {
            return false;
        }
        var rect = el.getBoundingClientRect();
        return rect.width > 0 && rect.height > 0;
    }

    function findVisibleSearchInput() {
        var primary = document.querySelectorAll('input[type="search"], .js-global-search');
        for (var i = 0; i < primary.length; i++) {
            if (isElementVisible(primary[i])) {
                return primary[i];
            }
        }
        var fallback = document.querySelectorAll('input[id*="Search"], input[id*="search"], input[name="search"], input[name="q"]');
        for (var j = 0; j < fallback.length; j++) {
            if (isElementVisible(fallback[j])) {
                return fallback[j];
            }
        }
        return null;
    }

    document.addEventListener('keydown', function (event) {
        if (event.key !== '/' || event.ctrlKey || event.altKey || event.metaKey) {
            return;
        }
        if (activeConfirmCleanup) {
            return;
        }
        if (isEditableElement(event.target) || isEditableElement(document.activeElement)) {
            return;
        }
        var input = findVisibleSearchInput();
        if (!input) {
            return;
        }
        event.preventDefault();
        input.focus();
        if (typeof input.select === 'function' && input.value) {
            input.select();
        }
    });

    /* ======================================================================
       Инициализация переключателей в сайдбаре
       ====================================================================== */
    function initPrefsUI() {
        var theme = normalizeTheme(safeGetStorage(THEME_KEY));
        var density = normalizeDensity(safeGetStorage(DENSITY_KEY));
        applyPrefs(theme, density, { persist: false, notify: false });

        document.addEventListener('click', function (event) {
            var target = event.target;
            if (!target || typeof target.closest !== 'function') {
                return;
            }
            var themeBtn = target.closest('[data-ias-toggle-theme]');
            if (themeBtn) {
                event.preventDefault();
                toggleTheme();
                return;
            }
            var densityBtn = target.closest('[data-ias-toggle-density]');
            if (densityBtn) {
                event.preventDefault();
                toggleDensity();
            }
        });

        window.addEventListener('storage', function (event) {
            if (event.key === THEME_KEY || event.key === DENSITY_KEY) {
                applyPrefs(
                    normalizeTheme(safeGetStorage(THEME_KEY)),
                    normalizeDensity(safeGetStorage(DENSITY_KEY)),
                    { persist: false, notify: true, changed: event.key === THEME_KEY ? 'theme' : 'density' }
                );
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initPrefsUI);
    } else {
        initPrefsUI();
    }
})();
