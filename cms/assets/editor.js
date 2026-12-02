/* CMS inline editor — vanilla JS, no build step. Loaded only when logged in. */
(function () {
    'use strict';
    var CFG = window.CMS_CONFIG || {};
    var API = CFG.api;
    var CONTENT = CFG.content;
    var MEDIA = CFG.media;
    var TOKEN = CFG.token || '';
    var VERSION = CFG.version || '';
    var sessionExpired = false;
    var recoveringSession = false;
    var sessionMessage = '';
    var CLIENT = window.PagecoreAdminClient.create(CFG, function () {
        sessionExpired = true;
        sessionMessage = 'Your editing session expired. Sign in, then resume editing here.';
        syncSessionRecovery();
    });
    var VIEW = window.PagecoreEditorView;

    /* ---------------------------------------------------------- helpers */
    function h(tag, cls, text) {
        return VIEW.element(tag, cls, text);
    }
    function icon(name) {
        return VIEW.icon(name);
    }
    function api(action, data, isForm) {
        return isForm ? CLIENT.upload(action, data) : CLIENT.post(action, data);
    }
    function apiGet(key) {
        return CLIENT.get('get', { key: key });
    }
    function apiGetAction(action, key) {
        return CLIENT.get(action, { key: key });
    }
    function syncSessionRecovery(resumed) {
        document.querySelectorAll('.cms-session-recovery').forEach(function (controls) {
            controls.hidden = !sessionExpired;
            controls.querySelector('span').textContent = sessionMessage;
            controls.querySelector('button').disabled = recoveringSession;
        });
        if (activePanel) activePanel._syncSession(resumed);
    }

    function sessionRecovery() {
        var controls = h('div', 'cms-session-recovery');
        controls.hidden = !sessionExpired;
        var notice = h('span', null, sessionMessage);
        notice.setAttribute('role', 'alert');
        var signIn = h('a', null, 'Sign in again');
        signIn.href = CFG.login;
        signIn.target = '_blank';
        signIn.rel = 'noopener';
        var resume = h('button', 'cms-btn cms-btn-ghost', 'Resume editing');
        resume.type = 'button';
        resume.disabled = recoveringSession;
        resume.addEventListener('click', function () {
            if (recoveringSession) return;
            recoveringSession = true;
            syncSessionRecovery();
            CLIENT.refreshSession().then(function () {
                sessionExpired = false;
            }).catch(function (err) {
                sessionMessage = err.message || 'Could not refresh the editing session.';
            }).finally(function () {
                recoveringSession = false;
                syncSessionRecovery(!sessionExpired);
            });
        });
        controls.append(notice, signIn, resume);
        return controls;
    }

    /* ---------------------------------------------------------- toolbar */
    function buildToolbar() {
        var bar = h('div', 'cms-toolbar');
        var brand = h('span', 'cms-toolbar-brand');
        brand.appendChild(icon('check'));
        brand.appendChild(h('span', null, 'Pagecore'));
        bar.appendChild(brand);
        if (VERSION) {
            bar.appendChild(h('span', 'cms-version', 'Pagecore ' + VERSION));
        }
        var content = h('a', null, 'Content');
        content.prepend(icon('dashboard'));
        content.href = CONTENT;
        content.target = '_blank';
        content.rel = 'noopener';
        bar.appendChild(content);
        var media = h('a', null, 'Media');
        media.prepend(icon('photo_library'));
        media.href = MEDIA;
        media.target = '_blank';
        media.rel = 'noopener';
        bar.appendChild(media);
        var out = h('button', 'cms-toolbar-logout', 'Log out');
        out.type = 'button';
        out.prepend(icon('logout'));
        var logoutStatus = h('span', 'cms-logout-status');
        logoutStatus.setAttribute('role', 'status');
        out.addEventListener('click', function () {
            out.disabled = true;
            logoutStatus.textContent = '';
            CLIENT.post('logout').then(function () {
                location.href = CFG.site;
            }).catch(function (err) {
                logoutStatus.textContent = err.message;
                out.disabled = false;
            });
        });
        bar.appendChild(out);
        bar.appendChild(logoutStatus);
        bar.appendChild(sessionRecovery());
        document.body.appendChild(bar);
    }

    /* ------------------------------------------------------ inline editing */
    function regionContentHtml(regionEl) {
        var clone = regionEl.cloneNode(true);
        var actions = clone.querySelector('.cms-inline-actions');
        if (actions) actions.remove();
        return clone.innerHTML;
    }

    function replaceRegionContent(regionEl, html) {
        var actions = regionEl._cmsInlineActions || regionEl.querySelector('.cms-inline-actions');
        if (actions && actions.parentNode === regionEl) actions.remove();
        regionEl.innerHTML = html || '<p class="cms-empty">(empty content — click to edit)</p>';
        if (actions) regionEl.appendChild(actions);
    }

    function enableInlineSurfaces(state) {
        var regionEl = state.region;
        state.surfaces = [];
        var children = Array.prototype.slice.call(regionEl.childNodes);
        children.forEach(function (node) {
            if (node === state.actions) return;
            if (node.nodeType === 3 && node.nodeValue.trim() !== '') {
                var span = h('span', 'cms-inline-text-node');
                node.parentNode.insertBefore(span, node);
                span.appendChild(node);
                node = span;
            }
            if (node.nodeType === 1) {
                if (node.classList.contains('cms-empty')) {
                    node.textContent = '';
                    node.removeAttribute('class');
                }
                node.setAttribute('contenteditable', 'true');
                node.setAttribute('spellcheck', 'true');
                state.surfaces.push(node);
            }
        });
        regionEl.classList.add('cms-inline-editing');
        regionEl.removeAttribute('aria-busy');
        state.ready = true;
        state.save.disabled = false;
        state.status.classList.remove('cms-inline-error');
        state.status.textContent = 'Editing content';
        state.editingHtml = regionContentHtml(regionEl);
        var first = Array.prototype.find.call(regionEl.children, function (child) {
            return child !== state.actions && child.getAttribute('contenteditable') === 'true';
        });
        if (first) {
            first.focus();
            var selection = window.getSelection();
            var range = document.createRange();
            range.selectNodeContents(first);
            range.collapse(false);
            selection.removeAllRanges();
            selection.addRange(range);
        }
    }

    function leaveInline(state, html) {
        state.generation += 1;
        state.active = false;
        state.ready = false;
        state.busy = false;
        replaceRegionContent(state.region, html);
        state.region.classList.remove('cms-inline-editing');
        state.region.removeAttribute('aria-busy');
        state.save.hidden = true;
        state.cancel.hidden = true;
        state.save.disabled = true;
        state.cancel.disabled = false;
        state.edit.disabled = false;
        state.status.classList.remove('cms-inline-error');
        state.status.textContent = '';
    }

    function cancelInline(state, restoreFocus) {
        if (!state || !state.active || state.busy) return;
        leaveInline(state, state.originalHtml);
        if (restoreFocus) state.edit.focus();
    }

    function beginInline(state) {
        if (state.active) return;
        var generation = ++state.generation;
        state.active = true;
        state.ready = false;
        state.originalHtml = regionContentHtml(state.region);
        state.revision = 'missing';
        state.save.hidden = false;
        state.cancel.hidden = false;
        state.save.disabled = true;
        state.status.classList.remove('cms-inline-error');
        state.status.textContent = 'Loading…';
        state.region.setAttribute('aria-busy', 'true');
        apiGet(state.key).then(function (res) {
            if (generation !== state.generation) return;
            state.revision = res.revision || 'missing';
            state.markdown = res.markdown || '';
            state.originalHtml = res.html || '';
            replaceRegionContent(state.region, state.originalHtml);
            enableInlineSurfaces(state);
        }).catch(function (err) {
            if (generation !== state.generation) return;
            state.region.removeAttribute('aria-busy');
            state.status.textContent = err.message || 'Could not load content.';
            state.status.classList.add('cms-inline-error');
        });
    }

    function inlinePreviewMatches(markdown, signature) {
        return api('preview', { markdown: markdown }).then(function (preview) {
            var rendered = document.createElement('div');
            rendered.innerHTML = preview.html;
            return window.PagecoreEditorState.inlineContentSignature(rendered) === signature;
        });
    }

    function saveInline(state) {
        if (!state.active || !state.ready || state.busy) return;
        var unchanged = regionContentHtml(state.region) === state.editingHtml;
        if (unchanged && state.revision !== 'missing') {
            leaveInline(state, state.originalHtml);
            state.edit.focus();
            return;
        }
        var markdown;
        try {
            markdown = unchanged ? state.markdown : window.PagecoreEditorState.inlineMarkdown(state.region);
        } catch (err) {
            state.status.textContent = err.message;
            state.status.classList.add('cms-inline-error');
            return;
        }
        state.busy = true;
        state.save.disabled = true;
        state.cancel.disabled = true;
        state.edit.disabled = true;
        state.status.classList.remove('cms-inline-error');
        state.status.textContent = 'Saving…';
        var expectedContent = window.PagecoreEditorState.inlineContentSignature(state.region);
        // Freeze the submitted snapshot until validation and publishing finish.
        state.surfaces.forEach(function (surface) { surface.setAttribute('contenteditable', 'false'); });
        var validation = unchanged ? Promise.resolve() : inlinePreviewMatches(markdown, expectedContent).then(function (matches) {
            if (!matches) {
                throw new Error('This edit cannot be saved inline without changing formatting. Use Edit to update the Markdown.');
            }
        });
        // Inline and full-window publishing intentionally use the same action,
        // validation, Markdown parser, escaping policy, lock, and write path.
        validation.then(function () {
            return api('publish', { key: state.key, markdown: markdown, revision: state.revision });
        }).then(function (res) {
            if (!state.active) return;
            state.revision = res.revision || state.revision;
            state.originalHtml = res.html || '';
            leaveInline(state, state.originalHtml);
            state.edit.focus();
        }).catch(function (err) {
            if (!state.active) return;
            state.busy = false;
            state.surfaces.forEach(function (surface) { surface.setAttribute('contenteditable', 'true'); });
            state.save.disabled = false;
            state.cancel.disabled = false;
            state.edit.disabled = false;
            state.status.textContent = err.message || 'Could not save content.';
            state.status.classList.add('cms-inline-error');
        });
    }

    /* ------------------------------------------------------ edit buttons */
    function decorateRegions() {
        var regions = document.querySelectorAll('.cms-editable');
        Array.prototype.forEach.call(regions, function (el) {
            // A span keeps the controls valid inside custom phrasing wrappers
            // such as cms_editable($key, 'p') as well as the default div.
            var actions = h('span', 'cms-inline-actions');
            actions.setAttribute('contenteditable', 'false');
            var save = h('button', 'cms-inline-btn cms-inline-save', 'Save');
            save.type = 'button';
            save.hidden = true;
            save.disabled = true;
            var cancel = h('button', 'cms-inline-btn cms-inline-cancel', 'Cancel');
            cancel.type = 'button';
            cancel.hidden = true;
            var btn = h('button', 'cms-edit-btn', 'Edit');
            btn.prepend(icon('edit'));
            btn.type = 'button';
            var status = h('span', 'cms-inline-status');
            status.setAttribute('role', 'status');
            var state = {
                region: el, key: el.getAttribute('data-cms-key'), actions: actions,
                save: save, cancel: cancel, edit: btn, status: status,
                active: false, ready: false, busy: false, generation: 0, originalHtml: '', revision: 'missing'
            };
            el._cmsInlineActions = actions;
            el._cmsInlineState = state;
            save.addEventListener('click', function (ev) {
                ev.preventDefault(); ev.stopPropagation();
                saveInline(state);
            });
            cancel.addEventListener('click', function (ev) {
                ev.preventDefault(); ev.stopPropagation();
                cancelInline(state, true);
            });
            btn.addEventListener('click', function (ev) {
                ev.preventDefault(); ev.stopPropagation();
                openEditor(el, btn);
            });
            actions.appendChild(save);
            actions.appendChild(cancel);
            actions.appendChild(btn);
            actions.appendChild(status);
            el.appendChild(actions);
            el.addEventListener('click', function (ev) {
                if (actions.contains(ev.target)) return;
                if (!state.active) {
                    ev.preventDefault(); ev.stopPropagation();
                    beginInline(state);
                } else if (ev.target.closest && ev.target.closest('a')) {
                    ev.preventDefault();
                }
            });
            el.addEventListener('keydown', function (ev) {
                if (!state.active || actions.contains(ev.target)) return;
                if (ev.key === 'Escape') {
                    ev.preventDefault();
                    cancelInline(state, true);
                } else if (ev.key === 'Enter' && (ev.ctrlKey || ev.metaKey)) {
                    ev.preventDefault();
                    saveInline(state);
                }
            });
            el.addEventListener('drop', function (ev) {
                if (state.active) ev.preventDefault();
            });
            el.addEventListener('paste', function (ev) {
                if (!state.active || actions.contains(ev.target)) return;
                ev.preventDefault();
                document.execCommand('insertText', false, ev.clipboardData.getData('text/plain'));
            });
        });
    }

    /* ------------------------------------------------------ editor panel */
    var activePanel = null;

    function closeEditor(panel, force) {
        if (activePanel !== panel) return;
        if (!force && (panel._hasUploads || panel._dirty)) {
            var message = panel._hasUploads
                ? 'Close the editor and discard unsaved changes and unfinished file insertions?'
                : 'Discard unsaved changes?';
            if (!confirm(message)) return;
        }
        document.removeEventListener('keydown', panel._keys);
        if (panel._dialog) panel._dialog.deactivate();
        panel._cancelPreview();
        window.cmsInsertMedia = null;
        panel._overlay.remove();
        panel.remove();
        activePanel = null;
    }

    function openEditor(regionEl, opener) {
        var inline = regionEl._cmsInlineState;
        if (inline && inline.busy) return;
        if (activePanel) {
            closeEditor(activePanel, false);
            if (activePanel) return;
        }
        var inlineTransfer = null;
        if (inline && inline.active && inline.ready && regionContentHtml(regionEl) !== inline.editingHtml) {
            try {
                inlineTransfer = {
                    markdown: window.PagecoreEditorState.inlineMarkdown(regionEl),
                    signature: window.PagecoreEditorState.inlineContentSignature(regionEl),
                    revision: inline.revision
                };
            } catch (err) {
                if (!confirm('This inline edit cannot be converted to Markdown. Discard these changes and open Markdown?')) return;
            }
        }
        var key = regionEl.getAttribute('data-cms-key');
        var isPost = key.indexOf('post:') === 0;
        var isPage = regionEl.getAttribute('data-cms-page') === '1';
        var hasMeta = isPost || isPage;
        var currentDraft = null;
        var publishedRevision = 'missing';
        var busy = false;
        var editGeneration = 0;
        var editorState = window.PagecoreEditorState.create();
        var reviewedRevision = null;
        var reviewGeneration = 0;
        var pendingUploads = 0;
        var failedUploads = [];
        var mediaPicker = null;

        var overlay = h('div', 'cms-overlay');
        overlay.addEventListener('click', function () { closeEditor(panel, false); });

        var panel = h('div', 'cms-panel ' + (hasMeta ? 'cms-panel-post' : 'cms-panel-region'));
        activePanel = panel;
        panel._overlay = overlay;
        panel._dirty = false;
        panel._cancelPreview = editorState.cancelPreview;
        panel.setAttribute('aria-labelledby', 'cms-editor-title');

        var head = h('div', 'cms-panel-head');
        var titleWrap = h('div', 'cms-panel-title');
        titleWrap.appendChild(h('span', 'cms-panel-kicker', isPost ? 'Post editor' : (isPage ? 'Page editor' : 'Page content')));
        var editorTitle = h('strong', null, isPost ? 'Edit post' : (isPage ? 'Edit page' : 'Edit content'));
        editorTitle.id = 'cms-editor-title';
        titleWrap.appendChild(editorTitle);
        titleWrap.appendChild(h('code', null, key));
        head.appendChild(titleWrap);
        var close = h('button', 'cms-panel-close');
        close.setAttribute('aria-label', 'Close editor');
        close.appendChild(icon('close'));
        close.type = 'button';
        close.addEventListener('click', function () { closeEditor(panel, false); });
        head.appendChild(close);
        panel.appendChild(head);

        var body = h('div', 'cms-panel-body');
        panel.appendChild(body);

        var draftState = h('div', 'cms-draft-state');
        draftState.appendChild(sessionRecovery());
        var draftMessage = h('div', null, 'Loading…');
        var draftReview = h('details', 'cms-draft-review');
        draftReview.hidden = true;
        draftReview.appendChild(h('summary', null, 'Review current published version'));
        draftReview.appendChild(h('p', null, 'Compare the published version with your draft and merge any changes before updating the draft base.'));
        var publishedReview = h('pre', null);
        draftReview.appendChild(publishedReview);
        var rebaseBtn = h('button', 'cms-btn cms-btn-ghost', 'Use reviewed version as draft base');
        rebaseBtn.type = 'button';
        draftReview.appendChild(rebaseBtn);
        draftState.appendChild(draftMessage);
        draftState.appendChild(draftReview);
        var uploadFailures = h('div', 'cms-upload-failures');
        uploadFailures.hidden = true;
        var uploadFailureMessage = h('p', null);
        uploadFailureMessage.setAttribute('role', 'status');
        var retryUploads = h('button', 'cms-btn cms-btn-ghost', 'Retry failed uploads');
        var discardUploads = h('button', 'cms-btn cms-btn-ghost', 'Discard failed uploads');
        retryUploads.type = discardUploads.type = 'button';
        uploadFailures.appendChild(uploadFailureMessage);
        uploadFailures.appendChild(retryUploads);
        uploadFailures.appendChild(discardUploads);
        draftState.appendChild(uploadFailures);
        var uploadPlacements = h('div', 'cms-upload-placements');
        uploadPlacements.hidden = true;
        draftState.appendChild(uploadPlacements);
        body.appendChild(draftState);

        /* post meta form */
        var metaInputs = null;
        var featuredDrop = null;
        var featuredFileInput = null;
        var featuredPreview = null;
        var featuredSelection = null;
        var featuredRemove = null;
        // Reuse the installation-wide upload limit instead of giving featured images a separate cap.
        var maxFeaturedImageMb = Number(CFG.maxUploadMb || 8);
        if (hasMeta) {
            var meta = h('div', 'cms-meta');
            metaInputs = {};
            [["title", isPage ? 'Page title' : 'Title', 'text', 'cms-field-wide'],
             ['date', 'Date (YYYY-MM-DD)', 'text', ''],
             ['category', 'Category', 'select', ''],
             ['excerpt', 'Excerpt (optional)', 'text', 'cms-field-wide'],
             ['tags', 'Tags (comma-separated)', 'text', 'cms-field-wide']
            ].filter(function (def) { return isPost || def[0] === 'title'; }).forEach(function (def) {
                var field = h('div', 'cms-field' + (def[3] ? ' ' + def[3] : ''));
                var lab = h('label', null, def[1]);
                field.appendChild(lab);
                var input;
                if (def[2] === 'select') {
                    input = document.createElement('select');
                    (CFG.categories || []).forEach(function (c) {
                        var o = document.createElement('option');
                        o.value = c[0]; o.textContent = c[1];
                        input.appendChild(o);
                    });
                } else {
                    input = document.createElement('input');
                    input.type = 'text';
                }
                input.setAttribute('aria-label', def[1]);
                input.disabled = true;
                input.addEventListener('input', markDirty);
                field.appendChild(input);
                metaInputs[def[0]] = input;
                meta.appendChild(field);
            });

            // Featured images use a file picker/drop target so editors never need to paste asset URLs.
            var featuredField = h('div', 'cms-field cms-field-wide');
            featuredField.appendChild(h('label', null, 'Featured image'));
            featuredFileInput = document.createElement('input');
            featuredFileInput.type = 'file';
            featuredFileInput.className = 'cms-featured-image-file';
            featuredFileInput.accept = 'image/jpeg,image/png,.jpg,.jpeg,.png';
            featuredFileInput.setAttribute('aria-label', 'Choose featured image');
            featuredDrop = h('div', 'cms-featured-image-drop');
            featuredDrop.tabIndex = 0;
            featuredDrop.setAttribute('role', 'button');
            featuredDrop.setAttribute('aria-label', 'Drag and drop a featured image or choose a file');
            featuredDrop.appendChild(h('strong', null, 'Drop a JPEG or PNG here'));
            featuredDrop.appendChild(h('span', null, 'or click to choose a file — maximum ' + maxFeaturedImageMb + ' MB'));
            featuredPreview = document.createElement('img');
            featuredPreview.className = 'cms-featured-image-preview';
            featuredPreview.alt = 'Selected featured image';
            featuredPreview.hidden = true;
            featuredSelection = h('span', 'cms-featured-image-selection', 'No featured image selected.');
            featuredRemove = h('button', 'cms-featured-image-remove', 'Remove image');
            featuredRemove.type = 'button';
            featuredRemove.hidden = true;
            // Keep the persisted front-matter value out of sight while replacing the editable URL field.
            var featuredImageValue = document.createElement('input');
            featuredImageValue.type = 'hidden';
            metaInputs.image = featuredImageValue;
            featuredField.appendChild(featuredFileInput);
            featuredField.appendChild(featuredDrop);
            featuredField.appendChild(featuredPreview);
            featuredField.appendChild(featuredSelection);
            featuredField.appendChild(featuredRemove);
            featuredField.appendChild(featuredImageValue);
            meta.appendChild(featuredField);
            body.appendChild(meta);
        }

        /* markdown editor */
        var area = h('div', 'cms-editor-area');
        var formatBar = h('div', 'cms-formatbar');
        [
            ['format_bold', 'Bold', '**', '**'],
            ['format_italic', 'Italic', '*', '*'],
            ['title', 'Heading', '## ', ''],
            ['format_list_bulleted', 'Bulleted list', '- ', ''],
            ['link', 'Link', '[', '](url)']
        ].forEach(function (def) {
            var format = h('button', 'cms-format-btn');
            format.type = 'button';
            format.disabled = true;
            format.title = def[1];
            format.setAttribute('aria-label', def[1]);
            format.appendChild(icon(def[0]));
            format.addEventListener('click', function () {
                if (ta.disabled) return;
                var start = ta.selectionStart;
                var end = ta.selectionEnd;
                var selected = ta.value.slice(start, end);
                var replacement = def[2] + selected + def[3];
                replaceMarkdown(replacement, start, end, 'end');
                ta.focus();
            });
            formatBar.appendChild(format);
        });
        area.appendChild(formatBar);
        var ta = h('textarea', 'cms-textarea');
        ta.placeholder = 'Loading…';
        ta.disabled = true;
        area.appendChild(ta);
        area.appendChild(h('div', 'cms-hint',
            'Markdown (headings #, lists -, tables |, images ![](url)). ' +
            'Paste or drag an image/PDF to upload it.'));
        body.appendChild(area);

        var prevLabel = h('div', 'cms-preview-label cms-content-preview-label', 'Preview');
        var preview = h('div', 'cms-preview');
        body.appendChild(prevLabel);
        body.appendChild(preview);

        var revLabel = h('div', 'cms-preview-label cms-revisions-label', 'Revisions');
        var revisions = h('div', 'cms-revisions', 'Loading revisions…');
        body.appendChild(revLabel);
        body.appendChild(revisions);

        var foot = h('div', 'cms-panel-foot');
        var draftBtn = h('button', 'cms-btn cms-btn-primary', 'Save draft');
        draftBtn.type = 'button';
        var mediaBtn = h('button', 'cms-btn cms-btn-ghost cms-media-open', 'Media library');
        mediaBtn.type = 'button';
        var previewBtn = h('button', 'cms-btn cms-btn-ghost', 'Preview draft');
        previewBtn.type = 'button';
        var publishBtn = h('button', 'cms-btn cms-btn-publish', 'Publish');
        publishBtn.type = 'button';
        var discardBtn = h('button', 'cms-btn cms-btn-ghost cms-btn-danger', 'Discard draft');
        discardBtn.type = 'button';
        var cancel = h('button', 'cms-btn cms-btn-ghost', 'Cancel');
        cancel.type = 'button';
        cancel.addEventListener('click', function () { closeEditor(panel, false); });
        var status = h('span', 'cms-status', '');
        status.setAttribute('role', 'status');
        foot.appendChild(draftBtn);
        foot.appendChild(publishBtn);
        foot.appendChild(mediaBtn);
        foot.appendChild(previewBtn);
        foot.appendChild(discardBtn);
        foot.appendChild(cancel);
        foot.appendChild(status);
        panel.appendChild(foot);

        document.body.appendChild(overlay);
        document.body.appendChild(panel);
        panel._dialog = window.PagecoreDialog.activate(panel, {
            opener: opener,
            initialFocus: close,
            permittedElements: [overlay],
            onRequestClose: function () { closeEditor(panel, false); }
        });

        function isOpen() {
            return activePanel === panel;
        }
        function canMutate() {
            return isOpen() && !busy && !ta.disabled && !panel._hasUploads && !sessionExpired;
        }
        function markDirty() {
            editGeneration += 1;
            panel._dirty = true;
        }
        function markSaved(generation) {
            panel._dirty = editGeneration !== generation;
            return !panel._dirty && !panel._hasUploads;
        }
        function setStatus(text, isError) {
            if (!isOpen()) return;
            status.className = isError ? 'cms-status cms-err' : 'cms-status';
            status.textContent = text || '';
        }
        function syncButtons() {
            uploadPlacements.hidden = uploadPlacements.childElementCount === 0;
            panel._hasUploads = pendingUploads > 0 || failedUploads.length > 0 || !uploadPlacements.hidden;
            var disabled = !canMutate();
            draftBtn.disabled = disabled;
            mediaBtn.disabled = disabled;
            previewBtn.disabled = disabled;
            publishBtn.disabled = disabled || draftNeedsReview();
            discardBtn.disabled = disabled || !currentDraft;
            rebaseBtn.disabled = disabled || reviewedRevision === null;
            uploadFailures.hidden = failedUploads.length === 0;
            discardUploads.disabled = busy || pendingUploads > 0;
            retryUploads.disabled = discardUploads.disabled || sessionExpired;
            uploadFailureMessage.textContent = failedUploads.length
                ? 'Upload failed for ' + failedUploads.map(function (upload) { return upload.file.name; }).join(', ') + '.'
                : '';
            Array.prototype.forEach.call(revisions.querySelectorAll('button'), function (button) {
                button.disabled = disabled;
            });
            // Keep the dedicated upload control in sync with saves and the initial content load.
            if (featuredFileInput) { featuredFileInput.disabled = disabled; }
            if (featuredDrop) {
                featuredDrop.classList.toggle('cms-featured-image-disabled', disabled);
                featuredDrop.setAttribute('aria-disabled', disabled ? 'true' : 'false');
            }
            if (featuredRemove) { featuredRemove.disabled = disabled; }
        }
        function setBusy(value) {
            busy = value;
            if (isOpen()) syncButtons();
        }
        window.cmsInsertMedia = function (source, markdown) {
            if (source !== mediaPicker || !canMutate() || !markdown) return false;
            mediaPicker = null;
            insertAttachment(markdown, ta.selectionStart, ta.selectionEnd, 'end');
            ta.focus();
            setStatus('Inserted file from media library.');
            return true;
        };
        function currentMeta() {
            if (!hasMeta || !metaInputs) { return {}; }
            if (isPage) {
                return { title: metaInputs.title.value, image: metaInputs.image.value };
            }
            return {
                title: metaInputs.title.value,
                date: metaInputs.date.value,
                category: metaInputs.category.value,
                image: metaInputs.image.value,
                excerpt: metaInputs.excerpt.value,
                tags: metaInputs.tags.value
            };
        }
        function currentPayload(target) {
            var revision = target === 'draft' ? draftRevision() : publishedRevision;
            var out = { key: key, markdown: ta.value, revision: revision };
            if (target === 'published') {
                out.draft_revision = draftRevision();
            } else {
                out.base_revision = publishedRevision;
            }
            var meta = currentMeta();
            Object.keys(meta).forEach(function (k) { out[k] = meta[k]; });
            return out;
        }
        function draftRevision() {
            return currentDraft && currentDraft.revision ? currentDraft.revision : 'missing';
        }
        function setMeta(meta) {
            if (!hasMeta || !metaInputs) { return; }
            meta = meta || {};
            metaInputs.title.value = meta.title || '';
            if (isPost) {
                metaInputs.date.value = meta.date || '';
                metaInputs.category.value = meta.category || '';
            }
            metaInputs.image.value = meta.image || '';
            if (isPost) {
                metaInputs.excerpt.value = meta.excerpt || '';
                metaInputs.tags.value = meta.tags || '';
            }
            updateFeaturedImageDisplay();
        }
        // Show the selected upload while retaining support for images stored by older posts.
        function updateFeaturedImageDisplay() {
            if (!metaInputs || !metaInputs.image || !featuredSelection) { return; }
            var url = metaInputs.image.value;
            featuredSelection.textContent = url ? 'Selected: ' + url : 'No featured image selected.';
            featuredPreview.hidden = !url;
            featuredPreview.removeAttribute('src');
            if (url) { featuredPreview.src = url; }
            featuredRemove.hidden = !url;
        }
        function fillEditor(payload) {
            ta.value = payload.markdown || '';
            editorState.adjustInsertions(ta.value);
            setMeta(payload.meta || {});
        }
        function draftNeedsReview() {
            return currentDraft !== null
                && (!currentDraft.base_revision || currentDraft.base_revision !== currentDraft.published_revision);
        }
        function updateDraftState(draft) {
            currentDraft = draft || null;
            draftMessage.textContent = currentDraft
                ? 'Loaded saved draft: ' + currentDraft.updated
                : 'No saved draft. Editing starts from the published version.';
            draftReview.hidden = !draftNeedsReview();
            if (draftReview.hidden) {
                draftReview.open = false;
                reviewedRevision = null;
            } else {
                draftMessage.textContent += ' Review the current published version before publishing this draft.';
            }
            syncButtons();
        }
        function replaceRegionHtml(html) {
            replaceRegionContent(regionEl, html);
        }
        function applyPayloadToPage(payload) {
            replaceRegionHtml(payload.html || '');
            if (hasMeta && payload.meta) {
                var h1 = document.querySelector('main h1');
                if (h1 && !regionEl.contains(h1) && payload.meta.title) { h1.textContent = payload.meta.title; }
                if (isPage && payload.meta.title) { document.title = payload.meta.title; }
            }
        }
        function renderRevisions(items) {
            revisions.innerHTML = '';
            if (!items || !items.length) {
                revisions.appendChild(h('p', 'cms-revisions-empty', 'No saved revisions for this content.'));
                return;
            }
            items.slice(0, 10).forEach(function (rev) {
                var row = h('div', 'cms-revision-row');
                row.appendChild(h('span', null, rev.label));
                var restore = h('button', 'cms-revision-restore', 'Restore');
                restore.type = 'button';
                restore.disabled = !canMutate();
                restore.addEventListener('click', function () { restoreRevision(rev.id, rev.label); });
                row.appendChild(restore);
                revisions.appendChild(row);
            });
        }
        function loadRevisions() {
            apiGetAction('revisions', key).then(function (res) {
                if (!isOpen()) return;
                if (!res.ok) { throw new Error(res.error || 'Could not load revisions.'); }
                renderRevisions(res.revisions || []);
            }).catch(function (err) {
                if (!isOpen()) return;
                revisions.innerHTML = '';
                revisions.appendChild(h('p', 'cms-revisions-empty', err.message));
            });
        }
        function renderPreview() {
            if (!isOpen() || ta.disabled || sessionExpired) return;
            var request = editorState.beginPreview();
            CLIENT.post('preview', { markdown: ta.value }, { signal: request.signal }).then(function (res) {
                if (isOpen() && editorState.isCurrentPreview(request.generation)) { preview.innerHTML = res.html; }
            }).catch(function (err) {
                if (isOpen() && err.name !== 'AbortError' && editorState.isCurrentPreview(request.generation)) { setStatus(err.message, true); }
            });
        }
        function saveDraft(openPreview) {
            if (!canMutate()) return;
            var win = openPreview ? window.open('about:blank', '_blank') : null;
            var generation = editGeneration;
            setBusy(true);
            setStatus('Saving draft…');
            return api('save-draft', currentPayload('draft')).then(function (res) {
                if (!isOpen()) {
                    if (win) win.close();
                    return;
                }
                updateDraftState(res.draft);
                setStatus(markSaved(generation) ? 'Draft saved.' : 'Draft saved. Newer edits are unsaved.');
                if (win && res.draft && res.draft.preview_url) {
                    win.location.href = res.draft.preview_url;
                }
                return res;
            }).catch(function (err) {
                if (win) { win.close(); }
                setStatus(err.message, true);
            }).then(function (res) {
                setBusy(false);
                return res;
            });
        }
        function publishCurrent() {
            if (!canMutate() || draftNeedsReview()) return;
            var generation = editGeneration;
            setBusy(true);
            setStatus('Publishing…');
            api('publish', currentPayload('published')).then(function (res) {
                if (!isOpen()) return;
                publishedRevision = res.revision || publishedRevision;
                updateDraftState(null);
                applyPayloadToPage(res);
                if (!markSaved(generation)) {
                    setStatus('Published. Newer edits are unsaved.');
                    return;
                }
                if (isPage && res.url && res.url !== window.location.pathname) {
                    window.location.href = res.url + '#cms-edit';
                    return;
                }
                closeEditor(panel, true);
            }).catch(function (err) {
                setStatus(err.message, true);
            }).then(function () {
                setBusy(false);
            });
        }
        draftReview.addEventListener('toggle', function () {
            var generation = ++reviewGeneration;
            reviewedRevision = null;
            syncButtons();
            if (!draftReview.open || !isOpen()) return;
            publishedReview.textContent = 'Loading published version…';
            apiGet(key).then(function (res) {
                if (!isOpen() || !draftReview.open || !draftNeedsReview() || generation !== reviewGeneration) return;
                if (!res.draft || res.draft.revision !== draftRevision()) {
                    throw new Error('The saved draft changed. Reopen this editor to review it.');
                }
                var meta = res.meta || {};
                var metadata = Object.keys(meta).map(function (field) { return field + ': ' + meta[field]; }).join('\n');
                publishedReview.textContent = res.revision === 'missing'
                    ? 'There is no published version.'
                    : (metadata ? metadata + '\n\n' : '') + (res.markdown || '');
                reviewedRevision = res.revision;
                syncButtons();
            }).catch(function (err) {
                if (generation === reviewGeneration) {
                    publishedReview.textContent = err.message || 'Could not load the current published version.';
                }
            });
        });
        rebaseBtn.addEventListener('click', function () {
            if (!canMutate() || !draftNeedsReview() || reviewedRevision === null) return;
            var payload = currentPayload('draft');
            payload.base_revision = reviewedRevision;
            payload.rebase = '1';
            var generation = editGeneration;
            setBusy(true);
            setStatus('Updating draft base…');
            api('save-draft', payload).then(function (res) {
                if (!isOpen()) return;
                publishedRevision = res.draft.base_revision;
                updateDraftState(res.draft);
                setStatus(markSaved(generation) ? 'Draft base updated.' : 'Draft base updated. Newer edits are unsaved.');
            }).catch(function (err) {
                draftReview.open = false;
                reviewedRevision = null;
                setStatus(err.message, true);
            }).finally(function () {
                setBusy(false);
            });
        });
        function discardDraft() {
            if (!canMutate() || !currentDraft || !confirm('Discard the saved draft and return to the published version?')) return;
            var generation = editGeneration;
            setBusy(true);
            setStatus('Discarding draft…');
            api('discard-draft', { key: key, revision: draftRevision() }).then(function (res) {
                if (!isOpen()) return;
                var clean = markSaved(generation);
                if (clean) {
                    fillEditor(res);
                    publishedRevision = res.revision || publishedRevision;
                    renderPreview();
                }
                updateDraftState(null);
                setStatus(clean ? 'Draft discarded.' : 'Draft discarded. Newer edits are unsaved.');
            }).catch(function (err) {
                setStatus(err.message, true);
            }).then(function () {
                setBusy(false);
            });
        }
        function restoreRevision(id, label) {
            if (!canMutate() || !confirm('Restore revision from ' + label + '? It will replace the published version.')) return;
            var generation = editGeneration;
            setBusy(true);
            setStatus('Restoring revision…');
            api('restore', { key: key, revision: id, expected_revision: publishedRevision, draft_revision: draftRevision() }).then(function (res) {
                if (!isOpen()) return;
                publishedRevision = res.revision || publishedRevision;
                var clean = markSaved(generation);
                if (clean) {
                    fillEditor(res);
                    renderPreview();
                }
                applyPayloadToPage(res);
                updateDraftState(null);
                if (clean && isPage && res.url && res.url !== window.location.pathname) {
                    window.location.href = res.url + '#cms-edit';
                    return;
                }
                loadRevisions();
                setStatus(clean ? 'Revision restored.' : 'Revision restored. Newer edits are unsaved.');
            }).catch(function (err) {
                setStatus(err.message, true);
            }).then(function () {
                setBusy(false);
            });
        }

        function showEditorContent(res) {
            if (!isOpen()) return;
            cancelInline(inline, false);
            publishedRevision = res.revision || 'missing';
            fillEditor(res.draft || res);
            if (inlineTransfer) {
                ta.value = inlineTransfer.markdown;
                editorState.adjustInsertions(ta.value);
                markDirty();
            }
            ta.disabled = false;
            ta.placeholder = '';
            if (metaInputs) {
                Object.keys(metaInputs).forEach(function (name) { metaInputs[name].disabled = false; });
            }
            Array.prototype.forEach.call(formatBar.children, function (button) { button.disabled = false; });
            updateDraftState(res.draft || null);
            renderPreview();
            loadRevisions();
        }
        function loadEditorContent() {
            apiGet(key).then(function (res) {
                if (!isOpen()) return;
                if (!inlineTransfer) { showEditorContent(res); return; }
                if (res.draft || (res.revision || 'missing') !== inlineTransfer.revision) {
                    closeEditor(panel, true);
                    inline.status.textContent = 'A saved draft exists or the publication changed. Cancel your inline edit before opening the current Markdown.';
                    inline.status.classList.add('cms-inline-error');
                    return;
                }
                return inlinePreviewMatches(inlineTransfer.markdown, inlineTransfer.signature).then(function (matches) {
                    if (!isOpen()) return;
                    if (!matches && !confirm('Some inline formatting has no Markdown equivalent. Open Markdown with the converted text?')) {
                        closeEditor(panel, true);
                        return;
                    }
                    showEditorContent(res);
                });
            }).catch(function (err) {
                setStatus(err.message, true);
            });
        }
        panel._syncSession = function (resumed) {
            syncButtons();
            if (!resumed) return;
            setStatus('Editing session restored.');
            if (ta.disabled) {
                loadEditorContent();
            } else {
                renderPreview();
                loadRevisions();
            }
        };
        if (!sessionExpired) loadEditorContent();

        /* preview (debounced server render) */
        var t = null;
        var pendingEdit = null;
        ta.addEventListener('beforeinput', function (ev) {
            if (ev.isComposing || !ev.inputType) return;
            var edit = { start: ta.selectionStart, end: ta.selectionEnd, inputType: ev.inputType };
            pendingEdit = edit;
            // A cancelled beforeinput has no matching input event.
            window.setTimeout(function () { if (pendingEdit === edit) pendingEdit = null; }, 0);
        });
        ta.addEventListener('input', function (ev) {
            var edit = pendingEdit;
            pendingEdit = null;
            editorState.adjustInsertions(ta.value, edit && !ev.isComposing && ev.inputType === edit.inputType ? edit : null);
            markDirty();
            clearTimeout(t);
            t = setTimeout(renderPreview, 450);
        });

        function replaceMarkdown(text, start, end, selectionMode) {
            ta.setRangeText(text, start, end, selectionMode);
            editorState.adjustInsertions(ta.value, { start: start, end: end });
            ta.dispatchEvent(new Event('input'));
        }

        function insertAttachment(markdown, start, end, selectionMode) {
            var pad = start > 0 && ta.value[start - 1] !== '\n' ? '\n\n' : '';
            replaceMarkdown(pad + markdown + '\n', start, end, selectionMode);
        }

        /* uploads: paste + drag/drop */
        function offerUploadPlacement(file, uploaded) {
            var row = h('div', 'cms-upload-placement');
            var message = h('p', null, 'Choose where to insert ' + file.name + '.');
            message.setAttribute('role', 'status');
            var insert = h('button', 'cms-btn cms-btn-ghost', 'Insert at cursor');
            var skip = h('button', 'cms-btn cms-btn-ghost', 'Skip insertion');
            insert.type = skip.type = 'button';
            insert.addEventListener('click', function () {
                var offset = ta.selectionStart;
                insertAttachment(uploaded.markdown, offset, offset, 'preserve');
                row.remove();
                syncButtons();
                ta.focus();
                setStatus('Uploaded: ' + uploaded.url);
            });
            skip.addEventListener('click', function () {
                row.remove();
                syncButtons();
                ta.focus();
                setStatus('File available in the media library: ' + file.name);
            });
            row.append(message, insert, skip);
            uploadPlacements.appendChild(row);
        }

        function uploadFile(upload) {
            var file = upload.file;
            pendingUploads += 1;
            syncButtons();
            editorState.enqueueUpload(function () {
                if (!isOpen()) return;
                if (sessionExpired) throw new Error('Resume your editing session to retry this upload.');
                setStatus('Uploading: ' + file.name + '…');
                var fd = new FormData();
                fd.append('file', file, file.name);
                return api('upload', fd, true).then(function (res) {
                    if (!isOpen()) return;
                    var offset = upload.insertion.offset;
                    editorState.releaseInsertion(upload.insertion);
                    if (offset === null) {
                        offerUploadPlacement(file, res);
                        setStatus('Uploaded. Choose where to insert the file.');
                        return;
                    }
                    // This upload owns an insertion point, never the current selection.
                    insertAttachment(res.markdown, offset, offset, 'preserve');
                    setStatus('Uploaded: ' + res.url);
                });
            }).catch(function (err) {
                if (!isOpen()) return;
                failedUploads.push(upload);
                setStatus(err.message || 'Network error while uploading.', true);
            }).finally(function () {
                pendingUploads -= 1;
                if (isOpen()) syncButtons();
            });
        }
        function queueFiles(files, offset = ta.selectionStart) {
            if (!files || !files.length || ta.disabled || busy || sessionExpired || !isOpen()) return;
            Array.prototype.forEach.call(files, function (file) {
                uploadFile({ file: file, insertion: editorState.trackInsertion(offset) });
            });
        }
        retryUploads.addEventListener('click', function () {
            var files = failedUploads;
            failedUploads = [];
            files.forEach(uploadFile);
        });
        discardUploads.addEventListener('click', function () {
            failedUploads.forEach(function (upload) { editorState.releaseInsertion(upload.insertion); });
            failedUploads = [];
            syncButtons();
            setStatus('Failed uploads discarded.');
        });
        ta.addEventListener('paste', function (ev) {
            var files = ev.clipboardData && ev.clipboardData.files;
            if (files && files.length) {
                ev.preventDefault();
                queueFiles(files);
            }
        });
        ['dragover', 'dragenter'].forEach(function (evName) {
            ta.addEventListener(evName, function (ev) {
                ev.preventDefault();
                ta.classList.add('cms-dragover');
            });
        });
        ['dragleave', 'drop'].forEach(function (evName) {
            ta.addEventListener(evName, function (ev) {
                ev.preventDefault();
                ta.classList.remove('cms-dragover');
            });
        });
        ta.addEventListener('drop', function (ev) {
            var files = ev.dataTransfer && ev.dataTransfer.files;
            if (!files || !files.length) return;
            var position = typeof document.caretPositionFromPoint === 'function'
                ? document.caretPositionFromPoint(ev.clientX, ev.clientY) : null;
            queueFiles(files, position && position.offsetNode === ta ? position.offset : ta.selectionStart);
        });

        // Upload a featured image and immediately persist its URL in the post's draft metadata.
        function saveFeaturedImage(file) {
            if (!file || !hasMeta || !canMutate()) return;
            var validMime = file.type === 'image/jpeg' || file.type === 'image/png';
            var validExtension = /\.(jpe?g|png)$/i.test(file.name || '');
            if ((file.type && !validMime) || (!file.type && !validExtension)) {
                setStatus('Featured image must be a JPEG or PNG file.', true);
                return;
            }
            if (file.size > maxFeaturedImageMb * 1024 * 1024) {
                setStatus('Featured image exceeds the ' + maxFeaturedImageMb + ' MB limit.', true);
                return;
            }
            setBusy(true);
            setStatus('Uploading featured image: ' + file.name + '…');
            var fd = new FormData();
            fd.append('file', file, file.name);
            // The shared endpoint receives the scope flag for JPEG/PNG-only server validation.
            fd.append('featured_image', '1');
            var generation;
            api('upload', fd, true).then(function (upload) {
                if (!isOpen()) return;
                metaInputs.image.value = upload.url;
                updateFeaturedImageDisplay();
                markDirty();
                generation = editGeneration;
                setStatus('Saving featured image to draft…');
                return api('save-draft', currentPayload('draft'));
            }).then(function (saved) {
                if (!isOpen()) return;
                updateDraftState(saved.draft);
                setStatus(markSaved(generation)
                    ? 'Featured image saved automatically to draft.'
                    : 'Featured image saved automatically to draft. Newer edits are unsaved.');
            }).catch(function (err) {
                setStatus(err.message || 'Network error while uploading featured image.', true);
            }).then(function () {
                setBusy(false);
            });
        }
        // The drop target and picker share validation and automatic draft persistence.
        if (featuredFileInput) {
            featuredFileInput.addEventListener('change', function () {
                var file = featuredFileInput.files && featuredFileInput.files[0];
                featuredFileInput.value = '';
                saveFeaturedImage(file);
            });
            featuredDrop.addEventListener('click', function () {
                if (canMutate()) { featuredFileInput.click(); }
            });
            featuredDrop.addEventListener('keydown', function (ev) {
                if ((ev.key === 'Enter' || ev.key === ' ') && canMutate()) {
                    ev.preventDefault();
                    featuredFileInput.click();
                }
            });
            ['dragover', 'dragenter'].forEach(function (evName) {
                featuredDrop.addEventListener(evName, function (ev) {
                    ev.preventDefault();
                    if (canMutate()) { featuredDrop.classList.add('cms-featured-image-dragover'); }
                });
            });
            ['dragleave', 'drop'].forEach(function (evName) {
                featuredDrop.addEventListener(evName, function (ev) {
                    ev.preventDefault();
                    featuredDrop.classList.remove('cms-featured-image-dragover');
                });
            });
            featuredDrop.addEventListener('drop', function (ev) {
                var files = ev.dataTransfer && ev.dataTransfer.files;
                if (files && files.length) { saveFeaturedImage(files[0]); }
            });
            featuredRemove.addEventListener('click', function () {
                // Removing a selection keeps the existing asset intact and marks only page/post metadata as changed.
                metaInputs.image.value = '';
                updateFeaturedImageDisplay();
                markDirty();
            });
        }

        draftBtn.addEventListener('click', function () { saveDraft(false); });
        mediaBtn.addEventListener('click', function () {
            mediaPicker = window.open(MEDIA + '?picker=1', '_blank', 'width=1100,height=760');
            if (!mediaPicker) setStatus('Allow pop-ups to open the media library.', true);
        });
        previewBtn.addEventListener('click', function () { saveDraft(true); });
        publishBtn.addEventListener('click', publishCurrent);
        discardBtn.addEventListener('click', discardDraft);
        syncButtons();

        panel._keys = function (ev) {
            if ((ev.ctrlKey || ev.metaKey) && ev.key.toLowerCase() === 's') {
                ev.preventDefault();
                saveDraft(false);
            }
        };
        document.addEventListener('keydown', panel._keys);
    }

    /* ------------------------------------------------------- add post UI */
    function bindAddPost() {
        Array.prototype.forEach.call(document.querySelectorAll('.cms-add-post'), function (btn) {
            btn.addEventListener('click', function () {
                var cat = btn.getAttribute('data-cms-category');
                var modal = h('div', 'cms-modal');
                var box = h('div', 'cms-modal-box');
                var modalTitle = h('h3', null, 'New post');
                modalTitle.id = 'cms-new-post-title-heading';
                box.appendChild(modalTitle);
                var label = h('label', 'cms-modal-label', 'Post title');
                label.htmlFor = 'cms-new-post-title';
                box.appendChild(label);
                var input = document.createElement('input');
                input.id = 'cms-new-post-title';
                input.name = 'title';
                input.type = 'text';
                input.placeholder = 'Post title';
                input.autocomplete = 'off';
                input.enterKeyHint = 'done';
                box.appendChild(input);
                var actions = h('div', 'cms-modal-actions');
                var ok = h('button', 'cms-btn cms-btn-primary', 'Create');
                ok.type = 'button';
                var no = h('button', 'cms-btn cms-btn-ghost', 'Cancel');
                no.type = 'button';
                var status = h('div', 'cms-status cms-err');
                status.setAttribute('role', 'status');
                var dialogController = null;
                function closeModal() {
                    if (dialogController) dialogController.deactivate();
                    modal.remove();
                }
                no.addEventListener('click', closeModal);
                ok.addEventListener('click', function () {
                    var title = input.value.trim();
                    if (!title) { input.focus(); return; }
                    ok.disabled = true;
                    status.textContent = '';
                    api('create-post', { title: title, category: cat }).then(function (res) {
                        if (dialogController.active) location.href = res.url + '#cms-edit';
                    }).catch(function (err) {
                        if (!dialogController.active) return;
                        status.textContent = err.message;
                        ok.disabled = false;
                    });
                });
                input.addEventListener('keydown', function (ev) {
                    if (ev.key === 'Enter') ok.click();
                });
                actions.appendChild(no); actions.appendChild(ok);
                box.appendChild(actions);
                box.appendChild(status);
                box.appendChild(sessionRecovery());
                modal.appendChild(box);
                modal.setAttribute('aria-labelledby', modalTitle.id);
                modal.addEventListener('click', function (ev) { if (ev.target === modal) closeModal(); });
                document.body.appendChild(modal);
                dialogController = window.PagecoreDialog.activate(modal, {
                    opener: btn,
                    initialFocus: input,
                    onRequestClose: closeModal
                });
            });
        });
    }

    /* --------------------------------------------------------------- init */
    function init() {
        buildToolbar();
        decorateRegions();
        bindAddPost();
        if (location.hash === '#cms-edit') {
            var region = document.querySelector('.cms-editable[data-cms-key^="post:"]')
                      || document.querySelector('.cms-editable');
            if (region) openEditor(region);
        }
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
