'use client';

/**
 * EventCarousel — premium horizontal image carousel with Apple-style
 * drag-to-snap physics.
 *
 * Peers: react >= 18, framer-motion >= 11, tailwindcss >= 3.4
 *
 * Interaction model
 *  - The active card is centred; its neighbours stay deliberately visible at
 *    both edges (the "peek"), so the rail always reads as continuous.
 *  - Drag is clamped to the first/last card with a little elastic give.
 *  - On release the target card is chosen from position *plus projected
 *    velocity*, so a fast flick carries further than a slow shove — then one
 *    spring (stiffness 300 / damping 30) settles it.
 */

import {
    useCallback,
    useEffect,
    useLayoutEffect,
    useMemo,
    useRef,
    useState,
} from 'react';
import {
    animate,
    motion,
    useMotionValue,
    useReducedMotion,
    useTransform,
} from 'framer-motion';

/* ------------------------------------------------------------------ *
 * Tuning
 * ------------------------------------------------------------------ */

/** The single spring every transition in this component uses. */
const SPRING = { type: 'spring', stiffness: 300, damping: 30, restDelta: 0.5 };

/** Seconds of velocity projected past the release point when picking a target. */
const VELOCITY_PROJECTION = 0.16;

/** A flick faster than this (px/s) always advances at least one card. */
const FLICK_VELOCITY = 420;

/** Pointer travel (px) beyond which a release counts as a drag, not a tap. */
const CLICK_SLOP = 8;

/** Widths requested from the image CDN for the srcSet. */
const SRC_WIDTHS = [640, 960, 1280, 1600, 2000];

/**
 * Card width + gutter for a given viewport width. The card is always narrower
 * than the viewport so a slice of the previous/next card stays on screen.
 *
 * How much actually shows works out to
 *
 *     peek = viewport/2 - card/2 - gap
 *
 * and a non-centred card is also drawn at `scale`, which pulls its leading
 * edge a further (card * (1 - scale)) / 2 inwards. Both terms matter on a
 * phone: at 390px a 0.86 ratio leaves 13px of geometric peek and the scale
 * eats 10px of it, so the neighbour is invisible and the rail reads as a
 * single card. The narrow ratios below clear ~22px AFTER the scale, which is
 * enough to register as "there is another card".
 *
 * Kept in step with measureTrack() in js/showcase_carousel.js — the two
 * implementations are meant to feel identical.
 */
function measureTrack(viewport) {
    if (viewport < 480) return { card: Math.round(viewport * 0.78), gap: 12 };
    if (viewport < 768) return { card: Math.round(viewport * 0.76), gap: 16 };
    if (viewport < 1200) return { card: Math.round(viewport * 0.66), gap: 22 };
    return { card: Math.round(Math.min(viewport * 0.56, 780)), gap: 28 };
}

/* ------------------------------------------------------------------ *
 * Content
 * ------------------------------------------------------------------ */

const unsplash = (id) =>
    'https://images.unsplash.com/photo-' + id + '?auto=format&fit=crop&q=80';

export const defaultEvents = [
    {
        id: 'signal-26',
        tag: 'Keynote',
        title: 'Signal 26 — The AI Product Summit',
        blurb:
            'Two days of hard-won lessons from the teams shipping AI into production at scale.',
        date: { month: 'Mar', day: '04' },
        venue: 'Moscone West',
        city: 'San Francisco',
        href: '#signal-26',
        image: unsplash('1540575467063-178a50c2df87'),
        alt: 'Packed auditorium facing a brightly lit conference stage',
    },
    {
        id: 'designing-trust',
        tag: 'Workshop',
        title: 'Designing for Trust',
        blurb:
            'A hands-on studio on interface honesty: consent, defaults, and the quiet cost of dark patterns.',
        date: { month: 'Mar', day: '19' },
        venue: 'The Foundry',
        city: 'Berlin',
        href: '#designing-trust',
        image: unsplash('1505373877841-8d25f7d46678'),
        alt: 'Speaker presenting to a seated audience in a modern hall',
    },
    {
        id: 'devstack-live',
        tag: 'Deep dive',
        title: 'Devstack Live',
        blurb:
            'Build a full observability pipeline on stage, from cold repo to green dashboard, in ninety minutes.',
        date: { month: 'Apr', day: '08' },
        venue: 'Kings Place',
        city: 'London',
        href: '#devstack-live',
        image: unsplash('1531482615713-2afd69097998'),
        alt: 'Engineer working at a desk lit by multiple code editors',
    },
    {
        id: 'growth-loops',
        tag: 'Marketing',
        title: 'Growth Loops, Not Funnels',
        blurb:
            'How six category leaders rebuilt acquisition around compounding loops — and what broke first.',
        date: { month: 'Apr', day: '23' },
        venue: 'Pier 27',
        city: 'San Francisco',
        href: '#growth-loops',
        image: unsplash('1552664730-d307ca884978'),
        alt: 'Marketing team reviewing campaign work spread across a table',
    },
    {
        id: 'founders-night',
        tag: 'Social',
        title: 'Founders Night',
        blurb:
            'Small rooms, no slide decks. One hundred operators, one long table, and an open bar.',
        date: { month: 'May', day: '02' },
        venue: 'Rooftop Nine',
        city: 'Singapore',
        href: '#founders-night',
        image: unsplash('1492684223066-81342ee5ff30'),
        alt: 'Crowd celebrating under warm light with confetti in the air',
    },
    {
        id: 'realtime-lab',
        tag: 'Lab',
        title: 'Realtime Systems Lab',
        blurb:
            'Latency budgets, backpressure, and the failure modes that only show up at the edge.',
        date: { month: 'May', day: '21' },
        venue: 'Station F',
        city: 'Paris',
        href: '#realtime-lab',
        image: unsplash('1517048676732-d65bc937f952'),
        alt: 'Team collaborating around laptops in a bright meeting room',
    },
    {
        id: 'brand-and-beyond',
        tag: 'Closing',
        title: 'Brand & Beyond',
        blurb:
            'The closing session: what a brand is worth once the paid channels stop working.',
        date: { month: 'Jun', day: '11' },
        venue: 'Warehouse 12',
        city: 'New York',
        href: '#brand-and-beyond',
        image: unsplash('1511578314322-379afb476865'),
        alt: 'Audience with raised hands at a live event',
    },
];

/* ------------------------------------------------------------------ *
 * Hooks
 * ------------------------------------------------------------------ */

const useIsoLayoutEffect =
    typeof window === 'undefined' ? useEffect : useLayoutEffect;

/** Observes the viewport element and derives card/gap/step geometry from it. */
function useTrackMetrics(viewportRef) {
    const [metrics, setMetrics] = useState({
        viewport: 0,
        card: 0,
        gap: 0,
        step: 0,
        inset: 0,
    });

    useIsoLayoutEffect(() => {
        const el = viewportRef.current;
        if (!el) return undefined;

        const measure = () => {
            const viewport = el.clientWidth;
            if (!viewport) return;
            const { card, gap } = measureTrack(viewport);
            setMetrics({
                viewport,
                card,
                gap,
                step: card + gap,
                inset: Math.max(0, (viewport - card) / 2),
            });
        };

        measure();

        if (typeof ResizeObserver === 'undefined') {
            window.addEventListener('resize', measure);
            return () => window.removeEventListener('resize', measure);
        }
        const observer = new ResizeObserver(measure);
        observer.observe(el);
        return () => observer.disconnect();
    }, [viewportRef]);

    return metrics;
}

/* ------------------------------------------------------------------ *
 * Card
 * ------------------------------------------------------------------ */

function EventCard({
    event,
    index,
    total,
    width,
    step,
    x,
    isActive,
    reduce,
    onSelect,
}) {
    const [imageFailed, setImageFailed] = useState(false);

    // Slots away from centre: 0 when centred, +1 one slot to the right, etc.
    const safeStep = step || 1;
    const distance = useTransform(x, (value) => (value + index * safeStep) / safeStep);
    const scale = useTransform(distance, [-1, 0, 1], [0.94, 1, 0.94]);
    const opacity = useTransform(distance, [-1.3, 0, 1.3], [0.45, 1, 0.45]);
    const parallax = useTransform(distance, [-1, 0, 1], ['-7%', '0%', '7%']);

    const srcSet = useMemo(
        () => SRC_WIDTHS.map((w) => event.image + '&w=' + w + ' ' + w + 'w').join(', '),
        [event.image],
    );

    return (
        <motion.article
            role="group"
            aria-roledescription="slide"
            aria-label={index + 1 + ' of ' + total + ': ' + event.title}
            onClick={onSelect}
            style={{ width, ...(reduce ? null : { scale, opacity }) }}
            className="flex-none"
        >
            <div
                className={[
                    'group relative overflow-hidden rounded-[26px] bg-neutral-900',
                    'ring-1 transition-shadow duration-500 ease-out',
                    isActive
                        ? 'ring-white/25 shadow-[0_40px_80px_-32px_rgba(0,0,0,0.85)]'
                        : 'ring-white/10 shadow-[0_24px_56px_-32px_rgba(0,0,0,0.7)]',
                ].join(' ')}
            >
                <div className="relative aspect-[4/5] overflow-hidden sm:aspect-[16/11] lg:aspect-[3/2]">
                    {imageFailed ? (
                        <div
                            aria-hidden="true"
                            className="absolute inset-0 bg-[linear-gradient(135deg,#1f2937_0%,#0f172a_45%,#312e81_100%)]"
                        />
                    ) : (
                        <motion.img
                            src={event.image + '&w=1600'}
                            srcSet={srcSet}
                            sizes="(max-width: 480px) 78vw, (max-width: 768px) 76vw, (max-width: 1200px) 66vw, 780px"
                            alt={event.alt}
                            draggable={false}
                            loading={index <= 1 ? 'eager' : 'lazy'}
                            decoding="async"
                            onError={() => setImageFailed(true)}
                            style={reduce ? { scale: 1.06 } : { x: parallax, scale: 1.12 }}
                            className="pointer-events-none absolute inset-0 h-full w-full select-none object-cover"
                        />
                    )}

                    {/* Legibility scrim */}
                    <div
                        aria-hidden="true"
                        className="absolute inset-0 bg-gradient-to-t from-black/90 via-black/35 to-black/5"
                    />

                    {/* Date chip */}
                    <div className="absolute left-5 top-5 flex flex-col items-center rounded-2xl bg-white/10 px-3 py-2 text-white ring-1 ring-inset ring-white/25 backdrop-blur-md">
                        <span className="text-[10px] font-semibold uppercase tracking-[0.18em] text-white/75">
                            {event.date.month}
                        </span>
                        <span className="text-xl font-semibold leading-none tabular-nums">
                            {event.date.day}
                        </span>
                    </div>

                    {/* Category pill */}
                    <span className="absolute right-5 top-5 rounded-full bg-black/35 px-3 py-1 text-[11px] font-medium uppercase tracking-[0.14em] text-white/90 ring-1 ring-inset ring-white/20 backdrop-blur-md">
                        {event.tag}
                    </span>

                    {/* Copy */}
                    <div className="absolute inset-x-0 bottom-0 p-5 sm:p-7">
                        <p className="text-[11px] font-medium uppercase tracking-[0.16em] text-white/65">
                            {event.venue} &middot; {event.city}
                        </p>
                        <h3 className="mt-2 text-balance text-xl font-semibold tracking-tight text-white sm:text-2xl lg:text-[28px] lg:leading-tight">
                            {event.title}
                        </h3>
                        <p className="mt-2 max-w-prose text-sm leading-relaxed text-white/70 sm:text-[15px]">
                            {event.blurb}
                        </p>
                        <a
                            href={event.href}
                            tabIndex={isActive ? 0 : -1}
                            className="mt-5 inline-flex min-h-11 items-center gap-2 rounded-full bg-white px-5 text-sm font-semibold text-neutral-950 outline-none transition hover:bg-white/90 focus-visible:ring-2 focus-visible:ring-white focus-visible:ring-offset-2 focus-visible:ring-offset-neutral-950"
                        >
                            Reserve a seat
                            <span aria-hidden="true">&rarr;</span>
                        </a>
                    </div>
                </div>
            </div>
        </motion.article>
    );
}

/* ------------------------------------------------------------------ *
 * Arrow button
 * ------------------------------------------------------------------ */

function ArrowButton({ direction, disabled, onClick }) {
    const isPrev = direction === 'prev';
    return (
        <button
            type="button"
            onClick={onClick}
            disabled={disabled}
            aria-label={isPrev ? 'Previous event' : 'Next event'}
            className="inline-flex h-11 w-11 items-center justify-center rounded-full bg-white/10 text-white ring-1 ring-inset ring-white/15 outline-none backdrop-blur transition hover:bg-white/20 focus-visible:ring-2 focus-visible:ring-white disabled:pointer-events-none disabled:opacity-30"
        >
            <svg
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                strokeWidth="1.8"
                strokeLinecap="round"
                strokeLinejoin="round"
                className="h-5 w-5"
                aria-hidden="true"
            >
                <path d={isPrev ? 'M15 5l-7 7 7 7' : 'M9 5l7 7-7 7'} />
            </svg>
        </button>
    );
}

/* ------------------------------------------------------------------ *
 * Carousel
 * ------------------------------------------------------------------ */

export default function EventCarousel({
    events = defaultEvents,
    eyebrow = 'Spring 2026 season',
    heading = 'Where the next platform gets built',
    subheading = 'Seven stops, one thread: the people actually shipping the tools everyone else will be using next year.',
    className = '',
}) {
    const count = events.length;
    const viewportRef = useRef(null);
    const reduce = useReducedMotion();

    const { card, gap, step, inset } = useTrackMetrics(viewportRef);

    const x = useMotionValue(0);
    const [activeIndex, setActiveIndex] = useState(0);
    const activeRef = useRef(0);
    const dragTravel = useRef(0);

    const maxOffset = Math.max(0, (count - 1) * step);

    /** Animate to a card index with the one spring, clamping to bounds. */
    const snapTo = useCallback(
        (index) => {
            const target = Math.max(0, Math.min(count - 1, index));
            activeRef.current = target;
            setActiveIndex(target);
            if (!step) return;
            animate(x, -target * step, reduce ? { duration: 0 } : SPRING);
        },
        [count, step, x, reduce],
    );

    // Keep the active card centred across resizes and breakpoint changes.
    useEffect(() => {
        if (!step) return;
        x.set(-Math.min(activeRef.current, count - 1) * step);
    }, [step, count, x]);

    const handleDragStart = useCallback(() => {
        dragTravel.current = 0;
    }, []);

    const handleDrag = useCallback((_event, info) => {
        dragTravel.current = Math.max(dragTravel.current, Math.abs(info.offset.x));
    }, []);

    const handleDragEnd = useCallback(
        (_event, info) => {
            if (!step) return;
            const velocity = info.velocity.x;
            const projected = x.get() + velocity * VELOCITY_PROJECTION;
            let target = Math.round(-projected / step);

            // A decisive flick should never settle back on the same card.
            if (target === activeRef.current && Math.abs(velocity) > FLICK_VELOCITY) {
                target += velocity < 0 ? 1 : -1;
            }
            snapTo(target);
        },
        [step, x, snapTo],
    );

    /**
     * Tapping a side card centres it. A release that travelled more than the
     * slop is a drag, so swallow the click the browser fires afterwards.
     */
    const handleCardClick = useCallback(
        (domEvent, index) => {
            if (dragTravel.current > CLICK_SLOP) {
                domEvent.preventDefault();
                domEvent.stopPropagation();
                return;
            }
            if (index !== activeRef.current) {
                domEvent.preventDefault();
                snapTo(index);
            }
        },
        [snapTo],
    );

    const handleKeyDown = useCallback(
        (domEvent) => {
            const targets = {
                ArrowRight: activeRef.current + 1,
                ArrowLeft: activeRef.current - 1,
                Home: 0,
                End: count - 1,
            };
            if (!(domEvent.key in targets)) return;
            domEvent.preventDefault();
            snapTo(targets[domEvent.key]);
        },
        [count, snapTo],
    );

    const constraints = useMemo(() => ({ left: -maxOffset, right: 0 }), [maxOffset]);

    // Continuous progress for the rail beneath the carousel.
    const progress = useTransform(x, [-(maxOffset || 1), 0], [1, 1 / count]);

    return (
        <section
            className={
                'relative isolate w-full overflow-hidden bg-neutral-950 py-16 text-white sm:py-20 lg:py-28 ' +
                className
            }
        >
            {/* Ambient wash */}
            <div
                aria-hidden="true"
                className="pointer-events-none absolute inset-x-0 top-0 -z-10 h-80 bg-[radial-gradient(60%_100%_at_50%_0%,rgba(99,102,241,0.22),transparent_70%)] blur-2xl"
            />

            <header className="mx-auto mb-10 flex max-w-7xl flex-col gap-6 px-5 sm:px-8 md:mb-12 md:flex-row md:items-end md:justify-between">
                <div className="max-w-2xl">
                    <p className="text-[11px] font-semibold uppercase tracking-[0.22em] text-indigo-300/80">
                        {eyebrow}
                    </p>
                    <h2 className="mt-3 text-balance text-3xl font-semibold tracking-tight sm:text-4xl lg:text-5xl">
                        {heading}
                    </h2>
                    <p className="mt-4 text-base leading-relaxed text-white/60 sm:text-lg">
                        {subheading}
                    </p>
                </div>

                <div className="hidden shrink-0 gap-3 md:flex">
                    <ArrowButton
                        direction="prev"
                        disabled={activeIndex === 0}
                        onClick={() => snapTo(activeIndex - 1)}
                    />
                    <ArrowButton
                        direction="next"
                        disabled={activeIndex === count - 1}
                        onClick={() => snapTo(activeIndex + 1)}
                    />
                </div>
            </header>

            {/* Viewport is full-bleed so the peek reaches the screen edges */}
            <div
                ref={viewportRef}
                role="region"
                aria-roledescription="carousel"
                aria-label="Upcoming events"
                tabIndex={0}
                onKeyDown={handleKeyDown}
                className="w-full overflow-hidden outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-white/40"
            >
                <motion.div
                    drag="x"
                    dragDirectionLock
                    dragMomentum={false}
                    dragElastic={0.12}
                    dragConstraints={constraints}
                    onDragStart={handleDragStart}
                    onDrag={handleDrag}
                    onDragEnd={handleDragEnd}
                    style={{
                        x,
                        paddingLeft: inset,
                        paddingRight: inset,
                        columnGap: gap,
                    }}
                    className="flex cursor-grab items-stretch will-change-transform active:cursor-grabbing"
                >
                    {events.map((event, index) => (
                        <EventCard
                            key={event.id}
                            event={event}
                            index={index}
                            total={count}
                            width={card}
                            step={step}
                            x={x}
                            reduce={reduce}
                            isActive={index === activeIndex}
                            onSelect={(domEvent) => handleCardClick(domEvent, index)}
                        />
                    ))}
                </motion.div>
            </div>

            <footer className="mx-auto mt-10 flex max-w-7xl items-center justify-between gap-6 px-5 sm:px-8">
                <div className="flex items-center gap-1">
                    {events.map((event, index) => (
                        <button
                            key={event.id}
                            type="button"
                            onClick={() => snapTo(index)}
                            aria-label={'Go to ' + event.title}
                            aria-current={index === activeIndex}
                            className="group grid h-11 w-6 place-items-center outline-none"
                        >
                            <span
                                className={[
                                    'block h-1.5 rounded-full transition-all duration-300 ease-out',
                                    index === activeIndex
                                        ? 'w-5 bg-white'
                                        : 'w-1.5 bg-white/30 group-hover:bg-white/60 group-focus-visible:bg-white',
                                ].join(' ')}
                            />
                        </button>
                    ))}
                </div>

                <div className="hidden h-px flex-1 bg-white/10 sm:block">
                    <motion.div
                        style={{ scaleX: progress, transformOrigin: 'left' }}
                        className="h-px w-full bg-white/70"
                    />
                </div>

                <div className="flex shrink-0 gap-3 md:hidden">
                    <ArrowButton
                        direction="prev"
                        disabled={activeIndex === 0}
                        onClick={() => snapTo(activeIndex - 1)}
                    />
                    <ArrowButton
                        direction="next"
                        disabled={activeIndex === count - 1}
                        onClick={() => snapTo(activeIndex + 1)}
                    />
                </div>
            </footer>

            <p aria-live="polite" aria-atomic="true" className="sr-only">
                {'Event ' +
                    (activeIndex + 1) +
                    ' of ' +
                    count +
                    ': ' +
                    (events[activeIndex] ? events[activeIndex].title : '')}
            </p>
        </section>
    );
}
