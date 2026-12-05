# HOA PH Facebook Page and Messenger kit (Batch 5 draft)

Status: **draft, nothing is posted or created.** Every item below needs the owner's explicit OK before it goes on Facebook. The owner has no Page yet, so every Page URL and Messenger link is a placeholder: `{{PLACEHOLDER: ...}}`.

Rules this kit follows: only facts the site already states and the code supports (price, trial, portal features); no HOA names, no testimonials, no numbers about customers; no real person's name or contact in a post.

## 1. Page setup (to type into Facebook)

| Field | Draft |
|---|---|
| Page name | HOA PH |
| Category | Software |
| Username | `{{PLACEHOLDER: Facebook username (this becomes facebook.com/<username> and m.me/<username>)}}` |
| Intro (101 characters max) | HOA management software for Philippine homeowners associations. ₱5 per property per month. |
| Website | https://hoaph.site |
| Email | `{{PLACEHOLDER: public contact mailbox}}` |
| Phone / Viber | `{{PLACEHOLDER: mobile or Viber number, if the owner wants one public}}` |
| Location / hours | `{{PLACEHOLDER: city, or leave blank for an online business}}` |
| Action button | **Send message** (Messenger) first; **Sign up** to https://hoaph.site/#register once the owner prefers it |
| Profile picture | `img/social/hoaph-facebook-profile.png` (720x720, the shield on white) |
| Cover photo | `img/social/hoaph-facebook-cover.png` (1640x624; the logo and tagline sit in the middle so phone cropping keeps them) |

**About text (long):**

HOA PH is HOA management software built in the Philippines for homeowners associations and the officers who run them. It bills dues, applies penalties, records payments with OR numbers, issues statements of account and gives homeowners a portal for their balance, payment proof, gate passes and maintenance requests. One plan, every feature included: ₱5 per property per month, with a 14-day free trial and no credit card. https://hoaph.site

(Every clause is already published on the site or its Terms; trim it if the owner wants it shorter.)

## 2. Messenger

Greeting (shown before the first message):

> Hi! This is HOA PH. Ask about pricing, the free trial or how the homeowner portal works. A person replies to anything not covered below.

Quick replies and answers (all from published site text):

| Button | Answer |
|---|---|
| What does it cost? | ₱5 per property per month, with every feature included, no minimum and no limit on properties. A 200-lot HOA pays ₱1,000 a month. Details: https://hoaph.site/pricing.html |
| How does the free trial work? | New accounts get a 14-day free trial, no credit card needed. Start at https://hoaph.site/#register |
| Can homeowners see their balance? | Yes. The homeowner portal shows the statement of account, accepts payment-proof uploads and handles gate passes and maintenance requests. It runs in any phone browser, no app to install. |
| Talk to a person | Thanks! Please leave your HOA name and the best time to reach you, and we will reply here. `{{PLACEHOLDER: who answers and the reply-time promise}}` |

Not scripted on purpose: security and data-privacy questions (answer from `/security.html` once it is live), demos and anything about a specific HOA.

Data Privacy Act note: a Messenger chat is personal data processed with Meta. When the Messenger button goes on the site, `privacy.html` needs a line naming Meta Platforms as a processor for chats (same deploy). Do not collect payment details, passwords or government IDs in Messenger.

## 3. First posts (drafts; nothing scheduled)

1. **Introduction.** "HOA PH is software for Philippine HOAs: dues, penalties, OR numbers, statements of account and a homeowner portal in one place. ₱5 per property per month, 14-day free trial, no credit card. https://hoaph.site" Image: `img/og/hoaph-og-default.png`.
2. **The statement problem.** "Spreadsheets, hand-encoded ledgers and statements that do not match the books. HOA PH computes dues and penalties and generates the statement of account from the same records." Image: the SOA screenshot (Batch 4, fake data).
3. **Homeowner portal.** "Check your balance, upload your payment proof, request a gate pass or file a maintenance request from your phone. No app to install." Image: the portal phone screenshot (Batch 4, fake data).
4. **Pricing in one line.** "A 200-lot HOA pays ₱1,000 a month. Every feature is included." Image: pricing card.
5. **Dues month your way.** "Bill November dues in November, December or October. Each HOA picks its own rule." Image: the Settings screenshot.
6. **Free trial.** "Try it for 14 days. No credit card." Image: the share card.

Each post: link to the matching site page, no hashtags wall (two at most), Taglish copy only if the owner writes or approves it.

## 4. Site-side wiring (builds only after the Page URL exists)

- Footer and contact page: Facebook and Messenger links (`https://www.facebook.com/<username>`, `https://m.me/<username>`), `rel="noopener"`, opened in a new tab; hidden until the placeholders are replaced (Batch 4 ships the hidden slots).
- `Organization` JSON-LD gains `sameAs` with the Page URL.
- Plausible events `messenger_click` and `facebook_click`.
- Optional Messenger chat bubble: not recommended (loads Meta scripts on every visit); a plain link button gives the same result without tracking.
- After the first deploy with the OG tags, ask Facebook to re-scrape https://hoaph.site/ in the Sharing Debugger so the share card appears.

## 5. What needs the owner

1. Create the Page (or tell me to open the creation flow in your signed-in browser so you can confirm each step; I never type your Facebook password or approve security prompts).
2. The username, public mailbox, phone/Viber decision and who answers Messenger.
3. OK on each post's text before it is published.
