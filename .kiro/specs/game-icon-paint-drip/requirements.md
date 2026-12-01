# Requirements Document

## Introduction

The two floating game launchers at the bottom-right of every view (the Puzzled Pixels palette icon `#pp-sign` and the Ghost Busters ghost icon `#ghost-sign`, both in `public/index.html`) get a small, looping paint animation. Each run of the animation uses one paint color. The palette drips four drops of that color, one after another. Each drop lands on the ghost, which starts white and receives a coat that covers 25%, then 50%, then 75%, then 100% of its body, top-down. The ghost holds the full color, shakes, and fades back to white. The next run then starts at once with the next color: red, purple, green, blue, then red again.

The ghost face shows how the ghost feels about the paint. The face is happiest on the white ghost and grows less happy with each coat: a small smile at 25%, a flat unsure mouth at 50%, a mild frown with flat-ish worried eyebrows at 75%, and a sad face with strongly slanted worried eyebrows and a deeper frown at 100%. Every face uses round dot eyes, and no face has droopy eyes. The faces blend into each other while a coat is painted, and the face turns happy again during the shake.

Now and then the ghost pulls out a classic striped umbrella and blocks one of the first three drops. The blocked drop adds no paint, the ghost laughs for a moment, and the next drop paints both steps, so the ghost still ends at 100% before the shake. In a blocked cycle the face follows the paint that is really on the ghost, so a blocked drop skips a mood. The block now follows a fixed schedule instead of a random chance, so testers see a predictable, repeating pattern.

The ghost also keeps a small thought bubble next to it. Once per Cycle the bubble pops in with one line of text, holds for about 3.5 seconds, and pops back out. In a Cycle without a Block_Class the line is a happy one, shown while the ghost is white or lightly painted. In a Cycle with a Block_Class the line is a painted one, shown while the ghost is fully coated and holding the color. The ghost no longer sheds a tear at full paint; the Level 4 Mood_Face stays a plain deep frown.

The icons no longer bob up and down. They stay still, except for the short shake at the end of each run. The ghost icon is larger than the palette icon (56 px against 48 px on wide viewports, 50 px against 44 px on compact ones), and its face sits higher in the body so the mouth keeps clear space above the wavy bottom edge.

The feature is frontend-only: SVG and CSS in `public/index.html` and `public/css/styles.css`, with a small script in `public/js/`. It makes no API or Gemini call and costs no credits.

Design decisions made in these requirements:
- Every Cycle uses a single Paint_Color. The four drops of a Cycle share that color.
- Coats stack. Each coat starts at the top and is taller than the last, so the newest coat covers the earlier ones. The ghost shows one color over its top part and white below it, until the 100% coat covers it fully.
- Coats fill from the top of the ghost downward, because drops land on its head.
- A Pause of 1.5 seconds separates a finished coat from the next drop. A Blocked_Drop keeps the same spacing, so every drop starts at the same time whether or not the earlier drop was blocked.
- In a Cycle with a Blocked_Drop, the blocked step is skipped and the next drop paints both steps in one 0.8 second Coat. The Cycle stays 16.5 seconds.
- The block now follows the fixed Umbrella_Schedule below instead of a random 1-in-3 chance. The schedule is chosen by `paintdrip.js` at the start of each Cycle and applied as one class on `<html>`. The CSS timeline itself stays fixed.
- The Mood_Level follows the height of the Coat that is really on the ghost. It changes only when a Coat step happens, never when a drop is blocked.
- The Laugh_Face overrides the Mood_Face while the Laugh_Window lasts.
- The mood faces blend by opacity only. Face shapes are never morphed.
- The Level 4 Mood_Face has no Tear and no droopy eyes. It is drawn with two round dot eyes, two strongly slanted worried eyebrows and a deep frown arc. The Level 3 Mood_Face uses the same parts with flatter eyebrows and a slighter frown, so Level 3 and Level 4 read as two clear steps.
- The Ghost_Sign is larger than the Palette_Sign: 56 px on wide viewports and 50 px on Compact_Viewports. The Palette_Sign keeps 48 px and 44 px. The Ghost_Sign keeps its bottom and right offsets. The Palette_Sign moves up so that the 12 px gap between the two icons stays the same.
- Every face feature moves up by 1.5 units, and the open mouths are made 0.5 units shallower, so that the lowest mouth point of every face is at most y = 21.5 in the 32-unit viewBox.
- The Thought_Bubble has no trailing dots. It is a plain rounded speech box with a narrower `max-width`.
- Bubble_Lines come from a Shuffle_Bag per line group. Every line of a group is shown once, in random order, before any line of that group repeats. The first line of a refilled bag never equals the last line of the previous bag.
- The Ghost_Sign now shows a Thought_Bubble once per Cycle, with one Bubble_Line of text. Cycles without a Block_Class use the Happy_Lines and Cycles with a Block_Class use the Painted_Lines, which is the same alternation as the Umbrella_Schedule.
- The Happy_Window and the Painted_Window each lie fully inside one Cycle and never cross the loop point, so the text never changes while a bubble is visible.
- The Thought_Bubble is two elements, one for each line group, and each always runs its own fixed animation on the shared 16.5 second clock. The Block_Class only decides which one is visible.
- The old floating (bobbing) motion of both icons is removed. This replaces the earlier requirement that kept it.
- This update redraws the Level 3 and Level 4 Mood_Faces, enlarges the Ghost_Sign, moves the Palette_Sign and the face features, removes the bubble dots, narrows the bubbles, extends the Bubble_Lines to six happy and five painted lines, and replaces the pick-not-last choice with a Shuffle_Bag. The Cycle timing, the Coats, the Shake, the color rotation, the Umbrella_Schedule, the Umbrella artwork and the Mood_Face crossfade timing stay as they are.
- A later update adds two more changes to the same game-icon theme. First, the Ghost Busters landing section shows a Tri_Ghost (one ghost, the same size and place as before, painted in three horizontal color bands of red, purple and blue) instead of the single lavender ghost, with a gentle bob. Second, the palette art in the Palette_Sign turns 90 degrees clockwise at every Paint_Color change (the Palette_Turn), while the Paint_Drop stays outside the turning art and keeps falling straight.
- The Palette_Turn starts at the loop point, when the ghost is white and no Paint_Drop is visible. It takes 0.6 seconds. The first Paint_Drop of a Cycle waits for the turn to finish, so the drop never leaves a moving palette. The wait is taken from the fall time of the first drop only, so every landing time, Coat, Mood_Face, Umbrella, bubble window and the 16.5 second Cycle stay as they are.
- The Palette_Turn is cumulative and always clockwise. The script keeps a Turn_Counter and writes the custom property `--pd-turn`. When the animation restarts, the Palette_Art returns to the base position without a visible counter-clockwise spin.
- The Tri_Ghost and the Palette_Turn change no game logic, no API and no credit rule. The Play Ghost Busters button stays exactly as it is.

## Glossary

- **Game_Icons**: The two floating launcher buttons, Palette_Sign and Ghost_Sign, shown together at the bottom-right.
- **Palette_Sign**: The Puzzled Pixels launcher button `#pp-sign` with its palette SVG.
- **Ghost_Sign**: The Ghost Busters launcher button `#ghost-sign` with its ghost SVG.
- **Paint_Animation**: The looping animation described in this document, covering drops, coats, moods, pauses, the full-color hold, the Shake and the fade to white. The Shake is part of the Paint_Animation.
- **Paint_Drop**: A single drop that falls from the Palette_Sign toward the Ghost_Sign, in the Paint_Color of the current Cycle.
- **Umbrella**: A classic striped umbrella drawn in the ghost SVG. Its canopy is a dome of four panels in alternating warm orange (`#ff9f43`) and cream (`#fff3d6`), with visible rib lines between the panels, a small finial tip on top, a scalloped lower edge and a black outline of 1.5 units. A long shaft with a J-hook handle runs down beside the ghost and is held by the Hand_Nub. The Umbrella is tilted 18 degrees so that the canopy leans toward the incoming drop. It opens above the ghost head to stop a drop and is hidden at all other times.
- **Hand_Nub**: A small white circle with a black outline at the left side of the ghost body. It holds the shaft of the Umbrella.
- **Mood_Face**: One of five ghost faces, one per Mood_Level, drawn in the ghost SVG. Mood_Faces replace the single normal face of the earlier design.
- **Mood_Level**: A whole number from 0 to 4 that matches the Coat height on the ghost. Level 0 is the white ghost (0%) with the happiest face: big open smile and happy eyes. Level 1 is 25% with a small smile. Level 2 is 50% with a flat, unsure mouth. Level 3 is 75% with two dot eyes, flat-ish worried eyebrows and a slight frown. Level 4 is 100% with two dot eyes set slightly lower, strongly slanted worried eyebrows and a deeper frown.
- **Laugh_Face**: The ghost face during a block: happy closed arc eyes and a wide open grin, drawn in the ghost SVG. It overrides the Mood_Face during the Laugh_Window.
- **Blocked_Drop**: The one Paint_Drop of a Cycle that the Umbrella stops. It is drop 1, 2 or 3 and never drop 4. It splashes off the Umbrella and adds no Coat.
- **Block_Class**: The class `pd-block-1`, `pd-block-2` or `pd-block-3` on `<html>`, naming which drop is blocked. No Block_Class means no drop is blocked in that Cycle.
- **Laugh_Window**: The 1.5 second period after a Blocked_Drop lands in which the Laugh_Face shows and the Umbrella stays open.
- **Umbrella_Schedule**: The fixed, repeating pattern that decides the Block_Class of each Cycle, replacing the earlier random choice. Across a repeating period of six Cycles: Cycle 1 (and the first Cycle after any start or restart) has no Block_Class, Cycle 2 blocks drop 1, Cycle 3 has no Block_Class, Cycle 4 blocks drop 2, Cycle 5 has no Block_Class, Cycle 6 blocks drop 3, and Cycle 7 restarts the pattern at the "no Block_Class, block drop 1" step. A Block_Class is set on exactly every alternate Cycle, and the blocked drop rotates 1, 2, 3 across the Cycles that do set one.
- **Schedule_Position**: The script's internal count of how many Cycles have run since the last start or restart, used to read the Umbrella_Schedule. It resets to the first position on every start or restart.
- **Thought_Bubble**: The small speech bubble shown to the left of the Game_Icons and visually aligned with the Ghost_Sign. It is made of two elements at the same position: the Happy_Bubble `#pd-bubble-happy` and the Painted_Bubble `#pd-bubble-painted`. Each shows one Bubble_Line of text once per Cycle at most and is otherwise hidden.
- **Happy_Bubble**: The Thought_Bubble element that shows Happy_Lines. It is visible only in a Cycle without a Block_Class.
- **Painted_Bubble**: The Thought_Bubble element that shows Painted_Lines. It is visible only in a Cycle with a Block_Class.
- **Bubble_Line**: One line of text shown in the Thought_Bubble, drawn from the Happy_Lines or the Painted_Lines.
- **Happy_Lines**: The five Bubble_Lines shown while the ghost is white or lightly painted: "Click me to play Ghost Busters!", "I love my ghostly white color!", "Stop gazing, user. Go read!", "30 seconds. One explainer. Go!", "Search first. It's free!" and "Explain it back. Earn credits!".
- **Painted_Lines**: The five Bubble_Lines shown while the ghost is mostly painted: "I hate colors!", "Someone fix the palette, please!", "Watch an explainer while I dry.", "Bust me out of this paint!" and "Pixels did this. Not cool.".
- **Shuffle_Bag**: The script's list of the not-yet-shown lines of one line group, in random order. The script takes the next line from the bag, and refills and reshuffles the bag only when it is empty. There is one Shuffle_Bag for the Happy_Lines and one for the Painted_Lines.
- **Happy_Window**: The period from about 1% to about 22% of a Cycle without a Block_Class (about 0.165 s to 3.630 s, about 3.5 s long), in which the Happy_Bubble is shown. The ghost is white and then has the 25% Coat with a small smile, so the Mood_Level is 0 or 1. It includes a 0.2 second pop in and a 0.2 second pop out and lies fully inside the Cycle.
- **Painted_Window**: The period from about 72% to about 93% of a Cycle with a Block_Class (about 11.880 s to 15.345 s, about 3.5 s long), in which the Painted_Bubble is shown. It covers the 100% Coat and the Full_Hold and ends before the Shake starts at 93.939%. It includes a 0.2 second pop in and a 0.2 second pop out and lies fully inside the Cycle.
- **Paint_Color**: One of four colors: red `#ff6b6b`, purple `#b57bff`, green `#7ee081`, blue `#5bc8f5`. These match the paint dots on the palette. A Cycle uses exactly one Paint_Color.
- **Color_Order**: The sequence of Paint_Colors across Cycles: red, purple, green, blue, then red again.
- **Coat**: A layer of the Paint_Color of the current Cycle painted over the ghost body. The four Coats of a Cycle cover 25%, 50%, 75% and 100% of the ghost body height, in that order. In a Cycle with a Blocked_Drop, one of the first three Coats is skipped and the next Coat takes its place after a single 0.8 second step.
- **Pause**: The 1.5 second wait after a Coat finishes, or after the 0.8 second Coat step would have finished for a Blocked_Drop, and before the next Paint_Drop starts.
- **Full_Hold**: The 3.0 second period in which the ghost stays fully painted after the fourth Coat.
- **Shake**: The final 1.0 second of a Cycle, in which the Ghost_Sign wiggles by a small rotation and translation while the paint fades to white.
- **Cycle**: One full run of four Paint_Drops and four Coats in one Paint_Color, followed by the Full_Hold and the Shake. A Cycle lasts 16.5 seconds.
- **Motion_Preference**: The browser setting `prefers-reduced-motion: reduce`.
- **Game_Open_State**: Any state where the Game_Icons are hidden or inert: `html.gb-running`, `html.pp-open`, or the `hidden`, `disabled` or `aria-disabled="true"` attribute on a sign.
- **Compact_Viewport**: A viewport 600 px wide or narrower, where the Palette_Sign icon renders at 44 px and the Ghost_Sign icon renders at 50 px.
- **Wide_Viewport**: A viewport wider than 600 px, where the Palette_Sign icon renders at 48 px and the Ghost_Sign icon renders at 56 px.
- **Icon_Gap**: The vertical distance between the top edge of the Ghost_Sign and the bottom edge of the Palette_Sign. It is 12 px on every viewport.
- **Ghost_Landing_Panel**: The `.landing-panel.landing-ghost` block inside the `#ghost-busters` landing section of `public/index.html`. It holds the text, the Play Ghost Busters button and the Tri_Ghost.
- **Tri_Ghost**: The single decorative ghost that replaces the single lavender ghost in the Ghost_Landing_Panel, at the same size and place (`viewBox="0 0 32 32"`, `width="120" height="120"`, the same body path). It is one `aria-hidden` SVG. The body is painted in three equal horizontal bands clipped to the body shape: Band_Top in red `#ff6b6b` (y 3 to 11), Band_Middle in purple `#b57bff` (y 11 to 19) and Band_Bottom in blue `#5bc8f5` (y 19 to 27). Green is not used, so the ghost does not blend with the green button. A single black outline (stroke 2) is drawn over the bands, followed by a black face: two round dot eyes of 2 unit radius at cy 14, and a small happy smile arc with rounded line caps.
- **Band_Edge**: The boundary between two adjacent bands of the Tri_Ghost. It is either a straight horizontal line or a slightly wavy line suggesting a drip, whichever stays visually clean at the Tri_Ghost's 120 px size.
- **Ghost_Bob**: The gentle up and down motion of the Tri_Ghost. The whole ghost moves up by 2 units and back in 3 seconds, using only `transform` on an inner wrapper group with no `transform` attribute of its own.
- **Palette_Art**: The palette body and its four paint dots inside the Palette_Sign SVG, wrapped in one group `.pd-pal`. The Paint_Drop paths are not part of the Palette_Art.
- **Palette_Turn**: The 90 degree clockwise rotation of the Palette_Art that happens each time the Paint_Color changes. It eases over 0.6 seconds. Four turns make one full rotation, and the same number of Cycles make one full pass through the Color_Order.
- **Turn_Counter**: The script's count of Palette_Turns since the last start or restart. The script writes `--pd-turn` as 90 degrees times the Turn_Counter, so the rotation value only grows and the direction stays clockwise.
- **Turn_Window**: The first 0.6 seconds of a Cycle, from the loop point to the end of the Palette_Turn.

## Requirements

### Requirement 1: Palette drips drops of one color

**User Story:** As a visitor, I want the palette icon to drip paint, so that the floating icons feel playful and alive.

#### Acceptance Criteria

1. WHEN the Turn_Window of a Cycle ends, THE Paint_Animation SHALL start the first Paint_Drop from the Palette_Sign in the Paint_Color of that Cycle.
2. THE Paint_Animation SHALL render exactly four Paint_Drops per Cycle, all in the Paint_Color of that Cycle.
3. WHEN the second, third or fourth Paint_Drop of a Cycle starts, THE Paint_Animation SHALL move the drop downward from the Palette_Sign in 1.2 seconds, to the top of the ghost head, or to the top surface of the Umbrella canopy when the drop is a Blocked_Drop.
4. WHEN a Paint_Drop reaches the Ghost_Sign or the Umbrella, THE Paint_Animation SHALL remove the drop from view.
5. THE Paint_Animation SHALL show at most one Paint_Drop at a time.

### Requirement 2: Ghost receives stacked coats

**User Story:** As a visitor, I want the ghost to get painted by each drop, so that the two icons look connected.

#### Acceptance Criteria

1. WHEN a Cycle begins, THE Ghost_Sign SHALL display a fully white (`#ffffff`) ghost body with its black outline and the Level 0 Mood_Face.
2. WHEN the first Paint_Drop reaches the Ghost_Sign and is not a Blocked_Drop, THE Paint_Animation SHALL paint a Coat over the top 25% of the ghost body in 0.8 seconds.
3. WHEN the second Paint_Drop reaches the Ghost_Sign and is not a Blocked_Drop, THE Paint_Animation SHALL paint a Coat over the top 50% of the ghost body in 0.8 seconds.
4. WHEN the third Paint_Drop reaches the Ghost_Sign and is not a Blocked_Drop, THE Paint_Animation SHALL paint a Coat over the top 75% of the ghost body in 0.8 seconds.
5. WHEN the fourth Paint_Drop reaches the Ghost_Sign, THE Paint_Animation SHALL paint a Coat over 100% of the ghost body in 0.8 seconds.
6. THE Paint_Animation SHALL clip every Coat to the ghost body shape so that paint never appears outside the ghost outline.
7. THE Paint_Animation SHALL draw the Mood_Faces and the Laugh_Face above every Coat and above the Umbrella so that the face stays visible.

### Requirement 3: Timing, shake and color rotation

**User Story:** As a visitor, I want each run to end with a shake and a fresh color, so that the animation reads clearly and stays varied.

#### Acceptance Criteria

1. WHEN a Paint_Drop lands and a further Paint_Drop remains in the Cycle, THE Paint_Animation SHALL start the next Paint_Drop 2.3 seconds after the landing, which is the 0.8 second Coat step plus the 1.5 second Pause, whether or not the landed drop was a Blocked_Drop.
2. WHEN the 100% Coat finishes, THE Paint_Animation SHALL keep the ghost fully painted for the 3.0 second Full_Hold.
3. WHEN the Full_Hold ends, THE Paint_Animation SHALL run the Shake for 1.0 second, wiggling the Ghost_Sign by a rotation of at most 8 degrees and a translation of at most 2 px.
4. WHILE the Shake runs, THE Paint_Animation SHALL fade the paint to white (`#ffffff`) with a plain opacity fade, so that the ghost is white when the Shake ends.
5. WHEN the Shake ends, THE Paint_Animation SHALL start the next Cycle at once, with the Paint_Color that follows in the Color_Order.
6. WHEN the Paint_Color of a Cycle is blue, THE Paint_Animation SHALL use red for the next Cycle.
7. WHEN the Paint_Animation starts or restarts, THE Paint_Animation SHALL use red as the Paint_Color of the first Cycle.
8. THE Paint_Animation SHALL repeat Cycles for as long as the page stays open.
9. THE Paint_Animation SHALL complete one Cycle in 16.5 seconds, calculated as four drops at 1.2 seconds, four coat steps at 0.8 seconds, three Pauses at 1.5 seconds, one Full_Hold at 3.0 seconds, and one Shake at 1.0 second, with or without a Blocked_Drop.

### Requirement 4: Coexistence with existing icon behavior

**User Story:** As a visitor, I want the icons to keep working exactly as before, so that the animation never gets in my way.

#### Acceptance Criteria

1. THE Game_Icons SHALL keep their current `aria-label` values ("Play Puzzled Pixels" and "Play Ghost Busters") and keep the SVG elements marked `aria-hidden="true"`.
2. THE Paint_Animation SHALL render the Paint_Drop, Coat, Umbrella, Hand_Nub, Mood_Face, Thought_Bubble and Laugh_Face elements with `pointer-events: none`, so that clicks and taps on the Game_Icons keep launching their games.
3. THE Game_Icons SHALL keep the icon-only presentation with no tile background, border or box-shadow.
4. THE Game_Icons SHALL stay at a fixed position with no bobbing, and the Palette_Sign SHALL stay stacked above the Ghost_Sign. Only the Palette_Art inside the Palette_Sign may rotate, as described in Requirement 14.
5. WHILE a Game_Open_State applies to a sign, THE Paint_Animation SHALL not display on that sign, including the Umbrella and the Laugh_Face.
6. WHEN a Game_Open_State ends, THE Paint_Animation SHALL restart at the beginning of a Cycle with a white ghost, the Level 0 Mood_Face, no Umbrella, no Block_Class and the red Paint_Color.
7. WHILE the Palette_Sign is in a Game_Open_State and the Ghost_Sign is not, THE Paint_Animation SHALL show no Paint_Drop, no Umbrella and the Level 0 Mood_Face, and keep the ghost white.
8. THE Paint_Animation SHALL not change the focus outline, hover scale or keyboard behavior of the Game_Icons.
9. WHILE the Shake is not running, THE Ghost_Sign SHALL stay still.

### Requirement 5: Reduced motion

**User Story:** As a visitor who prefers less motion, I want no moving paint, so that the page stays comfortable.

#### Acceptance Criteria

1. WHERE the Motion_Preference is `reduce`, THE Paint_Animation SHALL not move any Paint_Drop, SHALL not animate any Coat, SHALL not open the Umbrella, SHALL not show the Laugh_Face, SHALL not change the Mood_Face, SHALL not show the Thought_Bubble, SHALL not turn the Palette_Art, and SHALL not run the Shake.
2. WHERE the Motion_Preference is `reduce`, THE Ghost_Sign SHALL display the static white ghost with the Level 0 Mood_Face, no Umbrella and no Thought_Bubble.
3. WHEN the Motion_Preference changes during the session, THE Paint_Animation SHALL apply the new preference without a page reload.
4. WHILE a Game_Open_State applies to the Ghost_Sign, THE Paint_Animation SHALL not run the Shake.
5. WHERE the Motion_Preference is `reduce` and a Block_Class is set on `<html>`, THE Ghost_Sign SHALL still display the Level 0 Mood_Face.

### Requirement 6: Performance and tab visibility

**User Story:** As a visitor on a modest device, I want the animation to cost almost nothing, so that the page stays fast and battery use stays low.

#### Acceptance Criteria

1. THE Paint_Animation SHALL animate only `transform`, `opacity` and SVG fill properties, and SHALL add no image, font or network request.
2. THE Paint_Animation SHALL make no API call, no Gemini call, and no credit or ledger change.
3. WHERE the Paint_Animation is driven by JavaScript, THE Paint_Animation SHALL pause when the document becomes hidden and resume from the same step when the document becomes visible.
4. WHERE the Paint_Animation is driven by JavaScript, THE script SHALL be at most 3 KB minified and live in `public/js/`.
5. IF the Paint_Animation script fails to run, THEN THE Ghost_Sign SHALL display the static white ghost with the Level 0 Mood_Face, no Umbrella and no Thought_Bubble, and remain clickable.
6. THE script SHALL write only the classes `pd-run`, `pd-paused`, `pd-block-1`, `pd-block-2` and `pd-block-3`, the custom properties `--pd-color` and `--pd-turn` on `<html>`, and the `textContent` of the two Thought_Bubble text elements.
7. THE ghost SVG SHALL draw each Mood_Face, the Laugh_Face and the Umbrella artwork once in shared `<defs>` and place them with `<use>`, so that the markup holds one copy of each drawing.

### Requirement 7: Compact viewport behavior

**User Story:** As a mobile visitor, I want the animation to fit the smaller icons, so that it looks right and does not cover content.

#### Acceptance Criteria

1. WHILE the viewport is a Compact_Viewport, THE Paint_Animation SHALL scale the Paint_Drop with the 44 px Palette_Sign and the Coats, Umbrella and Mood_Faces with the 50 px Ghost_Sign, using the same timings as on larger viewports.
2. WHILE the viewport is a Compact_Viewport, THE Paint_Animation SHALL keep all drop, coat and Umbrella artwork within the vertical span between the top of the Palette_Sign and the bottom of the Ghost_Sign.
3. WHILE the viewport is a Compact_Viewport, THE Paint_Animation SHALL keep the Game_Icons at their existing safe-area offsets, so that the animation never covers the page content more than the icons already do.
4. WHILE the viewport is a Wide_Viewport, THE Paint_Animation SHALL scale the Paint_Drop with the 48 px Palette_Sign and the Coats, Umbrella and Mood_Faces with the 56 px Ghost_Sign.
5. WHILE the Shake runs, THE Ghost_Sign SHALL stay within 2 px of its resting position horizontally and vertically.
6. THE Umbrella SHALL extend at most 3 units to the left of the ghost icon box and at most 10 units above it, where one unit is 1/32 of the icon width.

### Requirement 8: Delivery and cache busting

**User Story:** As a developer, I want the change delivered by the project conventions, so that testers see it without a hard refresh.

#### Acceptance Criteria

1. WHEN `public/css/styles.css` is changed for this feature, THE change SHALL bump its `?v=` query string in `public/index.html` by 0.1 in the same change, from 14.3 to 14.4.
2. WHEN `public/js/paintdrip.js` is changed for this feature, THE change SHALL bump its `?v=` query string in `public/index.html` by 0.1 in the same change, from 1.4 to 1.5.
3. THE Paint_Animation SHALL change only `public/index.html`, `public/css/styles.css` and `public/js/paintdrip.js`.

### Requirement 9: Ghost blocks a drop with an umbrella

**User Story:** As a visitor, I want the ghost to block a drop with a classic umbrella and laugh on a predictable rhythm, so that the animation has a playful, repeatable surprise.

#### Acceptance Criteria

1. WHEN the Paint_Animation starts or restarts, THE script SHALL reset the Schedule_Position to the first position and SHALL set no Block_Class for the first Cycle.
2. WHEN a Cycle begins, THE script SHALL advance the Schedule_Position by one and SHALL set the Block_Class, if any, that the Umbrella_Schedule assigns to that Schedule_Position.
3. THE script SHALL never choose drop 4 as the Blocked_Drop.
4. THE Umbrella_Schedule SHALL set a Block_Class on exactly every alternate Cycle, with no Block_Class on the Cycles between them.
5. THE Umbrella_Schedule SHALL rotate the blocked drop 1, 2 and 3, in that order, across the Cycles that set a Block_Class, and SHALL repeat the full six-Cycle pattern for as long as the page stays open.
6. WHEN a Cycle begins, THE script SHALL replace the Block_Class of the previous Cycle with the Block_Class chosen for the new Cycle, so that `<html>` carries at most one Block_Class.
7. WHILE no Block_Class is set, THE Paint_Animation SHALL keep the Umbrella and the Laugh_Face hidden and show the Mood_Face that matches the Coat height.
8. WHEN a Blocked_Drop is within 0.4 seconds of landing, THE Paint_Animation SHALL open the Umbrella above the ghost head, so that the Umbrella is fully open when the drop arrives.
9. WHEN a Blocked_Drop arrives, THE Paint_Animation SHALL stop the drop on the top surface of the Umbrella canopy, remove the drop from view with a splash, and paint no Coat for that drop.
10. WHEN a Blocked_Drop arrives, THE Paint_Animation SHALL show the Laugh_Face for the 1.5 second Laugh_Window and hide the Mood_Face during that time.
11. WHEN the Laugh_Window ends, THE Paint_Animation SHALL show the Mood_Face for the current Coat height again and fold the Umbrella away in 0.3 seconds, and the Umbrella SHALL be hidden at least 0.5 seconds before the next Paint_Drop starts.
12. WHEN the Paint_Drop after a Blocked_Drop lands, THE Paint_Animation SHALL paint one Coat from the height reached before the Blocked_Drop to the height that drop would normally reach, in 0.8 seconds.
13. WHEN the Cycle reaches the Full_Hold, THE Paint_Animation SHALL show the ghost at 100% of the Paint_Color, as in a Cycle without a Blocked_Drop.
14. WHEN a new Cycle begins, THE Paint_Animation SHALL show a white ghost, the Level 0 Mood_Face and no Umbrella, so that changing the Block_Class at that moment causes no visible change.
15. THE Paint_Animation SHALL draw the Umbrella and the Laugh_Face in the ghost SVG, keep the SVG `aria-hidden="true"`, and keep the Umbrella clear of the ghost eyes, eyebrows and mouth.
16. THE Paint_Animation SHALL animate only `transform` and `opacity` for the Umbrella and the Laugh_Face.
17. WHILE the document is hidden, THE Paint_Animation SHALL pause the Umbrella, the Laugh_Face and the Mood_Faces together with the drops and Coats.
18. THE Paint_Animation SHALL keep the 16.5 second Cycle length when a Blocked_Drop occurs.
19. THE Umbrella canopy SHALL show four panels in alternating `#ff9f43` and `#fff3d6`, a visible rib line between each pair of panels, a finial tip on top, a scalloped lower edge and a black outline of 1.5 units.
20. THE Umbrella SHALL show a shaft with a J-hook handle that runs down beside the ghost, held by the Hand_Nub, which is a white circle with a black outline at the left side of the ghost body.
21. THE Umbrella SHALL be tilted 18 degrees clockwise about the Hand_Nub, so that the canopy leans toward the incoming drop.
22. THE Umbrella SHALL use no color from the four Paint_Colors, so that a viewer never mistakes the Umbrella for paint.
23. WHEN the Umbrella opens, THE Paint_Animation SHALL scale the Umbrella up from the Hand_Nub, and WHEN the Umbrella folds, THE Paint_Animation SHALL scale the Umbrella down toward the Hand_Nub, using only `transform` and `opacity`.
24. THE Umbrella artwork SHALL stay readable at 50 px and 56 px, with panel colors, rib lines, the outline and the J-hook visible at both sizes.
25. THE Umbrella canopy SHALL stay above the eyes of the ghost, so that no part of the canopy lies below 7 units from the top of the ghost icon box.

### Requirement 10: Mood faces follow the paint coverage

**User Story:** As a visitor, I want the ghost face to show its mood as the paint covers it, so that the animation tells a small story.

#### Acceptance Criteria

1. THE Ghost_Sign SHALL draw five Mood_Faces, one for each Mood_Level from 0 to 4, in the ghost SVG.
2. WHILE the Mood_Level is 0, THE Ghost_Sign SHALL show the happiest Mood_Face, with happy eyes and a big open smile.
3. WHILE the Mood_Level is 1, THE Ghost_Sign SHALL show a Mood_Face with a small smile.
4. WHILE the Mood_Level is 2, THE Ghost_Sign SHALL show a Mood_Face with a flat, unsure mouth.
5. WHILE the Mood_Level is 3, THE Ghost_Sign SHALL show a Mood_Face with two round dot eyes of 2 units radius, two short worried eyebrows slanting up toward the middle by about 10 degrees, and a slight frown arc 0.8 units deep.
6. WHILE the Mood_Level is 4, THE Ghost_Sign SHALL show a Mood_Face with two round dot eyes of 2 units radius set 0.5 units lower than at Level 3, two short worried eyebrows slanting up toward the middle by about 23 degrees, and a frown arc 2.0 units deep, with no droopy-eye shape and no tear.
7. WHEN a Coat step starts, THE Paint_Animation SHALL crossfade from the Mood_Face of the previous Mood_Level to the Mood_Face of the new Mood_Level over the same 0.8 seconds as that Coat step, using only `opacity`.
8. THE Paint_Animation SHALL set the Mood_Level to the Coat height on the ghost, where 0%, 25%, 50%, 75% and 100% map to the Mood_Levels 0, 1, 2, 3 and 4.
9. WHEN a Blocked_Drop lands, THE Paint_Animation SHALL keep the Mood_Level of the Coat height on the ghost, so that the Mood_Level changes only when the next Coat step starts.
10. WHEN the Shake begins, THE Paint_Animation SHALL crossfade from the Level 4 Mood_Face to the Level 0 Mood_Face over the 1.0 second paint fade, so that the ghost is happy again when the paint is gone.
11. WHILE the Laugh_Window lasts, THE Paint_Animation SHALL hide every Mood_Face and show the Laugh_Face, so that the Laugh_Face overrides the mood.
12. THE Paint_Animation SHALL show no more than two Mood_Faces at the same time, and show two only while a crossfade runs.
14. THE Mood_Faces SHALL stay within the ghost body, between 8 and 24 units from the left edge of the icon box and between 7 and 21.5 units from its top, so that the faces stay clear of the Umbrella canopy.
15. WHERE the Motion_Preference is `reduce`, OR the script has not set `pd-run`, THE Ghost_Sign SHALL show only the Level 0 Mood_Face.
16. THE Paint_Animation SHALL keep the Mood_Face crossfades on the same 16.5 second clock as the Coats, so that the faces never drift from the paint.
17. THE Mood_Faces and the Laugh_Face SHALL each have a lowest mouth point, including the stroke width, at or above 21.5 units from the top of the icon box, so that at least 1.5 units of clear space remain above the wavy bottom edge of the ghost, which has its wave tops at 24 units.
18. THE Mood_Faces SHALL use the same round dot eye size (2 units radius) at Levels 1, 2, 3 and 4, and SHALL draw the Level 3 and Level 4 eyebrows as strokes of 1.5 units with round caps.
19. THE Level 4 Mood_Face SHALL differ from the Level 3 Mood_Face by a steeper eyebrow slant, a deeper frown and eyes set 0.5 units lower, and SHALL keep every eyebrow at least 1.5 units clear of the eyes and at least 1.5 units clear of the Umbrella canopy.

### Requirement 11: Ghost thought bubble

**User Story:** As a visitor, I want the ghost to think out loud once in a while, so that the animation feels more alive and matches the ghost's mood.

#### Acceptance Criteria

1. THE Thought_Bubble SHALL render as two elements, the Happy_Bubble and the Painted_Bubble, placed at the same position to the left of the Game_Icons and visually aligned with the Ghost_Sign, so that neither overlaps the Palette_Sign or the Ghost_Sign.
2. WHILE the Happy_Window of a Cycle without a Block_Class runs, THE Paint_Animation SHALL show the Happy_Bubble with a Bubble_Line drawn from the Happy_Lines.
3. WHILE the Painted_Window of a Cycle with a Block_Class runs, THE Paint_Animation SHALL show the Painted_Bubble with a Bubble_Line drawn from the Painted_Lines.
4. WHILE neither the Happy_Window nor the Painted_Window of a Cycle runs, THE Paint_Animation SHALL hide both the Happy_Bubble and the Painted_Bubble.
5. WHEN a Cycle begins, THE script SHALL take the next line from the Shuffle_Bag of the group that matches the Block_Class value of that Cycle (Happy_Lines when none, Painted_Lines when set), so that every line of a group is shown once, in random order, before any line of that group repeats.
6. THE script SHALL write the chosen Bubble_Line with `textContent`, never with `innerHTML`, into the text element of the matching bubble only, at the start of the Cycle, so that the text of a bubble never changes while that bubble is visible.
7. WHEN the Paint_Animation starts or restarts, THE script SHALL write the Bubble_Line for the first Cycle before that Cycle's windows begin.
8. THE Thought_Bubble SHALL animate only `transform` and `opacity` when it pops in and out, using a small scale and translation change, so that it causes no layout shift.
9. THE Happy_Bubble and the Painted_Bubble SHALL each run one fixed animation on the shared 16.5 second clock for as long as `pd-run` is set, and the Paint_Animation SHALL never change the animation name of either bubble, so that neither bubble restarts or drifts from the shared clock.
10. WHILE a Block_Class is set, THE Paint_Animation SHALL hide the Happy_Bubble, and WHILE no Block_Class is set, THE Paint_Animation SHALL hide the Painted_Bubble.
11. THE Happy_Window SHALL run from about 1% to about 22% of the Cycle, with a 0.2 second pop in and a 0.2 second pop out, and THE Painted_Window SHALL run from about 72% to about 93% of the Cycle, with a 0.2 second pop in and a 0.2 second pop out.
12. THE Happy_Window and the Painted_Window SHALL each lie fully inside one Cycle and SHALL not cross the loop point at 0% and 100%.
13. THE Thought_Bubble SHALL have `pointer-events: none` and `aria-hidden="true"` on both elements, so that it never blocks clicks on the Game_Icons and adds no duplicate label.
14. WHILE a Game_Open_State applies to the Ghost_Sign, THE Paint_Animation SHALL hide both bubbles.
15. WHERE the Motion_Preference is `reduce`, THE Paint_Animation SHALL hide both bubbles.
16. WHILE the document is hidden, THE Paint_Animation SHALL pause both bubbles together with the drops, Coats, Umbrella and Mood_Faces, so that they resume at the same step when the document becomes visible.
17. THE Thought_Bubble SHALL use a white fill, a black outline matching `--ink`, a hard offset shadow matching the project's `--shadow-sm` style, and bold text in `--font-head` or `--font-mono` at 12px to 13px, so that it matches the Neo-Brutalist style of the rest of the page.
18. EACH Thought_Bubble element SHALL have a `max-width` of 160px on a Wide_Viewport and 130px on a Compact_Viewport, and SHALL be a plain rounded box with no trailing circles and no `pd-bubble-dot` element or rule.
19. THE Thought_Bubble SHALL stay within the viewport at every supported width, respecting the same safe-area offsets as the Game_Icons.
20. THE Happy_Window SHALL fall inside the part of a Cycle without a Block_Class where the Mood_Level shown on the ghost is 0 or 1, and THE Painted_Window SHALL fall inside the part of a Cycle with a Block_Class where the ghost is at or reaching 100% and holding the color, so that the Bubble_Line never contradicts the face.
21. WHEN a Shuffle_Bag is empty, THE script SHALL refill it with all lines of its group in a new random order, and SHALL order the refilled bag so that its first line differs from the last line the script took from that group.
22. THE Happy_Lines and the Painted_Lines SHALL each be at most 32 characters long.
23. THE Thought_Bubble SHALL sit to the left of the Game_Icons with a gap of at least 12 px to the Ghost_Sign and with its bottom edge within 12 px of the bottom edge of the Ghost_Sign, so that it stays level with the ghost and never overlaps either icon on a Wide_Viewport or a Compact_Viewport.

### Requirement 12: Larger ghost icon with room for the mouth

**User Story:** As a visitor, I want a bigger ghost whose mouth does not touch the wavy bottom edge, so that the face reads clearly.

#### Acceptance Criteria

1. WHILE the viewport is a Wide_Viewport, THE Ghost_Sign icon SHALL render at 56 px by 56 px, and WHILE the viewport is a Compact_Viewport, THE Ghost_Sign icon SHALL render at 50 px by 50 px.
2. THE Palette_Sign icon SHALL keep rendering at 48 px on a Wide_Viewport and 44 px on a Compact_Viewport.
3. THE Ghost_Sign SHALL keep its existing `bottom` and `right` offsets.
4. THE Palette_Sign SHALL sit above the Ghost_Sign with an Icon_Gap of 12 px on a Wide_Viewport and on a Compact_Viewport, with the same safe-area term on both signs.
5. THE Paint_Drop SHALL end on the top of the ghost head on a Wide_Viewport and on a Compact_Viewport, and a Blocked_Drop SHALL end on the top surface of the Umbrella canopy on both.
6. THE Mood_Faces and the Laugh_Face SHALL be drawn 1.5 units higher than in the earlier design, as listed in the design document.
7. THE Umbrella canopy SHALL stay clear of every eye and eyebrow of every Mood_Face and of the Laugh_Face.

### Requirement 13: Tri-color ghost on the Ghost Busters landing section

**User Story:** As a visitor reading the landing page, I want one colorful striped ghost next to the Ghost Busters text, so that the section feels playful and matches the floating ghost icon without crowding the tile.

#### Acceptance Criteria

1. THE Ghost_Landing_Panel SHALL show the Tri_Ghost in place of the single lavender ghost, as one SVG with `aria-hidden="true"` and `focusable="false"`, at the same `viewBox="0 0 32 32"`, `width="120"` and `height="120"` as the ghost it replaces.
2. THE Tri_Ghost SHALL draw its body with the same path the single lavender ghost used: `M16 3C9.9 3 5 7.9 5 14v13l3.7-3 3.6 3 3.7-3 3.7 3 3.6-3 3.7 3V14C27 7.9 22.1 3 16 3z`.
3. THE Tri_Ghost SHALL fill Band_Top (y 3 to 11) in red `#ff6b6b`, Band_Middle (y 11 to 19) in purple `#b57bff` and Band_Bottom (y 19 to 27) in blue `#5bc8f5`, each clipped to the body path, and SHALL use no green fill.
4. THE Tri_Ghost SHALL draw a Band_Edge between each pair of adjacent bands, either a straight horizontal line or a slightly wavy line, whichever stays visually clean at 120 px.
5. THE Tri_Ghost SHALL draw a black outline of stroke width 2 over the three bands, followed by a black face of two round dot eyes of 2 unit radius at cy 14 and a small happy smile arc with rounded line caps, so that the outline and the face sit above the bands.
6. THE Tri_Ghost SHALL use no element `id` other than ids unique to this tile (for example `lg-ghost-body` and `lg-ghost-clip`), so that no id clashes with the `pd-*` ids of the floating ghost.
7. THE Ghost_Landing_Panel SHALL keep the same layout it has today at every viewport width, because the Tri_Ghost keeps the single ghost's 120 px footprint.
8. THE Tri_Ghost SHALL keep the tile styling that the single ghost has now (the `var(--line)` border, the `var(--radius)` corners, the `var(--card)` background and the `var(--shadow-sm)` shadow).
9. WHERE the Motion_Preference is `no-preference`, THE Ghost_Bob SHALL move the whole Tri_Ghost up by 2 units and back over 3 seconds, ease-in-out, using only `transform` on an inner `<g class="lg-bob">` wrapper that carries no `transform` attribute of its own.
10. WHERE the Motion_Preference is `reduce`, THE Tri_Ghost SHALL stay still.
11. THE Ghost_Landing_Panel SHALL keep the Play Ghost Busters button, its markup, its `data-gb-launch` attribute, its classes and its text unchanged.
12. THE Tri_Ghost SHALL add no image, font or network request and SHALL change no script.

### Requirement 14: Palette turns clockwise at each color change

**User Story:** As a visitor, I want the palette to turn to the next color each time the paint color changes, so that the palette feels like it is bringing the next color round.

#### Acceptance Criteria

1. THE Palette_Sign SVG SHALL wrap the palette body and its four paint dots in one group `.pd-pal` (the Palette_Art) and SHALL keep the four Paint_Drop paths outside that group.
2. WHEN the Paint_Color changes at the loop point, THE Palette_Art SHALL turn 90 degrees clockwise about the visual center of the palette, with an ease of 0.6 seconds.
3. THE script SHALL keep a Turn_Counter and SHALL write `--pd-turn` on `<html>` as 90 degrees times the Turn_Counter, so that every Palette_Turn adds 90 degrees and the Palette_Art never turns counter-clockwise.
4. WHEN four Paint_Color changes have happened, THE Palette_Art SHALL have turned a full 360 degrees and look as it did at the start.
5. THE Palette_Turn SHALL use only `transform`, and SHALL be driven by a CSS transition on `.pd-pal` that applies only while `html.pd-run` is set.
6. WHEN the Turn_Window ends, THE Palette_Art SHALL be at rest, and THE first Paint_Drop of the Cycle SHALL stay hidden until 4% of the Cycle (0.66 seconds, which leaves a margin of 0.06 seconds after the Turn_Window) and then fall straight down for the remaining 0.54 seconds, landing at the same time as before (7.273% of the Cycle).
7. THE Paint_Drop paths SHALL stay outside the turning group, so that every Paint_Drop starts from the same point of the Palette_Sign and falls in a straight line.
8. THE Paint_Animation SHALL keep every Coat time, Mood_Face time, Umbrella time, Thought_Bubble window and the 16.5 second Cycle length unchanged by the Palette_Turn.
9. WHEN the Paint_Animation stops, THE script SHALL set `--pd-turn` to the next multiple of 360 degrees at or above the current value while `html.pd-run` is not set, so that the Palette_Art returns to its base position at once and without a transition, and a restart begins with red and the base position.
10. WHILE `html.pd-run` is not set, THE Palette_Art SHALL have no transition, so that no spin is ever visible when the Paint_Animation stops or restarts.
11. WHERE the Motion_Preference is `reduce`, THE Palette_Art SHALL not turn and SHALL stay in its base position.
12. WHILE the document is hidden and `html.pd-paused` is set, THE Paint_Animation SHALL produce no Paint_Color change and therefore no Palette_Turn.
13. THE Palette_Sign SHALL keep its hover scale, its focus outline, its `aria-label` and its click behavior.
14. THE Palette_Art SHALL turn about the point (16, 15) of the 32 unit palette viewBox, and SHALL stay inside the 32 unit icon box plus the 1 unit outline.
15. THE script SHALL stay at most 3 KB minified and make no network call.
