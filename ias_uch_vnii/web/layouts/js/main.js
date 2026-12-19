/**
 * Боковое меню, Topbar, мобильный off-canvas drawer, поповер профиля,
 * бейдж синхронизации (ias:sync-status) и стек уведомлений IASNotify.
 */
(function () {
    'use strict';

    function normalizeType(type) {
        var t = String(type || 'info').toLowerCase();
        if (t === 'error') return 'danger';
        if (t !== 'success' && t !== 'danger' && t !== 'warning' && t !== 'info') return 'info';
        return t;
    }

    function ensureStack() {
        var existing = document.getElementById('iasToastStack');
        if (existing) return existing;
        var stack = document.createElement('div');
        stack.id = 'iasToastStack';
        stack.className = 'ias-toast-stack';
        document.body.appendChild(stack);
        return stack;
    }

    window.IASNotify = function (message, type, options) {
        if (!message) return;
        var stack = ensureStack();
        var level = normalizeType(type);
        var timeout = (options && options.timeoutMs) || 5000;

        var toast = document.createElement('div');
        toast.className = 'ias-toast ias-toast--' + level;
        toast.setAttribute('role', 'status');
        toast.setAttribute('aria-live', 'polite');

        var msgEl = document.createElement('div');
        msgEl.className = 'ias-toast__message';
        msgEl.textContent = String(message);

        var closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'ias-toast__close';
        closeBtn.setAttribute('aria-label', 'Закрыть');
        closeBtn.textContent = '×';
        closeBtn.addEventListener('click', function () {
            toast.remove();
        });

        toast.appendChild(msgEl);
        toast.appendChild(closeBtn);
        stack.appendChild(toast);

        window.setTimeout(function () {
            if (toast && toast.parentNode) {
                toast.remove();
            }
        }, timeout);
    };
})();

document.addEventListener('DOMContentLoaded', function () {
    'use strict';

    var MOBILE_BREAKPOINT = 768;
    var TABLET_MAX_BREAKPOINT = 1200;

    var sidebar = document.getElementById('sidebar');
    var toggleBtn = document.getElementById('toggleSidebar');
    var mobileMenuBtn = document.getElementById('mobileMenuToggle');
    var mobileCloseBtn = document.getElementById('mobileSidebarClose');
    var sidebarBackdrop = document.getElementById('sidebarBackdrop');

    var activeTooltip = null;
    var activeTooltipTarget = null;

    function isMobileViewport() {
        return window.innerWidth < MOBILE_BREAKPOINT;
    }

    function isTabletViewport() {
        return window.innerWidth >= MOBILE_BREAKPOINT && window.innerWidth < TABLET_MAX_BREAKPOINT;
    }

    function setSidebarCookie(expanded) {
        document.cookie = 'sidebarExpanded=' + (expanded ? '1' : '0') + ';path=/;max-age=31536000;SameSite=Lax';
    }

    function updateToggleAria() {
        if (!sidebar || !toggleBtn) {
            return;
        }
        var expanded = sidebar.classList.contains('expanded');
        toggleBtn.setAttribute('aria-expanded', expanded ? 'true' : 'false');
        toggleBtn.title = expanded ? 'Свернуть меню' : 'Развернуть меню';
    }

    function removeSidebarTooltip() {
        if (activeTooltip) {
            activeTooltip.remove();
            activeTooltip = null;
        }
        activeTooltipTarget = null;
    }

    function showSidebarTooltip(link) {
        if (!sidebar || !link || sidebar.classList.contains('expanded') || isMobileViewport()) {
            return;
        }
        var textEl = link.querySelector('.sidebar-nav__text');
        var label = (textEl && textEl.textContent.trim()) || link.getAttribute('title') || '';
        if (!label) {
            return;
        }
        if (activeTooltipTarget === link && activeTooltip) {
            return;
        }
        removeSidebarTooltip();
        var rect = link.getBoundingClientRect();
        var tooltip = document.createElement('div');
        tooltip.className = 'sidebar-tooltip';
        tooltip.setAttribute('role', 'tooltip');
        tooltip.textContent = label;
        tooltip.style.top = Math.round(rect.top + rect.height / 2 - 14) + 'px';
        document.body.appendChild(tooltip);
        activeTooltip = tooltip;
        activeTooltipTarget = link;
    }

    /* ======================================================================
       1. Сайдбар: состояние cookie/localStorage, tablet-режим, тултипы (a11y)
       ====================================================================== */
    if (sidebar && toggleBtn) {
        var hasCookie = /\bsidebarExpanded=/.test(document.cookie);
        var stored = null;
        try {
            stored = window.localStorage ? window.localStorage.getItem('sidebarExpanded') : null;
        } catch (e) {
            stored = null;
        }

        if (!hasCookie) {
            if (stored === 'false' || (stored === null && isTabletViewport())) {
                sidebar.classList.remove('expanded');
                if (stored === 'false') {
                    setSidebarCookie(false);
                }
            } else {
                sidebar.classList.add('expanded');
                setSidebarCookie(true);
            }
        }

        updateToggleAria();

        toggleBtn.addEventListener('click', function () {
            removeSidebarTooltip();
            sidebar.classList.toggle('expanded');
            var expanded = sidebar.classList.contains('expanded');
            try {
                if (window.localStorage) {
                    window.localStorage.setItem('sidebarExpanded', expanded ? 'true' : 'false');
                }
            } catch (e) {
                // ignore storage errors
            }
            setSidebarCookie(expanded);
            updateToggleAria();
        });

        sidebar.addEventListener('mouseover', function (e) {
            var link = e.target && e.target.closest ? e.target.closest('.sidebar-nav__link') : null;
            if (!link) {
                return;
            }
            showSidebarTooltip(link);
        });

        sidebar.addEventListener('mouseout', function (e) {
            if (!activeTooltipTarget) {
                return;
            }
            var related = e.relatedTarget;
            if (!related || !activeTooltipTarget.contains(related)) {
                removeSidebarTooltip();
            }
        });

        sidebar.addEventListener('mouseleave', removeSidebarTooltip);

        // Доступность с клавиатуры: показываем подсказку при focusin на пункте свёрнутого меню
        sidebar.addEventListener('focusin', function (e) {
            var link = e.target && e.target.closest ? e.target.closest('.sidebar-nav__link') : null;
            if (!link) {
                return;
            }
            showSidebarTooltip(link);
        });

        sidebar.addEventListener('focusout', function (e) {
            if (!activeTooltipTarget) {
                return;
            }
            var related = e.relatedTarget;
            if (!related || !activeTooltipTarget.contains(related)) {
                removeSidebarTooltip();
            }
        });
    }

    /* ======================================================================
       2. Мобильный off-canvas drawer (<768px)
       ====================================================================== */
    function closeMobileSidebar(returnFocus) {
        if (!sidebar) {
            return;
        }
        var wasOpen = sidebar.classList.contains('sidebar--mobile-open');
        sidebar.classList.remove('sidebar--mobile-open');
        document.body.classList.remove('sidebar-mobile-lock');
        if (sidebarBackdrop) {
            sidebarBackdrop.hidden = true;
        }
        if (mobileMenuBtn) {
            mobileMenuBtn.setAttribute('aria-expanded', 'false');
            if (returnFocus && wasOpen) {
                mobileMenuBtn.focus();
            }
        }
    }

    function openMobileSidebar() {
        if (!sidebar) {
            return;
        }
        removeSidebarTooltip();
        sidebar.classList.add('sidebar--mobile-open');
        document.body.classList.add('sidebar-mobile-lock');
        if (sidebarBackdrop) {
            sidebarBackdrop.hidden = false;
        }
        if (mobileMenuBtn) {
            mobileMenuBtn.setAttribute('aria-expanded', 'true');
        }
        var focusTarget = mobileCloseBtn || sidebar.querySelector('.sidebar-nav__link');
        if (focusTarget && typeof focusTarget.focus === 'function') {
            focusTarget.focus();
        }
    }

    if (mobileMenuBtn && sidebar) {
        mobileMenuBtn.addEventListener('click', function () {
            if (sidebar.classList.contains('sidebar--mobile-open')) {
                closeMobileSidebar(true);
            } else {
                openMobileSidebar();
            }
        });
    }

    if (mobileCloseBtn) {
        mobileCloseBtn.addEventListener('click', function () {
            closeMobileSidebar(true);
        });
    }

    if (sidebarBackdrop) {
        sidebarBackdrop.addEventListener('click', function () {
            closeMobileSidebar(true);
        });
    }

    if (sidebar) {
        sidebar.addEventListener('click', function (e) {
            if (!isMobileViewport()) {
                return;
            }
            var navLink = e.target && e.target.closest ? e.target.closest('.sidebar-nav__link') : null;
            if (navLink) {
                closeMobileSidebar(false);
            }
        });
    }

    /* ======================================================================
       3. Поповер профиля в футере сайдбара + подтверждение выхода IASConfirm
       ====================================================================== */
    var profileBtn = document.getElementById('sidebarProfileBtn');
    var profilePopover = document.getElementById('sidebarProfilePopover');

    function isProfilePopoverOpen() {
        return !!(profilePopover && !profilePopover.hidden);
    }

    function positionProfilePopover() {
        if (!profileBtn || !profilePopover || profilePopover.hidden) {
            return;
        }
        var btnRect = profileBtn.getBoundingClientRect();
        var popWidth = profilePopover.offsetWidth || 248;
        var popHeight = profilePopover.offsetHeight || 280;
        var margin = 8;
        var collapsedDesktop = sidebar && !sidebar.classList.contains('expanded') && !isMobileViewport();

        var left;
        var top;

        if (collapsedDesktop) {
            left = btnRect.right + margin;
            top = Math.max(margin, Math.min(window.innerHeight - popHeight - margin, btnRect.bottom - popHeight));
        } else {
            left = Math.max(margin, Math.min(window.innerWidth - popWidth - margin, btnRect.left));
            top = btnRect.top - popHeight - margin;
            if (top < margin) {
                top = Math.max(margin, window.innerHeight - popHeight - margin);
            }
        }

        profilePopover.style.left = Math.round(left) + 'px';
        profilePopover.style.top = Math.round(top) + 'px';
    }

    function closeProfilePopover(returnFocus) {
        if (!profilePopover || profilePopover.hidden) {
            return;
        }
        profilePopover.hidden = true;
        if (profileBtn) {
            profileBtn.setAttribute('aria-expanded', 'false');
            if (returnFocus) {
                profileBtn.focus();
            }
        }
    }

    function openProfilePopover() {
        if (!profilePopover || !profileBtn) {
            return;
        }
        removeSidebarTooltip();
        profilePopover.hidden = false;
        profileBtn.setAttribute('aria-expanded', 'true');
        positionProfilePopover();
        var firstItem = profilePopover.querySelector('a, button:not([disabled])');
        if (firstItem && typeof firstItem.focus === 'function') {
            firstItem.focus();
        }
    }

    if (profileBtn && profilePopover) {
        profileBtn.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (isProfilePopoverOpen()) {
                closeProfilePopover(false);
            } else {
                openProfilePopover();
            }
        });

        document.addEventListener('click', function (e) {
            if (!isProfilePopoverOpen()) {
                return;
            }
            var target = e.target;
            if (profilePopover.contains(target) || profileBtn.contains(target)) {
                return;
            }
            closeProfilePopover(false);
        });
    }

    // Подтверждение выхода из системы через window.IASConfirm (POST с CSRF)
    var logoutForm = document.getElementById('sidebarLogoutForm');
    if (logoutForm) {
        var logoutConfirmed = false;
        logoutForm.addEventListener('submit', function (e) {
            if (logoutConfirmed) {
                return;
            }
            if (typeof window.IASConfirm !== 'function') {
                return;
            }
            e.preventDefault();
            closeProfilePopover(false);
            window.IASConfirm({
                title: 'Выход из системы',
                message: 'Вы действительно хотите выйти из учётной записи?',
                confirmText: 'Выйти',
                cancelText: 'Отмена',
                variant: 'warning',
            }).then(function (confirmed) {
                if (confirmed) {
                    logoutConfirmed = true;
                    logoutForm.submit();
                }
            });
        });
    }

    // Глобальный обработчик Escape и resize для тултипа, поповера и мобильного drawer
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') {
            return;
        }
        removeSidebarTooltip();
        if (isProfilePopoverOpen()) {
            e.preventDefault();
            closeProfilePopover(true);
            return;
        }
        if (sidebar && sidebar.classList.contains('sidebar--mobile-open')) {
            e.preventDefault();
            closeMobileSidebar(true);
        }
    });

    window.addEventListener('resize', function () {
        removeSidebarTooltip();
        if (!isMobileViewport() && sidebar && sidebar.classList.contains('sidebar--mobile-open')) {
            closeMobileSidebar(false);
        }
        if (isProfilePopoverOpen()) {
            positionProfilePopover();
        }
    });

    /* ======================================================================
       4. Индикатор фоновой синхронизации ([data-ias-sync-badge])
       ====================================================================== */
    var syncRetryTimer = null;

    function clearSyncRetryTimer() {
        if (syncRetryTimer) {
            window.clearInterval(syncRetryTimer);
            syncRetryTimer = null;
        }
    }

    function formatSyncTime(isoString) {
        if (!isoString) {
            return '';
        }
        var dt = new Date(isoString);
        if (isNaN(dt.getTime())) {
            return '';
        }
        var hh = String(dt.getHours()).padStart(2, '0');
        var mm = String(dt.getMinutes()).padStart(2, '0');
        var ss = String(dt.getSeconds()).padStart(2, '0');
        return hh + ':' + mm + ':' + ss;
    }

    function renderSyncBadge(badge, stateClass, text, titleText, showDot) {
        badge.hidden = false;
        badge.className = 'ias-sync-badge ' + stateClass;
        badge.setAttribute('title', titleText || '');
        badge.textContent = '';

        if (showDot) {
            var dot = document.createElement('span');
            dot.className = 'ias-sync-badge__dot';
            dot.setAttribute('aria-hidden', 'true');
            badge.appendChild(dot);
        }

        var label = document.createElement('span');
        label.className = 'ias-sync-badge__text';
        label.textContent = text;
        badge.appendChild(label);
    }

    function handleSyncStatusEvent(event) {
        var detail = (event && event.detail) || {};
        var badges = document.querySelectorAll('[data-ias-sync-badge]');
        if (!badges.length) {
            return;
        }

        clearSyncRetryTimer();

        if (detail.ok) {
            var timeLabel = formatSyncTime(detail.lastSyncAt);
            var okTitle = timeLabel ? ('Данные актуальны (обновлено в ' + timeLabel + ')') : 'Данные актуальны';
            for (var i = 0; i < badges.length; i++) {
                renderSyncBadge(badges[i], 'ias-sync-badge--ok', 'Актуально', okTitle, true);
            }
            return;
        }

        var consecutiveErrors = parseInt(detail.consecutiveErrors, 10) || 1;
        var errorClass = consecutiveErrors >= 2 ? 'ias-sync-badge--error' : 'ias-sync-badge--warn';
        var remainingSec = Math.max(1, Math.round((Number(detail.intervalMs) || 10000) / 1000));
        var errTitle = detail.error ? String(detail.error) : 'Нет связи с сервером';

        function updateRetryBadges() {
            var msg = '⚠ Нет связи, повтор через ' + remainingSec + 'с';
            for (var j = 0; j < badges.length; j++) {
                renderSyncBadge(badges[j], errorClass, msg, errTitle, false);
            }
        }

        updateRetryBadges();

        syncRetryTimer = window.setInterval(function () {
            if (remainingSec > 1) {
                remainingSec -= 1;
                updateRetryBadges();
            } else {
                clearSyncRetryTimer();
            }
        }, 1000);
    }

    window.addEventListener('ias:sync-status', handleSyncStatusEvent);

    /* ======================================================================
       5. Автозапуск быстрого действия из ?ias_action=... (+ Создать / Ctrl+K)
       ====================================================================== */
    try {
        var params = new URLSearchParams(window.location.search);
        var quickAction = params.get('ias_action');
        if (quickAction) {
            var triggerSelector = null;
            if (quickAction === 'create') {
                triggerSelector = '[data-arm-create-open], [data-delivery-create-open], [data-user-create-open], [data-bs-target="#inventoryCreateModal"]';
            } else if (quickAction === 'issue-kit') {
                triggerSelector = '#btnIssueKit';
            }

            if (triggerSelector) {
                window.setTimeout(function () {
                    var btn = document.querySelector(triggerSelector);
                    if (btn && typeof btn.click === 'function') {
                        btn.click();
                    }
                    params.delete('ias_action');
                    var cleanSearch = params.toString();
                    var nextUrl = window.location.pathname + (cleanSearch ? '?' + cleanSearch : '') + window.location.hash;
                    if (window.history && typeof window.history.replaceState === 'function') {
                        window.history.replaceState(null, '', nextUrl);
                    }
                }, 180);
            }
        }
    } catch (e) {
        // Игнорируем в браузерах без URLSearchParams
    }
});
