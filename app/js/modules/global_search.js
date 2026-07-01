/**
 * Global Search (G8)
 *
 * Bootstrap modal triggered by Cmd-K / Ctrl-K. Sends the trimmed query
 * to the `search_global` endpoint (debounced 250ms) and renders grouped
 * results. Selecting a result navigates the SPA to the result's `route`.
 *
 * Usage:
 *   App.openGlobalSearch();              // imperatively open
 *   Cmd-K (macOS) / Ctrl-K (others)      // global hotkey
 *
 * Depends on:
 *   - App.api(action, payload, method)
 *   - App.sanitizeHTML(value)
 *   - App.navigateTo(route)              (existing SPA router)
 *
 * Multi-tenant note: backend is tenant-scoped via session.
 */
(function () {
    'use strict';
    if (typeof App === 'undefined' || typeof window === 'undefined') return;

    // ── State ──────────────────────────────────────────────────────────────
    App.globalSearchState = {
        modal: null,
        inputEl: null,
        resultsEl: null,
        statusEl: null,
        debounceTimer: null,
        lastQuery: '',
        results: [],
        selectedIdx: -1,
        loading: false,
    };

    const DOMAIN_LABELS = {
        properties: { label: 'Properties', icon: 'bi-house', color: 'primary' },
        owners:     { label: 'Owners',     icon: 'bi-person', color: 'info' },
        payments:   { label: 'Payments',   icon: 'bi-receipt', color: 'success' },
        permits:    { label: 'Permits',    icon: 'bi-hammer', color: 'warning' },
        concerns:   { label: 'Concerns',   icon: 'bi-chat-left-dots', color: 'secondary' },
    };

    function _sanitize(v) {
        if (typeof App.sanitizeHTML === 'function') return App.sanitizeHTML(String(v ?? ''));
        return String(v ?? '').replace(/[&<>"']/g, c => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
        }[c]));
    }

    function _ensureModal() {
        const st = App.globalSearchState;
        if (st.modal) return st.modal;

        let host = document.getElementById('app-global-search-modal');
        if (!host) {
            host = document.createElement('div');
            host.id = 'app-global-search-modal';
            host.className = 'modal fade';
            host.tabIndex = -1;
            host.setAttribute('aria-hidden', 'true');
            host.setAttribute('aria-label', 'Global search');
            host.innerHTML = `
                <div class="modal-dialog modal-dialog-scrollable modal-lg" role="dialog">
                    <div class="modal-content">
                        <div class="modal-header py-2">
                            <div class="input-group">
                                <span class="input-group-text bg-transparent border-0"><i class="bi bi-search"></i></span>
                                <input type="text" class="form-control form-control-lg border-0 shadow-none"
                                    id="app-global-search-input"
                                    placeholder="Search properties, owners, OR numbers, permits, concerns…"
                                    autocomplete="off" spellcheck="false" />
                                <span class="input-group-text bg-transparent border-0 small text-muted d-none d-md-inline">Esc</span>
                            </div>
                        </div>
                        <div class="modal-body p-0" style="max-height: 60vh; overflow-y: auto;">
                            <div id="app-global-search-status" class="px-3 py-3 small text-muted text-center">
                                Type at least 2 characters to search.
                            </div>
                            <div id="app-global-search-results" role="listbox" aria-label="Search results"></div>
                        </div>
                        <div class="modal-footer py-1 small text-muted d-flex justify-content-between">
                            <span><kbd>↑</kbd> <kbd>↓</kbd> navigate &nbsp; <kbd>↵</kbd> open &nbsp; <kbd>Esc</kbd> close</span>
                            <span class="text-muted">Global search</span>
                        </div>
                    </div>
                </div>`;
            document.body.appendChild(host);
        }

        st.inputEl = host.querySelector('#app-global-search-input');
        st.resultsEl = host.querySelector('#app-global-search-results');
        st.statusEl = host.querySelector('#app-global-search-status');

        // Bootstrap 5 Modal
        // eslint-disable-next-line no-undef
        st.modal = new bootstrap.Modal(host, { backdrop: true, keyboard: true });

        host.addEventListener('shown.bs.modal', () => {
            st.inputEl?.focus();
            st.inputEl?.select();
        });
        host.addEventListener('hidden.bs.modal', () => {
            // Reset state on close
            if (st.inputEl) st.inputEl.value = '';
            st.lastQuery = '';
            st.results = [];
            st.selectedIdx = -1;
            _renderResults();
            _setStatus('Type at least 2 characters to search.');
        });

        st.inputEl.addEventListener('input', _onInput);
        st.inputEl.addEventListener('keydown', _onKeydown);
        st.resultsEl.addEventListener('click', _onResultClick);

        return st.modal;
    }

    function _setStatus(msg) {
        const st = App.globalSearchState;
        if (!st.statusEl) return;
        if (!msg) { st.statusEl.classList.add('d-none'); return; }
        st.statusEl.classList.remove('d-none');
        st.statusEl.textContent = msg;
    }

    function _onInput() {
        const st = App.globalSearchState;
        const q = (st.inputEl.value || '').trim();
        clearTimeout(st.debounceTimer);
        if (q.length < 2) {
            st.results = [];
            st.selectedIdx = -1;
            _renderResults();
            _setStatus('Type at least 2 characters to search.');
            return;
        }
        st.debounceTimer = setTimeout(() => _runSearch(q), 250);
    }

    async function _runSearch(q) {
        const st = App.globalSearchState;
        if (q === st.lastQuery && !st.loading) return;
        st.lastQuery = q;
        st.loading = true;
        _setStatus('Searching…');
        try {
            const result = await App.api('search_global', { q, limit: 5 }, 'GET', false);
            // Late results from a stale query? Discard.
            if (q !== (st.inputEl.value || '').trim()) return;
            st.results = (result && result.data) ? result.data : [];
            st.selectedIdx = st.results.length > 0 ? 0 : -1;
            _renderResults();
            if (st.results.length === 0) {
                _setStatus('No results.');
            } else {
                _setStatus('');
            }
        } catch (e) {
            _setStatus('Search failed. Please try again.');
            st.results = [];
            _renderResults();
        } finally {
            st.loading = false;
        }
    }

    function _renderResults() {
        const st = App.globalSearchState;
        if (!st.resultsEl) return;
        if (!st.results.length) { st.resultsEl.innerHTML = ''; return; }

        // Group by domain
        const groups = {};
        st.results.forEach((r, idx) => {
            (groups[r.domain] = groups[r.domain] || []).push({ ...r, _idx: idx });
        });

        const order = ['properties', 'owners', 'payments', 'permits', 'concerns'];
        let html = '';
        order.forEach(domain => {
            if (!groups[domain]) return;
            const meta = DOMAIN_LABELS[domain] || { label: domain, icon: 'bi-circle', color: 'secondary' };
            html += `<div class="px-3 pt-2 pb-1 small text-uppercase text-muted fw-semibold">
                <i class="bi ${_sanitize(meta.icon)} me-1"></i>${_sanitize(meta.label)}
            </div>`;
            groups[domain].forEach(r => {
                const sel = r._idx === st.selectedIdx ? 'active' : '';
                html += `<button type="button" class="list-group-item list-group-item-action border-0 px-3 py-2 ${sel} app-gs-row"
                    role="option" aria-selected="${r._idx === st.selectedIdx}"
                    data-idx="${r._idx}" data-route="${_sanitize(r.route)}" data-id="${_sanitize(r.id)}">
                    <div class="d-flex align-items-center">
                        <i class="bi ${_sanitize(r.icon || meta.icon)} me-2 text-${_sanitize(meta.color)}"></i>
                        <div class="flex-grow-1 min-w-0">
                            <div class="fw-semibold text-truncate">${_sanitize(r.label)}</div>
                            <div class="small text-muted text-truncate">${_sanitize(r.sublabel)}</div>
                        </div>
                        <i class="bi bi-arrow-return-left text-muted small"></i>
                    </div>
                </button>`;
            });
        });
        st.resultsEl.innerHTML = html;

        // Scroll selected into view
        const active = st.resultsEl.querySelector('.app-gs-row.active');
        active?.scrollIntoView({ block: 'nearest' });
    }

    function _onKeydown(e) {
        const st = App.globalSearchState;
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            if (!st.results.length) return;
            st.selectedIdx = Math.min(st.results.length - 1, st.selectedIdx + 1);
            _renderResults();
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            if (!st.results.length) return;
            st.selectedIdx = Math.max(0, st.selectedIdx - 1);
            _renderResults();
        } else if (e.key === 'Enter') {
            e.preventDefault();
            if (st.selectedIdx >= 0 && st.results[st.selectedIdx]) {
                _open(st.results[st.selectedIdx]);
            }
        }
    }

    function _onResultClick(e) {
        const btn = e.target.closest('.app-gs-row');
        if (!btn) return;
        const idx = parseInt(btn.dataset.idx, 10);
        const st = App.globalSearchState;
        if (Number.isInteger(idx) && st.results[idx]) {
            _open(st.results[idx]);
        }
    }

    function _open(result) {
        const st = App.globalSearchState;
        st.modal?.hide();
        // SPA navigation. Use existing router; fall back to hash change.
        try {
            if (typeof App.navigateTo === 'function') {
                App.navigateTo(result.route);
            } else {
                window.location.hash = '#' + result.route;
            }
        } catch (_) {
            window.location.hash = '#' + result.route;
        }
        // Notify with the chosen item so consumers can deep-link if they wish.
        try {
            window.dispatchEvent(new CustomEvent('app:global-search-open', { detail: result }));
        } catch (_) { /* noop */ }
    }

    // ── Public API ─────────────────────────────────────────────────────────
    App.openGlobalSearch = function () {
        const m = _ensureModal();
        m.show();
    };

    // ── Hotkey: Cmd-K / Ctrl-K ─────────────────────────────────────────────
    document.addEventListener('keydown', (e) => {
        if ((e.metaKey || e.ctrlKey) && (e.key === 'k' || e.key === 'K')) {
            // Don't hijack if user is in a textarea or contenteditable typing K
            const t = e.target;
            const tag = (t && t.tagName) ? t.tagName.toLowerCase() : '';
            if (tag === 'textarea' || (t && t.isContentEditable)) return;
            e.preventDefault();
            App.openGlobalSearch();
        }
    });
})();
