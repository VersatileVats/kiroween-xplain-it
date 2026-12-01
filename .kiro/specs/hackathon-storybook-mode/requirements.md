# Requirements Document

## Introduction

Hackathon Story Book Mode is a frontend-only presentation mode for the landing page (`public/index.html`). A Storybook_Toggle at the bottom-left of the screen turns the long scrolling Landing_Page into a physical object: a landscape, spiral-bound sketchbook sitting on a desk. The Visitor sees one wide Page at a time. A metal Spiral_Binding runs down the left edge, a thick Board border frames the book, a stack of page edges peeks out below and to the right of the current Page, and a soft drop shadow lets the book read as an object. The book never touches the screen edges.

The Cover reads "My hackathon project," above the animated xplain it! Wordmark, with a small "Made with Kiro" sticker. Each existing landing section becomes one Page, in the same order and with the same content. Pages turn like paper on a spiral notebook: the Page lifts, bends along a visible curl and rotates over the Spiral_Binding to the left. A Drag_Turn lets the Visitor peel the Page with a finger or pointer. Controls are small round arrows beside the book plus a small Control_Pill (Contents, page counter, Sound). Each turn plays a recorded page-flip sound with a synthesized fallback.

Two earlier implementations were rejected as ugly: a two-leaf spread, and then a full-stage page that rotated as a rigid card. This revision replaces the full-stage layout with the sketchbook object, replaces the rigid flip with a bending Strip-based flip, replaces the full-width Control_Bar with round arrows and a pill, hardens the audio path after the Visitor heard no sound, and makes verification in a real browser mandatory before any task counts as done.

The feature adds no backend endpoint, no database change, no Gemini call and no secret. The feature reuses the existing landing markup instead of duplicating content. Per the workspace rules, any changed stylesheet or script gets its `?v=` query string bumped by 0.1 in `public/index.html`.

Decisions assumed (editable on review):
- The mode is available only on the Landing_Page view, not on the catalog, My Space or other views.
- Each Landing_Section becomes one Page. A section too tall for a Page scrolls inside its own Page.
- Game launch buttons are hidden, but the Ghost Busters and Puzzled Pixels sections remain as descriptive Pages.
- Mode state is not persisted across reloads; the page always loads in Normal_Mode.
- Opening the mode shows the closed Cover with a short entrance animation. The Cover then turns over the Spiral_Binding like any other Page when the Visitor goes forward.
- On a portrait viewport the Sketchbook fills the available area with margins, because a landscape book cannot fit a portrait screen without rotating the device.
- Page_Sound uses bundled CC0 audio files and fetches them only after the Visitor opens the mode.
- Sound is on by default each time the page loads. The Sound_Toggle state lives in page memory only, so a reload resets sound to on.

## Glossary

- **Storybook_Mode**: The paged sketchbook presentation of the Landing_Page.
- **Normal_Mode**: The existing long scrolling Landing_Page.
- **Landing_Page**: The `#landing` view in `public/index.html`.
- **Landing_Section**: One direct child section of `#landing` (hero, how it works, inside an explainer, search first, collaboration, credits, Ghost Busters, Puzzled Pixels, your space, leaderboard, why I built it, built with Kiro, get started).
- **Storybook**: The front-end component (script and styles under `public/`) that renders and controls Storybook_Mode.
- **Storybook_Toggle**: The fixed button at the bottom-left of the viewport that turns Storybook_Mode on or off.
- **Desk**: The background surface of the Storybook_Mode view under the site header, on which the Sketchbook sits.
- **Sketchbook**: The book object drawn on the Desk, made of the Board, the Spiral_Binding, the Page_Area and the Stack_Edge.
- **Board**: The thick outer border and rounded frame around the Sketchbook, drawn as a cover board.
- **Spiral_Binding**: The column of metal coils along the left edge of the Sketchbook that loop through the Punched_Holes, drawn with CSS or inline SVG and no image file.
- **Punched_Holes**: The row of round holes along the left edge of every Page.
- **Page_Area**: The region inside the Board where the current Page is displayed.
- **Page**: One sketchbook page showing one Landing_Section. Exactly one Page is visible at rest.
- **Cover**: The first Page of the book.
- **Cover_Title**: The text "My hackathon project," shown on the Cover above the Wordmark.
- **Wordmark**: The animated "xplain it!" logo used in the loader (`#app-loader` markup styled in `public/css/styles.css`).
- **Kiro_Sticker**: The small tilted "Made with Kiro" label on the Cover.
- **Stack_Edge**: The visible stack of page edges peeking out below and to the right of the current Page.
- **Spine_Line**: The vertical line along the Spiral_Binding about which a turning Page rotates.
- **Page_Turn**: The animated transition between two Pages.
- **Snapshot**: A transient, inert, non-interactive visual copy of a Page made with `cloneNode(true)` and used only while that Page is turning.
- **Strip**: One vertical slice of a Snapshot that has its own rotation, lighting and Back_Face. A turning Page is made of 12 Strips (8 when the Page_Area is narrower than 700 px).
- **Turner**: The set of nested Strips that forms the turning Page.
- **Bend**: The relative rotation between neighbouring Strips that gives the turning Page its curl.
- **Back_Face**: The reverse side of the turning Page, drawn as plain paper with faint ruled lines and a faint grid.
- **Peel_Progress**: The fraction from 0 to 1 of a Page_Turn that has been completed.
- **Drag_Turn**: A Page_Turn driven by a finger or pointer drag, in which the Turner follows the pointer.
- **Round_Arrow**: One of the two small round Previous and Next buttons placed near the left and right of the Sketchbook.
- **Control_Pill**: The small rounded group holding the Contents button, the page counter and the Sound_Toggle.
- **Table_Of_Contents**: The dialog that lists book pages with titles, each linking to its Page.
- **Page_Sound**: The page-flip sound played for each Page_Turn.
- **Sound_Files**: The bundled recorded page-flip audio files under `public/audio/`.
- **Synth_Fallback**: The Web Audio synthesis that plays Page_Sound when the Sound_Files cannot be used.
- **Sound_Toggle**: The button in the Control_Pill that switches Page_Sound on or off and shows the state as an icon and the text "Sound on" or "Sound off".
- **Audio_Status**: The read-only diagnostic object returned by `window.Storybook.audioStatus()`.
- **Game_Launchers**: The floating `#ghost-sign` and `#pp-sign` buttons and all `[data-gb-launch]` and `[data-pp-launch]` buttons inside Landing_Sections.
- **Persistent_Chrome**: The site header with navigation, the credits and account controls, drawers, modals and the loader overlay.
- **Visitor**: Any guest or logged-in member viewing the Landing_Page.
- **Reduced_Motion**: The `prefers-reduced-motion: reduce` media setting.
- **Verification_Harness**: The local PHP server plus a headless Microsoft Edge or Chrome session driven by Playwright (installed outside the repository) that opens Storybook_Mode, captures screenshots and reads audio diagnostics.
- **Reference_Description**: The user's description of the target look: a landscape spiral-bound sketchbook on a desk, with coils down the left edge, a thick border, rounded paper, visible page-stack edges, a soft shadow, and a page that bends while turning over the spiral.

## Requirements

### Requirement 1: Storybook Toggle

**User Story:** As a Visitor, I want a storybook icon at the bottom left, so that I can switch the landing page into a sketchbook and back.

#### Acceptance Criteria

1. WHILE the Landing_Page is the active view, THE Storybook SHALL display the Storybook_Toggle fixed at the bottom-left of the viewport.
2. THE Storybook_Toggle SHALL show a storybook icon and have an accessible name stating the action it performs ("Open story book mode" or "Close story book mode").
3. THE Storybook_Toggle SHALL expose its state through `aria-pressed`.
4. WHEN the Visitor activates the Storybook_Toggle in Normal_Mode, THE Storybook SHALL enter Storybook_Mode and show the Cover.
5. WHEN the Visitor activates the Storybook_Toggle in Storybook_Mode, THE Storybook SHALL return to Normal_Mode.
6. WHEN the Visitor presses Enter or Space while the Storybook_Toggle has focus, THE Storybook SHALL perform the same action as a click.
7. WHILE the active view is not the Landing_Page, THE Storybook SHALL hide the Storybook_Toggle.
8. IF the Visitor navigates away from the Landing_Page while in Storybook_Mode, THEN THE Storybook SHALL leave Storybook_Mode and restore Normal_Mode state.
9. THE Storybook_Toggle SHALL NOT overlap the Game_Launchers, the ledger drawer controls or any other fixed control in Normal_Mode at viewport widths from 320 px upward.

### Requirement 2: Sketchbook Cover

**User Story:** As a Visitor, I want a sketchbook cover that introduces the project, so that the mode feels like picking up a real sketchbook.

#### Acceptance Criteria

1. WHEN Storybook_Mode starts, THE Storybook SHALL display the Cover as the current Page inside the Sketchbook, after an entrance animation of 300 ms or less.
2. THE Cover SHALL display the Cover_Title "My hackathon project," above the Wordmark.
3. THE Cover SHALL display the Wordmark rendered with the same visual style and animation as the loader logo.
4. THE Storybook SHALL render the Wordmark from a copy of the loader's logo markup that has unique element ids, so that the loader overlay and the Cover do not share ids.
5. WHILE the Cover is displayed, THE Storybook SHALL give the Wordmark an accessible name of "xplain it!".
6. WHILE the viewport height is 560 px or more, THE Storybook SHALL display the Kiro_Sticker reading "Made with Kiro" as a small tilted sticker on the Cover that does not overlap the Cover_Title or the Wordmark.
7. THE Cover SHALL use the same Board border, Punched_Holes and Spiral_Binding as every other Page.
8. WHEN the Visitor turns forward from the Cover, THE Storybook SHALL flip the Cover over the Spiral_Binding with the same Page_Turn rendering as every other Page.

### Requirement 3: Landing Sections as Book Pages

**User Story:** As a Visitor, I want every landing section to appear as a page of the book, so that I see the same content as the scrolling page.

#### Acceptance Criteria

1. THE Storybook SHALL create exactly one Page for each Landing_Section, in the same order as in Normal_Mode.
2. THE Storybook SHALL display each Page with the same heading, text, tables, lists and links as its Landing_Section in Normal_Mode.
3. THE Storybook SHALL source Page content from the existing `#landing` markup, so that one edit to a Landing_Section updates both modes.
4. WHEN a Page is taller than the Page_Area, THE Storybook SHALL make that Page content scrollable inside the Page without scrolling the browser window.
5. WHILE Storybook_Mode is active, THE Storybook SHALL display the current Page number and the total Page count in the Control_Pill.
6. WHEN the Visitor activates a link in a Page that points to a catalog or other non-landing view, THE Storybook SHALL leave Storybook_Mode and open that view.
7. WHEN the Visitor activates an in-page anchor link that points to another Landing_Section, THE Storybook SHALL turn to the Page that contains that Landing_Section.
8. IF a Landing_Section is missing from the DOM, THEN THE Storybook SHALL omit its Page and keep the remaining Pages in order.

### Requirement 4: Page Navigation

**User Story:** As a Visitor, I want to move forward and backward through the book in several ways, so that reading is comfortable on any device.

#### Acceptance Criteria

1. THE Storybook SHALL display the Round_Arrows as circular buttons of 44 px by 44 px or larger, the Previous arrow near the left of the Sketchbook and the Next arrow near the right.
2. WHILE a Page other than the last is displayed, THE Storybook SHALL enable the Next Round_Arrow so that activating the Next Round_Arrow turns to the following Page.
3. WHILE a Page other than the Cover is displayed, THE Storybook SHALL enable the Previous Round_Arrow so that activating the Previous Round_Arrow turns to the preceding Page.
4. WHEN the Visitor presses the Right Arrow key in Storybook_Mode and focus is not in a text field, THE Storybook SHALL turn to the next Page.
5. WHEN the Visitor presses the Left Arrow key in Storybook_Mode and focus is not in a text field, THE Storybook SHALL turn to the previous Page.
6. WHEN the Visitor flicks horizontally by at least 50 px on a touch screen without a completed Drag_Turn, THE Storybook SHALL turn to the next Page for a left flick and to the previous Page for a right flick.
7. WHILE the Cover is displayed, THE Storybook SHALL disable the Previous Round_Arrow.
8. WHILE the last Page is displayed, THE Storybook SHALL disable the Next Round_Arrow.
9. WHILE a Page_Turn started by a button, key or table-of-contents selection is in progress, THE Storybook SHALL ignore further navigation input until the Page_Turn ends.
10. WHEN the Visitor presses the Escape key in Storybook_Mode and no dialog is open, THE Storybook SHALL return to Normal_Mode.

### Requirement 5: Table of Contents

**User Story:** As a Visitor, I want to open a table of contents from any page, so that I can jump straight to the part I care about.

#### Acceptance Criteria

1. WHILE Storybook_Mode is active, THE Storybook SHALL display the Contents button in the Control_Pill on every Page, including the Cover.
2. WHEN the Visitor activates the Contents button, THE Storybook SHALL open the Table_Of_Contents as a modal dialog.
3. THE Table_Of_Contents SHALL list every Page with its number and title, and mark the current Page.
4. WHEN the Visitor selects an entry in the Table_Of_Contents, THE Storybook SHALL close the Table_Of_Contents and turn to the selected Page with one Page_Turn.
5. WHEN the Visitor selects an entry more than one Page away, THE Storybook SHALL play one Page_Turn animation and one Page_Sound, not one per skipped Page.
6. WHEN the Visitor presses the Escape key while the Table_Of_Contents is open, THE Storybook SHALL close the Table_Of_Contents and keep Storybook_Mode active.
7. WHILE the Table_Of_Contents is open, THE Storybook SHALL move keyboard focus into the dialog, keep focus inside the dialog, and return focus to the Contents button when the dialog closes.
8. THE Storybook SHALL derive Page titles from the heading of each Landing_Section and use "Cover" for the first Page.

### Requirement 6: Page Turn Sound

**User Story:** As a Visitor, I want page turns to sound like real paper and to be able to see whether sound is on, so that the mode feels tactile and never confusing.

#### Acceptance Criteria

1. THE Storybook SHALL ship between 2 and 3 Sound_Files under `public/audio/`, each a recorded page-flip clip of 1 s or less and 60 KB or less, with a royalty-free CC0 license recorded in a license note stored next to the files.
2. WHEN a Page_Turn starts and sound is on, THE Storybook SHALL play one randomly chosen Sound_File through the Web Audio API.
3. THE Storybook SHALL vary the playback rate between 0.92 and 1.08 and the volume between 0.8 and 1.0 of the base level on each Page_Turn.
4. THE Storybook SHALL normalise each decoded Sound_File to a peak amplitude of 0.8 and keep the final Page_Sound output gain at or below 0.9.
5. WHEN the Visitor opens Storybook_Mode, THE Storybook SHALL fetch and decode the Sound_Files lazily, after the user gesture that opened the mode.
6. THE Storybook SHALL create the audio context only inside a user gesture handler and start no sound before one.
7. IF a Sound_File fails to load or decode, or has not finished decoding when a Page_Turn starts, THEN THE Storybook SHALL play the Synth_Fallback for that Page_Turn without showing an error.
8. THE Synth_Fallback SHALL synthesize a paper sound of 900 ms or less from filtered noise with a quick attack, a swish sweep, short crinkle grains and a soft low thump at the end, without loading any file.
9. WHEN Storybook_Mode opens or closes, THE Storybook SHALL play one Page_Sound for that action.
10. WHILE Storybook_Mode is active, THE Storybook SHALL display the Sound_Toggle in the Control_Pill with an icon and the visible text "Sound on" or "Sound off" that names the current state.
11. WHILE sound is off, THE Storybook SHALL show the Sound_Toggle with a struck-through speaker icon, the text "Sound off" and a muted grey style, without using the amber highlight color.
12. WHEN the Visitor opens Storybook_Mode, THE Storybook SHALL start with sound on unless the Visitor turned sound off earlier in the same page session.
13. WHEN the Visitor activates the Sound_Toggle, THE Storybook SHALL switch sound on or off and keep that state in page memory until the page is reloaded, without writing it to `sessionStorage` or `localStorage`.
14. IF the browser does not support the Web Audio API, THEN THE Storybook SHALL continue Page_Turn animations without sound and without showing an error.

### Requirement 7: Sketchbook Page Turn Animation

**User Story:** As a Visitor, I want page turns that look like real paper bending and flipping over a spiral notebook, so that the book feels physical and never like a rigid card.

#### Acceptance Criteria

1. WHEN a forward Page_Turn starts, THE Storybook SHALL replace the displayed Page with a Turner built from a Snapshot of that Page and rotate the Turner about the Spine_Line with `rotateY`, revealing the next Page beneath.
2. WHEN a backward Page_Turn starts, THE Storybook SHALL build the Turner from a Snapshot of the destination Page and rotate the Turner from the turned state to flat about the same Spine_Line, landing over the current Page.
3. WHILE a Page is turning, THE Storybook SHALL give each Strip a Bend relative to the neighbouring Strip, so that the turning Page forms a visible curve that is flat at the start, peaks during the middle of the turn and is flat again at the end.
4. WHILE a Page is turning, THE Storybook SHALL light each Strip according to the Strip's absolute angle, so that a moving highlight and shade travel along the bend.
5. WHILE the absolute angle of a Strip is greater than 90 degrees, THE Storybook SHALL show the Back_Face of that Strip as plain paper with faint ruled lines and a faint grid.
6. WHILE a Page is turning, THE Storybook SHALL cast a soft shadow onto the Page underneath, whose opacity and extent follow Peel_Progress.
7. THE Storybook SHALL build each Snapshot with `cloneNode(true)`, remove every `id` (except on SVG descendants, whose references stay resolvable) and every `data-` attribute, mark the Snapshot `aria-hidden="true"` and `inert`, remove Snapshot controls from the tab order, replace `iframe`, `video`, `audio`, `canvas`, `object` and `embed` elements with empty blocks of the same size, and reproduce the scroll offset of the Page.
8. WHEN a Page_Turn starts, THE Storybook SHALL hide the real Page and show the Turner in the same frame, so that the first frame of the turn looks identical to the Page at rest.
9. WHEN a Page_Turn ends, THE Storybook SHALL remove the Turner and the Snapshot from the DOM and show the destination Page as the real, interactive Page.
10. THE Storybook SHALL write only `transform` and `opacity` on the Strips and the shadow layer during a Page_Turn, so that no layout is recalculated during the animation.
11. THE Storybook SHALL complete a button-driven Page_Turn in a duration between 800 ms and 1000 ms, using an easing that accelerates and then settles.
12. WHILE a Page_Turn is in progress, THE Storybook SHALL keep the Persistent_Chrome in place without movement or flicker.
13. WHEN a Page_Turn ends, THE Storybook SHALL move keyboard focus to the Page heading.
14. WHILE Reduced_Motion is active, THE Storybook SHALL replace the 3D turn with a crossfade of 200 ms or less, build no Strips, and omit the Bend, lighting and cast shadow motion.
15. IF Reduced_Motion changes while Storybook_Mode is active, THEN THE Storybook SHALL apply the new setting to the next Page_Turn.
16. WHILE the browser window is resized, THE Storybook SHALL scale the Sketchbook to fit the Desk without cutting off any Page content or controls.

### Requirement 8: Hidden Game Buttons

**User Story:** As a Visitor, I want the game buttons out of the way during the story, so that the book reads cleanly.

#### Acceptance Criteria

1. WHILE Storybook_Mode is active, THE Storybook SHALL hide all Game_Launchers.
2. WHEN Storybook_Mode ends, THE Storybook SHALL show all Game_Launchers again.
3. WHILE Storybook_Mode is active, THE Storybook SHALL keep the descriptive text of the Ghost Busters and Puzzled Pixels sections visible on their Pages.
4. WHILE a game overlay is already open, THE Storybook SHALL leave the Storybook_Toggle disabled until the overlay closes.
5. WHILE Storybook_Mode is active, THE Storybook SHALL keep Game_Launchers out of the keyboard tab order and the accessibility tree.

### Requirement 9: Persistent Chrome Stays Available

**User Story:** As a Visitor, I want the navbar and account controls to keep working in the book, so that I can log in or open the catalog at any time.

#### Acceptance Criteria

1. WHILE Storybook_Mode is active, THE Storybook SHALL keep the site header, navigation links, credit balance, login controls and account menu visible and operable.
2. WHILE Storybook_Mode is active, THE Storybook SHALL keep the credits drawer, auth dialogs, modals and loader overlay available and stacked above the Sketchbook.
3. WHEN the Visitor selects the Catalog link or the Leaderboard control in the navigation, THE Storybook SHALL leave Storybook_Mode before the target view opens.
4. WHEN the Visitor opens the auth dialog, THE Storybook SHALL keep the current Page and the book state unchanged after the dialog closes.
5. THE Storybook SHALL size the Desk so that the Desk never covers the site header.

### Requirement 10: Leaving Story Book Mode

**User Story:** As a Visitor, I want turning the mode off to put me back at the top of the regular landing page, so that I am not lost on the long page.

#### Acceptance Criteria

1. WHEN Storybook_Mode ends, THE Storybook SHALL restore Normal_Mode with all Landing_Sections in their original order and content.
2. WHEN Storybook_Mode ends, THE Storybook SHALL scroll the window to the top of the Landing_Page.
3. WHEN Storybook_Mode ends by the Storybook_Toggle or the Escape key, THE Storybook SHALL fade the Sketchbook out within 250 ms, unless Reduced_Motion is active, in which case THE Storybook SHALL skip the fade.
4. WHEN Storybook_Mode ends, THE Storybook SHALL close the Table_Of_Contents if the dialog is open.
5. WHEN Storybook_Mode ends, THE Storybook SHALL return keyboard focus to the Storybook_Toggle.
6. WHEN Storybook_Mode starts again after being ended, THE Storybook SHALL show the Cover.
7. IF the Visitor reloads the page while in Storybook_Mode, THEN THE Storybook SHALL load in Normal_Mode.

### Requirement 11: Accessibility

**User Story:** As a Visitor using a keyboard or screen reader, I want the book to be usable without a mouse or sight, so that the feature does not exclude anyone.

#### Acceptance Criteria

1. WHEN Storybook_Mode starts, THE Storybook SHALL move keyboard focus to the Cover heading.
2. WHILE Storybook_Mode is active, THE Storybook SHALL announce the current Page number and title to assistive technology through a polite live region on each completed Page_Turn.
3. WHILE Storybook_Mode is active, THE Storybook SHALL expose only the current Page to assistive technology and to the keyboard tab order, and mark all other Pages as `inert` or `aria-hidden`.
4. THE Storybook SHALL give every Storybook control a visible focus indicator and an accessible name that contains the control's visible text.
5. THE Storybook SHALL keep text and control colors at a contrast ratio of at least 4.5:1 for body text and 3:1 for large text and control borders.
6. THE Storybook SHALL size every touch control at 44 px by 44 px or larger on viewports of 768 px width or less.
7. THE Storybook SHALL provide the Round_Arrows and the arrow keys as complete alternatives to every Drag_Turn.
8. THE Storybook SHALL mark the Spiral_Binding, the Stack_Edge, the Turner and every Snapshot as decorative and hidden from assistive technology.

### Requirement 12: Sketchbook Layout and Controls

**User Story:** As a Visitor, I want the page to look like a real spiral-bound sketchbook sitting on a desk, so that the mode feels like a physical object and not a web panel.

#### Acceptance Criteria

1. WHILE Storybook_Mode is active, THE Storybook SHALL display exactly one Page at rest, with no second leaf and no empty filler page.
2. WHILE the viewport is landscape, THE Storybook SHALL draw the Sketchbook as one wide landscape object, centred on the Desk, with a width-to-height ratio of at least 1.4 at viewports of 1024 px width and above.
3. THE Storybook SHALL keep a margin between the Sketchbook and every edge of the Desk of at least 16 px at a viewport width of 320 px and at least 32 px at a viewport width of 1280 px.
4. THE Storybook SHALL draw the Spiral_Binding as a column of metal coils along the left edge of the Sketchbook, with a constant coil pitch, looping through the Punched_Holes of the current Page, using CSS or inline SVG and no image file.
5. THE Storybook SHALL draw the Board as a border of at least 4 px around the Sketchbook with rounded corners.
6. THE Storybook SHALL draw each Page in a paper color with rounded corners of at least 10 px radius on the right side.
7. THE Storybook SHALL draw the Stack_Edge as 1 to 4 stepped paper edges visible below and to the right of the current Page, with the layer count equal to the number of remaining Pages limited to the range 1 to 4.
8. THE Storybook SHALL draw a soft drop shadow under the Sketchbook so that the Sketchbook reads as an object on the Desk.
9. THE Storybook SHALL pad Page content by at least 20 px on every side, with the left padding clearing the Punched_Holes.
10. THE Storybook SHALL replace the full-width control bar with the two Round_Arrows and one Control_Pill, and keep the Control_Pill at a height of 56 px or less.
11. WHILE the viewport width is 320 px or more, THE Storybook SHALL keep all Storybook controls fully visible, non-overlapping and reachable, and keep clear of the Storybook_Toggle.
12. WHEN the viewport size changes in Storybook_Mode, THE Storybook SHALL keep the current Page selected.
13. THE Storybook SHALL follow the existing Neo-Brutalist visual style of the site (fonts, border weight, ink color) for the Board, the controls and the Table_Of_Contents.

### Requirement 13: Performance and Resource Use

**User Story:** As a Visitor on a low-end device, I want the book to open quickly and stay smooth, so that the feature works on any hardware.

#### Acceptance Criteria

1. THE Storybook SHALL make no network request at page load or in Normal_Mode.
2. THE Storybook SHALL make network requests in Storybook_Mode only for the Sound_Files, and only after the Visitor opens the mode.
3. WHEN the Visitor activates the Storybook_Toggle, THE Storybook SHALL show the Cover within 300 ms on the first activation, without waiting for the Sound_Files.
4. WHILE Storybook_Mode is not active, THE Storybook SHALL leave the Landing_Page layout, scroll behavior and markup unchanged from Normal_Mode.
5. WHEN Storybook_Mode ends, THE Storybook SHALL remove its event listeners that are bound to `document` or `window`, and close the audio context.
6. THE Storybook SHALL apply `will-change` only to the Strips of the Turner while the Page_Turn runs and remove `will-change` when the Page_Turn ends.
7. IF the document is hidden while a Page_Turn is in progress, THEN THE Storybook SHALL finish the Page_Turn in the final state.
8. WHEN the Visitor reopens Storybook_Mode in the same page session, THE Storybook SHALL reuse the decoded Sound_Files without a new network request.
9. WHEN a Page_Turn starts at a viewport of 1280 px by 720 px, THE Storybook SHALL complete the Snapshot and Strip build in 100 ms or less for the largest Page, recorded with `performance.measure`.
10. WHEN a Page_Turn ends, THE Storybook SHALL leave the number of DOM nodes inside `#sb-root` equal to the number before the Page_Turn started.

### Requirement 14: Project Conventions

**User Story:** As the project owner, I want the feature to follow workspace rules, so that the feature stays maintainable and safe to deploy.

#### Acceptance Criteria

1. THE Storybook SHALL be implemented as frontend files under `public/` (the script `public/js/storybook.js`, the styles `public/css/storybook.css` and the Sound_Files under `public/audio/`), with no change to `api/`, `sql/`, `public/js/views.js`, `public/js/loader.js`, `public/css/styles.css` or any secret.
2. WHEN a stylesheet or script under `public/` is changed, THE project SHALL bump its `?v=` query string in `public/index.html` by 0.1 in the same change, and bump only the files that changed.
3. THE Storybook SHALL reuse the existing Landing_Section markup and the existing Wordmark styles, without copying section text into JavaScript.
4. THE Storybook SHALL not alter the behavior of `views.js` routing for the catalog, My Space and other views, other than hiding the Storybook_Toggle outside the Landing_Page.
5. THE project SHALL include a manual QA checklist in `devlogs/` covering toggling, the sketchbook look, page-turn realism, drag turns, navigation, Table_Of_Contents, sound, Reduced_Motion, hidden Game_Launchers, return-to-top and responsive widths.
6. THE project SHALL record the source, author and CC0 license of each Sound_File in a license note under `public/audio/`.
7. THE project SHALL store the verification screenshots and a short results note under `devlogs/storybook-screens/`.

### Requirement 15: Drag-Driven Page Turn

**User Story:** As a Visitor on a touch screen or with a mouse, I want to peel the page with my finger and let go to finish or cancel, so that turning feels like handling a real sketchbook.

#### Acceptance Criteria

1. WHEN the Visitor starts a horizontal pointer drag on the displayed Page and moves at least 10 px, THE Storybook SHALL begin a Drag_Turn, forward for a leftward drag and backward for a rightward drag, using the same Turner as a button-driven Page_Turn.
2. WHILE a Drag_Turn is in progress, THE Storybook SHALL set the rotation, Bend, lighting and cast shadow of the Turner from the pointer position, so that the Page follows the pointer.
3. WHEN the Visitor releases the pointer at a Peel_Progress of 0.3 or more, or with a horizontal velocity of 0.4 px/ms or more in the drag direction, THE Storybook SHALL complete the Page_Turn from the current Peel_Progress and play one Page_Sound.
4. WHEN the Visitor releases the pointer below those thresholds, THE Storybook SHALL animate the Page back to its starting position and play no Page_Sound.
5. WHILE a Drag_Turn is in progress at the Cover for a backward drag or at the last Page for a forward drag, THE Storybook SHALL limit Peel_Progress to 0.15 and snap the Page back on release.
6. THE Storybook SHALL start a Drag_Turn only when the horizontal movement exceeds 1.5 times the vertical movement, so that vertical scrolling inside a Page keeps working.
7. IF a drag starts on a link, button, form field or horizontally scrollable element, THEN THE Storybook SHALL leave the gesture to that element and start no Drag_Turn.
8. IF a pointer cancel event occurs during a Drag_Turn, THEN THE Storybook SHALL snap the Page back and release the pointer capture.
9. WHILE Reduced_Motion is active, THE Storybook SHALL ignore drag gestures and rely on the Round_Arrows and arrow keys.

### Requirement 16: Robust Audio Path and Diagnosis

**User Story:** As a Visitor who heard no sound before, I want the audio to work on every supported browser, and as a developer I want a clear diagnosis when audio fails, so that silence never stays a mystery.

#### Acceptance Criteria

1. WHEN the Visitor activates the Storybook_Toggle or the Sound_Toggle, THE Storybook SHALL create the audio context and call `resume()` synchronously inside the click handler.
2. WHEN the Visitor activates a Round_Arrow, presses a navigation key or releases the pointer after a drag, THE Storybook SHALL call `resume()` on the audio context if the audio context is not running.
3. THE Storybook SHALL request each Sound_File through a URL resolved against `document.baseURI`.
4. WHEN a Page_Sound is due, THE Storybook SHALL check that the audio context state is `running` before scheduling the sound, and if the audio context is `suspended`, THE Storybook SHALL resume the audio context and schedule the sound after the resume settles.
5. IF the decoded Sound_Files are not ready when a Page_Sound is due, THEN THE Storybook SHALL play the Synth_Fallback.
6. IF audio fails because the Web Audio API is missing, `resume()` rejects, the audio context is still not running after `resume()` settles, or no Sound_File decodes, THEN THE Storybook SHALL log one `console.warn` message per cause, starting with "[storybook] audio:" and a short cause code, containing no secret and no personal data.
7. THE Storybook SHALL expose `window.Storybook.audioStatus()` returning the audio context state, the sound on or off state, the count of decoded Sound_Files, the load state, the kind of the last played sound ("clip", "synth" or "none") and the number of sounds played.
8. WHEN a Page_Turn starts and sound is on, THE Storybook SHALL start the Page_Sound within 50 ms of the first animation frame of the Page_Turn and scale the playback rate so that a clip lasts about as long as the turn, within the range 0.92 to 1.08.
9. WHEN the Storybook is loaded, THE Storybook SHALL remove any stale `sb-muted` key from `sessionStorage` so that a mute state saved by an earlier version cannot silence the sound.

### Requirement 17: Mandatory Verification in a Real Browser

**User Story:** As the project owner, I want every change checked in a real browser before the work counts as done, so that an ugly or silent result is caught before I see the result.

#### Acceptance Criteria

1. WHEN an implementation task is about to be marked complete, THE Verification_Harness SHALL run the site locally with `php -S localhost:8000 -t public router.php` and open Storybook_Mode in headless Microsoft Edge or Chrome driven by Playwright.
2. THE Verification_Harness SHALL be installed in a temporary folder outside the repository, and SHALL leave `package.json`, `node_modules` and browser downloads out of the repository.
3. THE Verification_Harness SHALL capture screenshots of the Cover, a content Page at rest, and a mid-turn frame, each at 1280 px by 720 px and at 390 px by 844 px, and save the screenshots under `devlogs/storybook-screens/`.
4. THE Verification_Harness SHALL report the HTTP status of every request to `audio/` and the status SHALL be 200 for each Sound_File.
5. THE Verification_Harness SHALL report that `Storybook.audioStatus().ctxState` equals "running" after the Storybook_Toggle click and after the Sound_Toggle click.
6. WHEN the screenshots are captured, THE project SHALL require a review of each screenshot against the Reference_Description, a written list of every visual problem, a fix for each problem and a new capture.
7. IF a screenshot still shows a visual problem against the Reference_Description, THEN THE project SHALL keep the related task open.
8. WHEN verification finishes, THE Verification_Harness SHALL stop the local PHP server process.
