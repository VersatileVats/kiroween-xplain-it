# Design Document

## Overview

This spec adds two independent but co-located features on top of the existing catalog, credit ledger, activity log and collab system:

1. **Ghost Busters** — a browser-only mini-game (`public/js/ghostbusters.js`) that overlays the catalog's existing 6-card grid. A Run is tracked entirely client-side (spawning, movement, hiding, scoring) and is only ever reported to the server twice: once to open a Ghost_Session (`start`) and once to close it with a final result (`finish`). The server never simulates the game; it only validates that a submitted result is *possible* given the elapsed wall-clock time, and pays a capped, cooldown-gated credit reward.
2. **Leaderboard** — a read-only, no-login-required pair of rankings (Top Contributors, Top Ghost Busters) served by one new GET action and rendered by a new navbar button and modal (`public/js/leaderboard.js`).

Both features follow the thin-endpoint / fat-service pattern already used by `collabs.php` + `collab_service.php`: `api/ghost-quest.php` stays thin and delegates to two new library files, `api/lib/ghost_service.php` (Ghost_Session lifecycle, validation, payout) and `api/lib/leaderboard_service.php` (ranking queries). This mirrors how `reaction_service.php` and `collab_service.php` are structured and keeps SQL and business rules out of the endpoint and out of the frontend.

No Gemini call is made anywhere in this spec (Requirement 14.7). No CRON script is added; the daily top-contributor payout described in `product.md` §6 is explicitly removed by this spec (see Discrepancies in requirements.md).

## Architecture

```mermaid
flowchart TB
    subgraph Browser
        Catalog["Catalog page<br/>(#catalog, .card-grid)"]
        GB["ghostbusters.js<br/>Game_Engine"]
        LB["leaderboard.js<br/>Leaderboard_View"]
        Sign["Ghost_Sign<br/>(fixed, bottom-right, every view)"] -- "click" --> GB
        GB -- "navigate + scroll" --> Catalog
        Catalog -- "navbar button" --> LB
    end

    subgraph Server["PHP (api/)"]
        EP["ghost-quest.php<br/>(thin: start / finish / leaderboard)"]
        GS["lib/ghost_service.php"]
        LS["lib/leaderboard_service.php"]
        CS["lib/credit_service.php<br/>(credit_apply)"]
        AS["lib/activity_service.php<br/>(activity_record)"]
        EP --> GS
        EP --> LS
        GS --> CS
        GS --> AS
    end

    subgraph DB["MySQL"]
        T1[("xit_ghost_sessions")]
        T2[("xit_wallets")]
        T3[("xit_credit_ledger")]
        T4[("xit_activity_log")]
        T5[("xit_explainers")]
        T6[("xit_collab_requests")]
    end

    GB -- "POST start / finish" --> EP
    LB -- "GET leaderboard" --> EP
    GS --> T1
    CS --> T2
    CS --> T3
    AS --> T4
    LS --> T1
    LS --> T5
    LS --> T6
```

### Launch sequence (follow-up)

The Ghost_Sign replaces the catalog-header button. The Countdown runs before `start`, so the server `started_at` marks the true beginning of the Wave schedule and the elapsed-time validation in Requirement 4 stays accurate. No server rule changes.

```mermaid
sequenceDiagram
    participant P as Player
    participant S as Ghost_Sign
    participant G as Game_Engine
    participant V as Views
    participant A as ghost-quest.php
    P->>S: click (any view)
    S->>G: launch()
    G->>G: guards: modal open, Run or Countdown active
    G->>P: Info_Box (Modal) on the CURRENT view: rules, Start / Cancel
    Note over G,P: Cancel, Escape or close: stay on the page, no navigation,<br/>no scroll, no locks, no request, no session.<br/>(Skip_Flag removed by revision 9: the Info_Box always opens.)
    P->>G: Start
    G->>V: show catalog view (only if another view is shown)
    G->>G: wait for First_Page_Grid cards, scroll 6-card first page into view
    G->>G: lock cards, pagination, filters
    loop 3, 2, 1 (1 s each, aria-live)
        G->>G: update Countdown_Overlay
    end
    Note over G: Escape or view change here aborts, no request sent
    G->>A: POST start (Member only)
    A-->>G: session_token or error (local fallback)
    G->>G: show Live_Score_Tracker, spawn Wave 1 at Game_Time 0
```

**Revision 4 (Requirement 21.1 to 21.3, 21.11, 21.12) AMENDS the order above:** the diagram now shows the Info_Box first, on the current view, and navigation plus scroll after Start. An earlier version of this diagram navigated and scrolled before the Info_Box. A Ghost_Sign click never navigates. SUPERSEDED by revision 9: the Skip_Flag no longer exists, so the click never skips the Info_Box. Play Again from the End_Screen is already on the catalog, so the navigation step is a no-op there and the Info_Box always shows.

**Revision (Requirements 17 and 18), AMENDED by revision 4:** the Info_Box sits before the navigation, scroll and Countdown (it formerly sat between the scroll and the Countdown). Everything before `start` is client-side, so cancelling at the Info_Box sends no request. Card eating is a pure client-side layer on top of the existing Run loop and touches no server rule.

### Info_Box flow and card-eating state (revision)

```mermaid
stateDiagram-v2
    [*] --> InfoBox: Ghost_Sign click on any view (no navigation)
    InfoBox --> Navigate: Start
    Navigate --> Countdown: catalog shown, grid scrolled into view
    InfoBox --> [*]: Cancel, Escape or close (stay on page, no session)
    Countdown --> Running: start answered or failed
    state Running {
        [*] --> Idle
        Idle --> Eating: Eat_Interval elapsed and eaten < N-1
        Eating --> Idle: card marked gb-eaten
        Idle --> Idle: Hit restores newest Eaten_Card
    }
    Running --> [*]: Run ends, all cards restored
```

The `Running` substates (`Idle`, `Eating`, `Eat_Interval`, N-1 cap) are SUPERSEDED by revision 2 (Requirement 19). Card eating is no longer a run-level timer. It is the per-Ghost state machine described in "Ghost-driven card eating" below. The Info_Box and Countdown transitions are unchanged.

### Ghost-driven card eating (revision 2, Requirement 19)

This revision replaces the timer-based Eat_Scheduler (a random card greyed out every 8 to 12 seconds) and the hide, peek and dart behavior with ghosts that eat the cards themselves. It is client-side only. No PHP, SQL, API, credit, scoring-bound or Wave schedule change.

**Ghost state machine.** Every Ghost owns one state. Ghosts are clickable in every state. (AMENDED by revision 3, Requirement 20: a travelling Ghost may be briefly near-invisible during a Travel_Fade, but is still clickable.)

```mermaid
stateDiagram-v2
    [*] --> Seek: spawn, a non-eaten card exists
    [*] --> Glide: spawn, every card eaten
    Glide --> Seek: a Bite is restored (non-eaten card exists)
    Seek --> Eat: reached Target_Card
    Seek --> Seek: Target_Card became eaten, retarget
    Eat --> Eat: Bite consumed, card not yet eaten
    Eat --> Seek: card fully eaten, retarget
    Eat --> Glide: card fully eaten, no non-eaten card left
    Eat --> Flee: Disturbance (Miss within 150 px or pointer enters 60 px)
    Flee --> Seek: 1.5 to 2.5 s elapsed, new Target_Card
    Flee --> Glide: 1.5 to 2.5 s elapsed, every card eaten
    Seek --> [*]: Hit
    Eat --> [*]: Hit
    Flee --> [*]: Hit
    Glide --> [*]: Hit
```

- **Glide** drifts at 60 to 140 px/s inside the Arena and is used only when no non-eaten card exists.
- **Seek** flies in a straight line to the Target_Card at 60 to 140 px/s. Target choice: take the non-eaten cards with the fewest assigned Ghosts, pick the nearest to the Ghost, and exclude the card the Ghost just fled from when another candidate exists. The fallback is any non-eaten card, including that one.
- **Eat** pins the Ghost to its Target_Card in a feeding pose (`gb-ghost-eating`). Each Ghost has its own `biteTimer`, drawn from 1 to 2 s of Game_Time per Bite. When it reaches 0 the Ghost consumes one Bite. Several Ghosts on one card run independent timers.
- **Flee** runs away from the Disturbance point for `fleeTimer` = 1.5 to 2.5 s at 1.5 to 2 times the Ghost's Glide speed, reflecting off the Arena bounds. The Ghost stays clickable. A fleeing Ghost cannot be disturbed again. When the timer ends the Ghost retargets and enters Seek (or Glide when every card is eaten).
- **Disturbance** is evaluated only for Ghosts in Eat. A Miss triggers it for Ghosts within 150 px of the click (the existing Miss radius). The pointer triggers it on the transition from outside to inside a 60 px radius (a `pointermove` handler remembers each Ghost's last inside state), and a Ghost that just landed ignores the pointer for 1 s of Game_Time so a resting pointer cannot loop it through flee and land. Touch input has no hover, so only Misses scare Ghosts there.

**Card fragment model.** Each card has 4 Bites. State lives in the DOM and in the engine:

| Card state | `data-bites` | Classes | Content |
| --- | --- | --- | --- |
| Intact | absent or `0` | none | normal |
| Bitten | `1` to `3` | `gb-bite-1` to `gb-bite-3` (one at a time) | normal, with a bite-mark and grey overlay that grows per level |
| Eaten | `4` | `gb-bite-4 gb-eaten` | descendants `visibility: hidden`, empty-slot look, `pointer-events: none` |

`setBites(card, n)` is the only function that writes these attributes. It sets `data-bites`, swaps the `gb-bite-*` class, toggles `gb-eaten` at 4, and sets or clears `aria-hidden`. Because eaten content gets `visibility: hidden`, it leaves the tab order and the accessibility tree without changing the card's DOM, data or listeners, and the grid slot keeps its size. This resolves the earlier open keyboard-focus note.

**Bite_Log and restore.** Each consumed Bite pushes its card onto `biteLog` (newest last). A Hit pops the newest entry, calls `setBites(card, bites - 1)` and shows a `gb-restore-fx` "+restore" cue on that card. When the popped card was Eaten, `gb-eaten` goes away and it returns to Bite level 3. An empty log shows no cue. A Ghost removed by a Hit while in Eat simply stops biting, so its card is saved from further bites by that Ghost. Any Ghost in Glide retargets on the next tick when a card is no longer eaten.

**All cards eaten (decision).** Allowed. Eaten cards stay as empty slots, so the grid layout does not change. Ghosts then glide until Haunt_Overload at 25, Stop & Save or a view change. Eating every card is not a stop condition. The alternative of keeping one intact card was rejected because it would add a rule with no gameplay need and would hide the stakes of a lost run.

**Tick order** (one `requestAnimationFrame` frame, `dt` in Game_Time, skipped while the tab is hidden):
1. Advance Game_Time by `dt`. Spawn Wave ghosts due at or before Game_Time, or at once when no Ghost is alive (Early_Wave, revision 4, "Instant next Wave" below). New ghosts start in Seek or Glide. Check Haunt_Overload at 25 Ghosts and end the Run if reached.
2. Apply queued Disturbances: for each Ghost in Eat, flee if a Miss landed within 150 px since the last tick or the pointer entered the 60 px radius.
3. Update each Ghost by state: Glide and Seek move toward their goal and retarget if the Target_Card is eaten, Eat decrements `biteTimer`, Flee moves and decrements `fleeTimer`.
4. Apply Bites: for each Ghost whose `biteTimer` reached 0, call `setBites` on its card (+1), push the card to `biteLog` and draw a new `biteTimer`. When a card reaches 4, retarget every Ghost feeding on it.
5. Promote Ghosts in Glide to Seek when a non-eaten card exists.
6. Write transforms for Ghosts, refresh HUD numbers, and throttle announcer text.
Hits and Misses are handled in pointer event handlers between frames and write to the same engine state, so their effect shows in the next tick.

**Cleanup.** On Run end, cancel or view change, `cleanupCards()` runs before the End_Screen opens. It clears `biteLog` and every Ghost timer and, for each card, removes `data-bites`, the `gb-bite-1` to `gb-bite-4` classes, `gb-eaten`, `gb-restoring`, `aria-hidden` and any inline style, so every card is keyboard accessible again.

**Reduced motion.** Ghosts jump to their next position instead of gliding. A disturbed Ghost jumps straight to its new Target_Card with no Flee animation. `setBites` applies instantly with no transition.

### Travel fade and mouse-approach dash (revision 3, Requirement 20)

This revision adds two client-side behaviors to the Ghost_State_Machine in `public/js/ghostbusters.js`. No PHP, SQL, API, credit, scoring, Wave schedule or database change.

**Dash is a sub-state of travel, and the fade is an overlay.** Dash is entered from Seek or Glide and returns to the state it came from. The Travel_Fade is not a state. It is a flag on the Ghost that is valid only while the Ghost is in Seek, Glide or Dash-from-travel, and it never changes the Ghost's state.

```mermaid
stateDiagram-v2
    state Travel {
        [*] --> Seek
        [*] --> Glide
        Seek --> Dash: pointer enters 120 px, no cooldown
        Glide --> Dash: pointer enters 120 px, no cooldown
        Dash --> Seek: 0.6 to 0.9 s elapsed, path recomputed
        Dash --> Glide: 0.6 to 0.9 s elapsed
    }
    Travel --> Eat: Seek reached Target_Card
    Eat --> Travel: card eaten, retarget
    Eat --> Flee: Disturbance
    Travel --> [*]: Hit
    Flee --> Travel: 1.5 to 2.5 s elapsed
    note right of Travel
        Fade overlay (not a state)
        faded flag on: Seek, Glide
        faded flag cleared by: Eat, Dash, Flee, Run end
        Faded ghosts stay clickable
    end note
```

- **Travel_Fade.** Each Ghost keeps `fadeGap` (random 3000 to 5000 ms of Game_Time, counted down only while travelling and not faded) and `fadeLeft` (random 800 to 1200 ms once a fade starts). When `fadeGap` reaches 0 in Seek or Glide, the engine adds `gb-ghost-faded`, sets `fadeLeft` and draws a new `fadeGap` that starts counting after the fade ends. When `fadeLeft` reaches 0 the class is removed. At most one fade per `FADE_GAP_MS` window follows from this. Entering Eat, starting a Dash or entering Flee clears the class and the timers at once. The Ghost element keeps its pointer handling, so a Hit on a faded Ghost scores +10 as usual. Faded Ghosts keep `aria-hidden="true"` like all Ghosts.
- **Dash.** The pointer handler remembers each Ghost's last inside state for the 120 px Approach_Radius, the same transition-only pattern as the 60 px scare. On an outside-to-inside change for a Ghost in Seek or Glide with `dashCooldown <= 0`, the engine saves the previous state, sets state Dash, adds `gb-ghost-dashing`, clears any fade and draws `dashLeft` (600 to 900 ms) and a speed multiplier of `DASH_SPEED_MULT` (2 to 2.5). The velocity points directly away from the pointer. The Ghost bounces off the Arena walls like Flee. When `dashLeft` reaches 0 the class is removed, `dashCooldown` is set to `DASH_COOLDOWN_MS` and the Ghost returns to the saved state. A returning Seek Ghost recomputes its path to the Target_Card (retargeting if that card is now eaten). Eat and Flee Ghosts never start a Dash. A Disturbance only applies to Eat Ghosts, so a dashing Ghost is not fled. The pointer must come from `pointermove` with `pointerType` mouse or pen that reports hover. Touch triggers no Dash.
- **Reduced motion.** The Dash becomes one jump of a short fixed distance directly away from the pointer, clamped to the Arena, with the cooldown still applying. `gb-ghost-faded` changes the opacity with no transition.
- **Styles.** `gb-ghost-faded` sets `opacity: 0.12` with a short opacity transition (about 200 ms). `gb-ghost-dashing` reuses the lean and speed-line look of `gb-ghost-fleeing`. Under `prefers-reduced-motion: reduce` the faded class has `transition: none` and the dashing class has no animation.
- **Info_Box.** One added short bullet: "Ghosts sometimes fade out while flying and dodge your mouse, but you can still click them." The text is set with `textContent`.

**Constants** (top of `ghostbusters.js`):

| Constant | Value | Meaning |
| --- | --- | --- |
| `FADE_OPACITY` | `0.12` | Opacity of a faded Ghost, mirrored by the CSS class |
| `FADE_MS` | `[800, 1200]` | Random fade duration in Game_Time |
| `FADE_GAP_MS` | `[3000, 5000]` | Random travel time between fades per Ghost |
| `APPROACH_RADIUS_PX` | `120` | Pointer distance that triggers a Dash |
| `DASH_SPEED_MULT` | `[2, 2.5]` | Dash speed as a multiple of normal speed |
| `DASH_MS` | `[600, 900]` | Random Dash duration in Game_Time |
| `DASH_COOLDOWN_MS` | `1200` | Cooldown per Ghost between Dashes |

**Tick order after revision 3** (replaces the order in revision 2, same frame and `dt`):
1. Advance Game_Time, spawn Waves, check Haunt_Overload.
2. Apply queued Disturbances for Eat Ghosts (150 px Miss, 60 px pointer entry). A Flee clears any fade and Dash.
3. Apply queued Approach events: for each Seek or Glide Ghost with no cooldown, start a Dash.
4. Update each Ghost by state: Seek and Glide move (and tick `fadeGap`, then `fadeLeft`), Dash moves away at the multiplied speed and ticks `dashLeft`, Eat ticks `biteTimer`, Flee ticks `fleeTimer`. Tick every `dashCooldown`. End a Dash when `dashLeft` is 0 and return to the saved state.
5. Apply Bites as before. Entering Eat clears any fade.
6. Promote Ghosts in Glide to Seek when a non-eaten card exists.
7. Write transforms and classes, refresh HUD numbers, and throttle announcer text.

**Cleanup.** `cleanupCards()` and the Run-end path also remove `gb-ghost-faded` and `gb-ghost-dashing` and clear `fadeGap`, `fadeLeft`, `dashLeft` and `dashCooldown` before the End_Screen opens.

### Instant next Wave (revision 4, Requirement 21)

The Wave scheduler in `ghostbusters.js` keeps two values: `waveNo` (the last Wave spawned, 0 before Wave 1) and `nextWaveAt` (Game_Time of the next scheduled Wave). The tick spawns a Wave when `Game_Time >= nextWaveAt` or when `liveGhostCount === 0` (after Wave 1 has spawned). Both conditions run the same spawn function, so Wave `k` always spawns `k + 1` Ghosts and `Max_Wave` is `k`.

```
function maybeSpawnWave():
    if waveNo > 0 and live == 0:   spawnWave(waveNo + 1)   # Early_Wave, same tick
    elif gameTime >= nextWaveAt:   spawnWave(waveNo + 1)   # timer Wave
spawnWave(k): add k + 1 ghosts; waveNo = k; nextWaveAt = gameTime + WAVE_MS   # WAVE_MS = 10 s of Game_Time
```

Decisions:
- **The schedule shifts.** Every spawn, early or timed, sets `nextWaveAt = gameTime + WAVE_MS`. A fixed clock was rejected because a player who clears early would then face two Waves in quick succession, which punishes skill.
- **One spawn per tick.** If the new Wave is also empty of live Ghosts it cannot be, since it just added `k + 1` Ghosts, so one check per tick is enough.
- **Haunt_Overload unchanged.** If the spawn would take live Ghosts to 25 or more, the Run ends as Haunt_Overload (Requirements 8.4, 8.5). Because an Early_Wave only spawns when live Ghosts are 0, an Early_Wave alone can only trigger Overload from Wave 24 on (25 Ghosts).
- **Pause rules unchanged.** Game_Time stops while the tab is hidden, so the instant check and the timer both pause.
- **Announcement.** An Early_Wave may announce "Wave k!" through the existing `aria-live` announcer, at most once per Wave, and the HUD Wave number updates at once.
- **HUD Ghosts stat.** It shows live Ghosts out of the Haunt_Overload limit (`Ghosts 3 / 25` means 3 alive), no longer Ghosts spawned.
- **No server change for the client.** The server learns of the change only through the looser validation rules in `ghost_validate_result()`.

### Local time and next-reward time (revision 5, Requirement 22)

Two display problems share one fix: the server sends an unambiguous Unix timestamp and the browser formats it in the viewer's own time zone. No schema change and no change to the reward rules.

- **Why Unix seconds.** `ended_at` is a `DATETIME` without a zone. PHP `strtotime()` or a date string would depend on the PHP and MySQL session zones. `UNIX_TIMESTAMP(ended_at)` is computed by MySQL with the same session zone that wrote `ended_at` through `NOW()`, so the pair is self-consistent and the integer is zone-free. The browser then renders it with `new Date(unix * 1000)`.
- **Leaderboard "When" column.** `leaderboard.js` formats `ended_at_unix` with `Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' })` and sets the cell `title` from a second formatter (`dateStyle: 'full'`, `timeStyle: 'medium'`, `timeZoneName: 'short'`). A missing or non-finite value falls back to the `date` string.
- **Status action.** `GET api/ghost-quest.php?action=status` lets the Info_Box show the reward state before any session exists. It is read-only, creates no session and needs no rate limit, because it runs one indexed lookup (`idx_ghost_sessions_user_ended`). The existing `ghost_start()` rate limit stays on `start`.
- **Info_Box status line.** When the Info_Box opens for a Member, the engine starts the status request without delaying the box. When the answer arrives and the box is still open, the line is added under the bullets with `textContent`. A late answer after close, a failed call or a Guest produces no line. The time comes from `next_eligible_at_unix` formatted with `dateStyle: 'medium'` and `timeStyle: 'short'`, so the page never does arithmetic on a client clock.
- **End_Screen.** The `cooldown` reward object gains `next_eligible_at_unix`, and the End_Screen shows the same "from <local time>" text, keeping the remaining-time text only as a fallback.
- **Helper.** `ghost_next_eligible_at()` runs one query: the latest `ended_at` of a paid session (`credits_awarded = 10`), returning `UNIX_TIMESTAMP(ended_at) + 86400` only when that value is greater than `UNIX_TIMESTAMP(NOW())`. `ghost_reward_cooldown_remaining()` stays as is, so `next_eligible_at_unix - now == cooldown_remaining_seconds` within 1 second (Property 14).

```mermaid
sequenceDiagram
    participant U as Member
    participant G as ghostbusters.js
    participant A as ghost-quest.php
    U->>G: click Ghost_Sign
    G->>U: open Info_Box (no wait)
    G->>A: GET status
    A-->>G: reward_eligible, next_eligible_at_unix
    G->>U: add status line (local time)
```

### Compact Info_Box, reward callout and formatter fix (revision 6, Requirement 23)

Frontend only. No PHP, SQL, API, credit or schema change.

- **Guest_Note.** The text becomes "Guests can play. Log in to win credits." (39 characters, limit 40). It fits one line in the 480px dialog at desktop widths. On very narrow screens it wraps (`overflow-wrap: anywhere`) instead of clipping or scrolling sideways. The longer explanation stays on the End_Screen, and the HUD label "Log in to earn" is unchanged.
- **Bullet order.** The bullets live in one fixed array in `ghostbusters.js`, pre-sorted by the character length of the final strings. A fixed array is simpler than sorting at render time and lets a static test read the array and assert ascending length. The order is the one listed in Requirement 23.9.
- **Shared Callout.** `.gb-info-callout` holds the yellow background, Neo-Brutalist border and padding. `.gb-info-note` (Guest) and `.gb-info-status` (Member) both carry it. The status callout sits after the rules list and before the buttons, with the local date and time in `<strong>`. Text is written with `textContent` and DOM nodes only.
- **Root cause of the missing local time.** `Intl.DateTimeFormat` throws a TypeError when `dateStyle` or `timeStyle` is combined with `timeZoneName`. In `leaderboard.js` the tooltip formatter did exactly that inside the same try/catch as the cell formatter, so both ended up null and every cell showed the plain `date`.
- **Fix.** Each formatter gets its own try/catch. The cell formatter `{ dateStyle: 'medium', timeStyle: 'short' }` works even if the tooltip formatter fails. The tooltip uses `{ dateStyle: 'full', timeStyle: 'long' }` (the long time style already includes the zone) or explicit fields without `dateStyle` or `timeStyle`.
- **Regression guard.** A static test in `tests/GhostSignMarkupTest.php` reads `leaderboard.js` and `ghostbusters.js` and asserts that no single options object combines `dateStyle` or `timeStyle` with `timeZoneName`. The same test file checks the version floors, the bullet order, the 40-character limit and the `gb-info-callout` class in both the script and the stylesheet.

### Game over screen and modal backdrop fix (revision 8, Requirement 25)

Frontend only. No PHP, SQL, API, credit or schema change.

**Root cause.** `showEndScreen()` opens the End_Screen with `window.Modal.open()`. `public/js/modal.js` closes any modal when a mousedown and a click both land on the backdrop. The player is still clicking fast when the Run ends, so the next click lands on the backdrop and closes the End_Screen before it can be read.

**Modal option.** `Modal.open(opts)` gains `dismissOnBackdrop` (default `true`). The backdrop handler returns early when `opts.dismissOnBackdrop === false`. The X button and the `close()` function are unchanged. Other callers pass nothing and behave as before. The End_Screen passes `dismissOnBackdrop: false`. (AMENDED by revision 9: Escape dismissal is now also optional through `dismissOnEscape`, and the End_Screen passes `dismissOnEscape: false` as well.)

**Flow and timing.**

```mermaid
sequenceDiagram
    participant G as Game_Engine
    participant A as ghost-quest.php
    participant O as Game_Over_Overlay
    participant M as End_Screen (Modal)
    G->>G: Run ends (overload / stop / other), cleanup, sound sting
    G->>A: finish (starts now, Member only)
    G->>O: mount gb-gameover, aria-live assertive, t = 0
    Note over O: 1600 ms, swallows all pointer input
    O-->>G: t = 1600 ms, or Escape, or click after 600 ms
    G->>O: fade out and remove
    G->>M: open with dismissOnBackdrop false, title states result
    Note over M: buttons ignore activation until t = 500 ms
    A-->>G: finish answer (kept until the End_Screen shows it)
```

- **`showGameOver(reason, score, done)`** builds the overlay from DOM nodes with `textContent`: a `div.gb-gameover` (no `role="alert"`, so the one announcement comes from the live region), a large `.gb-gameover-title` "GAME OVER", a `.gb-gameover-reason` line and a `.gb-gameover-score` line. Reason text: `overload` gives "Haunt Overload! 25 ghosts took over.", `stop` gives "You stopped the run.", anything else gives "Run ended.". A visually hidden child with `aria-live="assertive"` receives the combined sentence once, after mount.
- **Input swallowing.** The overlay is `position: fixed; inset: 0` with the highest z-index of the game layers, and `pointer-events: auto`. Its `mousedown`, `click`, `pointerdown` and `touchstart` listeners call `preventDefault` and `stopPropagation`. A click skips to the End_Screen only when `performance.now() - shownAt >= 600`. Escape (keydown on `document`) skips at any time.
- **Timer.** One `setTimeout` of 1600 ms starts the fade (about 250 ms, class `gb-gameover-out`) and then calls `done()`. Under `prefers-reduced-motion: reduce` there is no fade or entry animation: the overlay is removed at 1600 ms. A `finished` flag makes timer, Escape and click paths run `done()` exactly once.
- **`finish` request.** The request starts in the Run-end path before `showGameOver()` is called (unchanged from Requirement 11.3). Its promise result is stored in a variable that `showEndScreen()` reads when it opens, so a late or early answer both work.
- **Input_Guard.** `showEndScreen()` records `openedAt`. Each End_Screen button handler (Play Again, View Leaderboard, Retry) returns at once when `performance.now() - openedAt < 500`. The buttons are not disabled, so focus order and screen readers are unaffected.
- **Title.** The End_Screen title is "Game over: Haunt Overload!" for an overload end and "Game over: Run saved" for Stop & Save (and view-change ends, which are treated as Stop & Save).
- **Cleanup.** A view change or a new `launch()` while the overlay is shown removes the overlay, clears the timer and removes the Escape listener. The existing guard in `launch()` treats the overlay as active so no Run starts under it.

### Spooky sound layer (revision 8, Requirement 26)

Frontend only. No audio file, network call, Gemini call, PHP, SQL or schema change.

**Why client-side synthesis.** Gemini TTS is paid and `tech.md` forbids paid generation in loops or per event. Web Audio synthesis and `speechSynthesis` are free and local, add no payload and need no cache busting beyond one new script.

**Module `public/js/ghostsound.js`** (IIFE, `window.GhostSound`):

| Function | Behavior |
|---|---|
| `init()` | Called from the Start click path. Creates or resumes the `AudioContext` (`window.AudioContext \|\| window.webkitAudioContext`) in a try/catch and builds the master gain (0.25), a shared noise buffer and a compressor-free graph. Reads the Sound_Preference. Returns without error when Web Audio is missing. |
| `setMuted(bool)` | Writes `localStorage['xit_gb_sound']` (`'1'` on, `'0'` off) in a try/catch, updates the in-memory flag, and when muting calls `stopAll()`. |
| `isMuted()` | Returns the in-memory flag, initialised from storage (default not muted). |
| `play(name)` | No-op when muted, no context, or 8 voices are active. Names: `hit`, `miss`, `bite`, `eaten`, `wave`, `tick`, `go`, `overload`. `bite` returns if less than 250 ms passed since the last bite. |
| `say(text)` | (AMENDED by revision 11: signature is `say(text, opts)`, see "Clearer hit voice lines" below.) No-op when muted or `speechSynthesis` is missing. If `speechSynthesis.speaking`, skip the new line (or `cancel()` first for the end-of-run lines). Creates one `SpeechSynthesisUtterance` with `pitch` about 0.5, `rate` about 0.85, `volume` 0.8 and an `en` voice from `getVoices()` when present. |
| `startAmbience()` | No-op when muted or no context or already running. Two oscillators (about 55 Hz and 58 Hz, `sine` and `triangle`) feed a low-pass filter (about 220 Hz) and an ambience gain near 0.05 with a slow LFO (about 0.15 Hz) on the filter frequency. Fades in over about 1.5 s. |
| `stopAmbience()` | Ramps the ambience gain to 0 over about 0.4 s, then stops and disconnects the oscillators, LFO and filter. |
| `stopAll()` | `stopAmbience()`, `speechSynthesis.cancel()`, and stops and disconnects every active voice. Does not close the context, so a later Start reuses it. |

**Effect recipes** (all use a short gain envelope to avoid clicks, and each voice registers itself in an `active` set and removes itself on `onended`):

- `hit`: square or sawtooth oscillator, frequency ramp 500 to 1200 Hz over about 0.12 s, plus a 30 ms noise pop through a high-pass filter.
- `miss`: sawtooth, 220 to 90 Hz over about 0.25 s through a low-pass filter ("womp").
- `bite`: band-passed noise burst (about 60 ms, centre near 1800 Hz), low gain.
- `eaten`: sine 120 to 50 Hz over about 0.35 s with a short noise thump.
- `wave`: noise through a band-pass filter whose centre sweeps 200 to 1500 Hz over about 0.9 s, with a rising sine under it.
- `tick`: sine about 880 Hz for 60 ms. `go`: sine about 1320 Hz for 220 ms.
- `overload`: three sine or triangle oscillators forming a minor chord (for example 220, 261.6 and 329.6 Hz lowered a semitone each step), each gliding down about 3 semitones over about 1.6 s with a slow decay.

**Event hook points in `ghostbusters.js`** (every call is guarded with `window.GhostSound &&` so a missing module is harmless):

| Game_Engine event | Call |
|---|---|
| Start click (before the Countdown) | `GhostSound.init()` |
| Countdown 3, 2, 1 | `play('tick')` on each number |
| Countdown ends, play begins | `play('go')`, `startAmbience()`, `say('Let the haunting begin...')` |
| Wave N spawns | `play('wave')` on every Wave (unchanged). AMENDED by revision 9: `say('Wave 1... they are hungry.')` only when N is 1, otherwise `say('Wave ' + N + '.')` |
| Hit | `play('hit')`, and when 6 s have passed since the last hit line, `say(random of 3 lines)` (AMENDED by revision 11: 4 lines, no immediate repeat, passed with the hit options) |
| Miss | `play('miss')`; on a miss streak that reaches 3, `say('You missed... they are laughing.')`; the streak resets on a Hit |
| Bite (`setBites` raises a count) | `play('bite')` (throttled inside the module) |
| Card eaten (`gb-eaten` applied) | `play('eaten')` |
| Haunt_Overload | `stopAmbience()`, `play('overload')`, `say('The haunting has won.')` |
| Stop & Save | `stopAmbience()`, `say('You escaped... for now.')` |
| Run end (any reason), cancel, view change | `stopAll()` in the cleanup path, except the overload sting, which is left to finish |
| Tab hidden | `stopAmbience()` and `speechSynthesis.cancel()`; tab visible again during a Run: `startAmbience()` |

The ends-of-run lines are the only speech that may cancel a line in progress.

**UI.** The HUD gains a `button.gb-sound-toggle` (speaker icon as inline SVG, `aria-pressed`, `aria-label` "Sound on" or "Sound off", kept in sync with `GhostSound.isMuted()`). The HUD keeps `pointer-events: none`, and `.gb-sound-toggle` sets `pointer-events: auto` together with `.gb-stop`. The click handler is excluded from the Hit and Miss counting in the same way Stop & Save is. (AMENDED by revision 9: the toggle moves to the top of the right HUD panel, see "Revision 9" below.) SUPERSEDED by revision 9: the Info_Box no longer has a `label.gb-info-sound` checkbox, and the bullet "Turn sound on for spooky effects." is replaced by "Use the speaker button to mute sound." (37 characters, kept in ascending length order).

**Script order.** `index.html` loads `modal.js`, `leaderboard.js`, `ghostsound.js?v=1.0` and then `ghostbusters.js`, all with `defer`, so `window.GhostSound` exists when the engine runs.

**Reduced motion and accessibility.** Sound does not depend on `prefers-reduced-motion`. Sound is never required: every path works with the module missing, muted or silent. Voice lines are not placed in an `aria-live` region, and the Game_Over_Overlay announces itself once.

### Wave line, HUD toggle, Info_Box cleanup and End_Screen dismissal (revision 9, Requirement 27)

Frontend only. No PHP, SQL, API, credit or schema change.

**Wave voice line.** The Wave spawn function in `ghostbusters.js` keeps `play('wave')` unchanged on every Wave. It then speaks `'Wave 1... they are hungry.'` inside a branch guarded by `waveNo === 1`, and `'Wave ' + waveNo + '.'` otherwise. Both go through the same `GhostSound.say()` call, so pitch, rate and the no-overlap rule are the same.

**HUD layout.** (AMENDED by revision 10, Requirement 28: the Sound_Toggle now lives in the bottom-right Corner_Stack, not in the HUD. See "Corner_Stack" below.) The right HUD panel is a vertical stack. The Sound_Toggle becomes its first child, in a row of its own (`display: flex; justify-content: flex-end`), above the Score stat. It keeps `aria-pressed`, the "Sound on" / "Sound off" labels, `xit_gb_sound` and `pointer-events: auto` (shared with `.gb-stop`) under the HUD's `pointer-events: none`. The click handler stays excluded from Hit and Miss counting.

**Info_Box contents.** The box has the title, the rules list, the Guest_Note or reward callout, and the Cancel and Start buttons. The `label.gb-info-sound` and `label.gb-info-skip` checkboxes are removed from the builder, so the box has no `input`. The `.gb-info-sound` and `.gb-info-skip` rules are deleted from `styles.css`. The fixed bullets array swaps "Turn sound on for spooky effects." (33 characters) for "Use the speaker button to mute sound." (37 characters) and stays sorted by ascending length, which puts the new entry after any shorter bullet and at or before the next longer one. The static test checks the order against the final strings.

**Skip_Flag removal.** The code that read `xit_gb_skip_info` to bypass the Info_Box, and the code that wrote it on Start, are deleted. At load, the engine runs `try { sessionStorage.removeItem('xit_gb_skip_info'); } catch (e) {}` once, so a flag from an older session cannot skip the box. `launch()` always opens the Info_Box for both the Ghost_Sign and Play Again.

**Modal options.** `Modal.open(opts)` gains `dismissOnEscape` (default `true`). The Escape branch of the keydown handler returns early only when `opts.dismissOnEscape === false`. The Tab focus trap lives in the same handler and is not skipped. Other callers pass nothing and behave as before. The End_Screen passes `dismissOnBackdrop: false` and `dismissOnEscape: false`, so it closes only through its X button or its own action buttons (Play Again, View Leaderboard, Retry, Sign In / OK).

**End flow and the double Escape.** The Game_Over_Overlay keeps its Escape-to-skip listener on `document`. The End_Screen opens synchronously from that handler, and `modal.js` registers its own keydown listener on `document`, which would receive the same event. Because the End_Screen ignores Escape, a second delivery is harmless for that modal. To make the guarantee explicit, the overlay's Escape handler calls `event.preventDefault()` and `event.stopImmediatePropagation()`, and removes its listener before `done()` runs, so the same keydown is not handled twice. The 500 ms Input_Guard on the End_Screen buttons is unchanged.

```mermaid
sequenceDiagram
    participant P as Player
    participant O as Game_Over_Overlay
    participant G as Game_Engine
    participant M as End_Screen (Modal)
    P->>O: Escape (keydown)
    O->>O: preventDefault, stopImmediatePropagation, remove listener
    O->>G: done()
    G->>M: open with dismissOnBackdrop false, dismissOnEscape false
    P->>M: later Escape or backdrop click: ignored
    P->>M: X or action button after 500 ms: closes
```

### Corner_Stack: Sound_Toggle above the Live_Score_Tracker (revision 10, Requirement 28)

Frontend only. AMENDS the HUD layout paragraph of revision 9 (the Sound_Toggle is no longer the first child of the right HUD panel) and the UI paragraph of the Spooky sound layer.

**Decision: wrapper, not a computed offset.** Two options were weighed. A fixed `bottom` for the toggle computed from the tracker's CSS size (min-height 44px plus padding plus a 10 px gap) breaks as soon as the tracker grows (large scores, font scaling, safe-area insets). A shared column wrapper `.gb-corner` makes the browser do the stacking, so the two never overlap. The wrapper is chosen.

**Markup and mount.** When play begins, `beginPlay()` creates `div.gb-corner`, appends the `button.gb-sound-toggle` first and the `.gb-score-tracker` second, and appends the wrapper to `document.body`. The wrapper is body-level, so it is outside the arena and the HUD. The existing cleanup path (run end, cancel, view change) removes the wrapper, which removes both children. The toggle keeps its handler, `aria-pressed`, "Sound on" / "Sound off" labels and `xit_gb_sound` preference, and its click is excluded from Hit and Miss counting (it is not a child of the arena and the arena handler never sees it). The HUD builder no longer creates the toggle.

**CSS.**
- `.gb-corner { position: fixed; right: 16px; bottom: 16px; display: flex; flex-direction: column; align-items: flex-end; gap: 10px; z-index: <same as the tracker before>; pointer-events: none; }`. At 600 px or less: `right: max(8px, env(safe-area-inset-right)); bottom: max(8px, env(safe-area-inset-bottom));`.
- `.gb-score-tracker` loses its own `position: fixed`, `right` and `bottom` and becomes a normal flex child of the wrapper. It keeps its bare digit box look.
- The Ghost_Sign keeps its own fixed rule (`right: 16px; bottom: 16px`, and the safe-area form at 600 px or less). Before this revision the tracker shared that rule with the sign. The selectors are now separate, so the sign still sits in the same corner while no Run is playing. The sign is hidden during a Run, so the sign and the wrapper never show together.
- `.gb-sound-toggle { pointer-events: auto; }` stays, because the wrapper sets `pointer-events: none` and the toggle and tracker opt in as needed. The HUD-top rules for the toggle (the row, `order: -1` and the flex alignment) are deleted.
- **HUD bottom reserve.** The right HUD panel's bottom reserve (its `max-height` or bottom offset) must clear the whole stack: 16 px offset + tracker min-height 44 px + 10 px gap + toggle height (about 40 px) = about 110 px, plus `env(safe-area-inset-bottom)`. The implementation checks the current value and raises it to at least `calc(120px + env(safe-area-inset-bottom))` when it is smaller, so the HUD never covers the toggle.

**Mobile.** The same column applies at 600 px or less with the safe-area-aware offsets above.

```mermaid
flowchart TB
    B[document.body] --> C[div.gb-corner fixed bottom-right column, gap 10px]
    C --> T[button.gb-sound-toggle]
    C --> S[div.gb-score-tracker]
    B --> H[HUD panel: no toggle, bottom reserve clears the corner]
```

**Static checks** in `tests/GhostSignMarkupTest.php`: `.gb-corner` is defined with `position: fixed` and `flex-direction: column`; `ghostbusters.js` creates the wrapper and appends it to `document.body`; the toggle is not appended to the HUD element; the `?v=` floors are raised; the earlier assertion that the tracker shares the Ghost_Sign's fixed rule is updated to the new separate rules.

### Clearer hit voice lines (revision 11, Requirement 29)

Frontend only. AMENDS the `say(text)` row and the Hit row of the Spooky sound layer, and Requirements 26.18, 26.21 and 26.25.

**Why hit lines were hard to hear.** The voice used a pitch of 0.4 to 0.6 and a rate of 0.85, the line started at the same instant as the hit zap, and a line was skipped whenever another line was still speaking.

**`say(text, opts)`.** `opts` is `{ interrupt, pitch, rate, volume, delayMs }`. A boolean second argument is read as `{ interrupt: bool }`, so the end-of-run calls keep working. Defaults give the Story_Line voice: pitch 0.7, rate 0.9, volume 0.8, `interrupt` false, `delayMs` 0. Story-line call sites in `ghostbusters.js` need no change unless they set values themselves.

**Delay and drop, no queue.** With `delayMs` greater than 0, `say()` schedules a `setTimeout` and keeps the id in a `pendingSpeech` set. At the timer, it re-checks mute and `speechSynthesis.speaking || speechSynthesis.pending`. If a line is still speaking, the delayed line is dropped, so nothing queues. If `interrupt` is true, it cancels first and speaks instead. `stopAll()` and `setMuted(true)` clear every pending timer and cancel speech.

**Hit options.** `ghostbusters.js` passes `{ interrupt: false, pitch: 0.9, rate: 1.0, volume: 1, delayMs: 180 }`. The 180 ms delay lets the hit zap (about 0.12 s) finish first, so the two never mask each other.

**Ducking.** Decision: delay plus a small duck. The delay handles the normal case. The duck covers a hit during a story line: the module sets a `speaking` flag from the utterance `onstart` and clears it on `onend` and `onerror`. While it is set, the `hit` recipe multiplies its peak gain by 0.8. The flag is also cleared in `stopAll()`.

**Hit line pick.** `HIT_LINES` is `['Gotcha!', 'Busted!', 'Begone, spirit!', 'Back to the grave!']`. A `lastHitLine` index is kept, and the pick draws from the other three, so the same line never plays twice in a row. The 6 s window is stamped when the line is requested, even if the line is later dropped.

**Static checks** in `tests/GhostSignMarkupTest.php`: the `?v=` floors rise (`ghostsound.js` 1.1, `ghostbusters.js` 2.5); `ghostbusters.js` contains the four new lines and neither "One less haunting." nor "Boo to you!"; `ghostsound.js` contains `delayMs`. Manual checklist: hit lines are clearly audible, start just after the zap, never overlap a story line, and muting mid-delay produces no late speech.
### Why validation happens at `finish`, not during the Run

The Game_Engine runs the whole simulation (waves, movement, hits, misses) in the browser with `requestAnimationFrame`, because Shared Hosting has no realtime channel and the project explicitly keeps all rendering client-side (see `tech.md`'s video-rendering precedent: "Rendering happens in the browser"). A malicious client could submit any `score`. Requirement 4 closes this gap with *possibility bounds* computed from server-measured elapsed time (`finish_time - started_at`) rather than trusting any client-reported duration or wave log:

- A score cannot exceed `ghosts_busted * 10` (an Invariant of the scoring rule — Requirement 10.1-10.2) and cannot be *lower* than what misses alone could have produced, floored at 0 (Requirement 4.7).
- SUPERSEDED by revision 4 (Requirement 21.8, 21.9): the fixed-schedule spawn ceiling (Requirement 4.8) and its total cap of 25. `ghosts_busted` is now bounded by a human-speed ceiling `floor(3 * t) + 2`, with no fixed total.
- AMENDED by revision 4 (Requirement 21.10): `max_wave` must fall in `1 .. floor((t + 2) / 10) + 1 + W(ghosts_busted)` (Requirement 4.9 formerly allowed only the timer term).
- `ghosts_busted + misses` is capped by a generous clicks-per-second ceiling to block impossible click rates (Requirement 4.10).

**Why the timetable ceiling was replaced (revision 4).** With the instant next Wave (Requirement 21.4, 21.5), an honest player who clears every ghost gets the next Wave at once, so more Ghosts spawn than the fixed timetable of Waves at 0, 10, 20 seconds allows. A ceiling built on that timetable would reject honest runs. The server cannot know when a Wave spawned, so it checks only what no human can exceed: about 3 busts per second plus the 2 Ghosts of Wave 1 (`floor(3 * t) + 2`). The old total cap of 25 also goes, because Haunt_Overload limits 25 *simultaneous* live Ghosts, not the Ghosts busted over a whole Run. The bounds that remain are the human-speed ceiling and the click-rate ceiling `busted + misses <= 8t + 8`. The largest accepted score is therefore `10 * (3t + 2)`, so a best score above 250 is valid and the leaderboard has no fixed maximum. The `max_wave` bound gains the term `W(busted)`, the number of Waves that could have been cleared early with that many busts. It is sound because every early Wave `n` needs the Ghosts of Waves 1 to `n - 1` busted, and those sum to `(n - 1)(n + 2) / 2`. The reward rules do not change.

This is deliberately a *looser* server-side bound than the client enactment — it cannot replay the exact Run, only reject results that are provably impossible. That is sufficient for an anti-farming goal (the Quest_Reward is a flat, small +10 credits, gated once per day).

## Components and Interfaces

### `api/ghost-quest.php` (new)

Thin dispatcher, following the `collabs.php` pattern exactly: one `ghost_quest_handle()` function usable both by the HTTP front controller and directly by tests.

```
POST api/ghost-quest.php?action=start   {}                                    -> 200 {session_token, reward_eligible, cooldown_remaining_seconds, reward_score, reward_credits, personal_best, guest?}
POST api/ghost-quest.php?action=finish  {session_token, score, ghosts_busted, misses, max_wave} -> 200 {score, ghosts_busted, misses, max_wave, personal_best, is_personal_best, reward:{status, credits?, balance?, cooldown_remaining_seconds?}}
GET  api/ghost-quest.php?action=leaderboard&board=contributors|ghosts&limit=   -> 200 {board, rows:[...], me?: {...}}
GET  api/ghost-quest.php?action=status                                        -> 200 {guest:true} | {reward_eligible, cooldown_remaining_seconds, next_eligible_at_unix, reward_score, reward_credits, personal_best}   (revision 5)
```

- `status` (revision 5, Requirement 22) is GET only (405 otherwise), needs no login, reads no request parameters, takes the user from the session only, and writes nothing: no session row, no wallet, no ledger. It has no rate limit because it is one cheap indexed read.

- `start` and `finish` require a method of POST (405 otherwise); `leaderboard` requires GET (405 otherwise).
- `start` and `finish` call `explainers_require_user()`-style session lookup, but **`start` tolerates a Guest** (Requirement 3.6) — it is the one write-adjacent action a Guest may call, and it writes nothing for a Guest. `finish` requires a logged-in session (Requirement 4.3): a Guest's run never reaches the server at all, because the Game_Engine keeps Guest runs fully local (Requirement 6.11, 11.9).
- `finish` requires `Content-Type: application/json`, reads a body capped at 4096 bytes (reuses `EXPLAINERS_POST_BODY_MAX_BYTES`-style helper from `request_helpers.php`), and validates the four fields' shape before calling the service (Requirement 4.1-4.2).
- `leaderboard` needs no session; when one exists, it is used only to compute `is_me` / the separate `me` row (Requirement 12.12).

### `api/lib/ghost_service.php` (new)

Holds all Ghost_Session reads/writes, validation math and payout. Functions (mirroring the shape of `collab_service.php` / `reaction_service.php`):

- `ghost_start(PDO $pdo, ?int $userId): array` — for a Guest (`$userId === null`) returns `{guest: true, session_token: null, reward_eligible: false, cooldown_remaining_seconds: 0, reward_score: 100, reward_credits: 10, personal_best: null}` and touches no table. For a Member: deletes stale open sessions older than 2 hours for that user (Requirement 3.10), applies the per-Member rate limit via the existing `rate_limit_take()` helper (`start:u:<id>`, 20/60s — Requirement 3.8-3.9), generates a Session_Token with `bin2hex(random_bytes(32))`, inserts the row, and computes `reward_eligible` / `cooldown_remaining_seconds` from the Member's last rewarded session (Requirement 3.3-3.5).
- `ghost_finish(PDO $pdo, int $userId, string $sessionToken, int $score, int $ghostsBusted, int $misses, int $maxWave): array` — looks up the session by token scoped to `$userId` (404 if missing/foreign — Requirement 4.4), rejects if already closed (409 — Requirement 4.5), computes `$elapsed = now - started_at` in the database (`TIMESTAMPDIFF(SECOND, started_at, NOW())`) so no client clock is trusted (Requirement 4.6), runs `ghost_validate_result()` (pure function, see below), and on success performs the single guarded `UPDATE ... WHERE id = ? AND ended_at IS NULL` (Requirement 4.12) plus the payout step, all inside one transaction.
- `ghost_validate_result(int $elapsedSeconds, int $score, int $ghostsBusted, int $misses, int $maxWave): bool` — the **pure, testable** core described in Requirements 4.7-4.10. No DB, no I/O. This is the primary PBT target.
- SUPERSEDED by revision 4 (no longer used by `ghost_validate_result()`; task 23.1 removes it, or keeps it marked unused if another caller still needs it): `ghost_max_spawnable(int $elapsedSeconds): int` — former pure helper implementing the Wave schedule (Requirement 8.1-8.2) with the 2-second tolerance (Requirement 4.8): Wave 1 spawns 2 at t=0, Wave `k` spawns `k+1` at `t=(k-1)*10`; returns the running total of Ghosts spawned by `elapsedSeconds + 2`, capped at 25 (Haunt_Overload ceiling, Requirement 8.4-8.5) since a Run cannot still be open past that point.
- `ghost_max_wave_for(int $elapsedSeconds): int` — pure helper for Requirement 4.9: `floor((elapsed + 2) / 10) + 1`, minimum 1. AMENDED by revision 4: it stays as the timer term of the new max-wave formula (Requirement 21.10) if task 23.1 keeps it, and `ghost_validate_result()` adds `ghost_waves_clearable($ghostsBusted)` to it.
- **Revision 4 helpers (Requirement 21), pure, no DB, no I/O, no schema change:**
  - `ghost_waves_clearable(int $busted): int` — `W(b)`: the largest `w >= 0` with `w * (w + 3) / 2 <= b`. Clearing Waves 1 to `w` means busting `sum_{k=1..w}(k + 1) = w * (w + 3) / 2` Ghosts. Compute it with integer math (loop or integer square root with a correction step), never with a float result that could be off by one.
  - `ghost_human_bust_ceiling(int $elapsed): int` — `floor(3 * elapsed) + 2`, which for integer elapsed seconds is `3 * elapsed + 2`.
  - `ghost_validate_result()` now checks, in this order: score multiple of 5 and the score bound (4.7, unchanged); `ghosts_busted <= ghost_human_bust_ceiling(elapsed)` (21.8); `1 <= max_wave <= floor((elapsed + 2) / 10) + 1 + ghost_waves_clearable(ghosts_busted)` (21.10); `ghosts_busted + misses <= 8 * elapsed + 8` (4.10, unchanged). There is no fixed total cap on `ghosts_busted` (21.9).
- `ghost_reward_cooldown_remaining(PDO $pdo, int $userId): int` — seconds left in the Reward_Cooldown, 0 if none active. Shared by `start` and `finish`.
- `ghost_pay_reward(PDO $pdo, int $userId, int $sessionId): array` — locks the wallet row (`FOR UPDATE`, reusing the same pattern as `credit_apply()`), re-checks the cooldown at finish time (Requirement 5.5), and if eligible calls `credit_apply($pdo, $userId, 10, 'quest_reward', 'ghost_session', $sessionId, 'quest_reward:' . $sessionId)` then `activity_record($pdo, $userId, 'quest_reward', null, null, null, null, 10)`, all inside the caller's open transaction (`credit_apply()` already joins an open transaction instead of starting its own — see `credit_service.php`). Returns `{status: 'awarded', credits: 10, balance: int}` or one of `{status: 'too_short'|'not_reached'|'cooldown', cooldown_remaining_seconds?}`.
- `ghost_personal_best(PDO $pdo, int $userId): ?int` — the Member's highest finished `score`, or null.
- **Revision 5 (Requirement 22):**
  - `ghost_next_eligible_at(PDO $pdo, int $userId): ?int` — `UNIX_TIMESTAMP(ended_at) + 86400` of the Member's latest paid session (`credits_awarded = 10`, `ended_at IS NOT NULL`), or null when there is none or the value is not above `UNIX_TIMESTAMP(NOW())`. Both sides of the comparison come from MySQL.
  - `ghost_status(PDO $pdo, ?int $userId): array` — returns `{guest: true}` for a Guest, otherwise `reward_eligible`, `cooldown_remaining_seconds`, `next_eligible_at_unix`, `reward_score` (100), `reward_credits` (10) and `personal_best`. Read-only.
  - `ghost_start()` and the `cooldown` branch of `ghost_finish()` add `next_eligible_at_unix` by calling the same helper. The reward rules and `ghost_reward_decision()` stay unchanged.

The idempotency key `quest_reward:<session id>` (Requirement 5.4) reuses `credit_apply()`'s existing idempotency-key replay path verbatim — no new replay logic is needed, which is exactly why Requirement 5.11 (rollback leaves the session open, safe to retry) falls out for free: `credit_apply()` already rolls back cleanly on any failure inside a caller-owned transaction, and `ghost_finish()` only marks `ended_at` in the same transaction as the payout, so a failed payout also undoes the "close the session" update.

### `api/lib/leaderboard_service.php` (new)

- `leaderboard_contributors(PDO $pdo, int $limit): array` — one query joining a per-user count of `xit_explainers` (`status = 'published'`, grouped by `creator_user_id`) with a per-user count of `xit_collab_requests` (`status = 'completed'`, counted once for `requester_user_id` and once for `creator_user_id` via `UNION ALL` + `GROUP BY`), computing `points = explainers * 2 + collabs`, filtering `points > 0` (Requirement 12.7), ordered by `points DESC, username ASC` (Requirement 12.8).
- `leaderboard_ghosts(PDO $pdo, int $limit): array` — one query over `xit_ghost_sessions` joined to `xit_users`, grouped by `user_id` to get each Member's Best_Run (`MAX(score)`, tie-break by earliest `ended_at` then lowest `id` — Requirement 12.11 uses a correlated "first qualifying row" pattern: group to find `best_score`, then join back to find the single row with that score and the earliest `ended_at`), filtering `ended_at IS NOT NULL AND score > 0` (Requirement 12.10), ordered by `best_score DESC, ended_at ASC, username ASC`.
- `leaderboard_rank_of(PDO $pdo, string $board, int $userId): ?array` — used only when the logged-in Member's row did not make the `limit`-bounded result set, to build the separate `me` row with their true rank (Requirement 12.12). Computed as `1 + COUNT(*)` of rows that rank strictly above them, using the same ordering as the main query.
- **Revision 5 (Requirement 22):** the ghosts query and `leaderboard_rank_of()` select `UNIX_TIMESTAMP(ended_at) AS ended_at_unix` of the Best_Run and cast it to `int` in PHP. The `date` string stays. The statement count stays independent of `$limit`. The contributors board is unchanged.
- Every query uses a prepared statement; `$limit` is bound as an integer parameter, not interpolated, and the query shape (number of prepared statements executed) does not change with `$limit`'s value (Requirement 12.14) — only the bound `LIMIT` value changes.
- No function here ever selects `xit_users.email` or any password/session column (Requirement 12.13).

### `api/lib/entry_types.php` (edit)

Add one line: `entry_type_register('quest_reward');` (Requirement 2.1), following the existing "Spec N: ..." comment convention used for `collab_freeze` etc.

### `api/lib/activity_service.php` (edit)

Add `'quest_reward'` to the `ACTIVITY_EVENT_TYPES` array (Requirement 2.2).

### `public/js/ghostbusters.js` (new)

Self-contained IIFE exposing `window.GhostBusters = { launch: function() {...}, isActive: function() {...} }`, matching the `window.Cards` / `window.Modal` convention. `launch()` takes no arguments in the follow-up and finds the Arena itself after navigation. `isActive()` is true during the Countdown and the Run. Responsibilities:

- **Revision 4 (Requirement 21), AMENDS the next two bullets:** `launch(fromPlayAgain)` runs the guards first (Run or Countdown active, Info_Box or another modal open, Leaderboard modal open: return at once). Then, if the Skip_Flag is set, it calls `beginPlay()` directly. Otherwise it calls `showInfoBox(fromPlayAgain)` on the current view and does nothing else. `beginPlay()` is the Start path: it switches to `#catalog` through `views.js` when another view is shown, waits for the First_Page_Grid cards, scrolls the grid into view, locks cards, pagination and filters, and starts the Countdown. The Start button calls `beginPlay()`. Cancel, Escape and close only remove the Info_Box, restore focus to `#ghost-sign` and return, so no navigation, scroll, lock, request or session ever happens. The no-card message from the bullet below applies inside `beginPlay()`. The HUD Ghosts stat shows `liveGhostCount + ' / 25'` (Requirement 21.13), updated on every spawn and Hit, and the Wave scheduler follows "Instant next Wave" in the Architecture section.
- **Launch_Sequence (follow-up), AMENDED by revision 4 (navigation, scroll and lock now happen in `beginPlay()` after Start):** `launch()` returns at once when a Run or Countdown is active or the Leaderboard modal is open. Otherwise it calls the existing view switch in `views.js` to show `#catalog`, waits for the First_Page_Grid to render, calls `scrollIntoView({ block: 'start', behavior })` on the grid (behavior `auto` under reduced motion, `smooth` otherwise) so the 6 cards are in the viewport, and then starts the Countdown. If the grid holds no card it shows the "needs at least one card" message and stops.
- **Info_Box (revision, Requirement 17), AMENDED by revision 4 (it opens on the current view before any navigation, and Start navigates):** before the navigation and the Countdown, `launch()` calls `showInfoBox(fromPlayAgain)`, which opens a `window.Modal` dialog with `role="dialog"`, `aria-modal="true"` and `aria-labelledby` on its title ("How to play"). Content is a short bullet list: click ghosts to bust them (+10); clicking anything else is a miss (-5); ghosts eat the cards bite by bite; a miss-click or the pointer near a feeding ghost scares it away; bust ghosts to restore bites (Requirement 19.22, no hide wording); reach 100 points for 10 credits, once per 24 hours, login needed; Stop & Save ends the run. Guests get the same bullets plus a one-line login note. Buttons are "Start" (default focus, begins the Countdown) and "Cancel" (aborts). Escape cancels and Tab stays inside the dialog (the `Modal` helper's focus trap, with a fallback trap in the engine if the helper lacks one). Cancel returns focus to `#ghost-sign`, removes the locks and sends no `start`. When opened from Play Again a compact checkbox "Don't show again this session" appears. If it is ticked when Start is clicked, `sessionStorage['gb_skip_info'] = '1'` is written inside a try/catch. When the flag is set, Play Again calls the Countdown directly. A `sessionStorage` failure falls back to always showing the box. Reduced motion: no open or close animation. All text is static or set with `textContent`. The box counts no score, spawns nothing and sends no request.
- **Card-eating (revision, Requirement 18), SUPERSEDED by Requirement 19:** the timer-based Eat_Scheduler, `eatIntervalFor(wave)`, the `eaten` stack, `nextEatAt`, `pickHidingCard()` and the hide, peek and dart behavior no longer exist. Ghost-driven eating is described in "Ghost-driven card eating (revision 2, Requirement 19)" in the Architecture section: a per-Ghost state machine (Glide, Seek, Eat, Flee), the 4-Bite card model written only by `setBites(card, n)`, `biteLog` for restore on Hit, Disturbance by Miss or pointer, `cleanupCards()` at Run end, and a reduced-motion path with jumps and instant bites. DOM and CSS hooks: `data-bites` (0 to 4), `gb-bite-1` to `gb-bite-4`, `gb-eaten`, `gb-restore-fx`, `gb-ghost-eating`, `gb-ghost-fleeing`. Ghosts have no hidden state, so no `z-index` or `pointer-events` hiding code remains.
- **Reward_Status_Line (revision 5, Requirement 22):** for a Member, `showInfoBox()` opens the box at once and starts `Api.get('ghost-quest', {action: 'status'})` in parallel. On success, if the box is still open (a token or flag checked on arrival), it appends a `<p class="gb-info-status">` below the bullets: eligible, "The 10-credit prize is available now: reach 100 points."; in cooldown, "You already won today's prize. You can win 10 credits again from <local date and time>." with the time formatted from `next_eligible_at_unix`. Guests keep the login note and send no status request. On failure the line is omitted silently, and Start stays enabled. End_Screen `cooldown` text uses `reward.next_eligible_at_unix` the same way, falling back to remaining time. The status call makes no write and must not delay the Countdown or `start`.
- **Short guest meter text (revision, Requirement 6.9):** the Reward_Meter label for Guests becomes "Log in to earn" (14 characters). The longer sentence appears only in the Info_Box and End_Screen. The Meter_Label element uses `max-width: 100%`, `overflow-wrap: anywhere`, and `overflow: hidden; text-overflow: ellipsis` with at most two lines (`-webkit-line-clamp: 2`), so nothing overflows the 168px panel.
- **Countdown (follow-up):** builds a `.gb-countdown` overlay with the number in a `.gb-countdown-num` element and a visually hidden `aria-live="polite"` region that receives each number. A `setTimeout` chain steps 3, 2, 1 at 1000 ms. Cards, pagination and the filter controls are locked from the first step. Escape (keydown on `document`), a `views.js` view change or a `MutationObserver` re-render of the Arena aborts: timers, overlay, listeners and locks are removed, no `start` is sent and no Ghost_Session exists. `visibilitychange` pauses the chain and resumes it with the remaining time of the current number. When the chain ends, the engine removes the overlay, calls `start` (Member), and only then sets Game_Time 0 and spawns Wave 1.
- **Live_Score_Tracker (follow-up):** a `.gb-score-tracker` element, `position: fixed` at the identical bottom-right position and size as the Ghost_Sign (same offsets, including the safe-area offsets at 600 px and narrower), mounted when play begins after the Countdown and removed on Run end. The sign is hidden during the launch and the Run, so the tracker takes its place. It holds only a large bare number, with no label element and no other text. The score function updates `numberNode.textContent` directly on every Hit and Miss. The tracker sits outside the `aria-live` announcer and has `aria-hidden="true"` (or an `aria-label` that is not announced on change), because the HUD and the announcer already carry the accessible Score, which is announced at most once per second or on wave events (Requirement 14.8).
- Reads the existing `.card-grid` (built by `cards.js`) as the Arena; does not re-render it.
- Mounts a HUD (`<div class="gb-hud">`) as a fixed, body-level vertical panel on the right side of the viewport (Requirements 6.5, 6.6, 6.14 to 6.18), so it takes no page-flow space and the Arena does not shift. Layout: `position: fixed; right: 12px; top: 50%` with `transform: translateY(-50%)` (or `top` below the navbar), width 150 to 180px, `max-height: calc(100vh - 2 * safe margin)` with `overflow: auto`, and a bottom reserve of about 120px so the panel stays above the bottom-right Live_Score_Tracker. Children stack top to bottom: Score, `X / 25`, Wave, Reward_Meter (label plus a compact horizontal track sized to the panel width), Stop & Save. The panel uses `pointer-events: none` and only `.gb-stop` uses `pointer-events: auto`, so ghosts and cards beside it stay clickable (the Hit/Miss handler still ignores clicks that land on the HUD). At 900px and below the panel shrinks (smaller type, about 120px wide) or becomes a compact top-right stack below the navbar, never covering the tracker. The `aria-live` announcer and notice are mounted as separate body-level siblings, outside the panel. Class names (`gb-hud`, `gb-stat`, `gb-meter`, `gb-stop`, `gb-announcer`) stay unchanged. Styles keep the Neo-Brutalist look and use no transitions under `prefers-reduced-motion`. It also mounts ghost elements as absolutely-positioned inline SVGs inside the Arena (Requirement 9.1), moved with CSS `transform` driven by `requestAnimationFrame` (Requirement 14.5).
- Runs the Wave spawner, movement, the Ghost state machine (Requirement 19), scoring and Haunt_Overload logic entirely client-side using the same formulas as `ghost_service.php`'s pure helpers (kept in sync by the shared design, not by shared code, since one is PHP and one is JS — the server only needs to be *at least as permissive* as the client, never more, which the +2s tolerance guarantees).
- Calls `Api.post('ghost-quest', {action: 'start'}, {})` when the Countdown ends and before spawning (Requirements 6.10, 16.4); on failure, falls back to a local Guest-style run (Requirement 6.11).
- Blocks card-open and pagination clicks while active by installing a single capturing `click` listener on the Arena/pager that calls `stopPropagation`/`preventDefault` before `cards.js`'s own listeners run, removed on Run end (Requirement 7.1-7.2, 7.5).
- Watches `document.visibilitychange` to pause/resume Game_Time (Requirement 8.6-8.7) and a `MutationObserver` on the Arena plus `Views`'s hash-change events to detect a catalog re-render or view switch, ending the Run as Stop & Save if either fires (Requirement 7.4).
- On Run end, calls `Api.post('ghost-quest', {action: 'finish'}, {...})` for a Member, opens the End_Screen via `window.Modal.open()`, and updates the header balance display the same way `ledger.js` already does after a credit-spending action.
- Honors `window.matchMedia('(prefers-reduced-motion: reduce)')` to swap gliding/shake animations for fades (Requirement 9.9).
- A `<div class="gb-announcer" aria-live="polite">` carries Score/Wave/Haunt_Overload announcements, updated at most once per second or on state-changing events only (never per frame), satisfying Requirement 14.8.

### `public/js/leaderboard.js` (new)

`window.Leaderboard = { open: function() {...} }`. Opens a `Modal` with two `role="tab"` buttons (Top Contributors / Top Ghost Busters), arrow-key navigation (Requirement 13.10), lazy-loads each tab's data once via `Api.get('ghost-quest', {action: 'leaderboard', board: ...})` (Requirement 13.5), and renders rows with `textContent` only (Requirement 13.9). Highlights `is_me` rows and appends the `me` row when present (Requirement 13.8). **Revision 5 (Requirement 22), Leaderboard_View column:** the Top Ghost Busters header "Date" becomes "When". Each cell shows `Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' })` of `new Date(ended_at_unix * 1000)`, with a `title` from a formatter using `dateStyle: 'full'`, `timeStyle: 'medium'` and `timeZoneName: 'short'`. (AMENDED by revision 6, Requirement 23.15 to 23.17: that tooltip combination throws a TypeError, so the tooltip uses `dateStyle: 'full'` with `timeStyle: 'long'`, or explicit fields, and each formatter is built in its own try/catch.) If `ended_at_unix` is not a finite number the cell shows the `date` string. Cells use `textContent`, and the `title` uses `setAttribute`. Formatter objects are created once per render.

Calls `GhostBusters`'s running-state flag (a small exported getter) to refuse opening while a Run is active is unnecessary in reverse — Requirement 13.12 is the other direction: `ghostbusters.js` checks whether the Leaderboard modal is open (via `Modal`'s stack, or a shared flag) before starting a Run from the End_Screen's "View Leaderboard" button, which explicitly closes the End_Screen first (Requirement 11.12), so no conflict exists in practice; this is a one-line mutual guard documented here for clarity.

### Ghost_Sign, navbar and styles (edit `public/index.html`, `public/js/views.js`, `public/css/styles.css`)

- **Follow-up supersedes the catalog-header button.** The catalog-header "Ghost Busters" launch button is removed from `public/index.html`. A single `<button type="button" id="ghost-sign" class="ghost-sign" aria-label="Play Ghost Busters">` is added once, outside any view container, so it exists on every view (Requirements 6.1-6.2). It holds an inline SVG ghost and the visible text "Ghost Busters". Its click handler calls `GhostBusters.launch()`.
- `views.js` wiring: the existing view switch exposes what the engine needs to show `#catalog`, and `views.js` toggles the sign's state from `GhostBusters.isActive()` through a small `Views` hook called by the engine on Countdown start, Run end and cancel, setting `hidden` or `aria-disabled="true"` while active and restoring it after (Requirement 6.15). The old show/hide code for the catalog-header button is removed.
- `styles.css`: `.ghost-sign` uses `position: fixed; right: 16px; bottom: 16px; z-index` above page content and below modals, Neo-Brutalist border and hard shadow, and a `ghost-float` keyframe animation using `transform` only. `@media (prefers-reduced-motion: reduce)` sets `animation: none`. `@media (max-width: 600px)` shrinks it to a compact size, hides the text label visually (the `aria-label` stays) and uses `right: max(8px, env(safe-area-inset-right))` and `bottom: max(8px, env(safe-area-inset-bottom))` so it covers little of the grid and pagination (Requirement 6.16). Added styles also cover `.gb-countdown`, `.gb-countdown-num` (with a reduced-motion fade instead of a scale pulse) and `.gb-score-tracker`, which shares the Ghost_Sign position and size (right and bottom offsets, safe-area offsets at 600 px and narrower) and has no label styling.
- **Revision styles:** `.gb-info` (Info_Box content: bullet list, button row, checkbox row, Neo-Brutalist borders), `.gb-eaten` (darkened or ghosted card with a bite-mark pseudo-element or empty-slot look, `pointer-events: none`), `.gb-restoring` (opacity fade-in) and `.gb-restore-fx` ("+restore" floating text), and the `.gb-meter` label overflow fix. Under `prefers-reduced-motion: reduce` the new rules have no transition or animation.
- **Revision 2 styles (Requirement 19):** `.gb-bite-1` to `.gb-bite-4` (a growing grey overlay and bite-mark pseudo-element on the card, driven by the class so it also works without JavaScript attribute selectors), `.gb-eaten` (now the 4-bite state: empty-slot look, descendants `visibility: hidden`, `pointer-events: none`), `.gb-ghost-eating` (feeding pose, ghost sits on the card), `.gb-ghost-fleeing` (lean and speed-line style). The hidden, peek and card-duck rules are removed. Under `prefers-reduced-motion: reduce` the new rules have no transition or animation.
- Cache busting: `styles.css`, `ghostbusters.js` and `views.js` get `?v=` bumped by 0.1 in `public/index.html` in the same change, and any other changed asset likewise (Requirement 15.8).
- Focus: when the End_Screen closes, focus returns to `#ghost-sign` (Requirement 11.13).
- A "Leaderboard" button is added to `.site-nav`, visible on every view (Requirement 13.1).
- **Revision 7 scroll fix (Requirement 24):** `beginCountdown()` used `grid.scrollIntoView({ block: 'start' })`, which put the grid's top edge at the viewport top, under the sticky `.site-header` (`position: sticky; top: 0; z-index: 20`), and the catalog could still shift after `views.js` calls `window.scrollTo(0, 0)` on a view change. A new helper `scrollArenaIntoView(instant)` in `ghostbusters.js` computes `target = max(0, window.scrollY + grid.getBoundingClientRect().top - headerHeight - 12)`, with `headerHeight` from the `.site-header` bounding rect (0 if absent), and calls `window.scrollTo` (smooth unless `prefers-reduced-motion: reduce`). `beginCountdown()` calls it once the grid holds its cards, and `beginPlay()` calls it again just before the Run starts in instant mode, scrolling only when the grid top is more than 4 px away from `headerHeight + 12`. No scroll happens during the Run. As a fallback for any remaining `scrollIntoView` catch path, `.card-grid` gets `scroll-margin-top: calc(var(--header-h, 72px) + 12px)`. Frontend only, verified by the existing manual checklist plus static checks in `tests/GhostSignMarkupTest.php`.
- **Revision 8 (Requirements 25 and 26):** `styles.css` gains `.gb-gameover` (full-screen dark overlay, thick Neo-Brutalist border, big hard-shadow title, fade-in and fade-out transitions), `.gb-gameover-out`, and `.gb-sound-toggle` (small square button with `pointer-events: auto`). Under `prefers-reduced-motion: reduce` both have no transition or animation. `index.html` adds `<script src="js/ghostsound.js?v=1.0" defer>` before `ghostbusters.js` and bumps `modal.js` 1 to 1.1, `ghostbusters.js` 2.1 to 2.2 and `styles.css` 10.8 to 10.9. `deploy/bundle-manifest.json` lists `public/js/ghostsound.js` in `include_override` next to the other Ghost Busters scripts.
- Original wiring, still valid for the navbar: script tags for `ghostbusters.js?v=1.0` and `leaderboard.js?v=1.0` are added to `index.html`; `styles.css`'s `?v=` is bumped per `structure.md`'s cache-busting rule.

## Data Models

### `xit_ghost_sessions` (new table, migration `006_ghost_sessions.sql`, mirrored in `schema.sql`)

| Column | Type | Notes |
| --- | --- | --- |
| `id` | `BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY` | |
| `user_id` | `INT UNSIGNED NULL` | `FOREIGN KEY ... REFERENCES xit_users(id) ON DELETE CASCADE`; NULL is never actually written by this spec's code path (Guests write no row), but the column stays nullable per Requirement 1.2 so a future direct-insert path or a cascaded-delete-safe default is not blocked. |
| `session_token` | `CHAR(64) NOT NULL` | `UNIQUE KEY`; validated as lowercase hex by the service before insert. |
| `score` | `SMALLINT UNSIGNED NOT NULL DEFAULT 0` | |
| `ghosts_busted` | `SMALLINT UNSIGNED NOT NULL DEFAULT 0` | |
| `misses` | `SMALLINT UNSIGNED NOT NULL DEFAULT 0` | |
| `max_wave` | `SMALLINT UNSIGNED NOT NULL DEFAULT 0` | |
| `credits_awarded` | `TINYINT UNSIGNED NOT NULL DEFAULT 0` | `CHECK (credits_awarded IN (0, 10))` (Requirement 1.4). |
| `started_at` | `DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP` | |
| `ended_at` | `DATETIME NULL DEFAULT NULL` | NULL while open (Requirement 1.5). |

Indexes:
- `UNIQUE KEY uq_ghost_sessions_token (session_token)` (Requirement 1.3).
- `KEY idx_ghost_sessions_user_ended (user_id, ended_at)` (Requirement 1.6 — Reward_Cooldown lookups: `WHERE user_id = ? AND ended_at IS NOT NULL AND credits_awarded = 10 ORDER BY ended_at DESC LIMIT 1`).
- `KEY idx_ghost_sessions_score (score DESC)` (Requirement 1.7 — leaderboard).

The migration follows the `005_reactions.sql` convention exactly: `CREATE TABLE IF NOT EXISTS`, `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci`, DDL only, safe to re-run (Requirement 1.8-1.9). `seed.sql` is not touched (Requirement 1.10).

### Ledger / activity additions (no schema change)

`quest_reward` is a new value in the existing `xit_credit_ledger.entry_type` VARCHAR(50) column and the existing `xit_activity_log.event_type` VARCHAR column — both are already free-form strings by design (per `sql/README.md`'s "Extensible values use VARCHAR rather than ENUM" rule), so Requirement 2.6 is satisfied with zero migration changes; only the two PHP registries (`entry_types.php`, `activity_service.php`) and the `ledger.js` label map change.

### API response shapes

```
StartResponse (Member):
  { session_token: string(64 hex), reward_eligible: bool, cooldown_remaining_seconds: int>=0,
    reward_score: 100, reward_credits: 10, personal_best: int|null }

StartResponse (Guest):
  { guest: true, session_token: null, reward_eligible: false, cooldown_remaining_seconds: 0,
    reward_score: 100, reward_credits: 10, personal_best: null }

FinishResponse:
  { score: int, ghosts_busted: int, misses: int, max_wave: int,
    personal_best: int, is_personal_best: bool,
    reward: { status: 'awarded'|'cooldown'|'not_reached'|'too_short',
              credits?: 10, balance?: int, cooldown_remaining_seconds?: int,
              next_eligible_at_unix?: int|null /* revision 5, cooldown only */ } }

StartResponse (Member), revision 5: adds next_eligible_at_unix: int|null.

StatusResponse (revision 5, GET action=status):
  Guest:  { guest: true }
  Member: { reward_eligible: bool, cooldown_remaining_seconds: int>=0, next_eligible_at_unix: int|null,
            reward_score: 100, reward_credits: 10, personal_best: int|null }

LeaderboardResponse (board=contributors):
  { board: 'contributors', rows: [{ rank: int, username: string, explainers: int, collabs: int, points: int, is_me?: bool }],
    me?: { rank: int, username: string, explainers: int, collabs: int, points: int } }

LeaderboardResponse (board=ghosts):
  { board: 'ghosts', rows: [{ rank: int, username: string, best_score: int, ghosts_busted: int, date: string, ended_at_unix: int, is_me?: bool }],
    me?: { rank: int, username: string, best_score: int, ghosts_busted: int, date: string, ended_at_unix: int } }
  (ended_at_unix added by revision 5; `date` kept for backward compatibility)
```

## Correctness Properties

*A property is a characteristic or behavior that should hold true across all valid executions of a system—essentially, a formal statement about what the system should do. Properties serve as the bridge between human-readable specifications and machine-verifiable correctness guarantees.*

The prework above found several groups of acceptance criteria that reduce to the same underlying pure function (for example, the Reward_Cooldown boundary in Requirements 3.4/3.5 is the same decision evaluated again inside the Requirement 5.1/5.6-5.8 "reward decision" function, and the Wave-schedule bound of Requirement 4.8 is the identical formula behind Requirements 8.1-8.2). The properties below consolidate those duplicates into one property each, per the Property Reflection step, so every property provides unique validation value.

### Property 1: Score bound acceptance

*For all* non-negative integers `ghosts_busted`, `misses` and `score`, `ghost_validate_result()`'s score check accepts `score` if and only if `score` is a multiple of 5 and `max(0, ghosts_busted * 10 - misses * 5) <= score <= ghosts_busted * 10`.

**Validates: Requirements 4.7, 10.1, 10.2**

### Property 2: Human-speed ceiling (REPLACED by revision 4; formerly the Wave-schedule spawn ceiling)

*For all* non-negative elapsed seconds `t`, `ghost_human_bust_ceiling(t)` equals `floor(3 * t) + 2`; and *for all* non-negative integers `ghosts_busted` with otherwise valid score, `misses` and `max_wave` values, `ghost_validate_result()` rejects the result whenever `ghosts_busted > floor(3 * t) + 2` and does not reject it for the busted count whenever `ghosts_busted <= floor(3 * t) + 2` (no fixed total cap, so a `ghosts_busted` above 25 is accepted when the ceiling allows it and the click-rate ceiling holds).

**Validates: Requirements 21.8, 21.9**

### Property 3: Max-wave range acceptance (REPLACED by revision 4)

*For all* non-negative elapsed seconds `t`, non-negative integers `ghosts_busted` and non-negative integers `max_wave`, the max-wave rule of `ghost_validate_result()` accepts `max_wave` if and only if `1 <= max_wave <= floor((t + 2) / 10) + 1 + W(ghosts_busted)`, where `W(b)` is `ghost_waves_clearable(b)`. The earlier bound `floor((t + 2) / 10) + 1` is the special case `W = 0`, which holds for `ghosts_busted` below 2.

**Validates: Requirements 21.10**

### Property 4: Click-rate ceiling

*For all* non-negative elapsed seconds `t` and non-negative integers `ghosts_busted`, `misses`, `ghost_validate_result()` rejects the result whenever `ghosts_busted + misses > 8 * t + 8`, regardless of whether Properties 1-3 would otherwise accept it.

**Validates: Requirements 4.10**

### Property 5: Reward decision function

*For all* combinations of final `score`, elapsed seconds `t`, and seconds-since-last-reward `s` (or no prior reward), `ghost_reward_decision(score, t, s)` returns `awarded` if and only if `score >= 100 AND t >= 5 AND (s is null OR s >= 86400)`; otherwise it returns exactly one of `too_short` (when `t < 5`), `not_reached` (when `t >= 5 AND score < 100`), or `cooldown` (when `t >= 5 AND score >= 100 AND s < 86400`), and the three rejection statuses are mutually exclusive and exhaustive of the non-`awarded` cases.

**Validates: Requirements 3.4, 3.5, 5.1, 5.5, 5.6, 5.7, 5.8**

### Property 6: Reward payout idempotency

*For all* Ghost_Session ids, calling `ghost_pay_reward()` for that session id more than once (sequentially) results in exactly one `xit_credit_ledger` row with entry type `quest_reward` and reference id equal to the session id, exactly one wallet credit of +10, and exactly one `xit_activity_log` row with event type `quest_reward`; every call after the first returns the same ledger entry unchanged.

**Validates: Requirements 2.3, 2.4, 5.4**

### Property 7: Concurrent payout reconciliation

*For all* pairs of concurrent `finish` requests carrying a result that qualifies for a Quest_Reward for the same Member, at most one request pays the reward, and after both requests complete, `xit_wallets.balance` equals the sum of that Member's `xit_credit_ledger.amount` rows.

**Validates: Requirements 5.3, 5.12**

### Property 8: Contributor points formula

*For all* sets of Published_Explainer counts and Approved_Collab participations per Member, `leaderboard_contributors()` returns, for each Member with `points > 0`, a row where `points = explainers * 2 + collabs`, and for any Approved_Collab, both the requester and the creator each contribute exactly 1 to their own respective `collabs` count.

**Validates: Requirements 12.5, 12.6, 12.7**

### Property 9: Contributors ranking order

*For all* sets of contributor rows with assigned `points` and `username` values, `leaderboard_contributors()` returns them ordered such that `points` is non-increasing, and for any two adjacent rows with equal `points`, `username` is non-decreasing (case-sensitive ASCII order).

**Validates: Requirements 12.8**

### Property 10: Best-run selection and ghosts ranking order

*For all* sets of a Member's finished Ghost_Sessions with `score > 0`, the Member's Best_Run is the session with the highest `score`, breaking ties by the earliest `ended_at` and then the lowest `id`; and *for all* sets of Members' Best_Runs, `leaderboard_ghosts()` returns them ordered such that `best_score` is non-increasing, ties broken by non-decreasing `ended_at`, and further ties broken by non-decreasing `username`.

**Validates: Requirements 12.9, 12.10, 12.11**

### Property 11: Personal rank and "me" row placement

*For all* true ranks `r` and result-set sizes `limit`, when a logged-in Member's true rank is less than or equal to `limit`, their row appears among the returned rows with `is_me` true and no separate `me` row is returned; when their true rank exceeds `limit`, no returned row has `is_me` true for them and a separate `me` row is returned carrying their correct true rank.

**Validates: Requirements 12.12**

### Property 12: Leaderboard row shape never leaks identity fields

*For all* generated backing data for either board, every row and the `me` row returned by the `leaderboard` action contains only the documented keys (`rank`, `username`, and the board's own numeric/date fields, plus the optional `is_me`), and never contains an `email`, `user_id`, `password_hash`, or `session_token` key. AMENDED by revision 5: on the ghosts board the allowed keys are `rank`, `username`, `best_score`, `ghosts_busted`, `date`, `ended_at_unix` (an int) and `is_me`, and the contributors board keys are unchanged.

**Validates: Requirements 12.13, 22.1, 22.3**

### Property 13: Waves clearable by busts (added by revision 4)

*For all* non-negative integers `b`, `w = ghost_waves_clearable(b)` satisfies `w * (w + 3) / 2 <= b < (w + 1) * (w + 4) / 2`, and `ghost_waves_clearable` is non-decreasing in `b`, with `ghost_waves_clearable(0) = 0`, `ghost_waves_clearable(2) = 1`, `ghost_waves_clearable(5) = 2` and `ghost_waves_clearable(9) = 3`.

**Validates: Requirements 21.10**

### Property 14: Next-eligible time agrees with the cooldown (added by revision 5)

*For all* Members with any set of finished Ghost_Sessions (paid and unpaid, with `ended_at` at random ages from 0 to 3 days), `ghost_next_eligible_at()` returns null exactly when `ghost_reward_cooldown_remaining()` is 0, and otherwise returns a value equal to the database's current Unix time plus `ghost_reward_cooldown_remaining()`, within 1 second.

**Validates: Requirements 22.10, 22.11**

## Error Handling

| Condition | HTTP status | Response | Notes |
| --- | --- | --- | --- |
| `start`/`finish` with wrong HTTP method | 405 | `{ok:false, error:"Method not allowed"}` | Checked before any session or DB work, same as `collabs.php`. |
| `leaderboard` with wrong HTTP method | 405 | same shape | |
| `status` with wrong HTTP method | 405 | same shape | Revision 5. Guests get 200 `{guest: true}`, never 401. A failed status call makes the Info_Box omit the status line and nothing else. |
| `finish` with non-JSON content type | 415 | `{ok:false, error:"Content-Type must be application/json"}` | Reuses `explainers_require_json()`. |
| `finish` body over 4096 bytes | 413 | `{ok:false, error:"Request body too large"}` | Reuses the `explainers_read_body()` pattern. |
| `finish` with malformed/out-of-range fields | 422 | `{ok:false, error:"Invalid request"}` | Generic message; no field-level detail leaked. |
| `finish` with no session | 401 | `{ok:false, error:"Sign in required"}` | Nothing is written. |
| `finish` with unknown/foreign `session_token` | 404 | `{ok:false, error:"Session not found"}` | Generic message; does not reveal whether the token exists for another user. |
| `finish` on an already-closed session | 409 | `{ok:false, error:"This run has already been submitted"}` | No row changes. |
| `finish` result fails `ghost_validate_result()` | 422 | `{ok:false, error:"Result could not be verified"}` | Session stays open; the client may retry with the same token (Requirement 11.10 retries the same submission, which will fail again unless the stored session's elapsed time has grown, which only helps). |
| `start` rate limit exceeded | 429 | `{ok:false, error:"Too many starts, try again shortly"}` | Nothing written, per Requirement 3.9. |
| `leaderboard` with invalid `board` | 422 | `{ok:false, error:"board must be contributors or ghosts"}` | |
| `leaderboard` with out-of-range `limit` | 422 | same shape | Clamped error rather than silently clamped value, to match the explicit 1-50 contract. |
| Payout transaction failure (DB error inside `credit_apply`/`activity_record`) | 500 | `{ok:false, error:"Something went wrong, please try again"}` | Transaction rolls back as a whole; session stays open (`ended_at` still NULL) so the client's Retry button (Requirement 11.10) resubmits safely. Internal detail logged to `logs/log.txt` via the existing `app_log.php` helper, without secrets. |
| Any unexpected `Throwable` reaching the endpoint | 500 | generic envelope error | Caught by `envelope_handle()`, same as every other endpoint. |

Validation always happens before any write: `ghost_finish()` runs `ghost_validate_result()` strictly before opening the transaction that updates the session and pays the reward, so a 422 never leaves a partial write (mirrors `credit_apply()`'s "validate everything before touching the database" convention).

## Testing Strategy

**Unit tests** (PHPUnit, following the existing `tests/` naming convention, one file per concern):

- `GhostServiceScoreBoundsTest` — example/edge cases for Property 1 at the exact boundaries (`score` one above/below the bound, `score` not a multiple of 5, `ghosts_busted = 0`).
- `GhostServiceWaveScheduleTest` — example cases for Property 2 at wave boundaries (`t = 0, 9.999, 10, 19.999, 20`) and the 25-ghost cap.
- `GhostServiceMaxWaveTest` — example cases for Property 3 boundaries.
- `GhostServiceClickRateTest` — example cases for Property 4 boundaries (`t = 0`, exactly at the ceiling, one over).
- `GhostServiceRewardDecisionTest` — example cases for Property 5's four branches, including the exact 86400-second cooldown boundary (`s = 86399` vs `s = 86400`) and the exact 5-second too-short boundary.
- `GhostStartEndpointTest` — Member start (session row created, token shape, rate limit), Guest start (no row written, `guest: true`), stale-session cleanup (Requirement 3.10), rate-limit 429 (Requirement 3.9).
- `GhostFinishEndpointTest` — auth/ownership/already-closed guards (401/404/409), request shape validation (415/413/422), ignoring a client-supplied user id (Requirement 4.14 and 3.7).
- `GhostFinishEndpointDbTest` (db group) — a full valid submission end to end: session closes, reward paid or withheld per status, response shape.
- `LeaderboardEndpointTest` — method/shape validation (405/422), no-login-required (Requirement 12.4), zero write to wallet/ledger (Requirement 12.15).
- `LeaderboardQueryCountTest` — asserts a fixed number of prepared statements executes for `limit=1` and `limit=50` (Requirement 12.14).
- `MigrationGhostSessionsIdempotencyTest` — mirrors `MigrationIdempotencyTest`: running migration 006 twice is a no-op, and `schema.sql` creates the identical table (Requirement 15.4).
- `SqlReadmeGhostQuestWordingTest` or a lint assertion — confirms `sql/README.md` no longer contains `ghost_quest_bonus` and lists migration 006 (Requirement 15.5); can be a simple string-contains/not-contains unit test similar to `SqlLintTest`.

**Property-based tests** (Eris, minimum 100 iterations each, tagged with the design property they verify, following the `SceneTimingTest.php` / `CreditServiceProperty*Test.php` convention of one PBT per correctness property):

- `GhostServiceScoreBoundsPropertyTest` — **Feature: 04-leaderboard-and-ghost-busters, Property 1: Score bound acceptance**. Generates random non-negative `ghosts_busted`, `misses`, and candidate `score` values (including values deliberately constructed to be multiples of 5 and not) and asserts `ghost_validate_result()`'s score branch matches the formula exactly.
- `GhostServiceWaveSchedulePropertyTest` — **Feature: 04-leaderboard-and-ghost-busters, Property 2: Wave-schedule spawn ceiling**. Generates random non-negative elapsed seconds and compares `ghost_max_spawnable()` against a brute-force simulation of the wave schedule (sum waves while `wave_start <= t + 2`, capped at 25).
- `GhostServiceMaxWavePropertyTest` — **Feature: 04-leaderboard-and-ghost-busters, Property 3: Max-wave range acceptance**. Generates random elapsed seconds and `max_wave` candidates and checks acceptance against `floor((t+2)/10)+1`.
- `GhostServiceClickRatePropertyTest` — **Feature: 04-leaderboard-and-ghost-busters, Property 4: Click-rate ceiling**. Generates random elapsed seconds, `ghosts_busted`, and `misses`, and asserts rejection exactly when the sum exceeds `8t + 8`.
- `GhostServiceRewardDecisionPropertyTest` — **Feature: 04-leaderboard-and-ghost-busters, Property 5: Reward decision function**. Generates random `score`, elapsed seconds, and nullable seconds-since-last-reward, and asserts the returned status matches the four-way branch exactly once per input (mutual exclusivity).
- `GhostServiceRewardIdempotencyPropertyTest` (db group) — **Feature: 04-leaderboard-and-ghost-busters, Property 6: Reward payout idempotency**. For randomly generated session ids and repeat-call counts (2-5), asserts exactly one ledger row, one wallet credit, and one activity row result, using the real `credit_apply()`/`activity_record()` path inside a rolled-back test transaction (same harness as `CreditTestCase`).
- `GhostConcurrentPayoutPropertyTest` (db, live-process group, mirrors `CreditConcurrencyTest`/`CreditConcurrencyWorker`) — **Feature: 04-leaderboard-and-ghost-busters, Property 7: Concurrent payout reconciliation**. Spawns two worker processes finishing a qualifying run for the same Member at random small delays, asserts at most one payout and that `credit_reconcile()` balances afterward, repeated across many randomized delay values.
- `LeaderboardContributorsFormulaPropertyTest` (db group) — **Feature: 04-leaderboard-and-ghost-busters, Property 8: Contributor points formula**. Generates random counts of published explainers and completed collab requests (varying which side is requester vs. creator) per synthetic user, seeds the tables, and asserts the returned `points` formula and per-side collab crediting.
- `LeaderboardContributorsOrderPropertyTest` (db group) — **Feature: 04-leaderboard-and-ghost-busters, Property 9: Contributors ranking order**. Generates random (username, points) sets, seeds them, and asserts the returned order satisfies the sort invariant.
- `LeaderboardGhostsBestRunPropertyTest` (db group) — **Feature: 04-leaderboard-and-ghost-busters, Property 10: Best-run selection and ghosts ranking order**. Generates random sets of finished sessions per user (including score ties and `ended_at` ties) and asserts both the Best_Run choice and the overall board order.
- `LeaderboardMeRowPropertyTest` (db group) — **Feature: 04-leaderboard-and-ghost-busters, Property 11: Personal rank and "me" row placement**. Generates random true ranks and `limit` values and asserts the inline-vs-separate-`me`-row behavior.
- `LeaderboardRowShapePropertyTest` (db group) — **Feature: 04-leaderboard-and-ghost-busters, Property 12: Leaderboard row shape never leaks identity fields**. Generates random backing data (including users with emails containing adversarial substrings) and asserts the returned row key sets never include a disallowed key.

**Follow-up (Requirements 6.1-6.18, 7.6-7.7, 16):** the Ghost_Sign, Countdown and Live_Score_Tracker are DOM and timing behavior with no pure function to quantify over, so no new properties are added and Properties 1-12 are unchanged. The server code and its tests are untouched. The project has no JS test harness, so these changes are verified by a manual checklist: sign visible on every view and hidden or disabled during Countdown and Run; click scrolls the 6-card First_Page_Grid into view; 3, 2, 1 shown and announced; Network tab shows no `start` request until the Countdown ends; Escape and view change during the Countdown leave no request and no `xit_ghost_sessions` row; Live_Score_Tracker appears at the sign's bottom-right spot as a bare number with no label once play begins, stays in view while scrolling and updates on each Hit and Miss; reduced-motion removes the float animation; mobile layout at 375 px width leaves the grid usable. Existing PHP tests are re-run unchanged to confirm no regression.

**Revision (Requirements 6.9, 6.19, 9.10-9.11, 17, 18):** the Info_Box, short guest label and card eating are DOM and timing behavior, so no new properties are added and Properties 1-12 are unchanged. `tests/GhostSignMarkupTest.php` gains static string checks for the new CSS selectors and cache-bust floors. Manual checklist:
- Ghost_Sign click shows the Info_Box after the grid scrolls into view and before the 3, 2, 1 Countdown. Network tab shows no `start` request until the Countdown ends.
- Bullets match Requirement 17.2. A Guest also sees the login note.
- Focus lands on Start, Tab stays inside the box, Escape and Cancel abort with no request and no `xit_ghost_sessions` row, and focus returns to the Ghost_Sign.
- Screen reader announces a dialog with a name. Reduced motion shows no open or close animation.
- Play Again shows the box with the "Don't show again this session" checkbox. After ticking it and clicking Start, the next Play Again skips the box. A new browser session shows it again. Blocking `sessionStorage` does not throw.
- Guest HUD meter reads "Log in to earn" and stays inside the 168px panel at desktop and 375px widths, including with long translated or zoomed text.
- (Superseded by revision 2 checklist below) The timer-based one-card-at-a-time eating no longer exists.
- (Superseded by revision 2 checklist below) Ghosts never hide, peek or dart.
- (Superseded by revision 2 checklist below) A Hit now restores one Bite, not a whole card.
- Stop & Save, Haunt_Overload and a view change all restore every card at once before the End_Screen opens, with no leftover `gb-eaten`, `gb-restoring` or `aria-hidden`. Tab reaches every card after the run.
- Hiding the tab pauses the eat timer. Reduced motion applies and removes the eaten look instantly.

**Revision 2 (Requirement 19), ghost-driven eating:** DOM and timing behavior, so no new properties are added and Properties 1-12 are unchanged. Manual checklist:
- At run start every card has `data-bites` 0 (or none) and no `gb-bite-*` class. Ghosts spawn already flying toward cards. No card changes by itself without a ghost on it.
- A ghost reaches its target, sits on the card in the feeding pose, and the card's `data-bites` rises 1 to 4 about every 1 to 2 seconds, with a growing bitten overlay (`gb-bite-1` to `gb-bite-4`). At 4 the card gets `gb-eaten` and the ghost picks another card.
- Target choice: with 2 ghosts and several intact cards, ghosts go to different cards (fewest ghosts first, nearest first). Ghosts on the same card eat it faster.
- Ghosts never hide, peek or dart. No Hidden_Ghost state, no `z-index` or `pointer-events` change on ghosts. A ghost is clickable while gliding, seeking, feeding and fleeing.
- A Miss within 150 px of a feeding ghost makes it run for about 1.5 to 2.5 s, faster than its glide, then pick a new card. A Miss farther away or near a seeking ghost does nothing to it. Entering a feeding ghost's 60 px radius with the pointer scares it once, and a resting pointer does not repeat it.
- Hitting a fleeing ghost works: +10, pop, and it is removed.
- A Hit restores exactly one Bite of the most recently bitten card (data-bites minus 1, `gb-eaten` removed if it was 4) with a "+restore" cue. A Hit on a feeding ghost stops its bites. A Hit with no bites consumed shows no cue.
- Let every card be eaten: grid slots stay in place, ghosts glide without errors, and the run continues until 25 ghosts or Stop & Save. Restoring a bite sends gliding ghosts to the card again.
- Fully eaten cards cannot be reached by Tab and are not announced (`visibility: hidden` on the content). Score, +10, Miss -5, 100-point reward, wave counts (2, 3, 4...), HUD, guest label and Live_Score_Tracker behave as before.
- Stop & Save, Haunt_Overload and a view change remove `data-bites`, `gb-bite-*`, `gb-eaten`, `gb-restoring` and `aria-hidden` from every card before the End_Screen opens. Tab reaches every card after the run.
- Hiding the tab pauses bite and flee timers. With reduced motion ghosts jump, bites change instantly and a disturbed ghost jumps to a new card with no flee animation.
- Info_Box bullets mention bite-by-bite eating, scaring by miss-click or pointer, and restoring bites, with no "hide" wording.

**Revision 3 (Requirement 20), travel fade and approach dash:** timing and DOM behavior, so no new properties are added and Properties 1-12 are unchanged. `GhostSignMarkupTest.php` gains static checks for the `gb-ghost-faded` and `gb-ghost-dashing` classes in both files and the new version floors (10.6 and 1.6). Manual checklist:
- A travelling (Seek or Glide) ghost fades to near-invisible (about 0.12) for roughly 1 s, then fades back in, at most once every 3 to 5 s of travel. Eating, fleeing and dashing ghosts never fade, and a fade ends at once when a ghost starts eating.
- Clicking a faded ghost scores +10 as a normal Hit. Faded ghosts stay `aria-hidden` and nothing is announced.
- Moving the mouse to within 120 px of a travelling ghost makes it dash directly away at about 2 to 2.5 times its speed for 0.6 to 0.9 s, bouncing off the Arena walls, with the `gb-ghost-dashing` look. It then resumes (a seeking ghost heads to its card again). A pointer resting inside the radius does not repeat the dash, and the same ghost does not dash again within 1.2 s.
- A dashing ghost is fully visible and clickable. The existing 60 px and 150 px scare of a feeding ghost still makes it flee.
- Touch input triggers no dash. Hiding the tab pauses fade, dash and cooldown timers.
- With reduced motion the fade is an instant opacity change and the dash is a single short jump away from the pointer.
- Stop & Save, Haunt_Overload and a view change remove `gb-ghost-faded` and `gb-ghost-dashing` from every ghost. The Info_Box shows one extra bullet that ghosts fade out and dodge the mouse but can still be clicked.

**Revision 5 (Requirement 22), local time and next-reward time:** `LeaderboardRowShapePropertyTest` (Property 12) now allows `ended_at_unix` as an int on ghosts rows. `GhostNextEligiblePropertyTest` (db group) covers **Feature: 04-leaderboard-and-ghost-busters, Property 14: Next-eligible time agrees with the cooldown**, with unit cases for no paid session, the 86399 and 86400 second boundaries and an unpaid recent session. `GhostStatusEndpointTest` covers 405, the Guest shape, the Member shape, no `xit_ghost_sessions` row and no wallet or ledger change, and ignoring a client user id. `GhostFinishEndpointDbTest` asserts `next_eligible_at_unix` in the `cooldown` reward. `GhostSignMarkupTest` raises the `?v=` floors for `leaderboard.js` and `ghostbusters.js`. Manual checklist: the "When" column shows the local date and time and the tooltip shows the full time with a zone name, also after changing the OS time zone; the Info_Box of a Member who is eligible shows the "available now" line; a Member in cooldown sees the local "from" time that matches the End_Screen text; blocking the status request leaves the box working without a line; a Guest sees only the login note; the status call leaves no `xit_ghost_sessions` row.

**Revision 8 (Requirements 25 and 26), game over screen and sound:** frontend only, so no new properties are added and Properties 1-14 are unchanged. `GhostSignMarkupTest` gains static checks: the `?v=` floors (`modal.js` 1.1, `ghostbusters.js` 2.2, `styles.css` 10.9, `ghostsound.js` 1.0); the `ghostsound.js` script tag appears before `ghostbusters.js`; `styles.css` defines `gb-gameover` and `gb-sound-toggle`; `ghostbusters.js` passes `dismissOnBackdrop: false` for the End_Screen and `modal.js` reads `dismissOnBackdrop`; `ghostsound.js` contains no `fetch`, `XMLHttpRequest` or `new Audio(` with a URL; the Info_Box bullets stay in ascending length and include "Turn sound on for spooky effects." Manual checklist:
- End a Run by Haunt_Overload while clicking fast: the "GAME OVER" overlay with "Haunt Overload! 25 ghosts took over." and the final Score shows for about 1.6 s, clicks do nothing, then the End_Screen opens and stays open. Clicking the backdrop of the End_Screen does not close it. X, Escape and the buttons close it.
- Stop & Save shows "You stopped the run." Another end reason shows "Run ended."
- Escape skips the overlay at once. A click before 600 ms is ignored, a click after 600 ms skips it.
- The End_Screen buttons ignore a click in the first 500 ms. The title reads "Game over: Haunt Overload!" or "Game over: Run saved".
- The Network tab shows the `finish` request starting when the Run ends, not after the overlay. Reduced motion shows the overlay with no animation for the same time.
- Other modals (video player, collab form, leaderboard) still close on a backdrop click.
- Sound: nothing plays before Start. Ticks 3, 2, 1 and a higher "go" tone play, then ambience and "Let the haunting begin...". Hit, miss, bite, eaten, wave and overload sounds match the descriptions, bites are not noisier than one per 250 ms, and voice lines never overlap. Hit lines come at most every 6 s. A miss streak of 3 speaks the laugh line.
- The HUD speaker button and the Info_Box "Sound" checkbox mute everything at once, show the right label and `aria-pressed`, and survive a page reload through `xit_gb_sound`. The speaker button is clickable while the rest of the HUD is not.
- Hiding the tab fades out the ambience and returns it when visible. Stop & Save, view change and cancel leave no sound or speech. The Network tab shows no audio request. With Web Audio or `speechSynthesis` removed, the game runs silently.

**Revision 9 (Requirement 27), checklist and static checks:** frontend only, so no new properties. The revision 8 items above that mention the Info_Box "Sound" checkbox, the "Turn sound on for spooky effects." bullet, and Escape closing the End_Screen are SUPERSEDED by the items below. `GhostSignMarkupTest` is updated as listed in tasks 35.5. Manual checklist:
- Wave 1 says "Wave 1... they are hungry." Waves 2 and later say only "Wave 2.", "Wave 3." and so on, with the same voice. The wave whoosh plays on every Wave.
- The speaker button is the first item of the right HUD panel, above Score, right-aligned in its own row. It toggles `aria-pressed` and the "Sound on" / "Sound off" label, survives a reload through `xit_gb_sound`, and is clickable while the rest of the HUD is not.
- The How to play box has the rules list, the guest note or reward callout, and Cancel and Start only. It has no checkbox. The sound bullet reads "Use the speaker button to mute sound." and the bullets are still shortest first.
- Set `xit_gb_skip_info` by hand in `sessionStorage`, reload, click the Ghost_Sign: the box still opens, and the key is gone after load. Play Again always opens the box.
- On the End_Screen, Escape and a backdrop click do nothing. The X button, Play Again, View Leaderboard, Retry and Sign In / OK close it. Tab and Shift+Tab stay inside it.
- Press Escape on the GAME OVER overlay: the overlay closes and the End_Screen opens and stays open (the same key press does not close it). The 500 ms button guard still ignores early clicks.
- Other modals (video player, collab form, leaderboard) still close on Escape and on a backdrop click.

Tests tagged `db` require `TEST_DB_DSN` per the existing `CreditTestCase`/`bootstrap.php` convention; pure-function property tests (1-5) need no database and run under `composer test:nodb`.

**Why PBT applies here**: `ghost_validate_result()`, `ghost_max_spawnable()`, `ghost_max_wave_for()`, `ghost_reward_decision()`, and the leaderboard ranking/formatting functions are pure (or effectively pure, reading only generated rows) functions over a large numeric input space, which is exactly where property-based testing earns its cost (per the workflow's PBT guidance). The UI/animation/DOM requirements (Requirements 6-11, 13 minus the leaderboard query itself) are excluded from PBT for the same reason snapshot/example tests are preferred for rendering logic elsewhere in this codebase — there is no pure function to quantify over, only DOM state that this project's test suite does not exercise (no existing JS test harness; `public/js/*.js` is verified by convention and manual QA like prior specs).
