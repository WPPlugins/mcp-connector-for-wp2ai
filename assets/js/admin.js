/* wp2ai Connector — admin screen script. Enqueued by WP2AI_Admin::enqueue_admin_assets() */
/*
 * "Copy" buttons (.wp2ai-copy): copy their data-copy value to the clipboard,
 * then show data-copied-label for two seconds. The buttons are rendered
 * hidden and shown here, so a page without this script keeps only the
 * address, still selectable in one click.
 *
 * The Clipboard API needs a secure context (HTTPS or localhost): elsewhere,
 * or when it is refused, a hidden textarea is copied instead. When both
 * fail, the address itself is selected for a manual copy.
 */
(function () {
    'use strict';

    var buttons = document.querySelectorAll('.wp2ai-copy');

    function legacyCopy(text) {
        var area = document.createElement('textarea');
        var copied = false;

        area.value = text;
        area.setAttribute('readonly', '');
        area.style.position = 'fixed';
        area.style.top = '0';
        area.style.opacity = '0';
        document.body.appendChild(area);
        area.select();
        try {
            copied = document.execCommand('copy');
        } catch (e) {
            copied = false;
        }
        document.body.removeChild(area);
        return copied;
    }

    function selectAddress(button) {
        var code = button.parentNode ? button.parentNode.querySelector('.wp2ai-mcp-url') : null;
        var range;

        if (!code || !window.getSelection || !document.createRange) {
            return;
        }
        range = document.createRange();
        range.selectNodeContents(code);
        window.getSelection().removeAllRanges();
        window.getSelection().addRange(range);
    }

    Array.prototype.forEach.call(buttons, function (button) {
        var label = button.textContent;
        var timer = null;

        function copied() {
            button.textContent = button.getAttribute('data-copied-label') || label;
            window.clearTimeout(timer);
            timer = window.setTimeout(function () {
                button.textContent = label;
            }, 2000);
        }

        function fallback(text) {
            if (legacyCopy(text)) {
                copied();
            } else {
                selectAddress(button);
            }
        }

        button.addEventListener('click', function () {
            var text = button.getAttribute('data-copy') || '';

            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text).then(copied, function () {
                    fallback(text);
                });
            } else {
                fallback(text);
            }
        });

        button.hidden = false;
    });
}());
