# Puzzled Pixels: manual QA checklist

Covers UI behavior that the automated tests in `tests/` do not check. Each item names the requirement it verifies (numbers refer to `.kiro/specs/puzzled-pixels/requirements.md`).

## Setup

- Run the site locally with at least 3 illustrated explainers that are not used as thumbnails, so the Puzzle_Pool holds 2 or more images.
- Open the game with the "Play Puzzled Pixels" launch button (`data-pp-launch`).
- Record the browser, version, OS and date next to each run in the sign-off table at the end.
- Mark each box with `[x]` on pass. Write the failure under the item and file it before sign-off.

## 1. Pointer drag (Req 7.1, 7.9, 7.10)

- [ ] Mouse: press a Piece, drag it across the game view, release. The Piece follows the pointer and lifts above the others while dragging. (7.1)
- [ ] Touch: drag a Piece with a finger. It follows the finger. (7.1)
- [ ] Pen (stylus or tablet): drag a Piece. It follows the pen. (7.1)
- [ ] Touch: while dragging, the page behind does not scroll or bounce, including a vertical drag started on a Piece in the Tray. (7.9)
- [ ] Mouse and touch: dragging a Piece or the Board does not start the browser's native image ghost drag. (7.10)
- [ ] Mouse and touch: dragging across the Pieces, Board and labels selects no text, and long-press on a Piece shows no image save or callout menu. (7.10)

## 2. Rotation and keyboard (Req 6.5, 6.6, 7.11)

- [ ] The rotate button on a Piece turns it 90 degrees clockwise per activation. (6.5)
- [ ] The rotate-back button turns it 90 degrees counter-clockwise per activation. (6.6)
- [ ] Select a Piece (focus or click), press `R`: it turns clockwise. Press `Shift+R`: it turns counter-clockwise. (6.5, 6.6)
- [ ] Four clockwise presses return the Piece to its starting rotation. (6.5)
- [ ] With a Piece selected, each arrow key moves it exactly 10 px in that direction. (7.11)
- [ ] With a Piece selected and upright over its own Region, `Enter` snaps it. Away from the Region, `Enter` does not snap and leaves the Piece in place. (7.11)

## 3. Snap rules and drop handling (Req 7.4, 7.6, 7.8)

- [ ] Release a Piece within tolerance of its own Region but not upright: it does not snap and a short "needs turning" hint appears. (7.4)
- [ ] Release a Piece outside the game view (for example over the page margin or off the window edge): it returns to its Tray. (7.6)
- [ ] Release a Piece away from any Region: it stays where dropped and can be moved again. (7.5)
- [ ] After a Piece snaps, dragging it does nothing. (7.8)
- [ ] After a Piece snaps, its rotate buttons, `R`, `Shift+R`, arrow keys and `Enter` do nothing. (7.8)

## 4. Board shows no picture before snapping (Req 5.6)

- [ ] At the start of a Round, the Board shows only the 12 Region outlines and no picture content. (5.6)
- [ ] Inspect the page (DevTools, Elements and Network): the Board has no `<img>`, background image or canvas fill with the picture before any Piece snaps. (5.6)
- [ ] After one Piece snaps, only that Region shows picture content. All other Regions stay empty. (5.6)

## 5. Peek_Preview (Req 8.1, 8.2, 8.7)

- [ ] The Peek_Preview with the label "Reference" is visible from Round start and does not overlap the Board. (8.1)
- [ ] It stays visible while dragging a Piece, rotating a Piece and scrolling a Tray. (8.1, 8.2)
- [ ] Click it with a mouse: it enlarges over the game view. A second click dismisses it. (8.7)
- [ ] Tap it on a touch device: it enlarges. A second tap dismisses it. (8.7)
- [ ] While enlarged, `Escape` dismisses it and the game stays open. (8.7)

## 6. Layout and responsiveness (Req 11.3, 11.4, 11.5, 11.6, 11.8)

Test at each width with the browser's responsive mode or by resizing the window.

- [ ] 1280 px: left Tray, Board and right Tray in three columns, Board in the center. (11.3)
- [ ] 720 px: still three columns. (11.3)
- [ ] 719 px: Board at full width, Trays as horizontal strips above and below the Board, 6 Pieces each. (11.4)
- [ ] 320 px: Board, both Trays and the Peek_Preview fit and the page has no horizontal scrollbar. (11.4, 11.5)
- [ ] At every width above, no page-level horizontal scroll appears. (11.5)
- [ ] On a touch device or in touch emulation, every button (rotate, rotate-back, Shuffle again, Give up, Close, Play again) measures at least 44 x 44 px in DevTools. (11.6)
- [ ] Mid-Round, snap 3 Pieces and leave some Pieces free, then resize across 720 px in both directions (1280 to 719 to 320, and back). The Board and Pieces rescale, the snapped Pieces stay in their Regions, and every free Piece stays inside the game view. (11.8)
- [ ] Rotate a phone or tablet between portrait and landscape mid-Round. The same checks pass. (11.8)

## 7. Reduced motion (Req 6.8, 9.7)

Turn the OS setting on and off (macOS: Accessibility > Display > Reduce motion. Windows: Settings > Accessibility > Visual effects > Animation effects. Or use DevTools "Emulate CSS prefers-reduced-motion").

- [ ] Off: rotating a Piece animates through a CSS transform. (6.8)
- [ ] On: rotating a Piece applies the new rotation at once with no animation. (6.8)
- [ ] Off: winning plays the win animation. (9.7)
- [ ] On: winning shows a static highlight and no animation. (9.7)

## 8. Focus, Escape and screen reader (Req 10.4, 9.6)

- [ ] Opening the game moves keyboard focus into the overlay. (10.3, 10.4)
- [ ] `Tab` and `Shift+Tab` cycle only through controls inside the overlay and never reach the page behind. (10.4)
- [ ] The page behind does not scroll while the overlay is open. (10.5)
- [ ] `Escape` closes the overlay and focus returns to the launch control that opened it. (10.4)
- [ ] With VoiceOver (macOS or iOS) or NVDA/TalkBack: reaching the Win_State announces the win through the live region without moving focus. (9.6)
- [ ] The game view has an accessible name that says the picture is a reference image. (8.6)

## 9. Win screen and round controls (Req 9.4, 9.5, 9.8, 9.9)

- [ ] After the 12th Piece snaps, the Board shows the finished picture and a win message with the elapsed time and the number of rotation steps used, with the buttons "Play again" and "Close". (9.4)
- [ ] With 2 or more images in the pool, press "Play again" 5 times. Each new Round uses a different image than the one just finished. (9.5)
- [ ] With exactly 1 image in the pool, "Play again" still starts a new Round with that image and a new tear pattern. (9.5)
- [ ] "Shuffle again": unplaced Pieces are re-shuffled and re-rotated, snapped Pieces stay put, and the tear pattern and image stay the same. (9.8)
- [ ] "Give up" asks for confirmation. Cancel keeps the Round. Confirm closes it. (9.9)
- [ ] In the Network tab, a win, "Give up" and "Close" send no result request to the server. (9.10)

## 10. Empty pool and server error (Req 3.2, 3.5)

- [ ] Empty pool (for example, temporarily rename `public/uploads/scenes/` or use a database with no non-thumbnail images): the game shows a message that no puzzle picture is ready and that illustrated explainers are needed, plus a button that closes the game. (3.2)
- [ ] Server error (for example, block `api/ghost-quest.php?action=puzzle` in DevTools or stop the database): the game shows a retry message and stays closed, with no half-drawn Board. (3.5)
- [ ] After the fault is removed, the retry action starts a Round. (3.5)
- [ ] Restore the uploads folder or database after these checks.

## 11. Mutual exclusion with Ghost Busters (Req 10.6, 10.7)

- [ ] Start a Ghost Busters Run, then press "Play Puzzled Pixels": the game does not open, and the launch control is disabled with a short explanation. (10.6)
- [ ] Open Puzzled Pixels: all Ghost Busters launch controls are disabled. (10.7)
- [ ] Close Puzzled Pixels: the Ghost Busters launch controls work again. (10.7)
- [ ] End the Ghost Busters Run: the Puzzled Pixels launch control works again. (10.6)

## 12. Guest and Member play, no wallet change (Req 2.8, 9.10)

- [ ] Logged out (Guest): the game opens and plays to a win. (2.8)
- [ ] Logged in (Member, for example `Vats`): the game opens and plays to a win. (2.8)
- [ ] As a Member, note the wallet balance and open the ledger before the Round. After a win and after a "Give up", the balance and ledger rows are unchanged, and no new activity entry or leaderboard change appears. (2.8, 9.10)

## 13. Browser matrix

Run sections 1 to 12 on each target. Sections 1, 6 and 7 matter most on the phone.

| Browser | Version / OS | Tester | Date | Result |
| --- | --- | --- | --- | --- |
| Safari, desktop | | | | |
| Chrome, desktop | | | | |
| One phone browser (iOS Safari or Android Chrome) | | | | |

Notes and failures:

-
