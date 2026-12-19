/**
 * ИАС УТС — Единый доступный правый Slide-over Drawer (window.IASDrawer).
 * Поддерживает загрузку по URL (с skeleton loading и error/retry),
 * вставку готового HTML, управление фокусом, Esc и клик по backdrop.
 */
(function () {
    'use strict';

    var backdropEl = null;
    var drawerEl = null;
    var titleEl = null;
    var subtitleEl = null;
    var bodyEl = null;
    var footerEl = null;
    var closeBtnEl = null;

    var openState = false;
    var previouslyFocused = null;
    var prevBodyOverflow = '';
    var currentOptions = null;
    var activeController = null;
    var loadSeq = 0;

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

    function getFocusableElements(container) {
        if (!container) {
            return [];
        }
        var selector = [
            'a[href]',
            'button:not([disabled])',
            'input:not([disabled]):not([type="hidden"])',
            'select:not([disabled])',
            'textarea:not([disabled])',
            '[tabindex]:not([tabindex="-1"])'
        ].join(', ');
        return Array.prototype.slice.call(container.querySelectorAll(selector)).filter(function (el) {
            return el.offsetParent !== null;
        });
    }

    function normalizeWidth(width) {
        if (width == null || width === '') {
            return '600px';
        }
        if (typeof width === 'number' && isFinite(width) && width > 0) {
            return width + 'px';
        }
        return String(width);
    }

    function buildSkeletonHtml() {
        return ''
            + '<div class="ias-drawer__loading" aria-busy="true" aria-label="Загрузка содержимого">'
            + '  <span class="ias-skeleton ias-skeleton--title"></span>'
            + '  <span class="ias-skeleton ias-skeleton--line"></span>'
            + '  <span class="ias-skeleton ias-skeleton--line ias-skeleton--short"></span>'
            + '  <span class="ias-skeleton ias-skeleton--block"></span>'
            + '  <span class="ias-skeleton ias-skeleton--line"></span>'
            + '  <span class="ias-skeleton ias-skeleton--line ias-skeleton--short"></span>'
            + '</div>';
    }

    function buildErrorHtml(message) {
        return ''
            + '<div class="ias-drawer__error" role="alert">'
            + '  <i class="fas fa-circle-exclamation ias-drawer__error-icon" aria-hidden="true"></i>'
            + '  <h3 class="ias-drawer__error-title">Не удалось загрузить данные</h3>'
            + '  <p class="ias-drawer__error-msg">' + escapeText(message || 'Проверьте соединение и повторите попытку.') + '</p>'
            + '  <button type="button" class="btn btn-primary btn-sm" data-ias-drawer-retry>'
            + '    <i class="fas fa-arrows-rotate" aria-hidden="true"></i> Повторить'
            + '  </button>'
            + '</div>';
    }

    function ensureDom() {
        if (backdropEl && document.body.contains(backdropEl)) {
            return;
        }

        backdropEl = document.createElement('div');
        backdropEl.className = 'ias-drawer-backdrop';
        backdropEl.setAttribute('role', 'presentation');
        backdropEl.hidden = true;

        drawerEl = document.createElement('aside');
        drawerEl.className = 'ias-drawer';
        drawerEl.setAttribute('role', 'dialog');
        drawerEl.setAttribute('aria-modal', 'true');
        drawerEl.setAttribute('aria-labelledby', 'iasDrawerTitle');
        drawerEl.setAttribute('tabindex', '-1');

        var header = document.createElement('div');
        header.className = 'ias-drawer__header';

        var heading = document.createElement('div');
        heading.className = 'ias-drawer__heading';

        titleEl = document.createElement('h2');
        titleEl.className = 'ias-drawer__title';
        titleEl.id = 'iasDrawerTitle';

        subtitleEl = document.createElement('p');
        subtitleEl.className = 'ias-drawer__subtitle';
        subtitleEl.id = 'iasDrawerSubtitle';
        subtitleEl.hidden = true;

        heading.appendChild(titleEl);
        heading.appendChild(subtitleEl);

        closeBtnEl = document.createElement('button');
        closeBtnEl.type = 'button';
        closeBtnEl.className = 'ias-drawer__close';
        closeBtnEl.setAttribute('aria-label', 'Закрыть панель');
        closeBtnEl.setAttribute('title', 'Закрыть (Esc)');
        closeBtnEl.innerHTML = '<i class="fas fa-xmark" aria-hidden="true"></i>';

        header.appendChild(heading);
        header.appendChild(closeBtnEl);

        bodyEl = document.createElement('div');
        bodyEl.className = 'ias-drawer__body';

        footerEl = document.createElement('div');
        footerEl.className = 'ias-drawer__footer';
        footerEl.hidden = true;

        drawerEl.appendChild(header);
        drawerEl.appendChild(bodyEl);
        drawerEl.appendChild(footerEl);
        backdropEl.appendChild(drawerEl);
        document.body.appendChild(backdropEl);

        closeBtnEl.addEventListener('click', function () {
            close();
        });

        backdropEl.addEventListener('click', function (event) {
            if (event.target === backdropEl) {
                close();
            }
        });

        bodyEl.addEventListener('click', function (event) {
            var retryBtn = event.target && event.target.closest
                ? event.target.closest('[data-ias-drawer-retry]')
                : null;
            if (retryBtn) {
                event.preventDefault();
                reload();
            }
        });
    }

    function executeEmbeddedScripts(container) {
        if (!container) {
            return;
        }
        var scripts = Array.prototype.slice.call(container.querySelectorAll('script'));
        scripts.forEach(function (oldScript) {
            var type = (oldScript.getAttribute('type') || '').trim().toLowerCase();
            if (type && type !== 'text/javascript' && type !== 'application/javascript' && type !== 'module') {
                return;
            }
            var newScript = document.createElement('script');
            for (var i = 0; i < oldScript.attributes.length; i++) {
                var attr = oldScript.attributes[i];
                newScript.setAttribute(attr.name, attr.value);
            }
            if (!oldScript.src) {
                newScript.textContent = oldScript.textContent || '';
            }
            if (oldScript.parentNode) {
                oldScript.parentNode.replaceChild(newScript, oldScript);
            }
        });
    }

    function hasHigherOverlay() {
        return !!(
            document.querySelector('.ias-confirm-backdrop')
            || document.querySelector('.ias-cmdk-backdrop:not([hidden])')
        );
    }

    function onDocumentKeyDown(event) {
        if (!openState) {
            return;
        }
        if (hasHigherOverlay()) {
            return;
        }
        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            close();
            return;
        }
        if (event.key === 'Tab' && drawerEl) {
            var focusables = getFocusableElements(drawerEl);
            if (!focusables.length) {
                event.preventDefault();
                drawerEl.focus();
                return;
            }
            var first = focusables[0];
            var last = focusables[focusables.length - 1];
            if (event.shiftKey) {
                if (document.activeElement === first || !drawerEl.contains(document.activeElement)) {
                    event.preventDefault();
                    last.focus();
                }
            } else if (document.activeElement === last || !drawerEl.contains(document.activeElement)) {
                event.preventDefault();
                first.focus();
            }
        }
    }

    function setTitle(title, subtitle) {
        ensureDom();
        titleEl.textContent = title != null ? String(title) : '';
        if (subtitle != null && String(subtitle).trim() !== '') {
            subtitleEl.textContent = String(subtitle);
            subtitleEl.hidden = false;
            drawerEl.setAttribute('aria-describedby', 'iasDrawerSubtitle');
        } else {
            subtitleEl.textContent = '';
            subtitleEl.hidden = true;
            drawerEl.removeAttribute('aria-describedby');
        }
    }

    function setBody(content, opts) {
        ensureDom();
        var options = opts || {};
        bodyEl.innerHTML = '';
        if (content instanceof Node) {
            bodyEl.appendChild(content);
        } else if (content != null) {
            bodyEl.innerHTML = String(content);
        }
        if (options.runScripts !== false) {
            executeEmbeddedScripts(bodyEl);
        }
        bodyEl.scrollTop = 0;
    }

    function setFooter(content) {
        ensureDom();
        footerEl.innerHTML = '';
        if (content instanceof Node) {
            footerEl.appendChild(content);
            footerEl.hidden = false;
            return;
        }
        var html = content != null ? String(content).trim() : '';
        if (html !== '') {
            footerEl.innerHTML = html;
            footerEl.hidden = false;
        } else {
            footerEl.hidden = true;
        }
    }

    function abortInFlight() {
        if (activeController && typeof activeController.abort === 'function') {
            try {
                activeController.abort();
            } catch (e) {
                // ignore
            }
        }
        activeController = null;
    }

    function loadUrl(url, opts) {
        if (!url) {
            return;
        }
        abortInFlight();
        var seq = ++loadSeq;
        setBody(buildSkeletonHtml(), { runScripts: false });

        var fetchOpts = {
            method: 'GET',
            credentials: 'same-origin',
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                Accept: 'text/html, application/json;q=0.9, */*;q=0.8'
            }
        };

        if (typeof AbortController !== 'undefined') {
            activeController = new AbortController();
            fetchOpts.signal = activeController.signal;
        }

        fetch(url, fetchOpts)
            .then(function (response) {
                if (!response.ok) {
                    throw new Error('Ошибка сервера (HTTP ' + response.status + ')');
                }
                var ct = (response.headers.get('Content-Type') || '').toLowerCase();
                if (ct.indexOf('application/json') !== -1) {
                    return response.json().then(function (json) {
                        if (json && typeof json.html === 'string') {
                            return json.html;
                        }
                        if (json && typeof json.content === 'string') {
                            return json.content;
                        }
                        if (json && json.message) {
                            throw new Error(json.message);
                        }
                        return '<pre class="ias-audit-json">' + escapeText(JSON.stringify(json, null, 2)) + '</pre>';
                    });
                }
                return response.text();
            })
            .then(function (html) {
                if (seq !== loadSeq || !openState) {
                    return;
                }
                activeController = null;
                setBody(html, { runScripts: true });
                notifyLoaded(opts, url);
            })
            .catch(function (err) {
                if (err && err.name === 'AbortError') {
                    return;
                }
                if (seq !== loadSeq || !openState) {
                    return;
                }
                activeController = null;
                setBody(buildErrorHtml(err && err.message ? err.message : ''), { runScripts: false });
            });
    }

    function notifyLoaded(opts, url) {
        var payload = {
            drawer: drawerEl,
            body: bodyEl,
            footer: footerEl,
            url: url || null
        };
        if (opts && typeof opts.onLoaded === 'function') {
            try {
                opts.onLoaded(payload);
            } catch (e) {
                console.error('IASDrawer onLoaded error:', e);
            }
        }
        try {
            document.dispatchEvent(new CustomEvent('ias:drawer-loaded', { detail: payload }));
        } catch (e) {
            // ignore
        }
    }

    function open(options) {
        var opts = (options && typeof options === 'object') ? options : {};
        ensureDom();

        if (!openState) {
            previouslyFocused = document.activeElement;
            prevBodyOverflow = document.body.style.overflow;
            document.body.style.overflow = 'hidden';
            document.addEventListener('keydown', onDocumentKeyDown, true);
        }

        currentOptions = opts;
        openState = true;

        drawerEl.style.width = normalizeWidth(opts.width);
        setTitle(opts.title || '', opts.subtitle || '');
        setFooter(opts.footerHtml || '');

        backdropEl.hidden = false;
        // Принудительный reflow для плавной CSS-анимации выезда
        void backdropEl.offsetWidth;
        backdropEl.classList.add('is-open');

        if (opts.url) {
            loadUrl(opts.url, opts);
        } else {
            abortInFlight();
            setBody(opts.html != null ? opts.html : '', { runScripts: true });
            notifyLoaded(opts, null);
        }

        window.requestAnimationFrame(function () {
            if (!openState || !drawerEl) {
                return;
            }
            if (closeBtnEl && typeof closeBtnEl.focus === 'function') {
                closeBtnEl.focus();
            } else {
                drawerEl.focus();
            }
        });

        try {
            document.dispatchEvent(new CustomEvent('ias:drawer-opened', { detail: { drawer: drawerEl } }));
        } catch (e) {
            // ignore
        }

        return window.IASDrawer;
    }

    function close() {
        if (!openState) {
            return;
        }
        openState = false;
        loadSeq++;
        abortInFlight();
        document.removeEventListener('keydown', onDocumentKeyDown, true);

        var onCloseCb = currentOptions && typeof currentOptions.onClose === 'function'
            ? currentOptions.onClose
            : null;
        currentOptions = null;

        document.body.style.overflow = prevBodyOverflow;

        if (backdropEl) {
            backdropEl.classList.remove('is-open');
            var el = backdropEl;
            window.setTimeout(function () {
                if (!openState && el) {
                    el.hidden = true;
                }
            }, 220);
        }

        var restoreTarget = previouslyFocused;
        previouslyFocused = null;
        if (restoreTarget && typeof restoreTarget.focus === 'function') {
            try {
                restoreTarget.focus();
            } catch (e) {
                // Элемент мог быть удалён из DOM
            }
        }

        if (onCloseCb) {
            try {
                onCloseCb();
            } catch (e) {
                console.error('IASDrawer onClose error:', e);
            }
        }

        try {
            document.dispatchEvent(new CustomEvent('ias:drawer-closed'));
        } catch (e) {
            // ignore
        }
    }

    function reload() {
        if (!openState || !currentOptions || !currentOptions.url) {
            return;
        }
        loadUrl(currentOptions.url, currentOptions);
    }

    function isOpen() {
        return openState;
    }

    window.IASDrawer = {
        open: open,
        close: close,
        setTitle: setTitle,
        setBody: setBody,
        setFooter: setFooter,
        reload: reload,
        isOpen: isOpen
    };
})();
