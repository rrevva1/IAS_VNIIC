/**
 * ИАС УТС — Управление пользовательскими настройками UI (тема, плотность),
 * единый доступный диалог подтверждения window.IASConfirm и глобальный шорткат `/`.
 */
(function () {
    'use strict';

    var THEME_KEY = 'ias_theme';
    var THEME_MODE_KEY = 'ias_theme_mode';
    var THEME_PRESET_KEY = 'ias_theme_preset';
    var DENSITY_KEY = 'ias_density';

    var PRESETS = [
        {
            id: 'antigravity',
            label: 'Antigravity',
            lightLabel: 'Antigravity Light',
            darkLabel: 'Antigravity Dark',
            keywords: 'antigravity графит стандартная по умолчанию default'
        },
        {
            id: 'tokyo-night',
            label: 'Tokyo Night',
            lightLabel: 'Tokyo Day',
            darkLabel: 'Tokyo Night',
            keywords: 'tokyo night day токио индиго ночь'
        },
        {
            id: 'slate',
            label: 'Сланцевая',
            lightLabel: 'Polar Snow',
            darkLabel: 'Nord Slate',
            keywords: 'slate nord сланцевая норд полярная арктика'
        },
        {
            id: 'solarized',
            label: 'Solarized',
            lightLabel: 'Solarized Paper',
            darkLabel: 'Solarized Teal',
            keywords: 'solarized соляризд бирюзовая бумага глаза'
        },
        {
            id: 'emerald',
            label: 'Изумрудная',
            lightLabel: 'Soft Sage',
            darkLabel: 'Pine Graphite',
            keywords: 'emerald sage изумрудная зеленая зелёная шалфей хвойная'
        },
        {
            id: 'stone',
            label: 'Камень',
            lightLabel: 'Warm Stone',
            darkLabel: 'Matte Charcoal',
            keywords: 'stone warm charcoal теплый тёплый графит камень'
        }
    ];

    var PRESET_IDS = PRESETS.map(function (item) { return item.id; });
    var currentMode = null;
    var currentPreset = null;
    var mediaQuery = null;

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

    function getSystemTheme() {
        try {
            if (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) {
                return 'dark';
            }
        } catch (e) {
            // ignore
        }
        return 'light';
    }

    function normalizeTheme(value) {
        return value === 'dark' ? 'dark' : 'light';
    }

    function normalizeMode(value) {
        if (value === 'dark' || value === 'light' || value === 'system') {
            return value;
        }
        return 'light';
    }

    function normalizePreset(value) {
        if (typeof value === 'string' && PRESET_IDS.indexOf(value) !== -1) {
            return value;
        }
        return 'antigravity';
    }

    function normalizeDensity(value) {
        return value === 'compact' ? 'compact' : 'comfortable';
    }

    function resolveThemeFromMode(mode) {
        var m = normalizeMode(mode);
        if (m === 'system') {
            return getSystemTheme();
        }
        return m;
    }

    function readStoredMode() {
        var storedMode = safeGetStorage(THEME_MODE_KEY);
        if (storedMode === 'dark' || storedMode === 'light' || storedMode === 'system') {
            return storedMode;
        }
        // Бесшовная миграция со старого ключа ias_theme
        var legacyTheme = safeGetStorage(THEME_KEY);
        if (legacyTheme === 'dark' || legacyTheme === 'light') {
            return legacyTheme;
        }
        return 'light';
    }

    function readStoredPreset() {
        return normalizePreset(safeGetStorage(THEME_PRESET_KEY));
    }

    function getMode() {
        if (currentMode === 'dark' || currentMode === 'light' || currentMode === 'system') {
            return currentMode;
        }
        return readStoredMode();
    }

    function getPreset() {
        if (currentPreset && PRESET_IDS.indexOf(currentPreset) !== -1) {
            return currentPreset;
        }
        var attr = document.documentElement.getAttribute('data-theme-preset');
        if (attr && PRESET_IDS.indexOf(attr) !== -1) {
            return attr;
        }
        return readStoredPreset();
    }

    function getResolvedTheme() {
        var mode = getMode();
        if (mode === 'system') {
            return getSystemTheme();
        }
        var attr = document.documentElement.getAttribute('data-theme');
        if (attr === 'dark' || attr === 'light') {
            return attr;
        }
        return resolveThemeFromMode(mode);
    }

    function getTheme() {
        return getResolvedTheme();
    }

    function getPresets() {
        return PRESETS.map(function (p) {
            return {
                id: p.id,
                label: p.label,
                lightLabel: p.lightLabel,
                darkLabel: p.darkLabel,
                keywords: p.keywords
            };
        });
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

    function updateSidebarControls(theme, mode, preset, density) {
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

        var modeBtns = document.querySelectorAll('[data-ias-set-mode]');
        for (var m = 0; m < modeBtns.length; m++) {
            var mBtn = modeBtns[m];
            var btnMode = mBtn.getAttribute('data-ias-set-mode');
            var modeActive = btnMode === mode;
            mBtn.setAttribute('aria-pressed', modeActive ? 'true' : 'false');
            mBtn.classList.toggle('is-active', modeActive);
        }

        var presetBtns = document.querySelectorAll('[data-ias-set-preset]');
        for (var p = 0; p < presetBtns.length; p++) {
            var pBtn = presetBtns[p];
            var btnPreset = pBtn.getAttribute('data-ias-set-preset');
            var presetActive = btnPreset === preset;
            pBtn.setAttribute('aria-pressed', presetActive ? 'true' : 'false');
            pBtn.classList.toggle('is-active', presetActive);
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

    function dispatchPrefsChanged(theme, mode, preset, density, changed) {
        var detail = {
            theme: theme,
            mode: mode,
            preset: preset,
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

    function applyPrefs(mode, preset, density, options) {
        var opts = options || {};
        var nextMode = normalizeMode(mode);
        var nextPreset = normalizePreset(preset);
        var nextTheme = resolveThemeFromMode(nextMode);
        var nextDensity = normalizeDensity(density);
        var root = document.documentElement;

        currentMode = nextMode;
        currentPreset = nextPreset;

        root.setAttribute('data-theme', nextTheme);
        root.setAttribute('data-theme-preset', nextPreset);
        root.setAttribute('data-density', nextDensity);

        if (opts.persist !== false) {
            safeSetStorage(THEME_MODE_KEY, nextMode);
            safeSetStorage(THEME_PRESET_KEY, nextPreset);
            safeSetStorage(THEME_KEY, nextTheme);
            safeSetStorage(DENSITY_KEY, nextDensity);
        }

        updateSidebarControls(nextTheme, nextMode, nextPreset, nextDensity);

        if (opts.notify !== false) {
            if (opts.changed === 'density' || opts.changed === 'all') {
                recalcAgGridRowHeights();
            }
            dispatchPrefsChanged(nextTheme, nextMode, nextPreset, nextDensity, opts.changed || 'all');
        }
    }

    function setMode(mode) {
        applyPrefs(mode, getPreset(), getDensity(), { persist: true, notify: true, changed: 'mode' });
        return getMode();
    }

    function setPreset(preset) {
        applyPrefs(getMode(), preset, getDensity(), { persist: true, notify: true, changed: 'preset' });
        return getPreset();
    }

    function setTheme(theme) {
        applyPrefs(normalizeTheme(theme), getPreset(), getDensity(), { persist: true, notify: true, changed: 'theme' });
        return getResolvedTheme();
    }

    function toggleTheme() {
        return setTheme(getResolvedTheme() === 'dark' ? 'light' : 'dark');
    }

    function setDensity(density) {
        applyPrefs(getMode(), getPreset(), density, { persist: true, notify: true, changed: 'density' });
        return getDensity();
    }

    function toggleDensity() {
        return setDensity(getDensity() === 'compact' ? 'comfortable' : 'compact');
    }

    window.IASPrefs = {
        getTheme: getTheme,
        setTheme: setTheme,
        toggleTheme: toggleTheme,
        getMode: getMode,
        setMode: setMode,
        getPreset: getPreset,
        setPreset: setPreset,
        getResolvedTheme: getResolvedTheme,
        getPresets: getPresets,
        getDensity: getDensity,
        setDensity: setDensity,
        toggleDensity: toggleDensity,
        getRowHeight: getRowHeight,
        apply: function () {
            applyPrefs(
                readStoredMode(),
                readStoredPreset(),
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
        var storedMode = safeGetStorage(THEME_MODE_KEY);
        var legacyTheme = safeGetStorage(THEME_KEY);
        var mode = readStoredMode();
        var preset = readStoredPreset();
        var density = normalizeDensity(safeGetStorage(DENSITY_KEY));

        // Бесшовная миграция со старого ias_theme на новую схему хранения
        var needsMigration = (!storedMode && (legacyTheme === 'dark' || legacyTheme === 'light'));
        applyPrefs(mode, preset, density, { persist: needsMigration, notify: false });

        document.addEventListener('click', function (event) {
            var target = event.target;
            if (!target || typeof target.closest !== 'function') {
                return;
            }
            var modeBtn = target.closest('[data-ias-set-mode]');
            if (modeBtn) {
                event.preventDefault();
                setMode(modeBtn.getAttribute('data-ias-set-mode'));
                return;
            }
            var presetBtn = target.closest('[data-ias-set-preset]');
            if (presetBtn) {
                event.preventDefault();
                setPreset(presetBtn.getAttribute('data-ias-set-preset'));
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

        // Отслеживание системной темы при mode === 'system'
        try {
            if (window.matchMedia) {
                mediaQuery = window.matchMedia('(prefers-color-scheme: dark)');
                var onSystemChange = function () {
                    if (getMode() === 'system') {
                        applyPrefs('system', getPreset(), getDensity(), { persist: true, notify: true, changed: 'theme' });
                    }
                };
                if (typeof mediaQuery.addEventListener === 'function') {
                    mediaQuery.addEventListener('change', onSystemChange);
                } else if (typeof mediaQuery.addListener === 'function') {
                    mediaQuery.addListener(onSystemChange);
                }
            }
        } catch (e) {
            // ignore
        }

        window.addEventListener('storage', function (event) {
            if (
                event.key === THEME_MODE_KEY ||
                event.key === THEME_PRESET_KEY ||
                event.key === THEME_KEY ||
                event.key === DENSITY_KEY
            ) {
                var changed = 'all';
                if (event.key === DENSITY_KEY) {
                    changed = 'density';
                } else if (event.key === THEME_PRESET_KEY) {
                    changed = 'preset';
                } else if (event.key === THEME_MODE_KEY) {
                    changed = 'mode';
                } else if (event.key === THEME_KEY) {
                    changed = 'theme';
                }
                applyPrefs(
                    readStoredMode(),
                    readStoredPreset(),
                    normalizeDensity(safeGetStorage(DENSITY_KEY)),
                    { persist: false, notify: true, changed: changed }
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
