# Implementation Plan: game-icon-paint-drip

## Overview

Everything from the earlier updates is built and is not repeated here (one-color 16.5 s cycle, coats, shake, umbrella schedule, mood faces, thought bubble, larger ghost icon, shuffle-bag lines, the Palette_Turn and its first-drop wait). The current build is `styles.css?v=14.4` and `paintdrip.js?v=1.5`. The earlier three-ghost landing crowd was rejected. This plan covers only the remaining work: replacing the landing ghost with the single Tri_Ghost (one ghost, same size and place as the original, painted in three horizontal color bands) and bumping the stylesheet version. The design has no Correctness Properties section, so the plan uses example-based tests only.

## Tasks

- [x] 1. Replace the landing ghost markup with the Tri_Ghost in `public/index.html`
  - In `#ghost-busters`, inside `.landing-panel.landing-ghost`, replace the whole `<svg class="lg-trio" ...>` element (the `lg-ghost` def and the three `lg-bob` groups) with the exact markup in the design section "Tri_Ghost design": one `<svg viewBox="0 0 32 32" width="120" height="120" aria-hidden="true" focusable="false">`, one `<path id="lg-ghost-body">` and one `<clipPath id="lg-ghost-clip">` in `<defs>`, one inner `<g class="lg-bob">` with no `transform` attribute holding the three clipped band `rect` elements (red `#ff6b6b` top, purple `#b57bff` middle, blue `#5bc8f5` bottom), the black outline `<use>` (`stroke="#000" stroke-width="2"`), the two dot eyes and the smile arc
  - Leave the text `div`, both paragraphs and the `<button class="landing-cta landing-cta-ghost" data-gb-launch>Play Ghost Busters</button>` exactly as they are
  - Use no `id` other than `lg-ghost-body` and `lg-ghost-clip`, and no green fill anywhere in this svg
  - _Requirements: 13.1, 13.2, 13.3, 13.4, 13.5, 13.6, 13.11, 13.12_

- [x] 2. Replace the trio CSS with the Tri_Ghost bob in `public/css/styles.css`
  - Remove the `.landing-ghost svg.lg-trio` width rule, the `.lg-b2` and `.lg-b3` delay rules
  - Keep the `@media (prefers-reduced-motion: no-preference)` block but reduce it to `.lg-bob { animation: lg-bob 3s ease-in-out infinite; }` only, and keep the `lg-bob` keyframes (`translateY(0)` to `translateY(-2px)` and back) unchanged
  - Do not change the existing `.landing-ghost` rules, the 560 px media rule, or the tile styling (border, radius, background, shadow), since the Tri_Ghost keeps the original 120 px footprint
  - _Requirements: 13.7, 13.8, 13.9, 13.10_

- [x] 3. Bump the stylesheet cache-busting version string in `public/index.html`
  - Change `styles.css?v=14.4` to `styles.css?v=14.5`
  - Leave `paintdrip.js?v=1.5` unchanged, since no script file changes in this update
  - _Requirements: 8.1, 8.3_

- [x] 4. Checkpoint - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

- [x] 5. Update the automated asset checks
  - [x]* 5.1 Update `tests/PaintDripAssetsTest.php` for the Tri_Ghost
    - `index.html`: the `#ghost-busters` panel holds exactly one ghost svg with `aria-hidden="true"` and `viewBox="0 0 32 32" width="120" height="120"`; exactly one `id="lg-ghost-body"` and one `id="lg-ghost-clip"` in the file; three band `rect` elements with fills `#ff6b6b`, `#b57bff` and `#5bc8f5` inside a `clip-path="url(#lg-ghost-clip)"` group; no `#7ee081` or `#c4b0ff` in that panel; no `lg-trio`, `lg-b1`, `lg-b2` or `lg-b3` class anywhere in the file; the `landing-cta landing-cta-ghost` button with `data-gb-launch` and its text is unchanged
    - `styles.css`: no `.lg-trio`, `.lg-b2` or `.lg-b3` selector remains; `.lg-bob` and the `lg-bob` keyframes use only `transform`; the bob still sits inside a `prefers-reduced-motion: no-preference` block
    - `index.html` references `styles.css?v=14.5` (replace the earlier 14.4 check); `paintdrip.js?v=1.5` check is unchanged
    - _Requirements: 8.1, 8.3, 13.1, 13.2, 13.3, 13.4, 13.5, 13.6, 13.9, 13.10, 13.11_

- [x] 6. Final checkpoint - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

## Notes

- Tasks marked with `*` are optional and can be skipped for faster MVP
- Each task references specific requirements for traceability
- Everything built by the earlier updates stays as it is: the 16.5 s cycle, coats, shake, color rotation, Umbrella_Schedule, mood faces, bubbles, icon sizes, the Palette_Turn and the first-drop wait
- The design has no Correctness Properties section, so there are no property-based tests
- `tests/PaintDripAssetsTest.php` already exists, so task 5.1 updates it
- Tasks 1 and 3 both edit `public/index.html`, and task 2 edits `public/css/styles.css`, so each sits in a different wave from the other file's tasks that touch the same file
- Manual QA items 14 and 15 of the design (landing layout at 1280, 880, 600, 560 and 390 px, and the bob under both motion preferences) still apply

## Task Dependency Graph

```json
{
  "waves": [
    { "id": 0, "tasks": ["1"] },
    { "id": 1, "tasks": ["2"] },
    { "id": 2, "tasks": ["3"] },
    { "id": 3, "tasks": ["4"] },
    { "id": 4, "tasks": ["5.1"] },
    { "id": 5, "tasks": ["6"] }
  ]
}
```
