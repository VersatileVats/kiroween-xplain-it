# Implementation Plan

- [x] 1. Fix native image dragging in the ghost game
  - Verified current versions in `public/index.html`: `css/styles.css?v=11.6` and `js/ghostbusters.js?v=2.5`
  - Follow the root cause and fix described in `design.md`
  - _Requirements: 2.1, 2.2, 2.3, 2.4, 3.1, 3.2, 3.3, 3.4, 3.5_

  - [x] 1.1 Add JS listeners in `public/js/ghostbusters.js`
    - Add a `preOn` pair at the countdown lock that cancels `dragstart` (and the matching drag-start event used by the lock) only when `p.arena` is set
    - Add a run pair via `on(r, ...)` next to `onClickCapture` that cancels `dragstart` on images inside the running game
    - Leave behaviour outside the game and clicks/hits unchanged
    - _Requirements: 2.1, 2.2, 2.4, 3.1, 3.3, 3.4_

  - [x] 1.2 Add the CSS block in `public/css/styles.css`
    - Add one block scoped to `html.gb-running` that disables image dragging and selection (`-webkit-user-drag: none`, `user-select: none`) on game images
    - Do not affect selectors outside `html.gb-running`
    - _Requirements: 2.1, 2.2, 2.3, 2.4, 3.1, 3.5_

  - [x] 1.3 Bump cache-busting in `public/index.html`
    - `css/styles.css?v=11.6` to `11.7`
    - `js/ghostbusters.js?v=2.5` to `2.6`
    - Leave all other `?v=` values unchanged
    - _Requirements: 2.1, 2.4_

  - [x] 1.4 Add static PHPUnit checks in `tests/GhostSignMarkupTest.php`
    - Assert `ghostbusters.js` contains the `preOn` drag listener checking `p.arena` and the run-pair drag listener next to `onClickCapture`
    - Assert `styles.css` contains the `html.gb-running` drag-blocking rule
    - In `testCacheBustingVersionsWereBumped`, raise floors: `css/styles.css` 11.1 to 11.7 and `js/ghostbusters.js` 2.5 to 2.6
    - _Requirements: 2.1, 2.2, 2.3, 3.1, 3.5_

- [x] 2. Checkpoint - Ensure all tests pass
  - Run `php vendor/bin/phpunit --exclude-group db,live` from the project root
  - Ensure all tests pass, ask the user if questions arise.
