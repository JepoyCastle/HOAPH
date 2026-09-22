# EventCarousel

Drop-in marketing carousel. Self-contained — one file, no local imports.

## Relationship to the live site

This file is the **reference implementation**. The hoaph.site marketing pages are
static HTML with no React/Tailwind build, so what actually ships is a
dependency-free port:

| | Reference | Production |
| --- | --- | --- |
| Behaviour | `ui/react/EventCarousel.jsx` | `js/showcase_carousel.js` |
| Styling | Tailwind utilities | `marketing-carousel.css` |
| Instances | one per render | every `[data-sc-root]` on the page |

The two are meant to *feel* identical: same spring, same velocity projection,
same flick threshold, same click slop, same `measureTrack()` ratios, same
scale/opacity falloff. **Change a tuning constant in one and change it in the
other**, or the live rail and the reference drift apart.

The port also differs where the platform forces it to: it hand-rolls the spring
as a closed-form solution (no Framer Motion), and it degrades to a native
`scroll-snap` strip when JavaScript is unavailable.

## Install

```bash
npm i react framer-motion
# Tailwind 3.4+ required (uses text-balance, min-h-11, ring-inset)
```

Make sure Tailwind scans this folder:

```js
// tailwind.config.js
content: ['./ui/**/*.{js,jsx,ts,tsx}', /* ...your existing globs */]
```

## Use

```jsx
import EventCarousel from '@/ui/react/EventCarousel';

<EventCarousel />
```

With your own content:

```jsx
import EventCarousel, { defaultEvents } from '@/ui/react/EventCarousel';

<EventCarousel
  events={myEvents}            // same shape as `defaultEvents`
  eyebrow="Autumn 2026"
  heading="Ship week"
  subheading="Five days, one release."
/>
```

Event shape:

```ts
{
  id: string;
  tag: string;                       // category pill
  title: string;
  blurb: string;
  date: { month: string; day: string };
  venue: string;
  city: string;
  href: string;
  image: string;                     // CDN base URL, no &w= — srcSet appends it
  alt: string;
}
```

Next.js App Router: the file already carries `'use client'`. Plain Vite/CRA ignore it.

## Knobs

Top of the file:

| Constant | Default | What it does |
| --- | --- | --- |
| `SPRING` | `stiffness: 300, damping: 30` | The one spring used for every snap |
| `VELOCITY_PROJECTION` | `0.16` | Seconds of velocity projected past release when picking the target card |
| `FLICK_VELOCITY` | `420` | px/s above which a flick always advances at least one card |
| `CLICK_SLOP` | `8` | px of travel above which a release is a drag, not a tap |
| `measureTrack()` | — | Card width + gutter per breakpoint. Card width < viewport is what creates the edge peek |

## Behaviour notes

- **Snap target** = `round(-(x + velocity × 0.16) / step)`, clamped to `[0, n-1]`. Position alone feels sticky; velocity projection is what makes a flick land where you aimed it.
- **Bounds** come from `dragConstraints={{ left: -(n-1) × step, right: 0 }}`, with `dragElastic={0.12}` for give at the ends. `dragMomentum` is off — the spring owns the settle.
- **Peek** is structural: the track gets `paddingLeft/Right = (viewport − card) / 2`, so `x = 0` centres card 0 and `x = left` centres the last one. No magic offsets. How much neighbour actually shows is `viewport/2 − card/2 − gap`, *minus* `card × (1 − scale) / 2` lost to the falloff transform — budget for both when changing ratios. The narrow breakpoints are tuned to clear ~22px after the scale; measured peek is 22 / 25 / 42 / 93 / 132 / 279px at 390 / 430 / 600 / 768 / 1024 / 1440.
- **Tapping a side card** centres it instead of following its link.
- **Keyboard**: focus the rail, then `←` `→` `Home` `End`.
- **`prefers-reduced-motion`** drops the spring, the scale/fade falloff, and the image parallax.
- **Dead image URL** falls back to a gradient panel rather than a broken-image icon.
