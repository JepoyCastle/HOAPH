/**
 * Standing Pill — G2
 *
 * Single source of truth for the "standing at a glance" badge that
 * appears anywhere a property or homeowner is referenced.
 *
 * Replaces three inline copies that drifted apart:
 *   - app.js renderPropertyOverviewModal  (uses bg-info/danger/warning/success on raw arrears)
 *   - app.js Weekly Reports               (uses delinquent/good_standing/on_terms/na enum)
 *   - app.js Audit Center / DH Reports    (same enum, different label map)
 *
 * Canonical states (matches portal_api.php + reports.php):
 *   good_standing | delinquent | on_terms | na
 *
 * Usage:
 *   App.renderStandingPill('delinquent')
 *   App.renderStandingPill(propertyRow)               // auto-detects
 *   App.renderStandingPill(row, { size: 'sm', icon: false })
 *   App.standingMeta('on_terms')                      // { label, color, icon }
 *   App.normalizeStanding(row)                        // -> 'good_standing' | ...
 */
(function () {
    'use strict';
    if (typeof App === 'undefined') {
        // eslint-disable-next-line no-console
        console.error('[standing_pill] App singleton not found.');
        return;
    }

    const META = {
        good_standing: { label: 'Good Standing', color: 'success',   icon: 'bi-patch-check-fill' },
        on_terms:      { label: 'On Terms',      color: 'info',      icon: 'bi-calendar-check'   },
        delinquent:    { label: 'Delinquent',    color: 'danger',    icon: 'bi-exclamation-octagon-fill' },
        na:            { label: 'N/A',           color: 'secondary', icon: 'bi-dash-circle'      }
    };

    function _coerceArrears(v) {
        const n = Number(v);
        return Number.isFinite(n) ? n : 0;
    }

    /**
     * Accepts:
     *   - 'good_standing' / 'delinquent' / 'on_terms' / 'na'
     *   - { standing: '...' }
     *   - { is_delinquent, is_on_terms, total_arrears }  (legacy property shape)
     *   - 'Delinquent (3 months)' style human strings (used by some reports)
     *   - null / undefined  -> 'na'
     */
    function normalizeStanding(input) {
        if (input === null || input === undefined || input === '') return 'na';

        if (typeof input === 'string') {
            const s = input.trim().toLowerCase();
            if (META[s]) return s;
            if (s.startsWith('delinquent')) return 'delinquent';
            if (s.startsWith('on terms') || s.startsWith('on_terms')) return 'on_terms';
            if (s.startsWith('good')) return 'good_standing';
            return 'na';
        }

        if (typeof input === 'object') {
            if (input.standing) return normalizeStanding(input.standing);
            // Legacy property-row inference
            const isOnTerms    = input.is_on_terms === 1 || input.is_on_terms === '1' || input.is_on_terms === true;
            const isDelinquent = input.is_delinquent === 1 || input.is_delinquent === '1' || input.is_delinquent === true;
            const arrears      = _coerceArrears(input.total_arrears);
            if (isOnTerms) return 'on_terms';
            if (isDelinquent) return 'delinquent';
            if (arrears > 0) return 'delinquent';
            return 'good_standing';
        }
        return 'na';
    }

    function standingMeta(input) {
        return META[normalizeStanding(input)];
    }

    /**
     * Render the canonical pill markup (Bootstrap badge).
     *
     * @param {*} input
     * @param {object} [opts]
     * @param {'sm'|'md'|'lg'} [opts.size='md']
     * @param {boolean} [opts.icon=true]
     * @param {string} [opts.suffix]   sanitized suffix appended after the label (e.g. arrears amount)
     * @param {string} [opts.title]    tooltip; defaults to the label
     * @returns {string} HTML
     */
    function renderStandingPill(input, opts) {
        opts = opts || {};
        const key = normalizeStanding(input);
        const m = META[key];
        const sizeCls = opts.size === 'sm' ? 'badge-sm' : (opts.size === 'lg' ? 'fs-6 px-3 py-2' : '');
        const showIcon = opts.icon !== false;
        const iconHtml = showIcon ? `<i class="bi ${m.icon} me-1"></i>` : '';
        const suffix = opts.suffix ? ` · ${App.sanitizeHTML(String(opts.suffix))}` : '';
        const title = App.sanitizeHTML(opts.title || m.label);
        return `<span class="badge bg-${m.color} ${sizeCls} standing-pill" data-standing="${key}" title="${title}">${iconHtml}${m.label}${suffix}</span>`;
    }

    App.renderStandingPill = renderStandingPill;
    App.standingMeta       = standingMeta;
    App.normalizeStanding  = normalizeStanding;

    // Expose constants for callers that need to drive their own UI from the same map.
    App.STANDING_META = META;
})();
