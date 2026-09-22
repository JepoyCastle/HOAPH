/**
 * showcase_carousel.js — premium drag-to-snap image rail for the marketing site.
 *
 * Vanilla port of ui/react/EventCarousel.jsx. Same interaction model, same
 * tuning constants, no dependencies — the marketing pages are static HTML and
 * carry no React/Tailwind build, so the production rail is hand-rolled while
 * the JSX file stays the canonical reference implementation.
 *
 * Multi-instance: every [data-sc-root] on the page gets its own independent
 * carousel with its own state. Nothing is looked up globally, so several rails
 * can coexist on one page.
 *
 * Progressive enhancement: without this file the track is still a native
 * scroll-snap overflow strip, so a section never renders blank or unusable.
 *
 * Interaction model
 *  - The active card is centred; its neighbours stay partially visible at both
 *    edges (the "peek"), so the rail always reads as continuous.
 *  - Drag is clamped to the first/last card with a little elastic give.
 *  - On release the target is picked from position PLUS projected velocity, so
 *    a fast flick carries further than a slow shove. One spring settles it
 *    (stiffness 300, damping 30 — zeta 0.866, ~0.4% overshoot, ~270ms).
 */
(function () {
    'use strict';

    /* ── tuning (mirrors SPRING et al. in EventCarousel.jsx) ──────── */

    const STIFFNESS = 300;
    const DAMPING = 30;
    const PROJECTION = 0.16;      /* seconds of velocity projected past release */
    const FLICK_VELOCITY = 420;   /* px/s above which a flick always advances */
    const ELASTIC = 0.12;         /* give past the first/last card */
    const CLICK_SLOP = 8;         /* px of travel that makes a release a drag */
    const VELOCITY_WINDOW = 90;   /* ms of pointer history used for velocity */
    const AXIS_LOCK = 6;          /* px before the drag axis is decided */

    /* Closed-form underdamped spring, mass = 1. Shared by every instance —
       it depends only on the constants above. */
    const W0 = Math.sqrt(STIFFNESS);
    const ZETA = DAMPING / (2 * Math.sqrt(STIFFNESS));

    function springAt(t, d0, v0) {
        if (ZETA < 1 - 1e-6) {
            const wd = W0 * Math.sqrt(1 - ZETA * ZETA);
            const e = Math.exp(-ZETA * W0 * t);
            const a = d0;
            const b = (v0 + ZETA * W0 * d0) / wd;
            const cs = Math.cos(wd * t);
            const sn = Math.sin(wd * t);
            return {
                d: e * (a * cs + b * sn),
                v: e * ((b * wd - ZETA * W0 * a) * cs - (a * wd + ZETA * W0 * b) * sn)
            };
        }
        const ec = Math.exp(-W0 * t);
        const ac = d0;
        const bc = v0 + W0 * d0;
        return { d: ec * (ac + bc * t), v: ec * (bc - W0 * (ac + bc * t)) };
    }

    /* Clamped piecewise interpolation across three stops. */
    function track3(v, i0, i1, i2, o0, o1, o2) {
        if (v <= i0) return o0;
        if (v >= i2) return o2;
        if (v < i1) return o0 + (o1 - o0) * ((v - i0) / (i1 - i0));
        return o1 + (o2 - o1) * ((v - i1) / (i2 - i1));
    }

    /**
     * Card width + gutter for a rail of the given width.
     *
     * The card stays narrower than the rail, which is what creates the peek.
     * How much actually shows works out to
     *
     *     peek = width/2 - card/2 - gap
     *
     * and a non-centred card is also drawn at scale 0.94, which pulls its
     * leading edge a further (card * 0.06) / 2 inwards. Both terms matter on a
     * phone: at 390px a 0.86 ratio leaves 13px of geometric peek and the scale
     * eats 10px of that, so the neighbour is invisible and the rail reads as a
     * single card. The narrow ratios below are chosen to clear ~22px AFTER the
     * scale, which is enough to register as "there is another card".
     *
     * The ratios also have to keep the card wider than roughly a third of the
     * rail: below that, `inset + step + card` fits on screen and the next card
     * lands FULLY visible instead of partially, which reads as broken
     * centring. The rail's own max-width (see .sc-viewport) keeps this true on
     * very wide monitors.
     */
    function measureTrack(width) {
        if (width < 480) return { card: Math.round(width * 0.78), gap: 12 };
        if (width < 768) return { card: Math.round(width * 0.76), gap: 16 };
        if (width < 1200) return { card: Math.round(width * 0.66), gap: 22 };
        return { card: Math.round(Math.min(width * 0.56, 780)), gap: 28 };
    }

    const now = (window.performance && window.performance.now)
        ? function () { return window.performance.now(); }
        : function () { return new Date().getTime(); };

    /* ── one carousel ─────────────────────────────────────────────── */

    function initCarousel(root) {
        const viewport = root.querySelector('[data-sc-viewport]');
        const track = root.querySelector('[data-sc-track]');
        if (!viewport || !track) return;

        const dotsHost = root.querySelector('[data-sc-dots]');
        const railFill = root.querySelector('[data-sc-rail]');
        const live = root.querySelector('[data-sc-live]');
        const navButtons = root.querySelectorAll('[data-sc-nav]');

        const cards = Array.prototype.slice.call(track.querySelectorAll('.sc-card'));
        const count = cards.length;
        if (!count) return;

        /* The noun used in generated a11y labels ("Screen 2 of 7"). */
        const noun = root.getAttribute('data-sc-noun') || 'Slide';

        const reduce = !!(window.matchMedia
            && window.matchMedia('(prefers-reduced-motion: reduce)').matches);

        const state = {
            active: 0,
            x: 0,
            v: 0,
            card: 0,
            gap: 0,
            step: 0,
            anim: null,
            drag: null,
            travel: 0,
            raf: 0
        };

        function clampIndex(i) { return Math.max(0, Math.min(count - 1, i)); }
        function maxOffset() { return Math.max(0, (count - 1) * state.step); }

        function applyElastic(raw, min, max) {
            if (raw > max) return max + (raw - max) * ELASTIC;
            if (raw < min) return min + (raw - min) * ELASTIC;
            return raw;
        }

        function cardTitle(i) {
            const h = cards[i].querySelector('h3');
            return h ? h.textContent.trim() : '';
        }

        /* ── animation ────────────────────────────────────────────── */

        function startSpring(target) {
            if (reduce) {
                state.anim = null;
                state.x = target;
                state.v = 0;
                paint();
                return;
            }
            state.anim = {
                target,
                d0: state.x - target,
                v0: state.v,
                t0: now()
            };
            if (!state.raf) state.raf = window.requestAnimationFrame(frame);
        }

        function frame(ts) {
            state.raf = 0;
            const a = state.anim;
            if (a) {
                const t = (ts - a.t0) / 1000;
                const s = springAt(t, a.d0, a.v0);
                state.x = a.target + s.d;
                state.v = s.v;
                if ((Math.abs(s.d) < 0.4 && Math.abs(s.v) < 8) || t > 8) {
                    state.x = a.target;
                    state.v = 0;
                    state.anim = null;
                }
            }
            paint();
            if (state.anim) state.raf = window.requestAnimationFrame(frame);
        }

        function paint() {
            track.style.transform = 'translate3d(' + state.x + 'px,0,0)';

            const step = state.step || 1;
            for (let i = 0; i < count; i++) {
                if (reduce) continue;
                const dist = (state.x + i * step) / step;
                cards[i].style.transform =
                    'scale(' + track3(dist, -1, 0, 1, 0.94, 1, 0.94).toFixed(4) + ')';
                cards[i].style.opacity =
                    track3(dist, -1.3, 0, 1.3, 0.45, 1, 0.45).toFixed(3);

                /* Counter-drift on the image reads as depth — the same
                   parallax the JSX version applies via useTransform. */
                const img = cards[i].querySelector('.sc-img');
                if (img) {
                    img.style.transform =
                        'translate3d(' + track3(dist, -1, 0, 1, -7, 0, 7).toFixed(2)
                        + '%,0,0) scale(1.12)';
                }
            }

            if (railFill) {
                const span = maxOffset();
                const t = span ? Math.max(0, Math.min(1, -state.x / span)) : 1;
                const base = 1 / count;
                railFill.style.transform =
                    'scaleX(' + (base + t * (1 - base)).toFixed(4) + ')';
            }
        }

        function syncActive() {
            for (let i = 0; i < count; i++) {
                if (i === state.active) cards[i].classList.add('is-active');
                else cards[i].classList.remove('is-active');

                /* Only the centred card's link is reachable by Tab. */
                const cta = cards[i].querySelector('.sc-cta');
                if (cta) cta.setAttribute('tabindex', i === state.active ? '0' : '-1');
            }
            if (dotsHost) {
                const dots = dotsHost.children;
                for (let j = 0; j < dots.length; j++) {
                    dots[j].setAttribute('aria-current',
                        j === state.active ? 'true' : 'false');
                }
            }
            for (let n = 0; n < navButtons.length; n++) {
                const dir = Number(navButtons[n].getAttribute('data-sc-nav'));
                navButtons[n].disabled = dir < 0
                    ? state.active === 0
                    : state.active === count - 1;
            }
            if (live) {
                const title = cardTitle(state.active);
                live.textContent = noun + ' ' + (state.active + 1) + ' of ' + count
                    + (title ? ': ' + title : '');
            }
        }

        function snapTo(index) {
            state.active = clampIndex(index);
            syncActive();
            if (!state.step) return;
            startSpring(-state.active * state.step);
        }

        /* ── layout ───────────────────────────────────────────────── */

        function layout() {
            /* Zero width means the section is hidden (display:none, or the
               SaaS app route is showing). The ResizeObserver re-fires when it
               comes back. */
            const width = viewport.clientWidth;
            if (!width) return;

            /* Hand over from the native scroll-snap fallback to transform
               dragging. */
            viewport.classList.add('sc-ready');
            viewport.scrollLeft = 0;

            const m = measureTrack(width);
            state.card = m.card;
            state.gap = m.gap;
            state.step = m.card + m.gap;

            const inset = Math.max(0, (width - m.card) / 2);
            track.style.paddingLeft = inset + 'px';
            track.style.paddingRight = inset + 'px';
            track.style.columnGap = m.gap + 'px';
            for (let i = 0; i < count; i++) {
                cards[i].style.width = m.card + 'px';
            }

            state.active = clampIndex(state.active);
            state.anim = null;
            state.v = 0;
            state.x = -state.active * state.step;
            paint();
        }

        /* ── dots ─────────────────────────────────────────────────── */

        function buildDots() {
            if (!dotsHost) return;
            for (let i = 0; i < count; i++) {
                const title = cardTitle(i);
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'sc-dot';
                button.setAttribute('aria-label',
                    'Go to ' + noun.toLowerCase() + ' ' + (i + 1)
                    + (title ? ': ' + title : ''));
                button.setAttribute('aria-current', i === 0 ? 'true' : 'false');
                button.appendChild(document.createElement('i'));
                button.addEventListener('click', (function (index) {
                    return function () { snapTo(index); };
                }(i)));
                dotsHost.appendChild(button);
            }
        }

        /* ── images ───────────────────────────────────────────────── */

        /* A dead CDN URL should degrade to the gradient panel underneath, not
           a broken-image icon. */
        function guardImages() {
            const imgs = track.querySelectorAll('.sc-img');
            for (let i = 0; i < imgs.length; i++) {
                (function (img) {
                    function fail() { img.classList.add('is-failed'); }
                    img.addEventListener('error', fail);
                    /* Already errored before this script ran. */
                    if (img.complete && img.naturalWidth === 0) fail();
                }(imgs[i]));
            }
        }

        /* ── drag ─────────────────────────────────────────────────── */

        function velocityFrom(samples) {
            const last = samples[samples.length - 1];
            let ref = samples[0];
            for (let i = samples.length - 1; i >= 0; i--) {
                if (last.t - samples[i].t > VELOCITY_WINDOW) break;
                ref = samples[i];
            }
            const dt = (last.t - ref.t) / 1000;
            if (dt <= 0) return 0;
            return (last.x - ref.x) / dt;
        }

        viewport.addEventListener('pointerdown', function (e) {
            if (e.pointerType === 'mouse' && e.button !== 0) return;
            state.anim = null;
            state.travel = 0;
            state.drag = {
                id: e.pointerId,
                startX: e.clientX,
                startY: e.clientY,
                base: state.x,
                axis: null,
                samples: [{ t: e.timeStamp, x: e.clientX }]
            };
            try {
                viewport.setPointerCapture(e.pointerId);
            } catch {
                /* pointer not capturable — moves still arrive on the element */
            }
            viewport.classList.add('is-dragging');
        });

        viewport.addEventListener('pointermove', function (e) {
            const d = state.drag;
            if (!d || e.pointerId !== d.id) return;

            const dx = e.clientX - d.startX;
            const dy = e.clientY - d.startY;

            /* Direction lock: a mostly-vertical first move belongs to the
               page, so the rail must not hijack the scroll. */
            if (!d.axis && (Math.abs(dx) > AXIS_LOCK || Math.abs(dy) > AXIS_LOCK)) {
                d.axis = Math.abs(dx) >= Math.abs(dy) ? 'x' : 'y';
            }
            if (d.axis === 'y') return;

            state.travel = Math.max(state.travel, Math.abs(dx));
            d.samples.push({ t: e.timeStamp, x: e.clientX });
            if (d.samples.length > 12) d.samples.shift();

            state.x = applyElastic(d.base + dx, -maxOffset(), 0);
            paint();
        });

        function release(e, cancelled) {
            const d = state.drag;
            if (!d || (e && e.pointerId !== d.id)) return;
            state.drag = null;
            viewport.classList.remove('is-dragging');
            if (e) {
                try {
                    viewport.releasePointerCapture(e.pointerId);
                } catch {
                    /* already released */
                }
            }

            if (cancelled || d.axis === 'y' || !state.step) {
                snapTo(state.active);
                return;
            }

            if (e) d.samples.push({ t: e.timeStamp, x: e.clientX });
            const velocity = velocityFrom(d.samples);
            state.v = velocity;

            const projected = state.x + velocity * PROJECTION;
            let target = Math.round(-projected / state.step);

            /* A decisive flick should never settle back on the same card. */
            if (target === state.active && Math.abs(velocity) > FLICK_VELOCITY) {
                target += velocity < 0 ? 1 : -1;
            }
            snapTo(target);
        }

        viewport.addEventListener('pointerup', function (e) { release(e, false); });
        viewport.addEventListener('pointercancel', function (e) { release(e, true); });

        /* A release that travelled more than the slop is a drag, so swallow
           the click the browser fires afterwards. Tapping a side card centres
           it instead of following its link. */
        viewport.addEventListener('click', function (e) {
            if (state.travel > CLICK_SLOP) {
                e.preventDefault();
                e.stopPropagation();
                state.travel = 0;
                return;
            }
            const card = e.target.closest ? e.target.closest('.sc-card') : null;
            if (!card) return;
            const index = cards.indexOf(card);
            if (index !== -1 && index !== state.active) {
                e.preventDefault();
                snapTo(index);
            }
        }, true);

        viewport.addEventListener('keydown', function (e) {
            let next = null;
            if (e.key === 'ArrowRight') next = state.active + 1;
            else if (e.key === 'ArrowLeft') next = state.active - 1;
            else if (e.key === 'Home') next = 0;
            else if (e.key === 'End') next = count - 1;
            if (next === null) return;
            e.preventDefault();
            snapTo(next);
        });

        for (let b = 0; b < navButtons.length; b++) {
            navButtons[b].addEventListener('click', (function (button) {
                return function () {
                    snapTo(state.active + Number(button.getAttribute('data-sc-nav')));
                };
            }(navButtons[b])));
        }

        /* ── boot ─────────────────────────────────────────────────── */

        buildDots();
        guardImages();
        layout();
        syncActive();

        if (typeof window.ResizeObserver !== 'undefined') {
            new window.ResizeObserver(layout).observe(viewport);
        } else {
            window.addEventListener('resize', layout);
        }

        /* The SaaS app owns hash routing and can hide/show the marketing
           view, which leaves the rail at zero width until it returns. */
        window.addEventListener('hashchange', function () {
            window.setTimeout(layout, 0);
        });
    }

    /* ── boot every rail on the page ──────────────────────────────── */

    function boot() {
        const roots = document.querySelectorAll('[data-sc-root]');
        for (let i = 0; i < roots.length; i++) {
            if (roots[i].getAttribute('data-sc-booted') === '1') continue;
            roots[i].setAttribute('data-sc-booted', '1');
            initCarousel(roots[i]);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
}());
