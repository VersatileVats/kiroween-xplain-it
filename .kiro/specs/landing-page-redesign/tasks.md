# Implementation Plan: Landing Page Redesign

## Overview

Replace the inside of `#landing` in `public/index.html` with the 12-section static layout from the design, add the supporting CSS to `public/css/styles.css`, bump the stylesheet version, and add automated checks. No file under `api/`, `sql/` or `public/js/` changes, and no new script is added. The design has no Correctness Properties section, so there are no property tests. Tests are example-based PHPUnit checks.

## Tasks

- [x] 1. Verify the co-author claim before it is published
  - Read `api/lib/collab_service.php` (the `v2` draft insert sets `collaborator_user_id`, around line 929) and confirm the published version keeps that value.
  - Read `api/explainers.php` (the card list builds `co_authors` from `creator_user_id` and `collaborator_user_id`, around lines 313-329; the detail response returns `collaborator`, around line 430).
  - Read `public/js/player.js` (renders `By A & B` from `d.co_authors`, around line 235) and `public/js/cards.js` for the card display.
  - If all three confirm that creator and requester appear as co-authors of the published `v2`, keep Requirement 5.7 text in the markup. If any link is missing, do not write the claim; stop and ask the user.
  - Record the result in a short HTML comment-free note in the task summary (no code change in this task).
  - _Requirements: 5.7, 10.1, 10.7_

- [x] 2. Add landing CSS
  - [x] 2.1 Append new rules to the `/* Landing intro */` block in `public/css/styles.css`
    - Raise `.landing` `max-width` to 1040px and add `padding-bottom: 96px` so the Ghost_Sign never covers the last content.
    - Add `.landing-section` (margin, `scroll-margin-top`), `.landing-section > h2` amber underline bar, `.landing-cards` (1, 2 from 560px, 3 from 880px), `.landing-cards-2`, `.feature-card` with accent top stripes, `.landing-flow` (1, 2, 3 columns at the same breakpoints), `.landing-panel`, `.credits-table`, `.landing-ghost`, `.landing-closing`.
    - Add `.landing-cta-alt` and `.landing-cta-ghost`; edit `.landing-cta` to add `font: inherit` and `cursor: pointer`; add a 3px ink `:focus-visible` outline with offset.
    - Use only existing `:root` tokens. Add `min-width: 0` and `overflow-wrap: anywhere` on cards and table cells. Add no `scroll-behavior`, transition or animation on new elements. Do not use the strings `catalog-actions` or `gb-launch` in class names.
    - Keep the existing `.landing[hidden]` and `[hidden]` rules intact.
    - _Requirements: 2.6, 11.6, 12.1, 12.2, 12.3, 12.4, 12.5, 12.6, 12.7, 12.10, 13.5_

- [x] 3. Rewrite the `#landing` markup in `public/index.html`
  - [x] 3.1 Build sections 1 to 5 (Hero, How it works, Inside an explainer, Search first, Collaborate)
    - Keep `<section id="landing">` and its `hidden` handling. Hero keeps the H1 id `landing-title` and the text "Learn any concept in 30 seconds."
    - Each later section uses `<section id="..." class="landing-section" aria-labelledby="...">` with the ids from the design table.
    - Hero: eyebrow, H1, lead, "Browse the catalog" (`#catalog`), "See how it works" (`#how-it-works`), the 100-credit line.
    - How it works: four `.step-card` items in order Search, Generate, Collaborate, Earn.
    - Inside an explainer: six `.feature-card` items using display labels only (Simple, Analogy, Deep Dive).
    - Search first: panel with the three statements and a "Search the catalog" link to `#catalog`.
    - Collaborate: six-step `.landing-flow` list, the frozen-credits note, and the co-author sentence only if task 1 confirmed it.
    - Use one H3 per card; no other heading levels.
    - _Requirements: 1.1-1.7, 2.1-2.5, 3.1-3.6, 4.1-4.5, 5.1-5.9, 11.5, 12.9_

  - [x] 3.2 Build sections 6 to 12 (Credits, Ghost Busters, Your space, Leaderboard, Why I built it, Made with Kiro, Closing CTA)
    - Credits: a `<table class="credits-table">` with `<caption>`, `<th scope>` cells and exactly six body rows from the design, and the 24-hour window and "given once" statements.
    - Ghost Busters: text panel, decorative `aria-hidden="true"` ghost SVG, and `<button type="button" class="landing-cta landing-cta-ghost" data-gb-launch>Play Ghost Busters</button>`.
    - Your space: four Feature_Cards (Created by Me, Collaborated, Drafts, Collab Requests) plus the draft, activity panel, ledger and privacy statements.
    - Leaderboard: two Feature_Cards in `.landing-cards-2`, the usernames-and-counts and no-credits statements, and `<button type="button" class="landing-cta landing-cta-alt" data-leaderboard-open>Open the leaderboard</button>`.
    - Why I built it and Made with Kiro: keep the existing text unchanged, change only the wrapper to `<section>` with `id` and `aria-labelledby` (`why-title`, `kiro-title` kept).
    - Closing CTA: H2 "Ready to try it?", the no-account and 100-credit line, and a `landing-cta` link to `#catalog`.
    - Do not mention Explain It Back, the daily 5-credit reward, CRON, "coming soon", model names, emails or lens stored values. Add no `<script>`, `<img>` or `<link>` inside `#landing`.
    - Leave every other part of the page untouched, including all ids listed in Requirement 13.7 and the `#ghost-sign` button after `</main>`.
    - _Requirements: 5.8, 6.1-6.7, 7.1-7.5, 8.1-8.7, 9.1-9.5, 10.1-10.7, 11.1, 11.2, 11.4, 12.7, 12.8, 13.1, 13.7, 13.8_

  - [x] 3.3 Bump the stylesheet cache-busting version
    - Re-read the current `styles.css?v=` value in `public/index.html` (11.2 at time of writing) and raise it by 0.1 (to 11.3). Change no other `?v=` value.
    - _Requirements: 14.1, 14.4_

- [x] 4. Update and add automated tests
  - [x] 4.1 Update `tests/GhostSignMarkupTest.php` for the second `data-gb-launch` element
    - In `testGhostSignIsAButtonOutsideViewContainers`, replace `assertSame(1, substr_count($html, 'data-gb-launch'))` (line 34) with checks that the `#ghost-sign` button carries the attribute (already asserted at line 27), and that every other `data-gb-launch` element sits inside `#landing`: locate the `#landing` start and its closing position, and assert that all `data-gb-launch` offsets other than the `#ghost-sign` one fall inside that range. Keep the `</main>` ordering assertion.
    - Keep `testOldCatalogLaunchMarkupIsGone` and the cache-busting test as they are; confirm they still pass.
    - _Requirements: 6.5, 13.4_

  - [x] 4.2 Create `tests/LandingPageContentTest.php`
    - Read `public/index.html` and isolate `#landing` with `DOMDocument` (libxml errors suppressed).
    - Assert: one `h1`; every landing section has a non-empty `id` and an `aria-labelledby` pointing to a heading inside it; heading levels never skip.
    - Assert the visible text has none of: `Explain It Back`, `CRON`, `coming soon`, `5 credits`, `eli12`, `visual_analogy`, `technical_deep_dive`, `Gemini` (case-insensitive); contains `100`, `20`, `10` and `24 hours`; every `N credits` number is in {100, 20, 10}; no email-shaped string, `password` or `api key`.
    - Assert: `a[href="#catalog"]`, `button[data-gb-launch]`, `button[data-leaderboard-open]`, the hero `a[href="#how-it-works"]` and an element with id `how-it-works`; four `.step-card` items in order Search, Generate, Collaborate, Earn; six credits-table body rows; the "Why I built it" and "Made entirely with Kiro" headings kept; no `script`, `img` or `link` in `#landing`; each `svg` has `aria-hidden="true"`.
    - Assert all Requirement 13.7 ids exist in the full page, every `?v=` matches `/^\d+\.\d+$/`, and `styles.css` contains `.landing[hidden]` and `.feature-card`, has no `scroll-behavior`, and has `repeat(3` under a `min-width: 880px` block and `repeat(2` under a `min-width: 560px` block for `.landing-cards`.
    - Mirror the style of `tests/GhostSignMarkupTest.php` and `tests/PreservationMarkupTest.php`.
    - _Requirements: 1.7, 2.1, 3.6, 5.9, 8.7, 9.2, 9.5, 10.2-10.7, 11.1, 11.5, 12.9, 13.7, 15.1-15.7_

- [x] 5. Checkpoint - Run the PHPUnit suite
  - Run `vendor/bin/phpunit` (or `php vendor/phpunit/phpunit/phpunit`) and confirm `GhostSignMarkupTest`, `PreservationMarkupTest`, `LoaderMarkupTest`, `DeploymentBundleTest` and the new `LandingPageContentTest` pass. Ensure all tests pass, ask the user if questions arise.

- [x] 6. Layout rework from review feedback
  - [x] 6.1 Fix the half-visible "Inside an explainer" section at first load
    - Make the hero fill the first viewport height (min-height based on viewport, with the "How it works" section starting below the fold) or tighten spacing so that no section heading or card is cut off at the bottom of common viewports (for example 1024x450 to 1440x900 and mobile). Cards must never be sliced by the fold at load: either the whole section fits or it starts below the fold.
    - _Requirements: 12.1, 12.2_
  - [x] 6.2 Put the Collaborate step number and heading on one line
    - In the `#collaboration` flow cards (and the same `.step-card` pattern used in "How it works"), lay out the numbered circle and the H3 side by side (flex row, aligned center), with the description below spanning the card. Reduce the empty space in cards.
    - _Requirements: 5.1, 12.2_
  - [x] 6.3 Re-lay out "Your space"
    - Use an even grid: four cards in one row on wide screens, 2 columns at medium widths, 1 column on narrow, with equal heights and consistent gaps. Add clear vertical spacing between the cards and the notes panel below (the notes panel must not touch the cards). Keep the same content and ids.
    - _Requirements: 8.1, 12.2, 12.3_
  - [x] 6.4 Bump `styles.css?v=` in `public/index.html` by 0.1 and update `tests/LandingPageContentTest.php` only if a column-rule assertion needs to change; run `php vendor/phpunit/phpunit/phpunit --exclude-group db,live`.
    - _Requirements: 14.1, 14.4_
- [x] 7. Spacing and copy rework from second review
  - [x] 7.1 Remove the large vertical gaps between landing sections
    - Undo the full-viewport min-height rules added in task 6.1 (hero and How it works) so sections follow each other with a normal, consistent rhythm (about 40-56px between sections). Accept that sections may appear at the fold; the page must feel connected.
    - _Requirements: 12.1, 12.2_
  - [x] 7.2 Make Why I built it use the full container width
    - Remove the narrow max-width on the paragraphs in .landing-why (and check .landing-kiro) so the text spans the card with comfortable padding.
    - _Requirements: 10.1, 12.2_
  - [x] 7.3 Cut the empty space after the closing CTA
    - Reduce .landing padding-bottom and the closing block's bottom margin to the minimum that still keeps the fixed Ghost Sign from covering the CTA (about 24-32px extra), and make the closing block span the container width like the other sections.
    - _Requirements: 12.1, 12.7_
  - [x] 7.4 Rework the Collaborate Accept card copy
    - Shorten the Accept card text to one or two short sentences (for example: The 20-credit cost of v2 is split 50:50, 10 from the requester's frozen credits and 10 from the creator.) and move the creator needs 10 credits to accept, or can decline instead sentence into the note paragraph below the steps. Keep the 10, 20, 50:50 facts.
    - _Requirements: 5.1, 5.5_
  - [x] 7.5 Bump styles.css?v= by 0.1 in public/index.html and run the PHPUnit suite (--exclude-group db,live, output redirected to a file)
    - _Requirements: 14.1, 14.4_

- [x] 8. Hero-only first screen and shorter Earn card
  - [x] 8.1 Make the hero fill exactly the first screen
    - The hero (#landing-hero) is the only thing visible at load: min-height equal to the visible area below the site header at every viewport height (100svh with a 100vh fallback, minus the header height and the landing top padding), content vertically centered, no media-query gate on height. Nothing from How it works may peek into the first screen. Sections after the hero keep the normal 48px rhythm with no extra min-height.
    - _Requirements: 1.1, 12.1, 12.2_
  - [x] 8.2 Trim the Earn step text in How it works
    - Reduce the Earn card to one short line, for example: Play Ghost Busters to earn credits. Details are in Credits at a glance below. Keep the heading Earn and the card order; do not add forbidden terms.
    - _Requirements: 2.1, 2.2_
  - [x] 8.3 Bump styles.css?v= by 0.1 in public/index.html and run the PHPUnit suite (--exclude-group db,live, output redirected to a file)
    - _Requirements: 14.1, 14.4_

## Notes

- Task 1 is a read-only check that gates the co-author sentence in task 3.1. The code already points to support (`co_authors` in `api/explainers.php` and `player.js`), but it must be confirmed against the published `v2` path in `collab_service.php`.
- `README.md` has no landing description, so Requirement 14.6 needs no edit. `make-bundle.php` and `deploy/bundle-manifest.json` need no edit because no file is added under `public/`.
- The manual visual checks in the design's Testing Strategy (widths, keyboard focus, reduced motion, no-JS) are for the user to run in a browser and are not tasks here.

## Task Dependency Graph

```json
{
  "waves": [
    { "id": 0, "tasks": ["1"] },
    { "id": 1, "tasks": ["2.1"] },
    { "id": 2, "tasks": ["3.1"] },
    { "id": 3, "tasks": ["3.2"] },
    { "id": 4, "tasks": ["3.3"] },
    { "id": 5, "tasks": ["4.1", "4.2"] },
    { "id": 6, "tasks": ["5"] }
  ]
}
```
