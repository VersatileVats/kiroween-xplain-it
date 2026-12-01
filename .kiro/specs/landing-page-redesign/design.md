# Design Document

## Overview

This design replaces the content and layout of the `#landing` section in `public/index.html` so it describes the product as it exists today: illustrated 30-second video explainers, search-first credits, collaboration with frozen credits, reactions, My Space, the activity panel, Ghost Busters and the leaderboard.

The change is static markup plus CSS. It adds no endpoint, no database change and no script. `public/js/views.js` is not modified. The landing keeps rendering for Guests and when the API is down.

### Decisions

| Decision | Choice | Reason |
| --- | --- | --- |
| New JavaScript | None | Nothing on the page needs it. In-page links are plain `href="#id"` anchors, "Play Ghost Busters" and the leaderboard buttons are already handled by the delegated click listener in `views.js` (`[data-gb-launch]`, `[data-leaderboard-open]`). This satisfies Requirements 13.2 and 13.8 with no extra work. |
| Section markup | `<section id="..." class="landing-section" aria-labelledby="...-title">` | Requirement 11.5 asks for an `id` and an `aria-labelledby` heading on every section. The current `div`s have no `id`. |
| In-page scrolling | No `scroll-behavior` rule at all | `views.js` calls `window.scrollTo(0, 0)` on view changes. A global `scroll-behavior: smooth` would animate those jumps and change other views. Instant scrolling also satisfies Requirement 11.6 with no media query. `scroll-margin-top` keeps section tops clear of the sticky header. |
| Unbuilt features | Left out entirely | "Explain It Back" and the daily 5-credit reward and CRON are not built (requirements, "Items that are not built"). |
| Illustrations | Inline SVG and CSS shapes only | No new image or font file (Requirement 12.7). The ghost mirrors the SVG already in the Ghost_Sign button. |
| Stylesheet | Append new rules to the existing `/* Landing intro */` block in `public/css/styles.css`; reuse `.step-card`, `.landing-steps`, `.landing-cta` | Matches the existing Neo-Brutalist tokens and avoids duplicate card styles. |
| Landing width | Raise `.landing` `max-width` from 880px to 1040px | The 3-column Feature_Card grid needs room. `.container` already allows 1200px, so nothing else changes. |
| README | No edit required | `README.md` has no landing-page description today (a search for "landing" finds nothing), so Requirement 14.6 does not apply. |
| `make-bundle.php` / manifest | No edit required | `deploy/bundle-manifest.json` maps directories, and no new file is added under `public/`. |

### Research notes

- `views.js` `wanted()` returns `landing` for any hash other than `#catalog` and `#my-space`. A click on `href="#how-it-works"` therefore fires `hashchange`, `apply('landing')` runs with `current === 'landing'`, and `scrollTo(0, 0)` is skipped (it only runs when the view name changes). The browser's native anchor scroll then proceeds. If the URL has `?q=`, `hasQuery() && !location.hash` is false once a hash exists, so the view stays `landing`.
- `myspace.js` `route()` calls `exit()` on any non-`#my-space` hash. `exit()` is a no-op when My Space is not open, so in-page anchors do not disturb it.
- `[hidden] { display: none !important; }` and `.landing[hidden] { display: none !important; }` already exist (styles.css, lines 20 and 1744). Requirement 13.5 holds as long as new rules do not remove the `hidden` attribute. They do not.
- The existing `@media (prefers-reduced-motion: reduce)` block for `.landing-cta` removes transitions and hover transforms. New interactive elements reuse `.landing-cta`, so they inherit that rule. Feature_Cards get no hover transform.
- `.ghost-sign` is `position: fixed`, bottom-right, and floats with a CSS animation. The animation is already disabled under reduced motion. To keep the sign from covering the last lines of content (Requirement 12.10), the landing gets extra bottom padding.
- `tests/` uses PHPUnit and already has static markup checks (`GhostSignMarkupTest.php`, `PreservationMarkupTest.php`, `LoaderMarkupTest.php`). `GhostSignMarkupTest` asserts `substr_count($html, 'data-gb-launch') === 1`. The new "Play Ghost Busters" button would make the count two. That test must be updated in this change (see Testing Strategy). The same test also requires the Ghost_Sign to sit after `</main>`, which still holds.

## Architecture

The landing remains one `<section id="landing">` inside `<main class="container">`, toggled by `views.js`. Only its inner markup changes.

```mermaid
flowchart TD
  A[index.html] --> B[#landing section]
  A --> C[#catalog-view, .workspace, #my-space unchanged]
  A --> D[#ghost-sign outside main, unchanged]
  B --> S1[1 Hero]
  B --> S2[2 How it works]
  B --> S3[3 Inside an explainer]
  B --> S4[4 Search first]
  B --> S5[5 Collaborate]
  B --> S6[6 Credits at a glance]
  B --> S7[7 Ghost Busters]
  B --> S8[8 Your space]
  B --> S9[9 Leaderboard]
  B --> S10[10 Why I built it]
  B --> S11[11 Made with Kiro]
  B --> S12[12 Closing call to action]
  V[views.js] -- show/hide --> B
  V -- click delegation --> GB[data-gb-launch / data-leaderboard-open]
```

### Section order and ids

The order tells one story: what it is, how it works, what you get, how credits and collaboration behave, then the extras, then the project background and a final prompt to start.

| # | Section | `id` | Heading id | Content type |
| --- | --- | --- | --- | --- |
| 1 | Hero | `landing-hero` | `landing-title` (H1) | Eyebrow, H1, lead, two CTAs, credits line |
| 2 | How it works | `how-it-works` | `how-title` | 4 Step_Cards |
| 3 | Inside an explainer | `explainer-format` | `format-title` | 6 Feature_Cards |
| 4 | Search first, pay only for gaps | `search-first` | `search-title` | Text panel and CTA link |
| 5 | Collaborate on a better version | `collaboration` | `collab-title` | 6 Step_Cards in an ordered list, plus a notes panel |
| 6 | Credits at a glance | `credits` | `credits-title` | Table |
| 7 | Ghost Busters | `ghost-busters` | `ghost-title` | Text, ghost SVG, launch button |
| 8 | Your space | `your-space` | `space-title` | 4 tab Feature_Cards plus activity note |
| 9 | Leaderboard | `leaderboard` | `leaderboard-title` | 2 Feature_Cards, trigger button |
| 10 | Why I built it | `why-built` | `why-title` | Existing text, unchanged |
| 11 | Made with Kiro | `built-with-kiro` | `kiro-title` | Existing text, unchanged |
| 12 | Closing call to action | `get-started` | `start-title` | Heading, line, CTA |

The Hero keeps its current id `landing-title` on the H1. The existing `why-title`, `kiro-title` and `how-title` heading ids are kept, so nothing that references them breaks.

### Heading structure

One H1 (Hero). One H2 per section. One H3 per Step_Card or Feature_Card. No other heading levels. The credits table and the notes panels use no headings (Requirement 12.9).

## Components and Interfaces

There are no JavaScript interfaces. The "interfaces" are markup contracts and CSS classes.

### Markup contracts

Section wrapper (all sections except where noted):

```html
<section id="how-it-works" class="landing-section landing-how" aria-labelledby="how-title">
  <h2 id="how-title">How it works</h2>
  <ol class="landing-steps"> <li class="step-card">...</li> ... </ol>
</section>
```

Feature_Card grid (new):

```html
<ul class="landing-cards">
  <li class="feature-card">
    <h3>Timed illustrated scenes</h3>
    <p>...</p>
  </li>
</ul>
```

Calls to action:

```html
<a class="landing-cta" href="#catalog">Browse the catalog</a>
<a class="landing-cta landing-cta-alt" href="#how-it-works">See how it works</a>
<button type="button" class="landing-cta landing-cta-ghost" data-gb-launch>Play Ghost Busters</button>
<button type="button" class="landing-cta landing-cta-alt" data-leaderboard-open>Open the leaderboard</button>
```

`landing-cta` is currently styled for `<a>`. Adding `font: inherit` and `font-family: var(--font-body)`-equivalent (inherit) to the shared rule makes `<button>` render identically.

### Content by section

All numbers below come from the facts table in `requirements.md`.

**1. Hero (R1).** Eyebrow "Community micro-learning". H1 keeps the current text, "Learn any concept in `<mark>30 seconds</mark>`." Lead: "A community library of 30-second illustrated video explainers, each with a written summary and body you can read without the video. Watching, browsing and searching are free, no account needed." Primary CTA "Browse the catalog" (`#catalog`). Secondary CTA "See how it works" (`#how-it-works`). Credits line: "New accounts start with **100 free credits** once the email is confirmed."

**2. How it works (R2).** Four `step-card`s in this order:

1. Search: "Watching is free. The catalog is searched before anything is generated."
2. Generate: "Spend 20 credits, pick a lens, preview the result and publish it."
3. Collaborate: "Request a collab to freeze 10 credits. The creator has 24 hours to answer."
4. Earn: "Reach 100 points in Ghost Busters to earn 10 credits, at most once every 24 hours."

**3. Inside an explainer (R3).** Six Feature_Cards: Illustrated 30-second video (timed scenes with a voiceover); Written summary and body (readable without the video); Simple (the idea in plain words); Analogy (the idea explained through a comparison); Deep Dive (the technical detail); Love and Applaud (free reactions, one of each per Member). Only display labels appear; no `eli12`, `visual_analogy` or `technical_deep_dive` (R3.6).

**4. Search first (R4).** One panel with a short list: a search checks title, tags and summary first and costs nothing; meaning-based search runs only when that finds no match; generation is offered only when no explainer matches. Link "Search the catalog" to `#catalog`.

**5. Collaborate (R5).** Ordered list of six `step-card`s using the same class as How it works, in a `landing-flow` list:

1. Request: a Member sends Request Collab with a reason and what to expand.
2. Freeze: 10 credits are frozen, held apart from the spendable balance.
3. Answer: the creator is emailed and has 24 hours to accept or decline.
4. Decline or expire: no answer in 24 hours, or a decline, refunds the 10 frozen credits in full.
5. Accept: the 20-credit cost of `v2` splits 50:50, the requester's 10 frozen credits and 10 credits from the creator. The creator needs 10 credits to accept and can decline instead.
6. Publish: `v2` publishes after the creator approves it. `v1` stays viewable. Creator and requester appear as co-authors.

A short note under the list repeats that frozen credits sit apart from the balance.

Co-author claim: Requirement 5.7 states creator and requester appear as co-authors of `v2`. This is requirement-approved text. During implementation, confirm it against `api/lib/collab_service.php` and the card/player code; if the product does not display co-authors, raise it with the user instead of publishing the claim.

**6. Credits at a glance (R9).** A real `<table class="credits-table">` with a `<caption>` and `<th scope>` cells, two columns (What, Credits). Rows, and no others: Starter grant after email confirmation, given once (100); Generate an explainer (20); Request a collab, frozen, refunded on decline or after 24 hours (10); Accept a collab, each side pays (10); Reach 100 points in Ghost Busters, once per 24 hours (10); Browse, search, watch and react (free). A table beats a card list here because readers compare amounts. On narrow screens the table keeps two columns and wraps text, so no horizontal scroll.

**7. Ghost Busters (R6).** Text: ghosts glide over the catalog cards and eat them bite by bite; click ghosts to bust them; a Member who reaches 100 points earns 10 credits, at most once every 24 hours; replays are free; Guests can play and earn no credits; the Ghost Sign at the bottom-right is on every page. Button "Play Ghost Busters" with `data-gb-launch`. A decorative ghost SVG (`aria-hidden="true"`, same path as the sign icon, scaled up) sits beside the text.

**8. Your space (R7).** Four Feature_Cards named Created by Me, Collaborated, Drafts, Collab Requests, each with one line. Below, a panel: a generated draft is never lost and stays in Drafts until published; the activity panel is a private history of generations, collab requests and responses, and credit freezes, refunds and settlements; the balance equals the credit ledger and frozen credits show separately; only the owner sees the activity panel.

**9. Leaderboard (R8).** Two Feature_Cards. Top Contributors: 2 points per published explainer, 1 per approved collab. Top Ghost Busters: each Member's best single run. A line: the boards show usernames and counts only, and are recognition that pays no credits. Button "Open the leaderboard" with `data-leaderboard-open`. No usernames, emails or ids appear on the page (R8.7).

**10 and 11.** The "Why I built it" and "Made with Kiro" text is copied unchanged (R10.6). Only the wrapper changes from `div` to `section` with an `id`.

**12. Closing CTA (R11).** H2 "Ready to try it?", line "Browsing needs no account. New accounts start with 100 credits." and a `landing-cta` to `#catalog`.

### CSS design

New rules are appended inside the existing Landing intro block. Tokens come from `:root` only (`--paper`, `--card`, `--ink`, `--muted`, `--amber`, `--lime`, `--coral`, `--cyan`, `--line`, `--shadow`, `--shadow-sm`, `--radius`, `--font-head`, `--font-mono`).

| Selector | Purpose |
| --- | --- |
| `.landing` | `max-width: 1040px`; `padding-bottom: 96px` so the fixed Ghost_Sign never covers the last content |
| `.landing-section` | `margin: 0 0 64px`; `scroll-margin-top: calc(var(--header-h, 72px) + 12px)` (same pattern as `.card-grid`) |
| `.landing-section > h2` | Existing `.landing h2` size (1.6rem); a short amber underline bar using `background-image`, matching `.offer-card` |
| `.landing-cards` | `list-style: none; display: grid; grid-template-columns: 1fr; gap: 16px` |
| `.feature-card` | Same look as `.step-card`: `--card` background, `--line` border, `--radius`, `--shadow`; `h3` 1.1rem, `p` in `--muted` |
| `.feature-card:nth-child(4n+1..4)` | Accent top stripe in coral, lime, cyan, amber (as `.chip:nth-of-type` does), via `border-top-width: 8px` and `border-top-color`; no hover transform |
| `.landing-flow` | Reuses `.landing-steps`; uses a `counter` for step numbers so six steps need no hand-numbered spans, but each `li` keeps a `.step-num` for consistency |
| `.landing-panel` | Card panel for Search first, Your space notes and Ghost Busters text: `--card`, `--line`, `--shadow`, 20px padding |
| `.credits-table` | `width: 100%; border-collapse: separate; border: var(--line); box-shadow: var(--shadow)`; header row `--amber`; credit cells in `--font-mono`; `th, td { overflow-wrap: anywhere; }` |
| `.landing-ghost` | Two-column flex (text, SVG) above 560px; SVG hidden from AT, 120px wide, with an ink outline and a `--shadow-sm` drop |
| `.landing-cta-alt` | White (`--card`) background variant of `.landing-cta` for secondary actions |
| `.landing-cta-ghost` | Lime background variant for the game button |
| `.landing-cta` (edit) | Add `font: inherit` and `cursor: pointer` so `<button>` matches `<a>` |
| `.landing-closing` | Centered amber panel for the final CTA |

Breakpoints reuse the existing ones:

- `.landing-steps` already gives 1 column, 2 from `min-width: 560px`, 4 from `min-width: 880px`. This satisfies Requirement 2.6 unchanged. The six-item collab list uses `.landing-flow` which overrides to 1, 2 and 3 columns at the same breakpoints.
- `.landing-cards`: 1 column by default, 2 from 560px, 3 from 880px (Requirement 12.2). Sections with two cards (Leaderboard) use a modifier `.landing-cards-2` that stays at 2 columns from 560px.
- Below 560px, `.landing-why, .landing-kiro` keep their reduced padding. New panels use the same 22px 20px padding.
- `min-width: 0` and `overflow-wrap: anywhere` on cards and table cells prevent horizontal scroll at 360px (Requirement 12.3).

Focus and contrast:

- Global `:focus-visible` already draws a 3px cyan outline. `.landing-cta:focus-visible` uses a 3px ink outline with 3px offset, because the amber and lime buttons need a darker ring (the same choice `.brand` and `.ghost-sign` make).
- Body text is `--ink` (#141414) on `--card` (#FFF) or `--paper` (#FAF6EE), far above 4.5:1. Secondary text uses `--muted` (#5A554C), which gives about 7:1 on white and about 6.5:1 on paper. The dark Kiro band keeps white text on `--ink`. No text sits on `--cyan` or `--coral` except bold ink text, which is above 4.5:1.

Reduced motion: new elements have no transitions or animations. `.landing-cta` hover transforms are already removed under `prefers-reduced-motion: reduce`. The new variants extend the existing selector list in that block so `.landing-cta-alt`/`-ghost` inherit it (they share the `.landing-cta` class, so no extra rule is needed).

Ghost_Sign: only `.landing` bottom padding changes. The sign's own rules are untouched, including the narrow-screen safe-area offsets.

### Ids that must survive (R13.7)

`landing`, `catalog-view`, `search-section`, `generator`, `results`, `my-space`, `ghost-sign`, `ledger-drawer`, `ledger-panel`, `auth-bar`, `modal-root`, `app-loader`. The edit touches only the inside of `#landing`.

### Cache busting (R14)

| File | Change | New version |
| --- | --- | --- |
| `css/styles.css` | edited | `11.2` to `11.3` (re-check the current value before editing) |
| all `js/*.js` | not edited | unchanged |

`GhostSignMarkupTest::testCacheBustingVersionsWereBumped` asserts `>= 11.1`, so 11.3 passes.

## Data Models

No database, API or session data is touched. The only "data" is the static fact set the page may state. It is the single source for the content tests.

| Fact | Value |
| --- | --- |
| Starter grant | 100 credits, once, after email confirmation |
| Generation cost | 20 credits |
| Collab freeze | 10 credits |
| Collab response window | 24 hours |
| Collab split | 10 credits requester (frozen), 10 credits creator |
| Ghost Busters threshold and reward | 100 points, 10 credits, once per 24 hours |
| Contributor scoring | 2 points per published explainer, 1 per approved collab |
| Banned phrases | `Explain It Back`, `CRON`, `coming soon`, `5 credits`, `eli12`, `visual_analogy`, `technical_deep_dive`, model names (`gemini`) |

## Error Handling

The landing makes no network call, so there are no runtime errors to handle. The failure modes are:

| Situation | Behavior |
| --- | --- |
| JavaScript fails to load | All text and all `#catalog` and in-page links still work. The game and leaderboard buttons do nothing until `views.js` loads, which loads first in the script list. |
| `GhostBusters` or `Leaderboard` object is not yet defined on click | `views.js` already checks `window.GhostBusters` and `window.Leaderboard` and does nothing otherwise. |
| `#how-it-works` link clicked while a `?q=` search is in the URL | View stays `landing` (see Research notes). |
| Content drifts from the facts (a number or a banned phrase changes) | The content test fails (see Testing Strategy). |
| New CSS breaks another view | New rules are scoped under `.landing`, `.landing-*`, `.feature-card` or `.credits-table`. Only `.landing-cta` is edited, and it is used only on the landing. |

## Testing Strategy

Property-based testing does not apply. The feature is static HTML and CSS. Its requirements are exact strings, DOM structure, responsive layout and visual style. There is no function with a wide input space, so a "for all inputs" statement would only restate a fixed-file assertion. This design therefore has no Correctness Properties section and no prework analysis. Example-based PHPUnit checks and a manual visual pass cover the requirements.

### Automated: `tests/LandingPageContentTest.php` (new, PHPUnit, no database)

Reads `public/index.html`, isolates the `#landing` element with `DOMDocument` (libxml errors suppressed), and asserts:

| Check | Requirement |
| --- | --- |
| Exactly one `h1` inside `#landing` | 1.7, 15.1 |
| Every `section.landing-section` and the hero has a non-empty `id`, and its `aria-labelledby` points to an existing heading inside it | 11.5, 15.1 |
| Heading levels inside `#landing` never skip (h1, then h2 or h3 only, h3 only after an h2) | 12.9 |
| The visible text does not contain `Explain It Back`, `CRON`, `coming soon`, `5 credits`, `eli12`, `visual_analogy`, `technical_deep_dive`, `Gemini` (case-insensitive) | 3.6, 10.2, 10.3, 10.5, 15.2 |
| The text contains `100`, `20`, `10` and `24 hours` | 9.5, 15.3 |
| Every number followed by "credits" in the text is in the allowed set {100, 20, 10} (parses `(\d+)\s+(free\s+)?credits`) | 5.9, 9.5, 10.7 |
| The text contains no email-shaped string (`/[\w.+-]+@[\w-]+\.\w+/`) and no `password` or `api key` | 8.7, 10.4, 15.6 |
| Contains an `a[href="#catalog"]`, a `button[data-gb-launch]` and a `button[data-leaderboard-open]` | 1.4, 4.5, 6.5, 8.6, 11.1, 15.4 |
| The hero has an `a[href="#how-it-works"]` and `#how-it-works` exists | 1.5 |
| `#how-it-works` has four `.step-card` items in the order Search, Generate, Collaborate, Earn | 2.1 |
| The credits table has exactly six body rows | 9.2 |
| The text contains the retained "Why I built it" and "Made entirely with Kiro" headings and their first sentences | 10.6 |
| No `<script>`, `<img>` or `<link>` element inside `#landing` | 12.7, 13.1 |
| Each decorative `svg` has `aria-hidden="true"` | 6.7, 12.8 |
| All ids in the Requirement 13.7 list exist in the full `index.html` | 13.7, 15.5 |
| Every `?v=` in `index.html` matches `/^\d+\.\d+$/` | 15.7 |
| `styles.css` contains `.landing[hidden]` and `.feature-card`, and does not contain `scroll-behavior` | 13.5, 11.6 |
| `styles.css` has `repeat(3` inside a `min-width: 880px` block for `.landing-cards`, and `repeat(2` inside a `min-width: 560px` block | 12.2 |

### Existing tests that must stay green

- `GhostSignMarkupTest::testGhostSignIsAButtonOutsideViewContainers` asserts `substr_count($html, 'data-gb-launch') === 1`. The new "Play Ghost Busters" button breaks that count. Update the assertion to count only the `#ghost-sign` element (assert the sign carries the attribute and that every other `data-gb-launch` element sits inside `#landing`). This is a deliberate test change forced by Requirement 6.5, and it is part of this task.
- `GhostSignMarkupTest::testOldCatalogLaunchMarkupIsGone` asserts `catalog-actions` and a bare `gb-launch` do not appear. New class names must not use those strings. The design uses `landing-cta-ghost`, which is safe.
- `PreservationMarkupTest`, `LoaderMarkupTest`, `DeploymentBundleTest`: untouched markup, no impact.

### Manual verification

Run once in a browser, because layout and contrast cannot be unit tested here:

1. Open `/` as a Guest. Scroll all 12 sections. Confirm the order and the Neo-Brutalist look.
2. Widths 360, 560, 880 and 1280 pixels: column counts match Requirements 2.6 and 12.2, no horizontal scrollbar at 360.
3. Click "See how it works". Confirm the section top clears the sticky header. Press Back and confirm the landing stays visible.
4. Click "Browse the catalog" and "Search the catalog". Confirm the catalog view appears and the nav link shows the current page.
5. Click "Play Ghost Busters" and "Open the leaderboard". Confirm each opens as it does from the Ghost_Sign and the nav.
6. Keyboard only: every button and link shows a visible focus ring.
7. Enable "reduce motion" in the OS. Confirm there is no hover movement on buttons and the Ghost_Sign does not float.
8. Disable JavaScript. Confirm all text is present and `#catalog` links still work.
9. Log in as a Member and open My Space and the credits drawer. Confirm they work as before.

### Task hints for the next phase

The implementation touches three files, plus one new test: `public/index.html` (landing markup, `styles.css?v=` bump), `public/css/styles.css` (landing block), `tests/LandingPageContentTest.php` (new) and `tests/GhostSignMarkupTest.php` (one assertion). No file under `api/`, `sql/` or `public/js/` changes.
