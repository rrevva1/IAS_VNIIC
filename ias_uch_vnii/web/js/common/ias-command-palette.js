/**
 * ИАС УТС — Глобальная палитра команд (Ctrl+K / Cmd+K), window.IASCommandPalette.
 * Читает window.IASAppNavConfig (routes, quickActions, advanced, isAdmin, isSupport),
 * добавляет переключение темы/плотности и поддерживает полную клавиатурную навигацию.
 */
(function () {
    'use strict';

    var backdropEl = null;
    var dialogEl = null;
    var inputEl = null;
    var clearBtnEl = null;
    var listEl = null;

    var openState = false;
    var previouslyFocused = null;
    var filteredItems = [];
    var activeIndex = 0;

    function escapeText(value) {
        if (typeof window.escapeHtml === 'function') {
            return window.escapeHtml(value);
        }
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function getNavConfig() {
        return (window.IASAppNavConfig && typeof window.IASAppNavConfig === 'object')
            ? window.IASAppNavConfig
            : {};
    }

    function normalizeItem(raw, defaultGroup, defaultIcon) {
        if (!raw || typeof raw !== 'object') {
            return null;
        }
        var label = raw.label || raw.title || raw.name || '';
        label = String(label).trim();
        if (!label) {
            return null;
        }
        var url = raw.url || raw.href || '';
        var keywords = Array.isArray(raw.keywords)
            ? raw.keywords.join(' ')
            : (raw.keywords || raw.tags || '');
        return {
            id: raw.id || '',
            label: label,
            subtitle: raw.subtitle || raw.description || '',
            group: raw.group || raw.section || defaultGroup,
            icon: raw.icon || defaultIcon,
            url: url ? String(url) : '',
            shortcut: raw.shortcut || raw.kbd || '',
            method: raw.method ? String(raw.method).toLowerCase() : 'get',
            target: raw.target || '',
            action: raw.action || raw.onSelect || null,
            selector: raw.selector || '',
            keywords: String(keywords || '')
        };
    }

    function collectSidebarFallbackRoutes() {
        var links = document.querySelectorAll('.sidebar-nav__link[href]');
        var items = [];
        for (var i = 0; i < links.length; i++) {
            var a = links[i];
            var href = a.getAttribute('href');
            var textEl = a.querySelector('.sidebar-nav__text');
            var label = (textEl ? textEl.textContent : (a.getAttribute('title') || a.textContent || '')).trim();
            var iconEl = a.querySelector('i');
            if (!label || !href || href === '#') {
                continue;
            }
            items.push({
                label: label,
                subtitle: '',
                group: 'Навигация',
                icon: iconEl ? iconEl.className : 'fas fa-arrow-right',
                url: href,
                shortcut: '',
                method: 'get',
                target: '',
                action: null,
                selector: '',
                keywords: ''
            });
        }
        return items;
    }

    function buildViewSettingsItems() {
        var currentTheme = (window.IASPrefs && typeof window.IASPrefs.getResolvedTheme === 'function')
            ? window.IASPrefs.getResolvedTheme()
            : (document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light');
        var currentMode = (window.IASPrefs && typeof window.IASPrefs.getMode === 'function')
            ? window.IASPrefs.getMode()
            : currentTheme;
        var currentPreset = (window.IASPrefs && typeof window.IASPrefs.getPreset === 'function')
            ? window.IASPrefs.getPreset()
            : (document.documentElement.getAttribute('data-theme-preset') || 'antigravity');
        var isCompact = document.documentElement.getAttribute('data-density') === 'compact';

        var presets = (window.IASPrefs && typeof window.IASPrefs.getPresets === 'function')
            ? window.IASPrefs.getPresets()
            : [
                { id: 'antigravity', label: 'Antigravity', lightLabel: 'Antigravity Light', darkLabel: 'Antigravity Dark', keywords: 'antigravity графит default' },
                { id: 'tokyo-night', label: 'Tokyo Night', lightLabel: 'Tokyo Day', darkLabel: 'Tokyo Night', keywords: 'tokyo night day токио' },
                { id: 'slate', label: 'Сланцевая', lightLabel: 'Polar Snow', darkLabel: 'Nord Slate', keywords: 'slate nord сланцевая норд' },
                { id: 'solarized', label: 'Solarized', lightLabel: 'Solarized Paper', darkLabel: 'Solarized Teal', keywords: 'solarized соляризд' },
                { id: 'emerald', label: 'Изумрудная', lightLabel: 'Soft Sage', darkLabel: 'Pine Graphite', keywords: 'emerald sage изумрудная' },
                { id: 'stone', label: 'Тёплый графит', lightLabel: 'Warm Stone', darkLabel: 'Matte Charcoal', keywords: 'stone warm charcoal теплый графит' }
            ];

        var items = [
            {
                id: 'ias-cmd-mode-light',
                label: 'Режим темы: Светлая',
                subtitle: 'Светлая версия текущей палитры',
                group: 'Вид и интерфейс',
                icon: 'fas fa-sun',
                url: '',
                shortcut: currentMode === 'light' ? 'Активно' : 'Светлая',
                method: 'get',
                target: '',
                keywords: 'тема режим светлая light оформление вид theme mode',
                action: function () {
                    if (window.IASPrefs && typeof window.IASPrefs.setMode === 'function') {
                        window.IASPrefs.setMode('light');
                    }
                }
            },
            {
                id: 'ias-cmd-mode-dark',
                label: 'Режим темы: Тёмная',
                subtitle: 'Спокойная тёмная версия текущей палитры',
                group: 'Вид и интерфейс',
                icon: 'fas fa-moon',
                url: '',
                shortcut: currentMode === 'dark' ? 'Активно' : 'Тёмная',
                method: 'get',
                target: '',
                keywords: 'тема режим темная тёмная dark оформление вид theme mode',
                action: function () {
                    if (window.IASPrefs && typeof window.IASPrefs.setMode === 'function') {
                        window.IASPrefs.setMode('dark');
                    }
                }
            },
            {
                id: 'ias-cmd-mode-system',
                label: 'Режим темы: Авто (системная)',
                subtitle: 'Подстраивается под настройки операционной системы',
                group: 'Вид и интерфейс',
                icon: 'fas fa-circle-half-stroke',
                url: '',
                shortcut: currentMode === 'system' ? 'Активно' : 'Авто',
                method: 'get',
                target: '',
                keywords: 'тема режим авто системная system auto os оформление theme mode',
                action: function () {
                    if (window.IASPrefs && typeof window.IASPrefs.setMode === 'function') {
                        window.IASPrefs.setMode('system');
                    }
                }
            },
            {
                id: 'ias-cmd-toggle-density',
                label: isCompact ? 'Плотность интерфейса: Комфортно' : 'Плотность интерфейса: Компактно',
                subtitle: isCompact ? 'Сейчас: Компактно (строки 34px)' : 'Сейчас: Комфортно (строки 44px)',
                group: 'Вид и интерфейс',
                icon: isCompact ? 'fas fa-expand-alt' : 'fas fa-compress-alt',
                url: '',
                shortcut: isCompact ? 'Комфортно' : 'Компактно',
                method: 'get',
                target: '',
                keywords: 'плотность компактно комфортно таблица строки density compact comfortable',
                action: function () {
                    if (window.IASPrefs && typeof window.IASPrefs.toggleDensity === 'function') {
                        window.IASPrefs.toggleDensity();
                    }
                }
            }
        ];

        for (var i = 0; i < presets.length; i++) {
            (function (preset) {
                var isActive = preset.id === currentPreset;
                var variantLabel = currentTheme === 'dark' ? preset.darkLabel : preset.lightLabel;
                items.push({
                    id: 'ias-cmd-preset-' + preset.id,
                    label: 'Палитра: ' + preset.label,
                    subtitle: variantLabel + ' (' + preset.lightLabel + ' / ' + preset.darkLabel + ')',
                    group: 'Палитры оформления',
                    icon: 'fas fa-palette',
                    url: '',
                    shortcut: isActive ? 'Активно' : '',
                    method: 'get',
                    target: '',
                    keywords: 'палитра тема цвет оформление theme preset palette ' + preset.id + ' ' + preset.label + ' ' + (preset.keywords || ''),
                    action: function () {
                        if (window.IASPrefs && typeof window.IASPrefs.setPreset === 'function') {
                            window.IASPrefs.setPreset(preset.id);
                        }
                    }
                });
            })(presets[i]);
        }

        return items;
    }

    function buildCatalog() {
        var cfg = getNavConfig();
        var items = [];
        var seenKeys = {};

        function pushUnique(item) {
            if (!item) {
                return;
            }
            var key = (item.group + '|' + item.label + '|' + item.url).toLowerCase();
            if (seenKeys[key]) {
                return;
            }
            seenKeys[key] = true;
            items.push(item);
        }

        if (Array.isArray(cfg.quickActions)) {
            cfg.quickActions.forEach(function (raw) {
                pushUnique(normalizeItem(raw, 'Быстрые действия', 'fas fa-bolt'));
            });
        }

        if (Array.isArray(cfg.routes) && cfg.routes.length) {
            cfg.routes.forEach(function (raw) {
                pushUnique(normalizeItem(raw, 'Навигация', 'fas fa-compass'));
            });
        } else {
            collectSidebarFallbackRoutes().forEach(pushUnique);
        }

        if (Array.isArray(cfg.advanced)) {
            cfg.advanced.forEach(function (raw) {
                pushUnique(normalizeItem(raw, 'Утилиты и справка', 'fas fa-wrench'));
            });
        }

        buildViewSettingsItems().forEach(pushUnique);

        return items;
    }

    function scoreItem(item, tokens) {
        if (!tokens.length) {
            return 1;
        }
        var labelLower = item.label.toLowerCase();
        var haystack = [
            labelLower,
            (item.group || '').toLowerCase(),
            (item.subtitle || '').toLowerCase(),
            (item.keywords || '').toLowerCase(),
            (item.url || '').toLowerCase()
        ].join(' ');

        var score = 0;
        for (var i = 0; i < tokens.length; i++) {
            var token = tokens[i];
            if (haystack.indexOf(token) === -1) {
                return 0;
            }
            if (labelLower === token) {
                score += 100;
            } else if (labelLower.indexOf(token) === 0) {
                score += 50;
            } else if (labelLower.indexOf(token) !== -1) {
                score += 25;
            } else {
                score += 10;
            }
        }
        return score;
    }

    function highlightLabel(label, query) {
        var trimmed = (query || '').trim();
        if (!trimmed) {
            return escapeText(label);
        }
        var lower = label.toLowerCase();
        var token = trimmed.split(/\s+/)[0].toLowerCase();
        var idx = token ? lower.indexOf(token) : -1;
        if (idx === -1) {
            return escapeText(label);
        }
        var before = label.slice(0, idx);
        var match = label.slice(idx, idx + token.length);
        var after = label.slice(idx + token.length);
        return escapeText(before) + '<mark>' + escapeText(match) + '</mark>' + escapeText(after);
    }

    function filterCatalog(query) {
        var catalog = buildCatalog();
        var trimmed = (query || '').trim().toLowerCase();
        if (!trimmed) {
            return catalog;
        }
        var tokens = trimmed.split(/\s+/).filter(Boolean);
        var scored = [];
        for (var i = 0; i < catalog.length; i++) {
            var s = scoreItem(catalog[i], tokens);
            if (s > 0) {
                scored.push({ item: catalog[i], score: s, order: i });
            }
        }
        scored.sort(function (a, b) {
            if (b.score !== a.score) {
                return b.score - a.score;
            }
            return a.order - b.order;
        });
        return scored.map(function (entry) { return entry.item; });
    }

    function ensureDom() {
        if (backdropEl && document.body.contains(backdropEl)) {
            return;
        }

        backdropEl = document.createElement('div');
        backdropEl.className = 'ias-cmdk-backdrop';
        backdropEl.setAttribute('role', 'presentation');
        backdropEl.hidden = true;

        dialogEl = document.createElement('div');
        dialogEl.className = 'ias-cmdk';
        dialogEl.setAttribute('role', 'dialog');
        dialogEl.setAttribute('aria-modal', 'true');
        dialogEl.setAttribute('aria-label', 'Быстрый поиск и команды');

        var header = document.createElement('div');
        header.className = 'ias-cmdk__header';

        var searchIcon = document.createElement('i');
        searchIcon.className = 'fas fa-magnifying-glass ias-cmdk__search-icon';
        searchIcon.setAttribute('aria-hidden', 'true');

        inputEl = document.createElement('input');
        inputEl.type = 'text';
        inputEl.className = 'ias-cmdk__input';
        inputEl.placeholder = 'Перейти к разделу или выполнить действие…';
        inputEl.autocomplete = 'off';
        inputEl.spellcheck = false;
        inputEl.setAttribute('role', 'combobox');
        inputEl.setAttribute('aria-autocomplete', 'list');
        inputEl.setAttribute('aria-expanded', 'true');
        inputEl.setAttribute('aria-controls', 'iasCmdkListbox');
        inputEl.setAttribute('aria-label', 'Поиск по разделам и командам');

        clearBtnEl = document.createElement('button');
        clearBtnEl.type = 'button';
        clearBtnEl.className = 'ias-cmdk__clear';
        clearBtnEl.setAttribute('aria-label', 'Очистить поиск');
        clearBtnEl.innerHTML = '<i class="fas fa-xmark" aria-hidden="true"></i>';
        clearBtnEl.hidden = true;

        var escBadge = document.createElement('kbd');
        escBadge.className = 'ias-cmdk__kbd';
        escBadge.textContent = 'Esc';

        header.appendChild(searchIcon);
        header.appendChild(inputEl);
        header.appendChild(clearBtnEl);
        header.appendChild(escBadge);

        listEl = document.createElement('div');
        listEl.className = 'ias-cmdk__list';
        listEl.id = 'iasCmdkListbox';
        listEl.setAttribute('role', 'listbox');
        listEl.setAttribute('aria-label', 'Результаты поиска');

        var footer = document.createElement('div');
        footer.className = 'ias-cmdk__footer';
        footer.innerHTML = ''
            + '<div class="ias-cmdk__hints">'
            + '  <span class="ias-cmdk__hint"><kbd class="ias-cmdk__kbd">↑</kbd><kbd class="ias-cmdk__kbd">↓</kbd> выбор</span>'
            + '  <span class="ias-cmdk__hint"><kbd class="ias-cmdk__kbd">Enter</kbd> открыть</span>'
            + '  <span class="ias-cmdk__hint"><kbd class="ias-cmdk__kbd">Esc</kbd> закрыть</span>'
            + '</div>'
            + '<span>ИАС УТС</span>';

        dialogEl.appendChild(header);
        dialogEl.appendChild(listEl);
        dialogEl.appendChild(footer);
        backdropEl.appendChild(dialogEl);
        document.body.appendChild(backdropEl);

        backdropEl.addEventListener('click', function (event) {
            if (event.target === backdropEl) {
                close();
            }
        });

        inputEl.addEventListener('input', function () {
            clearBtnEl.hidden = inputEl.value === '';
            renderList(inputEl.value);
        });

        clearBtnEl.addEventListener('click', function () {
            inputEl.value = '';
            clearBtnEl.hidden = true;
            renderList('');
            inputEl.focus();
        });

        inputEl.addEventListener('keydown', onInputKeyDown);

        listEl.addEventListener('click', function (event) {
            var btn = event.target && event.target.closest ? event.target.closest('[data-cmdk-index]') : null;
            if (!btn) {
                return;
            }
            var idx = parseInt(btn.getAttribute('data-cmdk-index'), 10);
            if (isFinite(idx) && filteredItems[idx]) {
                executeItem(filteredItems[idx]);
            }
        });

        listEl.addEventListener('mousemove', function (event) {
            var btn = event.target && event.target.closest ? event.target.closest('[data-cmdk-index]') : null;
            if (!btn) {
                return;
            }
            var idx = parseInt(btn.getAttribute('data-cmdk-index'), 10);
            if (isFinite(idx) && idx !== activeIndex) {
                setActiveIndex(idx, false);
            }
        });
    }

    function renderList(query) {
        filteredItems = filterCatalog(query);
        activeIndex = 0;
        listEl.innerHTML = '';

        if (!filteredItems.length) {
            inputEl.removeAttribute('aria-activedescendant');
            listEl.innerHTML = ''
                + '<div class="ias-cmdk__empty" role="status">'
                + '  <i class="fas fa-magnifying-glass" aria-hidden="true"></i>'
                + '  <div>Ничего не найдено по запросу «' + escapeText(query.trim()) + '»</div>'
                + '</div>';
            return;
        }

        // Группируем с сохранением порядка первого появления группы
        var groups = [];
        var groupMap = {};
        for (var i = 0; i < filteredItems.length; i++) {
            var item = filteredItems[i];
            var gName = item.group || 'Разделы';
            if (!groupMap[gName]) {
                groupMap[gName] = { name: gName, entries: [] };
                groups.push(groupMap[gName]);
            }
            groupMap[gName].entries.push({ item: item, index: i });
        }

        var frag = document.createDocumentFragment();
        groups.forEach(function (group) {
            var section = document.createElement('div');
            section.className = 'ias-cmdk__group';
            section.setAttribute('role', 'group');
            section.setAttribute('aria-label', group.name);

            var gTitle = document.createElement('div');
            gTitle.className = 'ias-cmdk__group-title';
            gTitle.textContent = group.name;
            section.appendChild(gTitle);

            group.entries.forEach(function (entry) {
                var item = entry.item;
                var idx = entry.index;
                var optId = 'iasCmdkOpt_' + idx;

                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'ias-cmdk__item' + (idx === activeIndex ? ' is-active' : '');
                btn.id = optId;
                btn.setAttribute('role', 'option');
                btn.setAttribute('aria-selected', idx === activeIndex ? 'true' : 'false');
                btn.setAttribute('data-cmdk-index', String(idx));

                var subHtml = item.subtitle
                    ? '<span class="ias-cmdk__item-sub">' + escapeText(item.subtitle) + '</span>'
                    : '';
                var kbdHtml = item.shortcut
                    ? '<kbd class="ias-cmdk__kbd">' + escapeText(item.shortcut) + '</kbd>'
                    : '';

                btn.innerHTML = ''
                    + '<span class="ias-cmdk__item-main">'
                    + '  <span class="ias-cmdk__item-icon" aria-hidden="true"><i class="' + escapeText(item.icon) + '"></i></span>'
                    + '  <span class="ias-cmdk__item-text">'
                    + '    <span class="ias-cmdk__item-label">' + highlightLabel(item.label, query) + '</span>'
                    +      subHtml
                    + '  </span>'
                    + '</span>'
                    + kbdHtml;

                section.appendChild(btn);
            });

            frag.appendChild(section);
        });

        listEl.appendChild(frag);
        inputEl.setAttribute('aria-activedescendant', 'iasCmdkOpt_0');
    }

    function setActiveIndex(nextIndex, shouldScroll) {
        if (!filteredItems.length) {
            return;
        }
        var len = filteredItems.length;
        var wrapped = ((nextIndex % len) + len) % len;

        var prevEl = listEl.querySelector('.ias-cmdk__item.is-active');
        if (prevEl) {
            prevEl.classList.remove('is-active');
            prevEl.setAttribute('aria-selected', 'false');
        }

        activeIndex = wrapped;
        var nextEl = document.getElementById('iasCmdkOpt_' + activeIndex);
        if (nextEl) {
            nextEl.classList.add('is-active');
            nextEl.setAttribute('aria-selected', 'true');
            inputEl.setAttribute('aria-activedescendant', nextEl.id);
            if (shouldScroll !== false && typeof nextEl.scrollIntoView === 'function') {
                nextEl.scrollIntoView({ block: 'nearest' });
            }
        }
    }

    function executeItem(item) {
        if (!item) {
            return;
        }
        close();

        if (typeof item.action === 'function') {
            item.action(item);
            return;
        }
        if (typeof item.action === 'string') {
            if (item.action === 'toggle-theme' && window.IASPrefs) {
                window.IASPrefs.toggleTheme();
                return;
            }
            if (item.action === 'toggle-density' && window.IASPrefs) {
                window.IASPrefs.toggleDensity();
                return;
            }
        }
        if (item.selector) {
            var trigger = document.querySelector(item.selector);
            if (trigger && typeof trigger.click === 'function') {
                trigger.click();
                return;
            }
        }
        if (item.url) {
            if (item.target === '_blank') {
                window.open(item.url, '_blank', 'noopener');
            } else {
                window.location.href = item.url;
            }
        }
    }

    function onInputKeyDown(event) {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            setActiveIndex(activeIndex + 1, true);
            return;
        }
        if (event.key === 'ArrowUp') {
            event.preventDefault();
            setActiveIndex(activeIndex - 1, true);
            return;
        }
        if (event.key === 'Enter') {
            event.preventDefault();
            if (filteredItems[activeIndex]) {
                executeItem(filteredItems[activeIndex]);
            }
            return;
        }
        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            close();
            return;
        }
        if (event.key === 'Home' && (!inputEl.value || event.ctrlKey)) {
            event.preventDefault();
            setActiveIndex(0, true);
            return;
        }
        if (event.key === 'End' && (!inputEl.value || event.ctrlKey)) {
            event.preventDefault();
            setActiveIndex(filteredItems.length - 1, true);
        }
    }

    function open() {
        ensureDom();
        if (openState) {
            inputEl.focus();
            inputEl.select();
            return;
        }
        previouslyFocused = document.activeElement;
        openState = true;
        backdropEl.hidden = false;
        inputEl.value = '';
        clearBtnEl.hidden = true;
        renderList('');

        window.requestAnimationFrame(function () {
            if (openState && inputEl) {
                inputEl.focus();
            }
        });
    }

    function close() {
        if (!openState) {
            return;
        }
        openState = false;
        if (backdropEl) {
            backdropEl.hidden = true;
        }
        var restoreTarget = previouslyFocused;
        previouslyFocused = null;
        if (restoreTarget && typeof restoreTarget.focus === 'function') {
            try {
                restoreTarget.focus();
            } catch (e) {
                // ignore
            }
        }
    }

    function toggle() {
        if (openState) {
            close();
        } else {
            open();
        }
    }

    function isOpen() {
        return openState;
    }

    function bindGlobalEvents() {
        document.addEventListener('keydown', function (event) {
            if ((event.ctrlKey || event.metaKey) && !event.altKey && !event.shiftKey) {
                var keyLower = (event.key || '').toLowerCase();
                if (keyLower === 'k' || event.code === 'KeyK') {
                    // Не перехватываем, если открыт диалог подтверждения
                    if (document.querySelector('.ias-confirm-backdrop')) {
                        return;
                    }
                    event.preventDefault();
                    toggle();
                    return;
                }
            }
            if (openState && event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                close();
            }
        }, true);

        document.addEventListener('click', function (event) {
            var target = event.target;
            if (!target || typeof target.closest !== 'function') {
                return;
            }
            var trigger = target.closest('[data-ias-cmdk-open]');
            if (trigger) {
                event.preventDefault();
                open();
            }
        });
    }

    window.IASCommandPalette = {
        open: open,
        close: close,
        toggle: toggle,
        isOpen: isOpen,
        refresh: function () {
            if (openState && inputEl) {
                renderList(inputEl.value);
            }
        }
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bindGlobalEvents);
    } else {
        bindGlobalEvents();
    }
})();
