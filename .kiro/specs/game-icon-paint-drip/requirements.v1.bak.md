# Requirements Document

## Introduction

The two floating game launchers at the bottom-right of every view (the Puzzled Pixels palette icon `#pp-sign` and the Ghost Busters ghost icon `#ghost-sign`, both in `public/index.html`) get a small, looping paint animation. Each run of the animation uses one paint color. The palette drips four drops of that color, one after another. Each drop lands on the ghost, which starts white and receives a coat that covers 25%, then 50%, then 75%, then 100% of its body, top-down. The ghost holds the full color, shakes, and fades back to white. The next run then starts at once with the next color: red, purple, green, blue, then red again.

The icons no longer bob up and down. They stay still, except for the short shake at the end of each run.

The feature is frontend-only: SVG and CSS in `public/index.html` and `public/css/styles.css`, with a small script in `public/js/`. It makes no API or Gemini call and costs no credits.

Design decisions made in these requirements:
- Every Cycle uses a single Paint_Color. The four drops of a Cycle share that color.
- Coats stack. Each coat starts at the top and is taller than the last, so the newest coat covers the earlier ones. The ghost shows one color over its top part and white below it, until the 100% coat covers it fully.
- Coats fill from the top of the ghost downward, because drops land on its head.
- A Pause of 1.5 seconds separates a finished coat from the next drop.
- The old floating (bobbing) motion of both icons is removed. This replaces the earlier requirement that kept it.

## Glossary

- **Game_Icons**: The two floating launcher buttons, Palette_Sign and Ghost_Sign, shown together at the bottom-right.
- **Palette_Sign**: The Puzzled Pixels launcher button `#pp-sign` with its palette SVG.
- **Ghost_Sign**: The Ghost Busters launcher button `#ghost-sign` with its ghost SVG.
- **Paint_Animation**: The looping animation described in this document, covering drops, coats, pauses, the full-color hold, the Shake and the fade to white. The Shake is part of the Paint_Animation.
- **Paint_Drop**: A single drop that falls from the Palette_Sign toward the Ghost_Sign, in the Paint_Color of the current Cycle.
- **Paint_Color**: One of four colors: red `#ff6b6b`, purple `#b57bff`, green `#7ee081`, blue `#5bc8f5`. These match the paint dots on the palette. A Cycle uses exactly one Paint_Color.
- **Color_Order**: The sequence of Paint_Colors across Cycles: red, purple, green, blue, then red again.
- **Coat**: A layer of the Paint_Color of the current Cycle painted over the ghost body. The four Coats of a Cycle cover 25%, 50%, 75% and 100% of the ghost body height, in that order.
- **Pause**: The 1.5 second wait after a Coat finishes and before the next Paint_Drop starts.
- **Full_Hold**: The 3.0 second period in which the ghost stays fully painted after the fourth Coat.
- **Shake**: The final 1.0 second of a Cycle, in which the Ghost_Sign wiggles by a small rotation and translation while the paint fades to white.
- **Cycle**: One full run of four Paint_Drops and four Coats in one Paint_Color, followed by the Full_Hold and the Shake. A Cycle lasts 16.5 seconds.
- **Motion_Preference**: The browser setting `prefers-reduced-motion: reduce`.
- **Game_Open_State**: Any state where the Game_Icons are hidden or inert: `html.gb-running`, `html.pp-open`, or the `hidden`, `disabled` or `aria-disabled="true"` attribute on a sign.
- **Compact_Viewport**: A viewport 600 px wide or narrower, where each icon renders at 44 px.

## Requirements

### Requirement 1: Palette drips drops of one color

**User Story:** As a visitor, I want the palette icon to drip paint, so that the floating icons feel playful and alive.

#### Acceptance Criteria

1. WHEN a Cycle begins, THE Paint_Animation SHALL start the first Paint_Drop from the Palette_Sign in the Paint_Color of that Cycle.
2. THE Paint_Animation SHALL render exactly four Paint_Drops per Cycle, all in the Paint_Color of that Cycle.
3. WHEN a Paint_Drop starts, THE Paint_Animation SHALL move the drop downward from the Palette_Sign to the top of the ghost head in 1.2 seconds.
4. WHEN a Paint_Drop reaches the Ghost_Sign, THE Paint_Animation SHALL remove the drop from view.
5. THE Paint_Animation SHALL show at most one Paint_Drop at a time.

### Requirement 2: Ghost receives stacked coats

**User Story:** As a visitor, I want the ghost to get painted by each drop, so that the two icons look connected.

#### Acceptance Criteria

1. WHEN a Cycle begins, THE Ghost_Sign SHALL display a fully white (`#ffffff`) ghost body with its black outline, eyes and mouth unchanged.
2. WHEN the first Paint_Drop reaches the Ghost_Sign, THE Paint_Animation SHALL paint a Coat over the top 25% of the ghost body in 0.8 seconds.
3. WHEN the second Paint_Drop reaches the Ghost_Sign, THE Paint_Animation SHALL paint a Coat over the top 50% of the ghost body in 0.8 seconds.
4. WHEN the third Paint_Drop reaches the Ghost_Sign, THE Paint_Animation SHALL paint a Coat over the top 75% of the ghost body in 0.8 seconds.
5. WHEN the fourth Paint_Drop reaches the Ghost_Sign, THE Paint_Animation SHALL paint a Coat over 100% of the ghost body in 0.8 seconds.
6. THE Paint_Animation SHALL clip every Coat to the ghost body shape so that paint never appears outside the ghost outline.
7. THE Paint_Animation SHALL draw the ghost eyes and mouth above every Coat so that the face stays visible.

### Requirement 3: Timing, shake and color rotation

**User Story:** As a visitor, I want each run to end with a shake and a fresh color, so that the animation reads clearly and stays varied.

#### Acceptance Criteria

1. WHEN a Coat finishes and a further Paint_Drop remains in the Cycle, THE Paint_Animation SHALL wait for the 1.5 second Pause before starting the next Paint_Drop.
2. WHEN the 100% Coat finishes, THE Paint_Animation SHALL keep the ghost fully painted for the 3.0 second Full_Hold.
3. WHEN the Full_Hold ends, THE Paint_Animation SHALL run the Shake for 1.0 second, wiggling the Ghost_Sign by a rotation of at most 8 degrees and a translation of at most 2 px.
4. WHILE the Shake runs, THE Paint_Animation SHALL fade the paint to white (`#ffffff`) with a plain opacity fade, so that the ghost is white when the Shake ends.
5. WHEN the Shake ends, THE Paint_Animation SHALL start the next Cycle at once, with the Paint_Color that follows in the Color_Order.
6. WHEN the Paint_Color of a Cycle is blue, THE Paint_Animation SHALL use red for the next Cycle.
7. WHEN the Paint_Animation starts or restarts, THE Paint_Animation SHALL use red as the Paint_Color of the first Cycle.
8. THE Paint_Animation SHALL repeat Cycles for as long as the page stays open.
9. THE Paint_Animation SHALL complete one Cycle in 16.5 seconds, calculated as four drops at 1.2 seconds, four coats at 0.8 seconds, three Pauses at 1.5 seconds, one Full_Hold at 3.0 seconds, and one Shake at 1.0 second.

### Requirement 4: Coexistence with existing icon behavior

**User Story:** As a visitor, I want the icons to keep working exactly as before, so that the animation never gets in my way.

#### Acceptance Criteria

1. THE Game_Icons SHALL keep their current `aria-label` values ("Play Puzzled Pixels" and "Play Ghost Busters") and keep the SVG elements marked `aria-hidden="true"`.
2. THE Paint_Animation SHALL render the Paint_Drop and Coat elements with `pointer-events: none`, so that clicks and taps on the Game_Icons keep launching their games.
3. THE Game_Icons SHALL keep the icon-only presentation with no tile background, border or box-shadow.
4. THE Game_Icons SHALL stay at a fixed position with no bobbing, and the Palette_Sign SHALL stay stacked above the Ghost_Sign.
5. WHILE a Game_Open_State applies to a sign, THE Paint_Animation SHALL not display on that sign.
6. WHEN a Game_Open_State ends, THE Paint_Animation SHALL restart at the beginning of a Cycle with a white ghost and the red Paint_Color.
7. WHILE the Palette_Sign is in a Game_Open_State and the Ghost_Sign is not, THE Paint_Animation SHALL show no Paint_Drop and keep the ghost white.
8. THE Paint_Animation SHALL not change the focus outline, hover scale or keyboard behavior of the Game_Icons.
9. WHILE the Shake is not running, THE Ghost_Sign SHALL stay still.

### Requirement 5: Reduced motion

**User Story:** As a visitor who prefers less motion, I want no moving paint, so that the page stays comfortable.

#### Acceptance Criteria

1. WHERE the Motion_Preference is `reduce`, THE Paint_Animation SHALL not move any Paint_Drop, SHALL not animate any Coat, and SHALL not run the Shake.
2. WHERE the Motion_Preference is `reduce`, THE Ghost_Sign SHALL display the static white ghost.
3. WHEN the Motion_Preference changes during the session, THE Paint_Animation SHALL apply the new preference without a page reload.
4. WHILE a Game_Open_State applies to the Ghost_Sign, THE Paint_Animation SHALL not run the Shake.

### Requirement 6: Performance and tab visibility

**User Story:** As a visitor on a modest device, I want the animation to cost almost nothing, so that the page stays fast and battery use stays low.

#### Acceptance Criteria

1. THE Paint_Animation SHALL animate only `transform`, `opacity` and SVG fill properties, and SHALL add no image, font or network request.
2. THE Paint_Animation SHALL make no API call, no Gemini call, and no credit or ledger change.
3. WHERE the Paint_Animation is driven by JavaScript, THE Paint_Animation SHALL pause when the document becomes hidden and resume from the same step when the document becomes visible.
4. WHERE the Paint_Animation is driven by JavaScript, THE script SHALL be at most 3 KB minified and live in `public/js/`.
5. IF the Paint_Animation script fails to run, THEN THE Ghost_Sign SHALL display the static white ghost and remain clickable.
6. THE script SHALL write only the classes `pd-run` and `pd-paused` and the custom property `--pd-color` on the `<html>` element.

### Requirement 7: Compact viewport behavior

**User Story:** As a mobile visitor, I want the animation to fit the smaller icons, so that it looks right and does not cover content.

#### Acceptance Criteria

1. WHILE the viewport is a Compact_Viewport, THE Paint_Animation SHALL scale the Paint_Drop and Coats with the 44 px icons, using the same timings as on larger viewports.
2. WHILE the viewport is a Compact_Viewport, THE Paint_Animation SHALL keep all drop and coat artwork within the vertical span between the top of the Palette_Sign and the bottom of the Ghost_Sign, and within the horizontal span of the icons.
3. WHILE the viewport is a Compact_Viewport, THE Paint_Animation SHALL keep the Game_Icons at their existing safe-area offsets, so that the animation never covers the page content more than the icons already do.
4. WHILE the viewport is wider than 600 px, THE Paint_Animation SHALL scale the Paint_Drop and Coats with the 48 px icons.
5. WHILE the Shake runs, THE Ghost_Sign SHALL stay within 2 px of its resting position horizontally and vertically.

### Requirement 8: Delivery and cache busting

**User Story:** As a developer, I want the change delivered by the project conventions, so that testers see it without a hard refresh.

#### Acceptance Criteria

1. WHEN `public/css/styles.css` is changed for this feature, THE change SHALL bump its `?v=` query string in `public/index.html` by 0.1 in the same change, from 13.8 to 13.9.
2. WHEN `public/js/paintdrip.js` is changed for this feature, THE change SHALL bump its `?v=` query string in `public/index.html` by 0.1 in the same change, from 1.0 to 1.1.
3. THE Paint_Animation SHALL change only `public/index.html`, `public/css/styles.css` and one file under `public/js/`.
