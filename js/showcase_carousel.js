/**
 * showcase_carousel.js — drag-to-snap rail for the homepage "See It In Action"
 * section.
 *
 * No dependencies. Progressive enhancement: without this file the cards still
 * render as a plain horizontal overflow strip, so the section never goes blank.
 *
 * Interaction model
 *  - The active card is centred; its neighbours stay partially visible at both
 *    edges, so the rail reads as continuous.
 *  - Drag is clamped to the first/last card with a little elastic give.
 *  - On release the target is picked from position PLUS projected velocity, so
 *    a fast flick carries further than a slow shove. One spring settles it
 *    (stiffness 300, damping 30 — zeta 0.866, ~0.4% overshoot, ~270ms).
 */
(function () {
    'use strict';

    const STIFFNESS = 300;
    const DAMPING = 30;
    const PROJECTION = 0.16;   /* seconds of velocity projected past release */
    const FLICK_VELOCITY = 420; /* px/s above which a flick always advances */
    const ELASTIC = 0.12;      /* give past the first/last card */
    const CLICK_SLOP = 8;      /* px of travel that makes a release a drag */
    const VELOCITY_WINDOW = 90; /* ms of pointer history used for velocity */

    const viewport = document.getElementById('sc-viewport');
    const track = document.getElementById('sc-track');
    const dotsHost = document.getElementById('sc-dots');
    const railFill = document.getElementById('sc-rail-fill');
    const live = document.getElementById('sc-live');

    if (!viewport || !track) return;

    const cards = Array.prototype.slice.call(track.querySelectorAll('.sc-card'));
    const count = cards.length;
    if (!count) return;

    const reduce = window.matchMedia
        && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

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

    /* ── geometry ─────────────────────────────────────────────────── */

    /* Card stays narrower than the rail, which is what creates the peek.
       The ratios also have to keep the card wider than roughly a third of the
       rail: below that, `inset + step + card` fits on screen and the next card
       lands FULLY visible instead of partially, which reads as broken
       centring. The rail's own max-width (see .sc-viewport) is what keeps this
       true on very wide monitors. */
    function measureTrack(width) {
        if (width < 480) return { card: Math.round(width * 0.86), gap: 14 };
        if (width < 768) return { card: Math.round(width * 0.80), gap: 18 };
        if (width < 1200) return { card: Math.round(width * 0.66), gap: 22 };
        return { card: Math.round(Math.min(width * 0.56, 780)), gap: 28 };
    }

    function clampIndex(i) {
        return Math.max(0, Math.min(count - 1, i));
    }

    function maxOffset() {
        return Math.max(0, (count - 1) * state.step);
    }

    function applyElastic(raw, min, max) {
        if (raw > max) return max + (raw - max) * ELASTIC;
        if (raw < min) return min + (raw - min) * ELASTIC;
        return raw;
    }

    /* Clamped piecewise interpolation across three stops. */
    function track3(v, i0, i1, i2, o0, o1, o2) {
        if (v <= i0) return o0;
        if (v >= i2) return o2;
        if (v < i1) return o0 + (o1 - o0) * ((v - i0) / (i1 - i0));
        return o1 + (o2 - o1) * ((v - i1) / (i2 - i1));
    }

    /* ── spring (closed form, mass = 1) ───────────────────────────── */

    const w0 = Math.sqrt(STIFFNESS);
    const zeta = DAMPING / (2 * Math.sqrt(STIFFNESS));

    function springAt(t, d0, v0) {
        if (zeta < 1 - 1e-6) {
            const wd = w0 * Math.sqrt(1 - zeta * zeta);
            const e = Math.exp(-zeta * w0 * t);
            const a = d0;
            const b = (v0 + zeta * w0 * d0) / wd;
            const cs = Math.cos(wd * t);
            const sn = Math.sin(wd * t);
            return {
                d: e * (a * cs + b * sn),
                v: e * ((b * wd - zeta * w0 * a) * cs - (a * wd + zeta * w0 * b) * sn)
            };
        }
        const e = Math.exp(-w0 * t);
        const a = d0;
        const b = v0 + w0 * d0;
        return { d: e * (a + b * t), v: e * (b - w0 * (a + b * t)) };
    }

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
            t0: (window.performance && performance.now) ? performance.now() : Date.now()
        };
        if (!state.raf) state.raf = window.requestAnimationFrame(frame);
    }

    function frame(now) {
        state.raf = 0;
        const a = state.anim;
        if (a) {
            const t = (now - a.t0) / 1000;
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

    /* ── paint ────────────────────────────────────────────────────── */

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
        }
        if (dotsHost) {
            const dots = dotsHost.children;
            for (let j = 0; j < dots.length; j++) {
                dots[j].setAttribute('aria-current', j === state.active ? 'true' : 'false');
            }
        }
        const navs = document.querySelectorAll('[data-sc-nav]');
        for (let n = 0; n < navs.length; n++) {
            const dir = Number(navs[n].getAttribute('data-sc-nav'));
            navs[n].disabled = dir < 0 ? state.active === 0 : state.active === count - 1;
        }
        if (live) {
            const heading = cards[state.active].querySelector('h3');
            live.textContent = 'Screen ' + (state.active + 1) + ' of ' + count
                + (heading ? ': ' + heading.textContent : '');
        }
    }

    function snapTo(index) {
        state.active = clampIndex(index);
        syncActive();
        if (!state.step) return;
        startSpring(-state.active * state.step);
    }

    /* ── layout ───────────────────────────────────────────────────── */

    function layout() {
        /* Zero width means the marketing view is hidden (the SaaS app route is
           showing). The ResizeObserver re-fires when it comes back. */
        const width = viewport.clientWidth;
        if (!width) return;

        /* Hand over from the native scroll-snap fallback to transform dragging. */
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

    /* ── dots ─────────────────────────────────────────────────────── */

    function buildDots() {
        if (!dotsHost) return;
        for (let i = 0; i < count; i++) {
            const heading = cards[i].querySelector('h3');
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'sc-dot';
            button.setAttribute('aria-label',
                'Go to screen ' + (i + 1) + (heading ? ': ' + heading.textContent : ''));
            button.setAttribute('aria-current', i === 0 ? 'true' : 'false');
            button.appendChild(document.createElement('i'));
            button.addEventListener('click', (function (index) {
                return function () { snapTo(index); };
            }(i)));
            dotsHost.appendChild(button);
        }
    }

    /* ── drag ─────────────────────────────────────────────────────── */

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

        /* Direction lock: a mostly-vertical first move belongs to the page. */
        if (!d.axis && (Math.abs(dx) > 6 || Math.abs(dy) > 6)) {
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

    /* A release that travelled more than the slop is a drag, so swallow the
       click the browser fires afterwards. Tapping a side card centres it. */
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

    const navButtons = document.querySelectorAll('[data-sc-nav]');
    for (let i = 0; i < navButtons.length; i++) {
        navButtons[i].addEventListener('click', (function (button) {
            return function () {
                snapTo(state.active + Number(button.getAttribute('data-sc-nav')));
            };
        }(navButtons[i])));
    }

    /* ── boot ─────────────────────────────────────────────────────── */

    buildDots();
    layout();
    syncActive();

    if (typeof window.ResizeObserver !== 'undefined') {
        new window.ResizeObserver(layout).observe(viewport);
    } else {
        window.addEventListener('resize', layout);
    }

    /* The SaaS app owns hash routing and can hide/show the marketing view. */
    window.addEventListener('hashchange', function () {
        window.setTimeout(layout, 0);
    });
}());
