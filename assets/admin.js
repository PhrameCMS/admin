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

    function initBulkSelection() {
        document.addEventListener('change', function (event) {
            var target = event.target;
            if (!(target instanceof HTMLInputElement) || target.type !== 'checkbox') {
                return;
            }

            var selectAllFormId = target.getAttribute('data-bulk-select-all');
            if (selectAllFormId) {
                var items = document.querySelectorAll('input[data-bulk-item="' + selectAllFormId + '"]');
                for (var i = 0; i < items.length; i++) {
                    if (items[i] instanceof HTMLInputElement) {
                        items[i].checked = target.checked;
                    }
                }
                return;
            }

            var itemFormId = target.getAttribute('data-bulk-item');
            if (itemFormId) {
                var master = document.querySelector('input[data-bulk-select-all="' + itemFormId + '"]');
                if (!(master instanceof HTMLInputElement)) {
                    return;
                }

                var checkboxes = document.querySelectorAll('input[data-bulk-item="' + itemFormId + '"]');
                var checkedCount = 0;
                for (var j = 0; j < checkboxes.length; j++) {
                    if (checkboxes[j] instanceof HTMLInputElement && checkboxes[j].checked) {
                        checkedCount++;
                    }
                }

                master.checked = checkboxes.length > 0 && checkedCount === checkboxes.length;
                master.indeterminate = checkedCount > 0 && checkedCount < checkboxes.length;
            }
        });

        document.addEventListener('submit', function (event) {
            var form = event.target;
            if (!(form instanceof HTMLFormElement)) {
                return;
            }

            var deletePrompt = form.getAttribute('data-bulk-confirm-delete');
            if (!deletePrompt) {
                return;
            }

            var actionField = form.querySelector('select[name="action"]');
            if (actionField instanceof HTMLSelectElement && actionField.value === 'delete') {
                if (!window.confirm(deletePrompt)) {
                    event.preventDefault();
                }
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            initCopyButtons();
            initRepeaters();
            initConfirmPrompts();
            initBulkSelection();
        });
    } else {
        initCopyButtons();
        initRepeaters();
        initConfirmPrompts();
        initBulkSelection();
    }
})();
