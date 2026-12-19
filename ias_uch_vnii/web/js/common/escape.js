/**
 * Единая функция HTML-экранирования для защиты от Stored/DOM XSS.
 * Экранирует символы &, <, >, ", '.
 */
(function(global) {
    'use strict';

    var HTML_ESCAPE_MAP = {
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#39;',
    };

    function escapeHtml(value) {
        if (value === null || value === undefined) {
            return '';
        }
        return String(value).replace(/[&<>"']/g, function(ch) {
            return HTML_ESCAPE_MAP[ch];
        });
    }

    global.escapeHtml = escapeHtml;
})(window);
