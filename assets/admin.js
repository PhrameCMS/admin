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

    function revealMarkdownToolbars(root) {
        var toolbars = root.querySelectorAll('[data-markdown-toolbar]');
        for (var i = 0; i < toolbars.length; i += 1) {
            toolbars[i].hidden = false;
        }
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
                var addedRow = fragment.querySelector('[data-repeater-row]');
                revealMarkdownToolbars(fragment);
                revealJsonToolbars(fragment);
                revealColorControls(fragment);
                list.appendChild(fragment);
                if (addedRow && typeof window.CustomEvent === 'function') {
                    addedRow.dispatchEvent(new window.CustomEvent('phrame:repeater-row-added', {
                        bubbles: true,
                        detail: { container: container, row: addedRow }
                    }));
                }
                return;
            }

            var removeButton = event.target.closest('[data-repeater-remove]');
            if (removeButton) {
                var row = removeButton.closest('[data-repeater-row]');
                var removeContainer = removeButton.closest('[data-repeater]');
                if (row && row.parentNode) {
                    row.parentNode.removeChild(row);
                    if (removeContainer && typeof window.CustomEvent === 'function') {
                        removeContainer.dispatchEvent(new window.CustomEvent('phrame:repeater-row-removed', {
                            bubbles: true,
                            detail: { container: removeContainer }
                        }));
                    }
                }
            }
        });
    }

    var RAIL_STORAGE_KEY = 'phrame_admin_rail_collapsed';
    var confirmBypassTarget = null;
    var pendingConfirm = null;

    function readRailCollapsedPreference() {
        try {
            return window.localStorage && window.localStorage.getItem(RAIL_STORAGE_KEY) === '1';
        } catch (err) {
            return false;
        }
    }

    function writeRailCollapsedPreference(collapsed) {
        try {
            if (window.localStorage) {
                window.localStorage.setItem(RAIL_STORAGE_KEY, collapsed ? '1' : '0');
            }
        } catch (err) {
            // Ignore storage errors (private browsing / restricted storage)
        }
    }

    function initSidebarShell() {
        var shell = document.querySelector('[data-admin-shell]');
        if (!shell) {
            return;
        }

        var sidebar = shell.querySelector('[data-admin-sidebar]');
        var railToggle = shell.querySelector('[data-sidebar-rail-toggle]');
        var drawerToggle = shell.querySelector('[data-sidebar-drawer-toggle]');
        var drawerClose = shell.querySelector('[data-sidebar-drawer-close]');
        var backdrop = shell.querySelector('[data-sidebar-drawer-backdrop]');

        if (railToggle) {
            railToggle.hidden = false;
            var setRailCollapsed = function (collapsed) {
                shell.classList.toggle('is-rail-collapsed', collapsed);
                railToggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
                var label = collapsed ? 'Expand sidebar' : 'Collapse sidebar';
                railToggle.setAttribute('aria-label', label);
                railToggle.setAttribute('title', label);
            };

            setRailCollapsed(readRailCollapsedPreference());

            railToggle.addEventListener('click', function () {
                var next = !shell.classList.contains('is-rail-collapsed');
                setRailCollapsed(next);
                writeRailCollapsedPreference(next);
            });
        }

        if (drawerToggle) {
            drawerToggle.hidden = false;
        }
        if (drawerClose) {
            drawerClose.hidden = false;
        }

        var closeDrawer = function (returnFocus) {
            if (!shell.classList.contains('is-drawer-open')) {
                return;
            }

            shell.classList.remove('is-drawer-open');
            document.body.classList.remove('admin-drawer-open');
            if (drawerToggle) {
                drawerToggle.setAttribute('aria-expanded', 'false');
                if (returnFocus && typeof drawerToggle.focus === 'function') {
                    drawerToggle.focus();
                }
            }
        };

        var openDrawer = function () {
            shell.classList.add('is-drawer-open');
            document.body.classList.add('admin-drawer-open');
            if (drawerToggle) {
                drawerToggle.setAttribute('aria-expanded', 'true');
            }
            if (drawerClose && typeof drawerClose.focus === 'function') {
                drawerClose.focus();
            } else if (sidebar) {
                var firstLink = sidebar.querySelector('a, button');
                if (firstLink && typeof firstLink.focus === 'function') {
                    firstLink.focus();
                }
            }
        };

        if (drawerToggle) {
            drawerToggle.addEventListener('click', function () {
                if (shell.classList.contains('is-drawer-open')) {
                    closeDrawer(true);
                } else {
                    openDrawer();
                }
            });
        }

        if (drawerClose) {
            drawerClose.addEventListener('click', function () {
                closeDrawer(true);
            });
        }

        if (backdrop) {
            backdrop.addEventListener('click', function () {
                closeDrawer(true);
            });
        }

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && !document.querySelector('dialog[open]') && shell.classList.contains('is-drawer-open')) {
                event.preventDefault();
                closeDrawer(true);
            }
        });

        if (typeof window.matchMedia === 'function') {
            var desktopQuery = window.matchMedia('(min-width: 961px)');
            var handleBreakpoint = function (e) {
                if (e.matches) {
                    closeDrawer(false);
                }
            };
            if (typeof desktopQuery.addEventListener === 'function') {
                desktopQuery.addEventListener('change', handleBreakpoint);
            }
        }
    }

    function initAccountMenus() {
        document.addEventListener('click', function (event) {
            var openMenus = document.querySelectorAll('details[data-account-menu][open]');
            for (var i = 0; i < openMenus.length; i += 1) {
                if (!openMenus[i].contains(event.target)) {
                    openMenus[i].open = false;
                }
            }
        });

        document.addEventListener('keydown', function (event) {
            if (event.key !== 'Escape' || document.querySelector('dialog[open]')) {
                return;
            }

            var openMenus = document.querySelectorAll('details[data-account-menu][open]');
            for (var i = 0; i < openMenus.length; i += 1) {
                openMenus[i].open = false;
                var summary = openMenus[i].querySelector('summary');
                if (summary && typeof summary.focus === 'function') {
                    summary.focus();
                }
            }
        });
    }

    function openConfirmDialog(options) {
        var dialog = document.querySelector('[data-confirm-dialog]');
        if (!dialog || typeof dialog.showModal !== 'function') {
            if (window.confirm(options.message)) {
                options.onConfirm();
            }
            return;
        }

        var titleEl = dialog.querySelector('[data-confirm-title]');
        var messageEl = dialog.querySelector('[data-confirm-message]');
        var acceptBtn = dialog.querySelector('[data-confirm-accept]');
        var cancelBtn = dialog.querySelector('[data-confirm-cancel]');

        if (titleEl) {
            titleEl.textContent = options.title || 'Confirm Action';
        }
        if (messageEl) {
            messageEl.textContent = options.message;
        }
        if (acceptBtn) {
            acceptBtn.textContent = options.confirmLabel || 'Confirm';
        }

        var triggerEl = options.trigger || document.activeElement;
        if (dialog.open) {
            pendingConfirm = null;
            dialog.close('cancel');
        }

        pendingConfirm = {
            onConfirm: options.onConfirm,
            trigger: triggerEl,
        };
        dialog.returnValue = 'cancel';
        dialog.showModal();

        if (cancelBtn && typeof cancelBtn.focus === 'function') {
            cancelBtn.focus();
        }
    }

    function submitFormConfirmed(form, submitter) {
        confirmBypassTarget = form;
        try {
            if (typeof form.requestSubmit === 'function') {
                if (
                    submitter instanceof HTMLElement &&
                    (form.contains(submitter) || ('form' in submitter && submitter.form === form))
                ) {
                    form.requestSubmit(submitter);
                } else {
                    form.requestSubmit();
                }
            } else {
                form.submit();
            }
        } finally {
            if (confirmBypassTarget === form) {
                confirmBypassTarget = null;
            }
        }
    }

    function initConfirmPrompts() {
        var dialog = document.querySelector('[data-confirm-dialog]');
        if (dialog) {
            var acceptBtn = dialog.querySelector('[data-confirm-accept]');
            var cancelBtn = dialog.querySelector('[data-confirm-cancel]');

            if (acceptBtn) {
                acceptBtn.addEventListener('click', function () {
                    dialog.close('confirm');
                });
            }

            if (cancelBtn) {
                cancelBtn.addEventListener('click', function () {
                    dialog.close('cancel');
                });
            }

            dialog.addEventListener('click', function (event) {
                if (event.target === dialog) {
                    dialog.close('cancel');
                }
            });

            dialog.addEventListener('close', function () {
                if (dialog.open || !pendingConfirm) {
                    return;
                }

                var current = pendingConfirm;
                pendingConfirm = null;
                if (dialog.returnValue === 'confirm') {
                    current.onConfirm();
                } else if (current.trigger && typeof current.trigger.focus === 'function') {
                    current.trigger.focus();
                }
            });
        }

        document.addEventListener('submit', function (event) {
            var form = event.target;
            if (!(form instanceof HTMLFormElement)) {
                return;
            }

            if (confirmBypassTarget === form) {
                return;
            }

            var message = form.getAttribute('data-confirm');
            if (!message) {
                return;
            }

            event.preventDefault();
            var submitter = 'submitter' in event ? event.submitter : null;
            openConfirmDialog({
                title: form.getAttribute('data-confirm-title') || 'Confirm Action',
                message: message,
                confirmLabel: form.getAttribute('data-confirm-label') || 'Confirm',
                trigger: submitter || form,
                onConfirm: function () {
                    submitFormConfirmed(form, submitter);
                },
            });
        });

        document.addEventListener('click', function (event) {
            var trigger = event.target.closest('button[data-confirm], a[data-confirm]');
            if (!trigger) {
                return;
            }

            var message = trigger.getAttribute('data-confirm');
            if (!message) {
                return;
            }

            event.preventDefault();
            openConfirmDialog({
                title: trigger.getAttribute('data-confirm-title') || 'Confirm Action',
                message: message,
                confirmLabel: trigger.getAttribute('data-confirm-label') || 'Confirm',
                trigger: trigger,
                onConfirm: function () {
                    if (trigger instanceof HTMLAnchorElement && trigger.href) {
                        window.location.assign(trigger.href);
                        return;
                    }

                    var form = trigger.form || trigger.closest('form');
                    if (form instanceof HTMLFormElement) {
                        submitFormConfirmed(form, trigger);
                    }
                },
            });
        });
    }

    function syncBulkFormState(formId) {
        if (!formId) {
            return;
        }

        var checkboxes = document.querySelectorAll('input[data-bulk-item="' + formId + '"]');
        var checkedCount = 0;
        for (var i = 0; i < checkboxes.length; i += 1) {
            if (checkboxes[i] instanceof HTMLInputElement && checkboxes[i].checked) {
                checkedCount += 1;
            }
        }

        var master = document.querySelector('input[data-bulk-select-all="' + formId + '"]');
        if (master instanceof HTMLInputElement) {
            master.checked = checkboxes.length > 0 && checkedCount === checkboxes.length;
            master.indeterminate = checkedCount > 0 && checkedCount < checkboxes.length;
        }

        var countBadge = document.querySelector('[data-bulk-count="' + formId + '"]');
        if (countBadge) {
            countBadge.textContent = String(checkedCount) + ' selected';
            countBadge.classList.toggle('badge-primary', checkedCount > 0);
            countBadge.classList.toggle('badge-neutral', checkedCount === 0);
        }

        var actionSelect = document.querySelector('select[data-bulk-action="' + formId + '"]');
        var hasAction = actionSelect instanceof HTMLSelectElement && actionSelect.value !== '';
        var submitBtn = document.querySelector('button[data-bulk-submit="' + formId + '"]');
        if (submitBtn instanceof HTMLButtonElement) {
            submitBtn.disabled = checkedCount === 0 || !hasAction;
        }
    }

    function initBulkSelection() {
        var bulkForms = document.querySelectorAll('form[data-bulk-form]');
        for (var f = 0; f < bulkForms.length; f += 1) {
            if (bulkForms[f].id) {
                syncBulkFormState(bulkForms[f].id);
            }
        }

        document.addEventListener('change', function (event) {
            var target = event.target;
            if (target instanceof HTMLSelectElement) {
                var actionFormId = target.getAttribute('data-bulk-action');
                if (actionFormId) {
                    syncBulkFormState(actionFormId);
                }
                return;
            }

            if (!(target instanceof HTMLInputElement) || target.type !== 'checkbox') {
                return;
            }

            var selectAllFormId = target.getAttribute('data-bulk-select-all');
            if (selectAllFormId) {
                var items = document.querySelectorAll('input[data-bulk-item="' + selectAllFormId + '"]');
                for (var i = 0; i < items.length; i += 1) {
                    if (items[i] instanceof HTMLInputElement) {
                        items[i].checked = target.checked;
                    }
                }
                syncBulkFormState(selectAllFormId);
                return;
            }

            var itemFormId = target.getAttribute('data-bulk-item');
            if (itemFormId) {
                syncBulkFormState(itemFormId);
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
                if (confirmBypassTarget === form) {
                    confirmBypassTarget = null;
                    return;
                }

                event.preventDefault();
                var submitter = 'submitter' in event ? event.submitter : null;
                openConfirmDialog({
                    title: 'Confirm Bulk Delete',
                    message: deletePrompt,
                    confirmLabel: 'Delete',
                    trigger: submitter || form,
                    onConfirm: function () {
                        submitFormConfirmed(form, submitter);
                    },
                });
            }
        });
    }

    function isSafeLinkUrl(rawUrl) {
        if (typeof rawUrl !== 'string') {
            return false;
        }

        var trimmed = rawUrl.trim();
        if (trimmed === '') {
            return false;
        }

        if (/[\u0000-\u001F\u007F]/.test(trimmed)) {
            return false;
        }

        if (trimmed.charAt(0) === '/') {
            return trimmed.charAt(1) !== '/' && trimmed.charAt(1) !== '\\';
        }

        var lower = trimmed.toLowerCase();
        return (
            lower.indexOf('http://') === 0 ||
            lower.indexOf('https://') === 0 ||
            lower.indexOf('mailto:') === 0
        );
    }

    function appendInlineNodes(parent, text) {
        var remaining = String(text || '');
        var tokenRegex = /`([^`\n]+)`|\[([^\]]+)\]\(([^)\s]+)\)|\*\*([^*\n]+)\*\*|__([^_\n]+)__|\*([^*\n]+)\*|_([^_\n]+)_/g;
        var lastIndex = 0;
        var match;

        while ((match = tokenRegex.exec(remaining)) !== null) {
            if (match.index > lastIndex) {
                parent.appendChild(document.createTextNode(remaining.slice(lastIndex, match.index)));
            }

            if (match[1] !== undefined) {
                var inlineCode = document.createElement('code');
                inlineCode.textContent = match[1];
                parent.appendChild(inlineCode);
            } else if (match[2] !== undefined && match[3] !== undefined) {
                var href = match[3].trim();
                if (isSafeLinkUrl(href)) {
                    var link = document.createElement('a');
                    link.setAttribute('href', href);
                    link.setAttribute('rel', 'noopener noreferrer');
                    link.setAttribute('target', '_blank');
                    link.textContent = match[2];
                    parent.appendChild(link);
                } else {
                    parent.appendChild(document.createTextNode(match[0]));
                }
            } else if (match[4] !== undefined || match[5] !== undefined) {
                var strong = document.createElement('strong');
                strong.textContent = match[4] !== undefined ? match[4] : match[5];
                parent.appendChild(strong);
            } else if (match[6] !== undefined || match[7] !== undefined) {
                var emphasis = document.createElement('em');
                emphasis.textContent = match[6] !== undefined ? match[6] : match[7];
                parent.appendChild(emphasis);
            }

            lastIndex = tokenRegex.lastIndex;
        }

        if (lastIndex < remaining.length) {
            parent.appendChild(document.createTextNode(remaining.slice(lastIndex)));
        }
    }

    function clearElement(element) {
        while (element.firstChild) {
            element.removeChild(element.firstChild);
        }
    }

    function isBlockStart(line) {
        var trimmed = line.trim();
        if (trimmed === '') {
            return true;
        }

        return (
            /^```/.test(trimmed) ||
            /^#{1,6}\s+/.test(trimmed) ||
            /^(?:-{3,}|\*{3,}|_{3,})$/.test(trimmed) ||
            /^>\s?/.test(trimmed) ||
            /^[-*+]\s+/.test(trimmed) ||
            /^\d+\.\s+/.test(trimmed)
        );
    }

    function renderMarkdownPreview(container, source) {
        clearElement(container);

        var normalized = String(source || '').replace(/\r\n?|\u2028|\u2029/g, '\n');
        if (normalized.trim() === '') {
            var emptyNote = document.createElement('p');
            emptyNote.className = 'markdown-preview-empty';
            emptyNote.textContent = 'Nothing to preview.';
            container.appendChild(emptyNote);
            return;
        }

        var lines = normalized.split('\n');
        var i = 0;

        while (i < lines.length) {
            var line = lines[i];
            var trimmed = line.trim();

            if (trimmed === '') {
                i += 1;
                continue;
            }

            if (/^```/.test(trimmed)) {
                var codeLines = [];
                i += 1;
                while (i < lines.length && !/^```\s*$/.test(lines[i].trim())) {
                    codeLines.push(lines[i]);
                    i += 1;
                }
                if (i < lines.length) {
                    i += 1;
                }

                var pre = document.createElement('pre');
                var code = document.createElement('code');
                code.textContent = codeLines.join('\n');
                pre.appendChild(code);
                container.appendChild(pre);
                continue;
            }

            var headingMatch = /^(#{1,6})\s+([\s\S]+)$/.exec(trimmed);
            if (headingMatch) {
                var level = headingMatch[1].length;
                var heading = document.createElement('h' + String(level));
                appendInlineNodes(heading, headingMatch[2].trim());
                container.appendChild(heading);
                i += 1;
                continue;
            }

            if (/^(?:-{3,}|\*{3,}|_{3,})$/.test(trimmed)) {
                container.appendChild(document.createElement('hr'));
                i += 1;
                continue;
            }

            if (/^>\s?/.test(trimmed)) {
                var quoteLines = [];
                while (i < lines.length && /^>\s?/.test(lines[i].trim())) {
                    quoteLines.push(lines[i].trim().replace(/^>\s?/, ''));
                    i += 1;
                }
                var blockquote = document.createElement('blockquote');
                var quoteParagraph = document.createElement('p');
                appendInlineNodes(quoteParagraph, quoteLines.join(' '));
                blockquote.appendChild(quoteParagraph);
                container.appendChild(blockquote);
                continue;
            }

            if (/^[-*+]\s+/.test(trimmed)) {
                var ul = document.createElement('ul');
                while (i < lines.length && /^[-*+]\s+/.test(lines[i].trim())) {
                    var ulItem = document.createElement('li');
                    appendInlineNodes(ulItem, lines[i].trim().replace(/^[-*+]\s+/, ''));
                    ul.appendChild(ulItem);
                    i += 1;
                }
                container.appendChild(ul);
                continue;
            }

            if (/^\d+\.\s+/.test(trimmed)) {
                var ol = document.createElement('ol');
                while (i < lines.length && /^\d+\.\s+/.test(lines[i].trim())) {
                    var olItem = document.createElement('li');
                    appendInlineNodes(olItem, lines[i].trim().replace(/^\d+\.\s+/, ''));
                    ol.appendChild(olItem);
                    i += 1;
                }
                container.appendChild(ol);
                continue;
            }

            var paragraphLines = [trimmed];
            i += 1;
            while (i < lines.length && !isBlockStart(lines[i])) {
                paragraphLines.push(lines[i].trim());
                i += 1;
            }

            var paragraph = document.createElement('p');
            for (var pIdx = 0; pIdx < paragraphLines.length; pIdx += 1) {
                if (pIdx > 0) {
                    paragraph.appendChild(document.createElement('br'));
                }
                appendInlineNodes(paragraph, paragraphLines[pIdx]);
            }
            container.appendChild(paragraph);
        }
    }

    function applyMarkdownAction(textarea, action) {
        var value = textarea.value;
        var start = typeof textarea.selectionStart === 'number' ? textarea.selectionStart : value.length;
        var end = typeof textarea.selectionEnd === 'number' ? textarea.selectionEnd : value.length;
        var selected = value.slice(start, end);
        var replacement = '';
        var nextStart = start;
        var nextEnd = end;

        if (action === 'bold') {
            var boldText = selected || 'bold text';
            replacement = '**' + boldText + '**';
            nextStart = start + 2;
            nextEnd = nextStart + boldText.length;
        } else if (action === 'italic') {
            var italicText = selected || 'italic text';
            replacement = '*' + italicText + '*';
            nextStart = start + 1;
            nextEnd = nextStart + italicText.length;
        } else if (action === 'heading') {
            var headingText = selected || 'Heading';
            replacement = '## ' + headingText;
            nextStart = start + 3;
            nextEnd = nextStart + headingText.length;
        } else if (action === 'link') {
            var linkLabel = selected || 'link text';
            var defaultUrl = 'https://';
            replacement = '[' + linkLabel + '](' + defaultUrl + ')';
            nextStart = start + linkLabel.length + 3;
            nextEnd = nextStart + defaultUrl.length;
        } else if (action === 'code') {
            if (selected.indexOf('\n') !== -1) {
                replacement = '```\n' + selected + '\n```';
                nextStart = start + 4;
                nextEnd = nextStart + selected.length;
            } else {
                var codeText = selected || 'code';
                replacement = '`' + codeText + '`';
                nextStart = start + 1;
                nextEnd = nextStart + codeText.length;
            }
        } else if (action === 'list') {
            if (selected) {
                var prefixed = selected
                    .split('\n')
                    .map(function (item) {
                        return item.trim() === '' ? '' : '- ' + item;
                    })
                    .join('\n');
                replacement = prefixed;
                nextStart = start;
                nextEnd = start + replacement.length;
            } else {
                replacement = '- List item';
                nextStart = start + 2;
                nextEnd = start + replacement.length;
            }
        } else {
            return;
        }

        textarea.value = value.slice(0, start) + replacement + value.slice(end);
        textarea.focus();
        if (typeof textarea.setSelectionRange === 'function') {
            textarea.setSelectionRange(nextStart, nextEnd);
        }
        textarea.dispatchEvent(new Event('input', { bubbles: true }));
    }

    function setMarkdownMode(editor, mode) {
        var textarea = editor.querySelector('[data-markdown-input]');
        var preview = editor.querySelector('[data-markdown-preview]');
        if (!textarea || !preview) {
            return;
        }

        var isPreview = mode === 'preview';
        if (isPreview) {
            renderMarkdownPreview(preview, textarea.value);
        }

        textarea.hidden = isPreview;
        preview.hidden = !isPreview;

        var formatButtons = editor.querySelectorAll('[data-markdown-format-controls] button');
        for (var i = 0; i < formatButtons.length; i += 1) {
            formatButtons[i].disabled = isPreview;
        }

        var modeButtons = editor.querySelectorAll('[data-md-mode]');
        for (var j = 0; j < modeButtons.length; j += 1) {
            var active = modeButtons[j].getAttribute('data-md-mode') === mode;
            modeButtons[j].classList.toggle('is-active', active);
            modeButtons[j].setAttribute('aria-selected', active ? 'true' : 'false');
        }
    }

    function initMarkdownEditors() {
        revealMarkdownToolbars(document);

        document.addEventListener('invalid', function (event) {
            var target = event.target;
            if (!target || typeof target.matches !== 'function' || !target.matches('[data-markdown-input]')) {
                return;
            }

            var editor = target.closest('[data-markdown-editor]');
            if (editor && target.hidden) {
                setMarkdownMode(editor, 'write');
            }
        }, true);

        document.addEventListener('click', function (event) {
            var modeButton = event.target.closest('[data-md-mode]');
            if (modeButton) {
                var modeEditor = modeButton.closest('[data-markdown-editor]');
                if (!modeEditor) {
                    return;
                }

                var targetMode = modeButton.getAttribute('data-md-mode');
                if (targetMode === 'write' || targetMode === 'preview') {
                    setMarkdownMode(modeEditor, targetMode);
                }
                return;
            }

            var expandButton = event.target.closest('[data-md-expand]');
            if (expandButton) {
                var expandEditor = expandButton.closest('[data-markdown-editor]');
                if (!expandEditor) {
                    return;
                }

                var nextExpanded = !expandEditor.classList.contains('is-expanded');
                expandEditor.classList.toggle('is-expanded', nextExpanded);
                expandButton.setAttribute('aria-pressed', nextExpanded ? 'true' : 'false');
                expandButton.textContent = nextExpanded ? 'Exit Focus' : 'Expand';
                return;
            }

            var actionButton = event.target.closest('[data-md-action]');
            if (!actionButton) {
                return;
            }

            var editor = actionButton.closest('[data-markdown-editor]');
            if (!editor) {
                return;
            }

            var textarea = editor.querySelector('[data-markdown-input]');
            if (!textarea || textarea.hidden) {
                return;
            }

            var action = actionButton.getAttribute('data-md-action');
            if (action) {
                applyMarkdownAction(textarea, action);
            }
        });
        document.addEventListener('keydown', function (event) {
            if (event.key !== 'Escape' || document.querySelector('dialog[open]')) {
                return;
            }

            var expanded = document.querySelectorAll('[data-markdown-editor].is-expanded');
            for (var i = 0; i < expanded.length; i += 1) {
                expanded[i].classList.remove('is-expanded');
                var btn = expanded[i].querySelector('[data-md-expand]');
                if (btn) {
                    btn.setAttribute('aria-pressed', 'false');
                    btn.textContent = 'Expand';
                }
            }
        });
    }

    function updateJsonEditorStatus(editor, customValidLabel) {
        var textarea = editor.querySelector('[data-json-input]');
        var statusEl = editor.querySelector('[data-json-status]');
        if (!(textarea instanceof HTMLTextAreaElement) || !statusEl) {
            return;
        }

        var trimmed = textarea.value.trim();
        statusEl.classList.remove('is-valid', 'is-invalid');
        if (trimmed === '') {
            statusEl.textContent = '';
            return;
        }

        try {
            JSON.parse(trimmed);
            statusEl.textContent = customValidLabel || 'Valid JSON';
            statusEl.classList.add('is-valid');
        } catch (err) {
            var message = err instanceof Error ? err.message : 'Syntax error';
            statusEl.textContent = 'Invalid JSON: ' + message;
            statusEl.classList.add('is-invalid');
        }
    }

    function revealJsonToolbars(root) {
        var toolbars = root.querySelectorAll('[data-json-toolbar]');
        for (var i = 0; i < toolbars.length; i += 1) {
            toolbars[i].hidden = false;
        }
    }

    function initJsonEditors() {
        revealJsonToolbars(document);

        var editors = document.querySelectorAll('[data-json-editor]');
        for (var j = 0; j < editors.length; j += 1) {
            updateJsonEditorStatus(editors[j]);
        }

        document.addEventListener('input', function (event) {
            var target = event.target;
            if (!(target instanceof HTMLTextAreaElement) || !target.hasAttribute('data-json-input')) {
                return;
            }

            var editor = target.closest('[data-json-editor]');
            if (editor) {
                updateJsonEditorStatus(editor);
            }
        });

        document.addEventListener('click', function (event) {
            var formatBtn = event.target.closest('[data-json-format]');
            if (!formatBtn) {
                return;
            }

            var editor = formatBtn.closest('[data-json-editor]');
            if (!editor) {
                return;
            }

            var textarea = editor.querySelector('[data-json-input]');
            if (!(textarea instanceof HTMLTextAreaElement)) {
                return;
            }

            var trimmed = textarea.value.trim();
            if (trimmed === '') {
                updateJsonEditorStatus(editor);
                return;
            }

            try {
                var parsed = JSON.parse(trimmed);
                textarea.value = JSON.stringify(parsed, null, 2);
                textarea.dispatchEvent(new Event('input', { bubbles: true }));
                updateJsonEditorStatus(editor, 'Formatted JSON');
            } catch (err) {
                updateJsonEditorStatus(editor);
            }
        });
    }

    function initEditorialSafeguards() {
        var dirtyForms = new Set();

        function findGuardedForm(target) {
            if (!(target instanceof HTMLElement)) {
                return null;
            }

            var form = ('form' in target && target.form instanceof HTMLFormElement)
                ? target.form
                : target.closest('form');

            if (form instanceof HTMLFormElement && form.hasAttribute('data-dirty-guard')) {
                return form;
            }

            return null;
        }

        function markDirty(event) {
            var form = findGuardedForm(event.target);
            if (form) {
                dirtyForms.add(form);
            }
        }

        document.addEventListener('input', markDirty);
        document.addEventListener('change', markDirty);
        document.addEventListener('phrame:repeater-row-added', markDirty);
        document.addEventListener('phrame:repeater-row-removed', markDirty);

        document.addEventListener('submit', function (event) {
            var form = event.target;
            if (form instanceof HTMLFormElement) {
                dirtyForms.delete(form);
            }
        });

        window.addEventListener('beforeunload', function (event) {
            if (dirtyForms.size > 0) {
                event.preventDefault();
                event.returnValue = '';
            }
        });

        document.addEventListener('keydown', function (event) {
            if (!(event.ctrlKey || event.metaKey) || event.altKey || String(event.key || '').toLowerCase() !== 's') {
                return;
            }

            var form = document.querySelector('form[data-shortcut-save]');
            if (!(form instanceof HTMLFormElement)) {
                return;
            }

            event.preventDefault();

            var primarySubmit = form.id
                ? document.querySelector('button[type="submit"][form="' + form.id + '"][data-primary-save]')
                : form.querySelector('button[type="submit"][data-primary-save]');

            if (typeof form.requestSubmit === 'function') {
                if (primarySubmit instanceof HTMLElement) {
                    form.requestSubmit(primarySubmit);
                } else {
                    form.requestSubmit();
                }
            } else {
                dirtyForms.delete(form);
                form.submit();
            }
        });
    }

    function slugify(value) {
        var normalized = String(value || '')
            .replace(/[æÆ]/g, 'ae')
            .replace(/[øØ]/g, 'o')
            .replace(/[åÅ]/g, 'a')
            .replace(/ß/g, 'ss')
            .replace(/[đĐ]/g, 'd')
            .replace(/[łŁ]/g, 'l');

        if (typeof normalized.normalize === 'function') {
            normalized = normalized.normalize('NFKD').replace(/[\u0300-\u036f]/g, '');
        }

        return normalized
            .toLowerCase()
            .replace(/[^a-z0-9]+/g, '-')
            .replace(/^-+|-+$/g, '');
    }

    function initAutoSlug() {
        var targets = document.querySelectorAll('input[data-slug-target]');
        for (var i = 0; i < targets.length; i += 1) {
            (function (target) {
                var sourceId = target.getAttribute('data-slug-source');
                if (!sourceId) {
                    return;
                }

                var source = document.getElementById(sourceId);
                if (!source || !('value' in source)) {
                    return;
                }

                var manualOverride = String(target.value || '').trim() !== '';

                target.addEventListener('input', function () {
                    manualOverride = String(target.value || '').trim() !== '';
                });

                source.addEventListener('input', function () {
                    if (manualOverride) {
                        return;
                    }

                    target.value = slugify(source.value);
                });
            })(targets[i]);
        }
    }

    function isValidHexColor(value) {
        return /^#[0-9a-fA-F]{6}$/.test(String(value || '').trim());
    }

    function revealColorControls(root) {
        var controls = root.querySelectorAll(
            '[data-color-field] [data-color-hex], [data-color-field] [data-color-clear], [data-color-field="multi"] [data-color-picker]'
        );
        for (var i = 0; i < controls.length; i += 1) {
            controls[i].hidden = false;
            controls[i].disabled = false;
        }
    }

    function handleColorControlChange(event) {
        var target = event.target;
        if (!(target instanceof HTMLInputElement)) {
            return;
        }

        var container = target.closest('[data-color-field]');
        if (!container) {
            return;
        }

        var picker = container.querySelector('[data-color-picker]');
        var hexInput = container.querySelector('[data-color-hex]');
        var enabledCheckbox = container.querySelector('[data-color-enabled]');

        if (target.matches('[data-color-picker]')) {
            var normalizedPicker = String(target.value || '').toLowerCase();
            if (hexInput instanceof HTMLInputElement) {
                hexInput.value = normalizedPicker;
            }
            if (enabledCheckbox instanceof HTMLInputElement) {
                enabledCheckbox.checked = true;
            }
            return;
        }

        if (target.matches('[data-color-hex]')) {
            var trimmed = String(target.value || '').trim();
            if (isValidHexColor(trimmed)) {
                if (picker instanceof HTMLInputElement) {
                    picker.value = trimmed.toLowerCase();
                }
                if (enabledCheckbox instanceof HTMLInputElement) {
                    enabledCheckbox.checked = true;
                }
            } else if (trimmed === '' && enabledCheckbox instanceof HTMLInputElement) {
                enabledCheckbox.checked = false;
            }
            return;
        }

        if (target.matches('[data-color-enabled]')) {
            if (target.checked) {
                if (
                    hexInput instanceof HTMLInputElement &&
                    !isValidHexColor(hexInput.value) &&
                    picker instanceof HTMLInputElement &&
                    isValidHexColor(picker.value)
                ) {
                    hexInput.value = picker.value.toLowerCase();
                }
            } else if (hexInput instanceof HTMLInputElement) {
                hexInput.value = '';
            }
        }
    }

    function initColorFields() {
        revealColorControls(document);

        document.addEventListener('input', handleColorControlChange);
        document.addEventListener('change', handleColorControlChange);

        document.addEventListener('click', function (event) {
            var clearButton = event.target.closest('[data-color-clear]');
            if (!clearButton) {
                return;
            }

            var container = clearButton.closest('[data-color-field]');
            if (!container) {
                return;
            }

            var enabledCheckbox = container.querySelector('[data-color-enabled]');
            var hexInput = container.querySelector('[data-color-hex]');

            if (enabledCheckbox instanceof HTMLInputElement) {
                enabledCheckbox.checked = false;
            }
            if (hexInput instanceof HTMLInputElement) {
                hexInput.value = '';
            }
        });
    }

    function initPasswordToggles() {
        var toggles = document.querySelectorAll('[data-password-toggle]');
        for (var i = 0; i < toggles.length; i += 1) {
            toggles[i].hidden = false;
        }

        document.addEventListener('click', function (event) {
            var toggle = event.target.closest('[data-password-toggle]');
            if (!toggle) {
                return;
            }

            var container = toggle.closest('[data-password-field]');
            if (!container) {
                return;
            }

            var input = container.querySelector('[data-password-input]');
            if (!(input instanceof HTMLInputElement)) {
                return;
            }

            var reveal = input.type === 'password';
            input.type = reveal ? 'text' : 'password';
            toggle.textContent = reveal ? 'Hide' : 'Show';
            toggle.setAttribute('aria-label', reveal ? 'Hide password' : 'Show password');
            toggle.setAttribute('aria-pressed', reveal ? 'true' : 'false');
        });
    }

    function syncPermissionGroupMaster(groupEl) {
        var master = groupEl.querySelector('input[data-permission-select-all]');
        if (!(master instanceof HTMLInputElement)) {
            return;
        }

        var items = groupEl.querySelectorAll('input[data-permission-item]');
        var checkedCount = 0;
        for (var i = 0; i < items.length; i += 1) {
            if (items[i] instanceof HTMLInputElement && items[i].checked) {
                checkedCount += 1;
            }
        }

        master.checked = items.length > 0 && checkedCount === items.length;
        master.indeterminate = checkedCount > 0 && checkedCount < items.length;
    }

    function initPermissionGroups() {
        var wraps = document.querySelectorAll('[data-permission-select-all-wrap]');
        for (var i = 0; i < wraps.length; i += 1) {
            wraps[i].hidden = false;
        }

        var groups = document.querySelectorAll('[data-permission-group]');
        for (var j = 0; j < groups.length; j += 1) {
            syncPermissionGroupMaster(groups[j]);
        }

        document.addEventListener('change', function (event) {
            var target = event.target;
            if (!(target instanceof HTMLInputElement) || target.type !== 'checkbox') {
                return;
            }

            var groupEl = target.closest('[data-permission-group]');
            if (!groupEl) {
                return;
            }

            if (target.hasAttribute('data-permission-select-all')) {
                var items = groupEl.querySelectorAll('input[data-permission-item]');
                for (var k = 0; k < items.length; k += 1) {
                    if (items[k] instanceof HTMLInputElement) {
                        items[k].checked = target.checked;
                    }
                }
                target.indeterminate = false;
                return;
            }

            if (target.hasAttribute('data-permission-item')) {
                syncPermissionGroupMaster(groupEl);
            }
        });
    }

    function initRowActionMenus() {
        document.addEventListener('click', function (event) {
            var openMenus = document.querySelectorAll('details[data-row-actions-menu][open]');
            for (var i = 0; i < openMenus.length; i += 1) {
                if (!openMenus[i].contains(event.target)) {
                    openMenus[i].open = false;
                }
            }
        });

        document.addEventListener('toggle', function (event) {
            var target = event.target;
            if (!(target instanceof HTMLDetailsElement) || !target.hasAttribute('data-row-actions-menu') || !target.open) {
                return;
            }

            var openMenus = document.querySelectorAll('details[data-row-actions-menu][open]');
            for (var i = 0; i < openMenus.length; i += 1) {
                if (openMenus[i] !== target) {
                    openMenus[i].open = false;
                }
            }
        }, true);

        document.addEventListener('keydown', function (event) {
            if (event.key !== 'Escape' || document.querySelector('dialog[open]')) {
                return;
            }

            var openMenus = document.querySelectorAll('details[data-row-actions-menu][open]');
            for (var i = 0; i < openMenus.length; i += 1) {
                openMenus[i].open = false;
                var summary = openMenus[i].querySelector('summary');
                if (summary && typeof summary.focus === 'function') {
                    summary.focus();
                }
            }
        });
    }

    function initAutoSubmitForms() {
        var fallbacks = document.querySelectorAll('[data-auto-submit-fallback]');
        for (var i = 0; i < fallbacks.length; i += 1) {
            fallbacks[i].hidden = true;
        }

        document.addEventListener('change', function (event) {
            var target = event.target;
            if (!(target instanceof HTMLSelectElement) || !target.hasAttribute('data-auto-submit')) {
                return;
            }

            var form = target.form || target.closest('form');
            if (!(form instanceof HTMLFormElement)) {
                return;
            }

            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit();
            } else {
                form.submit();
            }
        });
    }

    function syncReorderTable(tbody) {
        var rows = tbody.querySelectorAll('tr[data-reorder-row]');
        for (var i = 0; i < rows.length; i += 1) {
            var upBtn = rows[i].querySelector('[data-reorder-up]');
            var downBtn = rows[i].querySelector('[data-reorder-down]');
            if (upBtn instanceof HTMLButtonElement) {
                upBtn.disabled = i === 0;
            }
            if (downBtn instanceof HTMLButtonElement) {
                downBtn.disabled = i === rows.length - 1;
            }
        }
    }

    function assignSequentialWeights(tbody) {
        var rows = tbody.querySelectorAll('tr[data-reorder-row]');
        for (var i = 0; i < rows.length; i += 1) {
            var weightInput = rows[i].querySelector('input[data-reorder-weight]');
            if (weightInput instanceof HTMLInputElement) {
                weightInput.value = String(i * 10);
            }
        }
        syncReorderTable(tbody);
    }

    function initSchemaReorder() {
        var tables = document.querySelectorAll('table[data-reorder-table]');
        for (var t = 0; t < tables.length; t += 1) {
            (function (table) {
                var tbody = table.querySelector('tbody[data-reorder-tbody]');
                if (!tbody) {
                    return;
                }

                var rows = tbody.querySelectorAll('tr[data-reorder-row]');
                if (rows.length < 2) {
                    return;
                }

                for (var i = 0; i < rows.length; i += 1) {
                    rows[i].setAttribute('draggable', 'true');
                    var handle = rows[i].querySelector('[data-reorder-handle]');
                    var upBtn = rows[i].querySelector('[data-reorder-up]');
                    var downBtn = rows[i].querySelector('[data-reorder-down]');
                    if (handle) {
                        handle.hidden = false;
                    }
                    if (upBtn) {
                        upBtn.hidden = false;
                    }
                    if (downBtn) {
                        downBtn.hidden = false;
                    }
                }
                syncReorderTable(tbody);

                var draggedRow = null;

                tbody.addEventListener('click', function (event) {
                    var upTrigger = event.target.closest('[data-reorder-up]');
                    if (upTrigger) {
                        var rowUp = upTrigger.closest('tr[data-reorder-row]');
                        if (rowUp && rowUp.previousElementSibling) {
                            tbody.insertBefore(rowUp, rowUp.previousElementSibling);
                            assignSequentialWeights(tbody);
                        }
                        return;
                    }

                    var downTrigger = event.target.closest('[data-reorder-down]');
                    if (downTrigger) {
                        var rowDown = downTrigger.closest('tr[data-reorder-row]');
                        if (rowDown && rowDown.nextElementSibling) {
                            tbody.insertBefore(rowDown.nextElementSibling, rowDown);
                            assignSequentialWeights(tbody);
                        }
                    }
                });

                tbody.addEventListener('dragstart', function (event) {
                    var row = event.target.closest('tr[data-reorder-row]');
                    if (!row) {
                        return;
                    }
                    draggedRow = row;
                    row.classList.add('is-dragging');
                    if (event.dataTransfer) {
                        event.dataTransfer.effectAllowed = 'move';
                        event.dataTransfer.setData('text/plain', '');
                    }
                });

                tbody.addEventListener('dragover', function (event) {
                    if (!draggedRow) {
                        return;
                    }
                    var targetRow = event.target.closest('tr[data-reorder-row]');
                    if (!targetRow || targetRow === draggedRow) {
                        return;
                    }
                    event.preventDefault();
                    var rect = targetRow.getBoundingClientRect();
                    var insertAfter = event.clientY > rect.top + rect.height / 2;
                    if (insertAfter) {
                        tbody.insertBefore(draggedRow, targetRow.nextElementSibling);
                    } else {
                        tbody.insertBefore(draggedRow, targetRow);
                    }
                });

                tbody.addEventListener('drop', function (event) {
                    if (!draggedRow) {
                        return;
                    }
                    event.preventDefault();
                    assignSequentialWeights(tbody);
                });

                tbody.addEventListener('dragend', function () {
                    if (draggedRow) {
                        draggedRow.classList.remove('is-dragging');
                        draggedRow = null;
                        assignSequentialWeights(tbody);
                    }
                });
            })(tables[t]);
        }
    }

    function syncAddFieldMode(form) {
        var selected = form.querySelector('input[data-add-field-mode]:checked');
        var mode = selected instanceof HTMLInputElement ? selected.value : 'create';
        var createBlocks = form.querySelectorAll('[data-add-field-create-only]');
        var reuseBlocks = form.querySelectorAll('[data-add-field-reuse-only]');

        for (var i = 0; i < createBlocks.length; i += 1) {
            createBlocks[i].hidden = mode !== 'create';
        }
        for (var j = 0; j < reuseBlocks.length; j += 1) {
            reuseBlocks[j].hidden = mode !== 'reuse';
        }
        syncGuidedControls(form);
    }

    function initSchemaAddFieldModes() {
        var forms = document.querySelectorAll('form[data-add-field-form]');
        for (var i = 0; i < forms.length; i += 1) {
            syncAddFieldMode(forms[i]);
        }

        document.addEventListener('change', function (event) {
            var target = event.target;
            if (!(target instanceof HTMLInputElement) || !target.hasAttribute('data-add-field-mode')) {
                return;
            }
            var form = target.closest('form[data-add-field-form]');
            if (form) {
                syncAddFieldMode(form);
            }
        });
    }

    function syncGuidedControls(form) {
        var selectedType = '';
        var selectedMode = form.querySelector('input[data-add-field-mode]:checked');
        var isReuseMode = selectedMode instanceof HTMLInputElement && selectedMode.value === 'reuse';

        if (isReuseMode) {
            var reuseSelect = form.querySelector('select[data-guided-reuse-select]');
            if (reuseSelect instanceof HTMLSelectElement && reuseSelect.selectedIndex >= 0) {
                var opt = reuseSelect.options[reuseSelect.selectedIndex];
                selectedType = opt ? (opt.getAttribute('data-field-type') || '') : '';
            }
        } else {
            var typeSelect = form.querySelector('select[data-guided-field-type]');
            if (!(typeSelect instanceof HTMLSelectElement)) {
                return;
            }
            selectedType = typeSelect.value;
        }

        var blocks = form.querySelectorAll('[data-guided-for]');
        for (var i = 0; i < blocks.length; i += 1) {
            var allowedTypes = (blocks[i].getAttribute('data-guided-for') || '').split(/\s+/);
            if (selectedType === '') {
                blocks[i].hidden = false;
            } else {
                blocks[i].hidden = allowedTypes.indexOf(selectedType) === -1;
            }
        }
    }

    function initSchemaGuidedControls() {
        var forms = document.querySelectorAll('form[data-guided-field-form]');
        for (var i = 0; i < forms.length; i += 1) {
            syncGuidedControls(forms[i]);
        }

        document.addEventListener('change', function (event) {
            var target = event.target;
            if (
                !(target instanceof HTMLSelectElement)
                || (!target.hasAttribute('data-guided-field-type') && !target.hasAttribute('data-guided-reuse-select'))
            ) {
                return;
            }
            var form = target.closest('form[data-guided-field-form]');
            if (form) {
                syncGuidedControls(form);
            }
        });
    }

    function initAgentScopePresets() {
        document.addEventListener('click', function (event) {
            var trigger = event.target.closest('button[data-scope-preset]');
            if (!(trigger instanceof HTMLButtonElement)) {
                return;
            }

            var form = trigger.closest('form[data-agent-token-form]');
            if (!form) {
                return;
            }

            var rawScopes = trigger.getAttribute('data-preset-scopes') || '';
            var presetScopes = rawScopes === '' ? [] : rawScopes.split(',');
            var lookup = Object.create(null);
            for (var i = 0; i < presetScopes.length; i += 1) {
                var trimmed = presetScopes[i].trim();
                if (trimmed !== '') {
                    lookup[trimmed] = true;
                }
            }

            var checkboxes = form.querySelectorAll('input[type="checkbox"][name="scopes[]"]');
            for (var j = 0; j < checkboxes.length; j += 1) {
                if (checkboxes[j] instanceof HTMLInputElement) {
                    checkboxes[j].checked = Boolean(lookup[checkboxes[j].value]);
                    checkboxes[j].dispatchEvent(new Event('change', { bubbles: true }));
                }
            }

            var allPresetButtons = form.querySelectorAll('button[data-scope-preset]');
            for (var k = 0; k < allPresetButtons.length; k += 1) {
                allPresetButtons[k].classList.toggle('is-active', allPresetButtons[k] === trigger);
            }
        });
    }

    function bootAdminUi() {
        initSidebarShell();
        initAccountMenus();
        initRowActionMenus();
        initAutoSubmitForms();
        initCopyButtons();
        initRepeaters();
        initConfirmPrompts();
        initBulkSelection();
        initMarkdownEditors();
        initJsonEditors();
        initEditorialSafeguards();
        initAutoSlug();
        initColorFields();
        initPasswordToggles();
        initPermissionGroups();
        initSchemaReorder();
        initSchemaAddFieldModes();
        initSchemaGuidedControls();
        initAgentScopePresets();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bootAdminUi);
    } else {
        bootAdminUi();
    }
})();
