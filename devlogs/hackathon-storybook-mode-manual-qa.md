# Hackathon Story Book Mode: manual QA checklist (spiral sketchbook)

Spec: `.kiro/specs/hackathon-storybook-mode/` (requirement 14.5). Numbers in brackets are requirement criteria (`[15.3]` = requirement 15, criterion 3). Automated screenshots and the results note live in [`devlogs/storybook-screens/`](storybook-screens/) [14.7, 17.3].

Setup: `php -S localhost:8000 -t public router.php`. Use Chrome or Edge with DevTools, one run in Safari or Firefox, and one on a touch device or device mode. Test as guest and as Vats. Run viewport items at 320, 375, 768, 1280 and 1920 px.

- Tester: ______  Date: ______  Browser(s): ______

## 1. Toggle
- [ ] Storybook icon button is fixed bottom-left on the landing page; hidden on catalog, My Space, leaderboard. [1.1, 1.7]
- [ ] No overlap with game signs, ledger controls or the book controls at 320, 375, 768, 1280, 1920 px. [1.9, 12.11]
- [ ] Name is "Open story book mode" / "Close story book mode"; `aria-pressed` follows state. [1.2, 1.3]
- [ ] Click, Enter and Space open the book and close it again. [1.4, 1.5, 1.6]
- [ ] Navigating away from inside the book restores Normal_Mode. [1.8]
- [ ] Toggle is disabled while a Ghost Busters or Puzzled Pixels overlay is open. [8.4]

## 2. Sketchbook look (desk, board, spiral, stack, shadow, margins)
- [ ] One page at rest; no second leaf or filler page, at all widths. [12.1]
- [ ] Landscape book centred on the desk, ratio at least 1.4 at 1024 px and up (1280, 1920). [12.2]
- [ ] Margin to every desk edge is at least 16 px at 320 px and at least 32 px at 1280 px. [12.3]
- [ ] Metal spiral coils run down the left edge at a constant pitch and loop through punched holes. [12.4]
- [ ] Board border is at least 4 px with rounded corners; page has rounded right corners of 10 px or more. [12.5, 12.6]
- [ ] 1 to 4 stepped stack edges show below and right, fewer on the last pages. [12.7]
- [ ] Soft drop shadow under the book. [12.8]
- [ ] Page content has at least 20 px padding, left side clears the holes; tall pages scroll inside the page, not the window. [12.9, 3.4]
- [ ] Desk never covers the site header, including when the header wraps. [9.5]
- [ ] Resize with the book on page 5: page stays selected, nothing clipped. [12.12, 7.16]
- [ ] Neo-Brutalist fonts, border weight and ink color on board, controls, TOC. [12.13]
- [ ] Sections in landing order, same text and links as Normal_Mode; anchors turn to the page, catalog/My Space links leave the book; a removed section is skipped. [3.1, 3.2, 3.6, 3.7, 3.8]

## 3. Flip realism (check at 375 and 1280 px)
- [ ] Forward turn lifts the page, bends along a visible curl and rotates over the spiral on the left, revealing the next page. [7.1]
- [ ] Backward turn lands the previous page over the current one about the same spine. [7.2]
- [ ] Bend is flat at start, peaks mid-turn, flat at end (not a rigid card). [7.3]
- [ ] Moving highlight and shade travel along the bend. [7.4]
- [ ] Back face shows plain paper with faint ruled lines and grid. [7.5]
- [ ] Cast shadow on the page underneath grows and fades with progress. [7.6]
- [ ] First frame looks identical to the resting page; no flash at the end. [7.8, 7.9]
- [ ] Button turn lasts 800 to 1000 ms, accelerates then settles. [7.11]
- [ ] Header, nav and credits do not move or flicker. [7.12]
- [ ] After a turn the page is interactive and focus is on its heading. [7.13]
- [ ] Performance panel: only transform and opacity change; snapshot build is 100 ms or less at 1280x720. [7.10, 13.9]
- [ ] `will-change` only on strips during the turn. [13.6]
- [ ] DOM node count in `#sb-root` is the same before and after a turn. [13.10]
- [ ] Switching tabs mid-turn ends in the final state. [13.7]
- [ ] Snapshot has no ids or `data-` attributes, is `aria-hidden` and inert. [7.7, 11.8]

## 4. Drag to peel (touch, then mouse)
- [ ] Horizontal drag of 10 px or more starts a turn: left is forward, right is back. [15.1]
- [ ] Page, bend, light and shadow follow the pointer. [15.2]
- [ ] Release at 30 percent or more, or flick of 0.4 px/ms or more, completes the turn with one sound. [15.3]
- [ ] Release below those thresholds snaps back silently. [15.4]
- [ ] Back drag on the Cover and forward drag on the last page resist at about 15 percent and snap back. [15.5]
- [ ] Vertical scroll in tall pages still works; mostly vertical drags never turn. [15.6]
- [ ] Drags starting on links, buttons, fields or the scrollable credits table act on that element. [15.7]
- [ ] Pointer cancel or window blur mid-drag snaps back and releases capture. [15.8]
- [ ] Arrows and keys replace every drag. [11.7]

## 5. Cover
- [ ] Cover appears within 300 ms of the first click, with a short entrance animation, without waiting for audio. [2.1, 13.3]
- [ ] "My hackathon project," sits above the animated "xplain it!" wordmark matching the loader. [2.2, 2.3]
- [ ] Wordmark has name "xplain it!" and no duplicate ids (`[...document.querySelectorAll('[id]')]` check). [2.4, 2.5]
- [ ] Tilted "Made with Kiro" sticker shows at 560 px height or more and overlaps neither title nor wordmark. [2.6]
- [ ] Cover has the same board, holes and spiral as other pages. [2.7]
- [ ] Forward from the Cover uses the same bending flip. [2.8]
- [ ] Focus lands on the Cover heading. [11.1]

## 6. Navigation
- [ ] Round arrows are 44 px or larger, Previous near the left of the book, Next near the right. [4.1]
- [ ] Next and Previous turn correctly; Previous disabled on the Cover, Next on the last page. [4.2, 4.3, 4.7, 4.8]
- [ ] Right and Left arrow keys turn, except in text fields or with a dialog or TOC open. [4.4, 4.5]
- [ ] Touch flick of 50 px or more turns when no drag completed. [4.6]
- [ ] Input during a running turn is ignored; no skipped pages. [4.9]
- [ ] Escape with no dialog leaves the book; with the auth dialog or TOC open it closes only that. [4.10]
- [ ] Control pill is 56 px or less high; arrows and pill are visible, non-overlapping and reachable at 320, 375, 768, 1280, 1920 px, clear of the toggle. [12.10, 12.11]
- [ ] Header nav, credits, login and account menu stay usable; drawer, dialogs and loader sit above the book. [9.1, 9.2]
- [ ] Catalog link and Leaderboard control leave the book first. [9.3]
- [ ] Auth dialog open and close keeps the page. [9.4]
- [ ] Live region announces "Page N of 14: title" after each turn; only the current page is tabbable. [11.2, 11.3]
- [ ] Visible focus outline and names on every control; touch targets 44 px at 768 px and below; contrast 4.5:1 text, 3:1 large. [11.4, 11.5, 11.6]

## 7. Table of contents dialog
- [ ] Contents button shows on every page including the Cover. [5.1]
- [ ] Opens a modal listing all pages with number and title, "Cover" first, current marked. [5.2, 5.3, 5.8]
- [ ] Focus moves in, stays in, and returns to the button on close. [5.7]
- [ ] Picking an entry several pages away gives one turn, one sound. [5.4, 5.5]
- [ ] Escape closes only the TOC. [5.6]
- [ ] Leaving the book with the TOC open closes it. [10.4]

## 8. Sound
- [ ] Recorded clips play on button, key, TOC and committed-drag turns; 2 to 3 variants audible over about 15 turns. [6.1, 6.2]
- [ ] Pitch and volume vary slightly; not clipped. [6.3, 6.4]
- [ ] Open and close each play one sound. [6.9]
- [ ] Sound starts within 50 ms of the first frame and a clip lasts about as long as the turn. [16.8]
- [ ] Pill shows "Sound on" or "Sound off" with icon; off is struck-through, grey, not amber. [6.10, 6.11]
- [ ] Sound is on after a reload, and off state persists after closing and reopening in the same page session; nothing stored in `sessionStorage` or `localStorage`; stale `sb-muted` key removed. [6.12, 6.13, 16.9]
- [ ] Snapped-back drag is silent. [15.4]
- [ ] No network request at load or in Normal_Mode; after opening, only `audio/` requests (all 200); reopening makes none. [13.1, 13.2, 13.8, 17.4]
- [ ] Audio context is created in the click and `Storybook.audioStatus().ctxState` is "running" after toggle and sound clicks. [6.6, 16.1, 17.5]
- [ ] Sound resumes after a suspended context (arrow, key, drag release). [16.2, 16.4]
- [ ] Block or rename the clips: synthesized paper sound plays (under 900 ms), no visible error. [6.7, 6.8, 16.5]
- [ ] `audioStatus()` reports state, sound, decoded count, load state, last kind, played count; failures log one `[storybook] audio:` warning per cause. [16.6, 16.7]
- [ ] Without Web Audio (`delete window.AudioContext; delete window.webkitAudioContext` before opening) turns still animate, no error. [6.14]
- [ ] `public/audio/` has 2 to 3 clips of 60 KB or less and a license note naming source, author and CC0. [6.1, 14.6]

## 9. Reduced_Motion
- [ ] With reduce emulated, turns crossfade in 200 ms or less with no strips, bend, light or shadow motion. [7.14]
- [ ] Drag does nothing; arrows and keys work. [15.9]
- [ ] Changing the setting with the book open applies on the next turn. [7.15]
- [ ] Closing skips the fade. [10.3]

## 10. Hidden game buttons
- [ ] In the book, both signs and all launch buttons are hidden, and the two game pages keep their text. [8.1, 8.3]
- [ ] Launchers are not tabbable or in the accessibility tree. [8.5]
- [ ] After leaving, all launchers are back and work. [8.2]

## 11. Return to top and exit
- [ ] Scroll down, enter, close: fade-out within 250 ms, window at top of landing. [10.2, 10.3]
- [ ] Sections restored in order and content; TOC closed; focus on the toggle. [10.1, 10.4, 10.5]
- [ ] Reopening shows the Cover; reload loads Normal_Mode. [10.6, 10.7]
- [ ] Exit during a turn or drag is clean, no Console error. [10.1]

## 12. Resources and conventions
- [ ] After leaving, `document` and `window` listener counts match the pre-open counts; audio context closed. [13.5]
- [ ] `git diff` of `api/`, `sql/`, `public/js/views.js`, `public/js/loader.js`, `public/css/styles.css` is empty. [14.1, 14.4]
- [ ] `index.html` bumps `?v=` by 0.1 only for changed storybook files. [14.2]
- [ ] No section text copied into `storybook.js`. [14.3]

## 13. Normal_Mode regression
- [ ] Never opened: landing looks and scrolls as before. [13.4]
- [ ] After open and close: identical markup, no leftover wrappers or `inert`. [13.4, 10.1]
- [ ] Catalog, search, filters, video modal, My Space tabs, login, sign-up and credits drawer work. [14.4, 9.2]
- [ ] Ghost Busters and Puzzled Pixels launch and play; loader logo still animates. [8.2, 2.3]
- [ ] No Console error throughout.

## Notes and defects found

(Record browser, viewport, steps and result for any unchecked item.)
