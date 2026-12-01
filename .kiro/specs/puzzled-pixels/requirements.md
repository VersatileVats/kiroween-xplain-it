# Requirements Document

> **Superseded by puzzled-pixels-rewards.** The spec `.kiro/specs/puzzled-pixels-rewards/` replaces these statements of this document:
>
> - The "Scope decisions" note that the game gives no credits and writes no wallet, ledger, activity or leaderboard data, and the landing text in `public/index.html` that says the game "gives no credits".
> - Requirement 2.8 (the Puzzle_Endpoint makes no wallet, ledger or activity change).
> - Requirement 9.10 (the Puzzle_UI sends no result to the server).
> - Requirement 12.3 (no new database table) and Requirement 13.8 (`DEPLOY.md` needs no change).
> - The "Rewards" open question, which the new spec answers.
>
> All other statements here remain in force.

## Introduction

Puzzled Pixels is a jigsaw mini-game for xplain it!. The server picks one illustrated scene image that no explainer uses as its thumbnail, tears it into 12 pieces along a freshly generated tear map, and the browser shows an empty board that outlines the 12 tear regions in the center, with the 12 pieces shuffled and rotated on the left and right sides. The player rotates, drags and snaps each piece into its region. A reference preview of the finished picture stays visible at all times. Because thumbnails are excluded, the puzzle images stay a small surprise: players meet pictures they have not seen on the catalog cards.

The game follows the Neo-Brutalist look of the site, works with mouse, touch and pen, and is launched in the same style as Ghost Busters. It builds on `02c-illustrated-scene-video` (scene images and thumbnails), `04-leaderboard-and-ghost-busters` (game conventions, `api/ghost-quest.php`) and `game-image-drag-fix`.

Scope decisions:

- The game gives no credits and writes no wallet, ledger, activity or leaderboard data. Rewards are listed under Open Questions and are out of scope until the project owner decides.
- The game makes no Gemini call and spends no credits. It reuses images that already exist on disk.
- The game needs no new database table or column.

## Glossary

- **Puzzled_Pixels**: the jigsaw mini-game defined by this spec.
- **Puzzle_Service**: the PHP helper file `api/lib/puzzle_service.php` that selects the image, builds the Tear_Map and holds the pure helper logic.
- **Puzzle_Endpoint**: the `puzzle` action of `api/ghost-quest.php` (`GET api/ghost-quest.php?action=puzzle`).
- **Puzzle_UI**: the browser script `public/js/puzzledpixels.js` and its styles in `public/css/styles.css`.
- **Scene_Image**: a stored illustration file under `public/uploads/scenes/` whose URL matches `SCENE_IMAGE_URL_PATTERN` and appears as `image_url` of a scene in `scenes_json` of a published explainer version.
- **Thumbnail_Image**: the image that `generator_thumbnail_url()` returns for a published explainer version (the creator's chosen scene, otherwise the first scene with an image).
- **Puzzle_Pool**: the set of Scene_Images from the latest published version of every published explainer, minus every Thumbnail_Image, with duplicate URLs removed.
- **Round**: one play of Puzzled_Pixels, from the server response that supplies the image to the win state or the player's abandonment.
- **Piece**: one of the 12 fragments of the Scene_Image cut along the Tear_Map.
- **Tear_Map**: the server-generated description of the 12 regions: a 4 by 3 grid of regions whose shared edges are irregular jagged curves, defined by a Seed.
- **Seed**: a random 32-bit unsigned integer that the Puzzle_Service creates for each Round. The same Seed always produces the same Tear_Map.
- **Board**: the center area of the Puzzle_UI that shows the empty outline of the Tear_Map, where pieces are placed.
- **Region**: the empty outline on the Board where one specific Piece belongs.
- **Tray**: the left or right side column of the Puzzle_UI that holds unplaced Pieces.
- **Peek_Preview**: the always visible small reference image of the complete Scene_Image.
- **Snap**: the action that locks a Piece into its Region when the Piece is dropped close enough with the correct rotation.
- **Snap_Tolerance**: the maximum distance, 8 percent of the Board width, between a dropped Piece's center and its Region's center for a Snap.
- **Rotation_Step**: a quarter turn (90 degrees). Pieces are rotated in whole Rotation_Steps only.
- **Win_State**: the state in which all 12 Pieces are snapped.
- **Member**: a registered, logged-in user.
- **Guest**: a visitor who is not logged in.

## Requirements

### Requirement 1: Puzzle pool excludes thumbnails

**User Story:** As a player, I want puzzles to use only pictures that are not catalog thumbnails, so that the pictures stay a surprise.

#### Acceptance Criteria

1. THE Puzzle_Service SHALL build the Puzzle_Pool from the `scenes_json` of the latest published version of each published explainer.
2. THE Puzzle_Service SHALL exclude from the Puzzle_Pool every Scene_Image whose URL equals the Thumbnail_Image URL of any published explainer version.
3. THE Puzzle_Service SHALL compute the Thumbnail_Image with `generator_thumbnail_url()` and `generator_row_thumbnail_index()`, so the exclusion matches what the catalog shows.
4. THE Puzzle_Service SHALL include in the Puzzle_Pool only scenes whose `image_url` matches `SCENE_IMAGE_URL_PATTERN` and whose file exists on disk under `public/uploads/scenes/`.
5. THE Puzzle_Service SHALL remove duplicate image URLs from the Puzzle_Pool.
6. FOR ALL sets of published explainer versions, THE Puzzle_Pool SHALL share no URL with the set of Thumbnail_Image URLs (invariant).
7. THE Puzzle_Service SHALL read the pool with prepared statements through PDO.

### Requirement 2: Puzzle endpoint and image selection

**User Story:** As a player, I want the server to give me a random puzzle image, so that each Round feels new and the secret stays on the server.

#### Acceptance Criteria

1. WHEN a client sends `GET api/ghost-quest.php?action=puzzle`, THE Puzzle_Endpoint SHALL return the standard envelope `{ "ok": true, "data": ... }` with the fields `image_url`, `seed`, `grid_cols`, `grid_rows`, `width` and `height`.
2. THE Puzzle_Endpoint SHALL choose the Scene_Image uniformly at random from the Puzzle_Pool.
3. WHERE the Puzzle_Pool holds two or more images and the client passes the optional parameter `exclude` with the image URL of its previous Round, THE Puzzle_Endpoint SHALL choose a different image than `exclude`.
4. THE Puzzle_Endpoint SHALL return `grid_cols` as 4 and `grid_rows` as 3.
5. THE Puzzle_Endpoint SHALL return the pixel `width` and `height` of the stored image, read server-side from the file.
6. THE Puzzle_Endpoint SHALL return no explainer id, title, slug, creator, scene index or thumbnail flag for the chosen image.
7. THE Puzzle_Endpoint SHALL return no list of pool images and no pool size.
8. THE Puzzle_Endpoint SHALL accept requests from Guests and Members and SHALL make no wallet, ledger, activity, leaderboard or Gemini change or call.
9. IF the HTTP method is not GET for the `puzzle` action, THEN THE Puzzle_Endpoint SHALL return the 405 error envelope used by the other actions of `api/ghost-quest.php`.
10. IF the optional `exclude` parameter is present and does not match `SCENE_IMAGE_URL_PATTERN`, THEN THE Puzzle_Endpoint SHALL return a 422 error envelope.
11. THE Puzzle_Endpoint SHALL limit each client to 60 requests per 10 minutes, and WHEN the limit is exceeded, THE Puzzle_Endpoint SHALL return a 429 error envelope.

### Requirement 3: Empty pool handling

**User Story:** As a player, I want a clear message when no puzzle picture is available, so that the game never shows a broken board.

#### Acceptance Criteria

1. IF the Puzzle_Pool is empty, THEN THE Puzzle_Endpoint SHALL return the envelope `{ "ok": true, "data": { "available": false } }` with HTTP status 200.
2. WHEN the Puzzle_Endpoint reports `available: false`, THE Puzzle_UI SHALL show a message stating that no puzzle picture is ready yet and that illustrated explainers are needed, with a button that closes the game.
3. WHEN the Puzzle_Endpoint reports `available: true`, THE Puzzle_Endpoint SHALL include the Round fields defined in Requirement 2.
4. IF the chosen image file cannot be read at response time, THEN THE Puzzle_Endpoint SHALL remove that image from the candidates and choose another one, and IF no candidate remains, THEN THE Puzzle_Endpoint SHALL return `available: false`.
5. IF the Puzzle_Endpoint fails with a server error, THEN THE Puzzle_UI SHALL show a retry message and keep the game closed.

### Requirement 4: Tear map generation

**User Story:** As a player, I want a different tear pattern each Round, so that repeated puzzles with the same picture feel different.

#### Acceptance Criteria

1. WHEN the Puzzle_Service builds a Round, THE Puzzle_Service SHALL create a new Seed from a cryptographically secure random source.
2. THE Puzzle_Service SHALL generate the Tear_Map deterministically from the Seed, the grid size and the image dimensions.
3. THE Tear_Map SHALL describe exactly 12 Regions in a 4 by 3 grid, numbered 0 to 11 in row-major order.
4. THE Tear_Map SHALL describe each interior edge shared by two neighboring Regions once, so the two neighbors fit together with no gap and no overlap.
5. THE Tear_Map SHALL keep the outer border of the picture straight.
6. THE Tear_Map SHALL describe each interior edge as an irregular jagged curve whose offset from the straight grid line is at most 12 percent of the shorter cell side.
7. FOR ALL Seeds, THE Puzzle_Service SHALL produce a Tear_Map whose 12 Regions cover the whole image area exactly once (partition invariant).
8. FOR ALL Seeds, generating the Tear_Map twice from the same Seed and image dimensions SHALL produce an identical Tear_Map (determinism).
9. FOR ALL pairs of distinct Seeds in a sample of 100 random Seeds, THE Puzzle_Service SHALL produce Tear_Maps with at least one different interior edge.
10. THE Puzzle_Endpoint SHALL return the Tear_Map edge data in its response, so the browser draws the Regions and cuts the Pieces from the Seed's description without generating its own randomness for the tear.
11. THE Tear_Map data SHALL be serialized as JSON, and FOR ALL valid Tear_Maps, decoding the JSON then encoding it again SHALL produce an equivalent Tear_Map (round-trip property).

### Requirement 5: Board with empty Tear_Map outline

**User Story:** As a player, I want an empty board in the center showing where each piece goes, so that I know the shape of the target.

#### Acceptance Criteria

1. WHEN a Round starts, THE Puzzle_UI SHALL draw the Board in the center of the game view with the outline of all 12 Regions and no picture content inside.
2. THE Puzzle_UI SHALL draw the Board with the aspect ratio of the Scene_Image.
3. THE Puzzle_UI SHALL draw the Region outlines from the Tear_Map returned by the Puzzle_Endpoint.
4. THE Puzzle_UI SHALL style the Board with the Neo-Brutalist border, offset shadow and palette used by other site panels.
5. WHEN a Piece snaps into its Region, THE Puzzle_UI SHALL show that Piece's picture content inside the Region and SHALL keep the Region outline visible as a thin line.
6. THE Puzzle_UI SHALL keep the Region outlines free of any picture content, so the Board alone never reveals the image.

### Requirement 6: Pieces, shuffling and rotation

**User Story:** As a player, I want the 12 pieces shuffled and turned around on both sides, so that the puzzle is a real challenge.

#### Acceptance Criteria

1. WHEN a Round starts, THE Puzzle_UI SHALL cut the Scene_Image into 12 Pieces along the Tear_Map.
2. WHEN a Round starts, THE Puzzle_UI SHALL place the 12 Pieces in the left and right Trays, 6 Pieces in each Tray.
3. WHEN a Round starts, THE Puzzle_UI SHALL shuffle the Piece order across both Trays with a Fisher-Yates shuffle.
4. WHEN a Round starts, THE Puzzle_UI SHALL give each Piece a random starting rotation of 90, 180 or 270 degrees, so that no Piece starts upright.
5. WHEN the player activates the rotate control of a Piece (click or tap on the Piece's rotate button, or the `R` key while the Piece is selected), THE Puzzle_UI SHALL turn the Piece by one Rotation_Step clockwise.
6. WHEN the player activates the counter-rotate control of a Piece (the rotate-back button, or `Shift+R` while the Piece is selected), THE Puzzle_UI SHALL turn the Piece by one Rotation_Step counter-clockwise.
7. FOR ALL Pieces, four consecutive clockwise Rotation_Steps SHALL return the Piece to its original rotation (round-trip property).
8. THE Puzzle_UI SHALL animate rotation with a CSS transform, and WHERE the browser reports `prefers-reduced-motion`, THE Puzzle_UI SHALL apply the rotation without animation.
9. THE Puzzle_UI SHALL keep every Tray Piece fully inside its Tray, scrolling the Tray vertically when the viewport is too short.

### Requirement 7: Drag, drop and snap

**User Story:** As a player, I want to drag pieces onto the board and have them lock into place, so that building the picture is satisfying.

#### Acceptance Criteria

1. THE Puzzle_UI SHALL handle drag with pointer events, so mouse, touch and pen all work.
2. WHEN the player presses a Piece, THE Puzzle_UI SHALL lift the Piece above all others and move it with the pointer until release.
3. WHEN the player releases a Piece whose center is within Snap_Tolerance of its own Region's center and whose rotation is upright (0 degrees), THE Puzzle_UI SHALL Snap the Piece into that Region and lock it.
4. IF the player releases a Piece within Snap_Tolerance of its own Region but with a rotation other than 0 degrees, THEN THE Puzzle_UI SHALL not Snap the Piece and SHALL show a short hint that the Piece needs turning.
5. IF the player releases a Piece that does not meet the Snap conditions, THEN THE Puzzle_UI SHALL leave the Piece where it was dropped, free to move again.
6. IF the player releases a Piece outside the game view, THEN THE Puzzle_UI SHALL return the Piece to its Tray.
7. WHEN a Piece snaps, THE Puzzle_UI SHALL remove the Piece from its Tray, play a short snap animation and update the progress indicator.
8. WHILE a Piece is snapped, THE Puzzle_UI SHALL ignore drag and rotate input on that Piece.
9. WHILE the player drags with a touch pointer, THE Puzzle_UI SHALL prevent page scrolling for that gesture through `touch-action: none` on the Pieces.
10. THE Puzzle_UI SHALL disable native image dragging and text selection on the Pieces and the Board, as the earlier `game-image-drag-fix` spec requires for game images.
11. WHEN a Piece is selected with the keyboard, THE Puzzle_UI SHALL allow arrow keys to move the Piece by 10 pixels and the `Enter` key to try a Snap.
12. FOR ALL Pieces and Regions, THE Puzzle_UI SHALL Snap a Piece only into the Region with the same index as the Piece (a Piece never snaps into a foreign Region).

### Requirement 8: Always-visible reference preview

**User Story:** As a player, I want to see the finished picture at all times, so that I can use it as a guide.

#### Acceptance Criteria

1. WHILE a Round is active, THE Puzzle_UI SHALL show the Peek_Preview, a small image of the complete Scene_Image, in a fixed position that does not overlap the Board.
2. THE Puzzle_UI SHALL keep the Peek_Preview visible during dragging, rotating and scrolling of the Trays.
3. THE Puzzle_UI SHALL show the Peek_Preview with a Neo-Brutalist frame and a label "Reference".
4. WHERE the viewport is narrower than 720 pixels, THE Puzzle_UI SHALL dock the Peek_Preview at the top of the game view above the Board.
5. WHERE the viewport is 720 pixels or wider, THE Puzzle_UI SHALL place the Peek_Preview above the Board's center in the game view.
6. THE Puzzle_UI SHALL give the Peek_Preview an empty `alt` attribute and `aria-hidden="true"` when it duplicates information in a text label, and SHALL give the game view an accessible name that announces the picture is a reference image.
7. WHEN the player taps or clicks the Peek_Preview, THE Puzzle_UI SHALL enlarge the Peek_Preview over the game view until the player dismisses it with a second tap, click or the `Escape` key.

### Requirement 9: Round flow, progress and win state

**User Story:** As a player, I want clear progress and a satisfying finish, so that I know how I am doing and when I am done.

#### Acceptance Criteria

1. WHILE a Round is active, THE Puzzle_UI SHALL show a progress indicator in the form "N / 12 placed".
2. WHILE a Round is active, THE Puzzle_UI SHALL show an elapsed-time counter that starts at the first Piece interaction.
3. WHEN the progress indicator reaches 12 of 12, THE Puzzle_UI SHALL enter the Win_State.
4. WHEN the Win_State starts, THE Puzzle_UI SHALL show the finished picture on the Board, a win message with the elapsed time and the number of Rotation_Steps used, and the buttons "Play again" and "Close".
5. WHEN the player activates "Play again", THE Puzzle_UI SHALL request a new Round from the Puzzle_Endpoint with `exclude` set to the finished Round's `image_url`.
6. WHEN the Win_State starts, THE Puzzle_UI SHALL announce the win through an `aria-live` region.
7. WHERE the browser reports `prefers-reduced-motion`, THE Puzzle_UI SHALL replace win animations with a static highlight.
8. THE Puzzle_UI SHALL offer a "Shuffle again" control that re-shuffles and re-rotates the unplaced Pieces of the current Round without requesting a new Seed.
9. THE Puzzle_UI SHALL offer a "Give up" control that closes the Round after the player confirms, and SHALL keep no per-player state on the server.
10. WHEN a Round ends by a win or by "Give up", THE Puzzle_UI SHALL send no result to the server.

### Requirement 10: Launch, placement and integration

**User Story:** As a player, I want an easy way to start Puzzled Pixels from the site, so that I can find it next to the other game.

#### Acceptance Criteria

1. THE `public/index.html` page SHALL include a launch button for Puzzled_Pixels with the attribute `data-pp-launch` and the accessible label "Play Puzzled Pixels".
2. THE `public/index.html` page SHALL show a landing section "Puzzled Pixels" next to the Ghost Busters section, explaining the game in at most 3 sentences and stating that it gives no credits.
3. WHEN the player activates a `data-pp-launch` control, THE Puzzle_UI SHALL open the game as a full-view modal overlay with focus moved into it.
4. WHEN the game overlay is open, THE Puzzle_UI SHALL trap keyboard focus inside the overlay and SHALL close the overlay on `Escape` after returning focus to the launch control.
5. WHILE the game overlay is open, THE Puzzle_UI SHALL keep the page behind from scrolling.
6. WHILE a Ghost Busters Run is active, THE Puzzle_UI SHALL not open, and the launch control SHALL be disabled with a short explanation.
7. WHILE the Puzzled_Pixels overlay is open, THE Ghost Busters launch controls SHALL be disabled.
8. THE Puzzle_UI SHALL be loaded from the new script `public/js/puzzledpixels.js` with a `defer` script tag starting at `?v=1.0` in `public/index.html`.
9. WHEN `public/css/styles.css` is changed for Puzzled_Pixels, THE change SHALL bump the `?v=` value of `styles.css` by 0.1 in `public/index.html`, and WHEN `public/js/views.js` or any other existing script is changed for Puzzled_Pixels, THE change SHALL bump that file's `?v=` value by 0.1 in the same change.

### Requirement 11: Visual design and responsiveness

**User Story:** As a player, I want the game to look like the rest of the site and work on my phone, so that it feels polished.

#### Acceptance Criteria

1. THE Puzzle_UI SHALL use the existing Neo-Brutalist design tokens of `public/css/styles.css` (borders, offset shadows, colors and fonts) and SHALL define no color or font that conflicts with them.
2. THE Puzzle_UI SHALL draw Pieces with a thick outline and an offset shadow, and SHALL raise the shadow while a Piece is dragged.
3. WHERE the viewport is 720 pixels or wider, THE Puzzle_UI SHALL lay out the left Tray, the Board and the right Tray in three columns, with the Board in the center.
4. WHERE the viewport is narrower than 720 pixels, THE Puzzle_UI SHALL lay out the Board at full width and place the two Trays as horizontal strips above and below the Board, 6 Pieces each.
5. THE Puzzle_UI SHALL size the Board so that the Board, both Trays and the Peek_Preview fit in the viewport without page-level horizontal scrolling at widths from 320 pixels.
6. THE Puzzle_UI SHALL keep every interactive control at least 44 by 44 pixels on touch devices.
7. THE Puzzle_UI SHALL meet a text contrast ratio of at least 4.5 to 1 for all labels and messages.
8. WHEN the viewport size changes during a Round, THE Puzzle_UI SHALL rescale the Board and the Pieces and SHALL keep each snapped Piece in its Region and each free Piece inside the game view.

### Requirement 12: Security, privacy and performance

**User Story:** As a maintainer, I want the game to leak nothing and stay light, so that it cannot harm the site or the secrecy of thumbnails.

#### Acceptance Criteria

1. THE Puzzle_Endpoint SHALL return only URLs that match `SCENE_IMAGE_URL_PATTERN` and that are outside the Thumbnail_Image set.
2. THE Puzzle_Endpoint SHALL return no email, wallet value, session token or user id.
3. THE Puzzle_Service SHALL add no new database table or column, and SHALL change no existing SQL migration.
4. THE Puzzle_UI SHALL load the Scene_Image through the returned `image_url` only, over a single image request per Round, and SHALL create the Pieces from that one loaded image with canvas or CSS clipping.
5. THE Puzzle_UI SHALL contact only `api/ghost-quest.php`, and no database or Gemini service.
6. IF the Scene_Image fails to load in the browser, THEN THE Puzzle_UI SHALL show a retry message with a button that requests a different Round.
7. THE Puzzle_UI SHALL render all server-provided text with `textContent`, never `innerHTML`.
8. THE Puzzle_Service and the Puzzle_Endpoint SHALL contain no Gemini client call, so no paid generation can run from the game.
9. THE `api/ghost-quest.php` file SHALL keep the thin-endpoint pattern, and the selection, Tear_Map and pool logic SHALL live in `api/lib/puzzle_service.php`.

### Requirement 13: Tests and documentation

**User Story:** As a maintainer, I want the logic covered by tests, so that later changes stay safe.

#### Acceptance Criteria

1. THE project SHALL include `tests/puzzle_service_test.php` (or the naming the existing `tests/` files use) covering the Puzzle_Pool, the Tear_Map and the endpoint response shape.
2. THE tests SHALL verify that no Thumbnail_Image URL appears in the Puzzle_Pool, including the case where the creator chose a non-first thumbnail scene.
3. THE tests SHALL verify the empty-pool response `available: false`.
4. THE tests SHALL verify Tear_Map determinism, the partition invariant, the straight outer border, the 12-region count and the JSON round-trip, with at least 100 random Seeds.
5. THE tests SHALL verify that the `exclude` parameter never returns the excluded image when the Puzzle_Pool holds two or more images.
6. THE tests SHALL verify that the response contains none of the forbidden fields listed in Requirement 2.6 and 2.7.
7. THE tests SHALL verify that the `puzzle` action rejects non-GET methods and an invalid `exclude` value.
8. WHEN Puzzled_Pixels is delivered, THE `DEPLOY.md` file SHALL need no change, because the game adds no schema, cron job or configuration value.

## Open Questions

1. **Rewards:** Should a win ever give credits? The existing specs define no reward for this game, so this spec gives none. A future spec would have to define the amount, a cooldown and server-side validation of a win, which needs a Round session token like Ghost Busters uses.
2. **Reveal after win:** Should the win screen show which explainer the picture came from, with a link? This spec shows nothing to keep the secrecy. Revealing it after a win would need the endpoint to return the explainer slug at that time.
3. **Image dependency:** The pool relies on the scene images that exist under `public/uploads/scenes/`. With the 8 pre-made explainers and one thumbnail each, the pool holds only the non-thumbnail scenes. The expected pool size depends on how many scenes per explainer already have images, and the project owner should confirm this is large enough.
4. **Guest play:** This spec lets Guests play, like Ghost Busters. Confirm if Guests should be excluded.
5. **Difficulty:** This spec fixes 12 pieces and quarter-turn rotation. A later spec could add difficulty levels.
