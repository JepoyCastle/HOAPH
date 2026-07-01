/**
 * Unified Notification Surface — G3
 *
 * Replaces ad-hoc `alert()`, `confirm()`, `prompt()`, and the legacy
 * `App.showToast()` call sites with a single `App.notify` API.
 *
 *   App.notify(msg, opts?)            // generic
 *   App.notify.success(msg, opts?)
 *   App.notify.error(msg, opts?)
 *   App.notify.warning(msg, opts?)
 *   App.notify.info(msg, opts?)
 *   App.notify.confirm(msg, opts?) -> Promise<boolean>
 *   App.notify.prompt(msg, opts?)  -> Promise<string|null>
 *
 *   opts:
 *     type     : 'success' | 'danger' | 'warning' | 'info'
 *     title    : optional bold header
 *     duration : auto-dismiss ms (default 4000; 0 = sticky)
 *     sticky   : boolean alias for duration:0
 *     html     : if true, the caller is responsible for sanitization
 *
 * SECURITY: by default, `msg` and `title` are passed through
 * `App.sanitizeHTML()`. Pass `html: true` ONLY when the caller has
 * already sanitized the value — never with raw user input.
 *
 * Back-compat: `App.showToast(msg, type)` is monkey-patched to delegate.
 */
(function () {
    'use strict';
    if (typeof App === 'undefined') {
        // eslint-disable-next-line no-console
        console.error('[notify] App singleton not found; module not initialized.');
        return;
    }

    const CONTAINER_ID = 'app-notify-container';
    const TYPE_META = {
        success: { bg: 'bg-success', icon: 'bi-check-circle-fill', label: 'Success' },
        danger:  { bg: 'bg-danger',  icon: 'bi-x-octagon-fill',     label: 'Error'   },
        warning: { bg: 'bg-warning text-dark', icon: 'bi-exclamation-triangle-fill', label: 'Warning' },
        info:    { bg: 'bg-info text-dark',    icon: 'bi-info-circle-fill',          label: 'Info'    }
    };

    function _safe(value, allowHtml) {
        if (value === null || value === undefined) return '';
        if (allowHtml) return String(value);
        return App.sanitizeHTML(String(value));
    }

    function _container() {
        let el = document.getElementById(CONTAINER_ID);
        if (!el) {
            el = document.createElement('div');
            el.id = CONTAINER_ID;
            el.className = 'toast-container position-fixed top-0 end-0 p-3';
            el.style.zIndex = '9999';
            document.body.appendChild(el);
        }
        return el;
    }

    function _normalizeOpts(opts) {
        opts = opts || {};
        const type = TYPE_META[opts.type] ? opts.type : 'info';
        let duration = (typeof opts.duration === 'number') ? opts.duration : 4000;
        if (opts.sticky) duration = 0;
        return { type, duration, title: opts.title || '', html: !!opts.html };
    }

    function notify(msg, opts) {
        const { type, duration, title, html } = _normalizeOpts(opts);
        const meta = TYPE_META[type];
        const safeBody = _safe(msg, html);
        const safeTitle = _safe(title, html);

        const wrapper = document.createElement('div');
        wrapper.className = `toast show align-items-center text-white ${meta.bg} border-0`;
        wrapper.setAttribute('role', 'alert');
        wrapper.setAttribute('aria-live', 'assertive');
        wrapper.setAttribute('aria-atomic', 'true');

        if (safeTitle) {
            wrapper.innerHTML = `
                <div class="toast-header ${meta.bg} text-white border-0">
                    <i class="bi ${meta.icon} me-2"></i>
                    <strong class="me-auto">${safeTitle}</strong>
                    <button type="button" class="btn-close btn-close-white" data-notify-close aria-label="Close"></button>
                </div>
                <div class="toast-body">${safeBody}</div>`;
        } else {
            wrapper.innerHTML = `
                <div class="d-flex">
                    <div class="toast-body"><i class="bi ${meta.icon} me-2"></i>${safeBody}</div>
                    <button type="button" class="btn-close btn-close-white me-2 m-auto" data-notify-close aria-label="Close"></button>
                </div>`;
        }

        const close = () => {
            if (!wrapper.parentNode) return;
            wrapper.classList.add('fade');
            setTimeout(() => { try { wrapper.remove(); } catch (e) { /* noop */ } }, 150);
        };

        wrapper.querySelector('[data-notify-close]')?.addEventListener('click', close);
        _container().appendChild(wrapper);

        let timer = null;
        if (duration > 0) timer = setTimeout(close, duration);

        return {
            close: () => { if (timer) clearTimeout(timer); close(); },
            element: wrapper
        };
    }

    notify.success = (msg, opts) => notify(msg, Object.assign({ type: 'success' }, opts || {}));
    notify.error   = (msg, opts) => notify(msg, Object.assign({ type: 'danger',  duration: 6000 }, opts || {}));
    notify.warning = (msg, opts) => notify(msg, Object.assign({ type: 'warning', duration: 6000 }, opts || {}));
    notify.info    = (msg, opts) => notify(msg, Object.assign({ type: 'info' }, opts || {}));

    // ── Modal-based confirm / prompt ───────────────────────────────────────
    let _modalSeq = 0;

    function _ensureModalRoot() {
        let root = document.getElementById('app-notify-modal-root');
        if (!root) {
            root = document.createElement('div');
            root.id = 'app-notify-modal-root';
            document.body.appendChild(root);
        }
        return root;
    }

    function _modalShell({ title, bodyHtml, footerHtml, variant }) {
        const id = `notify-modal-${++_modalSeq}`;
        const headerBg = TYPE_META[variant] ? TYPE_META[variant].bg : '';
        const headerCls = headerBg ? `${headerBg} text-white` : '';
        const closeBtnCls = headerBg ? 'btn-close-white' : '';
        const wrapper = document.createElement('div');
        wrapper.innerHTML = `
            <div class="modal fade" id="${id}" tabindex="-1" aria-modal="true" role="dialog">
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content">
                        <div class="modal-header ${headerCls}">
                            <h5 class="modal-title">${title}</h5>
                            <button type="button" class="btn-close ${closeBtnCls}" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">${bodyHtml}</div>
                        <div class="modal-footer">${footerHtml}</div>
                    </div>
                </div>
            </div>`;
        _ensureModalRoot().appendChild(wrapper);
        return { id, root: wrapper };
    }

    notify.confirm = function (msg, opts) {
        opts = opts || {};
        const variant = TYPE_META[opts.type] ? opts.type : 'warning';
        const safeMsg = _safe(msg, !!opts.html);
        const safeTitle = _safe(opts.title || 'Please confirm', !!opts.html);
        const okLabel = _safe(opts.okLabel || 'Confirm', false);
        const cancelLabel = _safe(opts.cancelLabel || 'Cancel', false);
        const okClass = App.sanitizeHTML(opts.okClass || (variant === 'danger' ? 'btn-danger' : 'btn-primary'));

        const { id, root } = _modalShell({
            title: safeTitle,
            variant,
            bodyHtml: `<p class="mb-0">${safeMsg}</p>`,
            footerHtml: `
                <button type="button" class="btn btn-secondary" data-notify-cancel data-bs-dismiss="modal">${cancelLabel}</button>
                <button type="button" class="btn ${okClass}" data-notify-ok>${okLabel}</button>`
        });

        return new Promise((resolve) => {
            const modalEl = root.querySelector('#' + id);
            const bs = bootstrap.Modal.getOrCreateInstance(modalEl);
            let result = false;

            modalEl.querySelector('[data-notify-ok]').addEventListener('click', () => {
                result = true;
                bs.hide();
            });
            modalEl.addEventListener('hidden.bs.modal', () => {
                try { bs.dispose(); } catch (e) { /* noop */ }
                root.remove();
                resolve(result);
            });
            bs.show();
        });
    };

    notify.prompt = function (msg, opts) {
        opts = opts || {};
        const safeMsg = _safe(msg, !!opts.html);
        const safeTitle = _safe(opts.title || 'Input required', !!opts.html);
        const okLabel = _safe(opts.okLabel || 'OK', false);
        const cancelLabel = _safe(opts.cancelLabel || 'Cancel', false);
        const placeholder = _safe(opts.placeholder || '', false);
        const defaultValue = _safe(opts.defaultValue || '', false);
        const inputType = (opts.inputType === 'textarea') ? 'textarea' : 'input';
        const inputHtml = inputType === 'textarea'
            ? `<textarea class="form-control" data-notify-input rows="3" placeholder="${placeholder}">${defaultValue}</textarea>`
            : `<input type="${_safe(opts.htmlType || 'text', false)}" class="form-control" data-notify-input placeholder="${placeholder}" value="${defaultValue}">`;

        const { id, root } = _modalShell({
            title: safeTitle,
            variant: 'info',
            bodyHtml: `<p>${safeMsg}</p>${inputHtml}`,
            footerHtml: `
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">${cancelLabel}</button>
                <button type="button" class="btn btn-primary" data-notify-ok>${okLabel}</button>`
        });

        return new Promise((resolve) => {
            const modalEl = root.querySelector('#' + id);
            const bs = bootstrap.Modal.getOrCreateInstance(modalEl);
            const input = modalEl.querySelector('[data-notify-input]');
            let value = null;

            const submit = () => { value = input.value; bs.hide(); };
            modalEl.querySelector('[data-notify-ok]').addEventListener('click', submit);
            input.addEventListener('keydown', (e) => {
                if (e.key === 'Enter' && inputType !== 'textarea') { e.preventDefault(); submit(); }
            });
            modalEl.addEventListener('shown.bs.modal', () => input.focus());
            modalEl.addEventListener('hidden.bs.modal', () => {
                try { bs.dispose(); } catch (e) { /* noop */ }
                root.remove();
                resolve(value);
            });
            bs.show();
        });
    };

    // Attach to App
    App.notify = notify;

    // Back-compat: route legacy showToast through the new surface so existing
    // call sites benefit from stacking + sanitization without edits.
    const _legacyShowToast = App.showToast;
    App.showToast = function (message, type) {
        const t = (type === 'danger' || type === 'warning' || type === 'info' || type === 'success') ? type : 'success';
        return notify(message, { type: t });
    };
    // Preserve legacy reference for diagnostics.
    App._legacyShowToast = _legacyShowToast;
})();
