(function () {
    'use strict';

    function initCopyButtons() {
        document.addEventListener('click', function (event) {
            var trigger = event.target.closest('[data-copy-target], [data-copy-text]');
            if (!trigger) {
                return;
            }

            var text = trigger.getAttribute('data-copy-text');
            if (text === null) {
                var targetId = trigger.getAttribute('data-copy-target');
                var target = targetId ? document.getElementById(targetId) : null;
                if (!target) {
                    return;
                }
                text = 'value' in target ? String(target.value) : String(target.textContent || '');
            }

            if (!navigator.clipboard || typeof navigator.clipboard.writeText !== 'function') {
                return;
            }

            var originalLabel = trigger.textContent;
            navigator.clipboard.writeText(text).then(function () {
                trigger.textContent = trigger.getAttribute('data-copied-label') || 'Copied';
                window.setTimeout(function () {
                    trigger.textContent = originalLabel;
                }, 1800);
            });
        });
    }

    function initRepeaters() {
        document.addEventListener('click', function (event) {
            var addButton = event.target.closest('[data-repeater-add]');
            if (addButton) {
                var container = addButton.closest('[data-repeater]');
                if (!container) {
                    return;
                }

                var list = container.querySelector('[data-repeater-list]');
                var template = container.querySelector('template[data-repeater-template]');
                if (!list || !template) {
                    return;
                }

                var maxAttr = container.getAttribute('data-repeater-max');
                var maxRows = maxAttr ? parseInt(maxAttr, 10) : 0;
                if (maxRows > 0 && list.querySelectorAll('[data-repeater-row]').length >= maxRows) {
                    return;
                }

                var fragment = template.content.cloneNode(true);
                list.appendChild(fragment);
                return;
            }

            var removeButton = event.target.closest('[data-repeater-remove]');
            if (removeButton) {
                var row = removeButton.closest('[data-repeater-row]');
                if (row && row.parentNode) {
                    row.parentNode.removeChild(row);
                }
            }
        });
    }

    function initConfirmPrompts() {
        document.addEventListener('submit', function (event) {
            var form = event.target;
            if (!(form instanceof HTMLFormElement)) {
                return;
            }

            var message = form.getAttribute('data-confirm');
            if (message && !window.confirm(message)) {
                event.preventDefault();
            }
        });

        document.addEventListener('click', function (event) {
            var button = event.target.closest('button[data-confirm], a[data-confirm]');
            if (!button) {
                return;
            }

            var message = button.getAttribute('data-confirm');
            if (message && !window.confirm(message)) {
                event.preventDefault();
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            initCopyButtons();
            initRepeaters();
            initConfirmPrompts();
        });
    } else {
        initCopyButtons();
        initRepeaters();
        initConfirmPrompts();
    }
})();
