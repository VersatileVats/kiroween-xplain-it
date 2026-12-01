# Requirements Document

## Introduction

Spec 04 is the fourth and final spec of xplain it!. It adds two things: **Ghost Busters**, a live mini-game played on top of the catalog's 6-card grid, and a public **Leaderboard** with two tabs.

Ghost Busters is the Side Quest that `product.md` left deferred. A player launches it from the floating Ghost_Sign, sees a 3-second countdown over the catalog, and then ghosts spawn in escalating waves and glide over the cards, and the player clicks visible ghosts to banish them. A logged-in Member who reaches 100 points earns +10 credits at most once every 24 hours. Replays are unlimited and cost nothing. Guests play locally with no database row.

The Leaderboard is pure recognition. **Top Contributors** ranks Members by published explainers and approved collabs. **Top Ghost Busters** ranks Members by their best single run. Neither tab pays anything. The daily top-contributor CRON payout was removed, so this spec adds no CRON script.

The spec builds on `01-catalog-and-search`, `02-landing-and-generator`, `02b-video-search-and-studio`, `02c-illustrated-scene-video`, `03-collab-and-activity`, `05-reactions` and `user-onboarding-and-login`. Search, generation, collab, reactions, credit math and email behavior stay as they are, apart from the additive changes listed here.

## Glossary

- **Ghost_Busters**: the live-grid mini-game defined by this spec.
- **Run**: one play of Ghost_Busters, from Start to End_Screen.
- **Game_Engine**: the browser script `public/js/ghostbusters.js` that runs a Run.
- **Arena**: the `.card-grid` container that holds the catalog's cards while a Run is active.
- **Ghost**: one animated SVG/CSS enemy inside the Arena.
- **Visible_Ghost**: a Ghost that accepts clicks. Since Requirement 19 every Ghost is a Visible_Ghost at all times, including while it feeds or flees.
- **Hidden_Ghost**: SUPERSEDED by Requirement 19. A Ghost that ducks behind a card no longer exists. The term is kept only so that superseded criteria stay readable.
- **Active_Ghosts**: the number of Ghosts in the Arena, Visible and Hidden together.
- **Wave**: a spawn event. Wave `k` (k = 1, 2, 3, ...) happens at `(k - 1) * 10` seconds of game time and spawns `k + 1` Ghosts.
- **Game_Time**: elapsed Run time that stops while the browser tab is hidden or the Run is paused by the engine.
- **HUD**: the compact vertical panel fixed on the right side of the viewport during a Run, stacked top to bottom: Score, Active_Ghosts (X / 25), Wave number, Reward_Meter and the Stop & Save button.
- **Reward_Meter**: the HUD element that shows progress toward 100 points, or "Daily Reward Claimed".
- **Haunt_Overload**: the game-over state reached when Active_Ghosts reaches 25.
- **Hit**: a click on a Visible_Ghost. A Hit is worth +10 points.
- **Miss**: a click inside the Arena that does not land on a Visible_Ghost. A Miss costs 5 points, and the Score never goes below 0.
- **Score**: the points the Game_Engine shows during a Run.
- **Ghosts_Busted**: the number of Hits in a Run.
- **Misses**: the number of Miss events in a Run, counted even when the Score is already 0.
- **Max_Wave**: the highest Wave number that has spawned in a Run.
- **End_Screen**: the modal shown when a Run ends by Haunt_Overload or Stop & Save.
- **Quest_Reward**: the +10 credit payout, recorded in `xit_credit_ledger` with entry type `quest_reward`.
- **Reward_Threshold**: a final Score of 100 or more.
- **Reward_Cooldown**: 24 hours (86400 seconds) after a Member's last Quest_Reward, counted from `ended_at` of the rewarded Run.
- **Ghost_Session**: one row in `xit_ghost_sessions`.
- **Session_Token**: the random 64-character hex string issued at start, which proves a finish request belongs to that Ghost_Session.
- **Quest_Endpoint**: `api/ghost-quest.php`, with actions `start`, `finish` and `leaderboard`.
- **Ghost_Service**: `api/lib/ghost_service.php`, which holds Ghost_Session, validation and payout logic.
- **Leaderboard_Service**: `api/lib/leaderboard_service.php`, which holds the ranking queries.
- **Leaderboard_View**: the browser script `public/js/leaderboard.js` and the modal it opens.
- **Top_Contributors**: the leaderboard tab ranked by Contributor_Points.
- **Contributor_Points**: 2 points per Published_Explainer the Member created plus 1 point per Approved_Collab the Member took part in.
- **Published_Explainer**: an `xit_explainers` row with `status = 'published'`.
- **Approved_Collab**: an `xit_collab_requests` row with `status = 'completed'`. The Member who requested it and the Member who created the explainer each take part.
- **Top_Ghost_Busters**: the leaderboard tab ranked by each Member's highest single-run Score.
- **Best_Run**: a Member's finished Ghost_Session with the highest `score`. Ties go to the earlier `ended_at`, then the lower `id`.
- **Member**: a logged-in user with a verified email.
- **Guest**: a visitor with no logged-in session.
- **Catalog_Page**: the catalog view of `index.html` (`#catalog`), including its search results.
- **Ghost_Sign**: the fixed floating button at the bottom-right of the viewport, shown on every view, that launches Ghost_Busters. It replaces the catalog-header launch button of the original spec.
- **First_Page_Grid**: the `.card-grid` of the catalog with its first page of 6 explainer cards.
- **Countdown**: the 3-second visible count of 3, 2, 1 that runs after the First_Page_Grid is in view and before the Run starts.
- **Countdown_Overlay**: the element that shows the Countdown numbers and carries the `aria-live` announcement for them.
- **Live_Score_Tracker**: the bare score number, with no label or other text, fixed at the same bottom-right position as the Ghost_Sign, that appears when play begins and updates on every Hit and Miss. It supplements the HUD.
- **Launch_Sequence**: the ordered steps that follow a Ghost_Sign click: navigate to the Catalog_Page, scroll the First_Page_Grid into view, show the Info_Box, run the Countdown, request `start`, begin the Run.
- **Info_Box**: the how-to-play modal, built with the existing `window.Modal` helper, shown after the Ghost_Sign click and Catalog_Page navigation and before the Countdown. It has a "Start" button and a "Cancel" button.
- **Skip_Flag**: SUPERSEDED by Requirement 27.9 and 27.10. The `sessionStorage` key `xit_gb_skip_info` that recorded the "Don't show again this session" tick. The UI no longer sets it, and the Game_Engine removes any stored value on load.
- **Eaten_Card**: a card in the First_Page_Grid that carries the `gb-eaten` visual during a Run, which since Requirement 19 means a card whose 4 Bites are all gone. An Eaten_Card keeps its content and data in the DOM.
- **Eat_Scheduler**: SUPERSEDED by Requirement 19. The timer-based part of the Game_Engine that marked a random card as eaten every 8 to 12 seconds. It is replaced by the Ghost_State_Machine.
- **Eat_Interval**: SUPERSEDED by Requirement 19. It is replaced by the Bite_Duration.
- **Restore**: the return of eaten material to a card after a Hit. Since Requirement 19 it restores one Bite, not a whole card.
- **Bite**: one of the 4 fragments of a card. A card starts with 4 Bites and `data-bites="0"`, which counts Bites already consumed, from 0 to 4.
- **Bite_Level**: the number of Bites consumed on a card, stored in the card's `data-bites` attribute (0 to 4) and shown by the `gb-bite-1` to `gb-bite-4` classes.
- **Bite_Duration**: the random Game_Time of 1 to 2 seconds a feeding Ghost needs to consume one Bite.
- **Bite_Log**: the ordered list of cards in which Bites were consumed during the Run, newest last, with one entry per consumed Bite that has not been restored.
- **Ghost_State_Machine**: the per-Ghost client-side logic with the states Glide, Seek, Eat and Flee.
- **Target_Card**: the card a Ghost flies to and feeds on.
- **Feeding**: the Eat state, in which a Ghost sits on its Target_Card and consumes Bites.
- **Flee**: the Flee state, in which a disturbed Ghost runs away for about 1.5 to 2.5 seconds at 1.5 to 2 times its Glide speed.
- **Disturbance**: a Miss within the Miss_Scare_Radius of a feeding Ghost, or the pointer entering the Pointer_Scare_Radius of a feeding Ghost.
- **Miss_Scare_Radius**: 150 pixels, the existing Miss radius from Requirement 9.4.
- **Pointer_Scare_Radius**: 60 pixels around a feeding Ghost.
- **Meter_Label**: the short text line of the Reward_Meter inside the HUD.
- **Travel_Fade**: the brief drop of a travelling Ghost to near-invisible opacity (about 0.12) for 800 to 1200 ms of Game_Time, added by Requirement 20. The Ghost stays clickable and is marked with the `gb-ghost-faded` class.
- **Approach_Radius**: 120 pixels around a travelling Ghost. The pointer entering it triggers a Dash.
- **Dash**: the short burst in which a travelling Ghost moves directly away from the pointer at 2 to 2.5 times its normal speed for 0.6 to 0.9 seconds of Game_Time, added by Requirement 20. A dashing Ghost carries the `gb-ghost-dashing` class.

- **Early_Wave**: a Wave that the Game_Engine spawns before its scheduled time because Active_Ghosts reached 0, added by Requirement 21.
- **WAVE_MS**: the spacing of 10 seconds of Game_Time between a Wave spawn and the next scheduled Wave.
- **Human_Speed_Ceiling**: the server rule `ghosts_busted <= floor(3 * elapsed) + 2` added by Requirement 21.8.
- **ended_at_unix**: an integer count of seconds since the Unix epoch for a Ghost_Session's `ended_at`, computed in SQL with `UNIX_TIMESTAMP(ended_at)` so it is correct whatever the MySQL session time zone. Added by Requirement 22.
- **Local_Time**: a date and time shown in the viewer's own time zone, formatted by the browser with `Intl.DateTimeFormat` or `toLocaleString`.
- **Next_Eligible_At**: the Unix time (seconds) at which a Member's Reward_Cooldown ends, equal to `UNIX_TIMESTAMP(ended_at) + 86400` of the Member's latest paid Ghost_Session, or null when no cooldown is active. Returned as `next_eligible_at_unix`.
- **Status_Action**: the read-only `GET api/ghost-quest.php?action=status` action added by Requirement 22.
- **Reward_Status_Line**: the one-line reward status the Info_Box shows to a logged-in Member, added by Requirement 22 and shown in a Callout by Requirement 23.
- **Guest_Note**: the short note the Info_Box shows to Guests ("Guests can play. Log in to win credits.").
- **Callout**: the shared yellow Neo-Brutalist box style (class `gb-info-callout`) used by the Guest_Note and the Reward_Status_Line.
- **Game_Over_Overlay**: the full-screen "GAME OVER" overlay (class `gb-gameover`) shown for about 1.6 seconds between the end of a Run and the End_Screen, defined by Requirement 25.
- **Backdrop_Dismiss**: the `Modal` behavior that closes a modal when a mousedown and a click both land on its backdrop. The `dismissOnBackdrop` option of `Modal.open()` (default true) switches it off for one modal.
- **Input_Guard**: the 500 ms period after the End_Screen opens in which its buttons ignore activation.
- **Ghost_Sound**: the optional client-side sound layer in `public/js/ghostsound.js`, exposed as `window.GhostSound`, defined by Requirement 26.
- **Sound_Preference**: the stored on or off choice for Ghost_Sound, kept in `localStorage` under the key `xit_gb_sound` (default on).
- **Sound_Toggle**: the speaker button (class `gb-sound-toggle`) in the HUD that mutes and unmutes Ghost_Sound.
- **Voice_Line**: one short spoken phrase produced locally by the browser SpeechSynthesis API.

## Design decisions fixed by project rules and this request

| Decision | Choice | Source |
| --- | --- | --- |
| Endpoint file | `api/ghost-quest.php` with `?action=start`, `?action=finish` and `?action=leaderboard`. The requested routes `POST /api/quest/start` and `POST /api/quest/finish` map to these actions because the project has no URL rewriting for `api/`. | `structure.md`, existing `api/*.php` pattern |
| Leaderboard endpoint | `?action=leaderboard` in `api/ghost-quest.php`. `structure.md` lists no leaderboard file and says to extend an existing domain file first. | `structure.md` |
| Logic placement | `api/lib/ghost_service.php` and `api/lib/leaderboard_service.php`. Endpoints stay thin. | `structure.md` |
| Frontend placement | `public/js/ghostbusters.js` and `public/js/leaderboard.js`. UI never touches SQL. | `structure.md` |
| Migration | `sql/migrations/006_ghost_sessions.sql`, additive, repeatable and phpMyAdmin-compatible, mirrored in `sql/schema.sql`. | `tech.md`, `structure.md` |
| Credit path | Every payout goes through `credit_apply()` inside one transaction, with entry type `quest_reward`. | `tech.md` |
| User identity | The Member id comes from the session, never from request input. | `tech.md` |
| Envelope | The standard `{ "ok": ... }` envelope. | `tech.md` |
| CRON | None. The leaderboard pays nothing. | This request |
| Entry point (follow-up) | A Ghost_Sign fixed at the bottom-right of every view replaces the catalog-header launch button. | Follow-up correction, Requirement 6 |
| Countdown (follow-up) | A 3-second Countdown runs before the server `start` call, so server elapsed time and Wave schedule validation start when play starts. | Follow-up correction, Requirement 16 |
| Live score (follow-up) | A fixed Live_Score_Tracker supplements the HUD. | Follow-up correction, Requirement 16 |
| Server rules (follow-up) | Credit, validation, cooldown and security rules are unchanged by the follow-up. | Follow-up correction |
| Info_Box (revision) | A how-to-play modal before the Countdown. Client-side only. | Revision request, Requirement 17 |
| Card eating (revision) | Visual-only mechanic. No server, database, API, scoring or Wave schedule change. | Revision request, Requirement 18 |
| Ghost-driven eating (revision 2) | Ghosts eat cards bite by bite. Requirement 19 replaces the timer-based Eat_Scheduler of Requirement 18 and the hide, peek and dart behavior of Requirement 9. Client-side only, with no server, credit, scoring-bound, Wave schedule, database or API change. | Revision request, Requirement 19 |
| All cards eaten | Allowed. Eaten cards stay as empty slots so the grid layout holds, and Ghosts then glide until the Run ends by Haunt_Overload or Stop & Save. Eating every card is not a stop condition. | Revision request, Requirement 19.19 |
| Guest meter text (revision) | Meter_Label of at most 16 characters. Longer text lives in the Info_Box and End_Screen. | Revision request, Requirement 6.9 |
| Cache busting | Every changed script or stylesheet gets its `?v=` bumped by 0.1 in `public/index.html`. New files start at `?v=1.0`. | `structure.md` |

## Requirements

### Requirement 1: Ghost session storage

**User Story:** As a maintainer, I want game runs stored in an additive, indexed table, so that rewards, cooldowns and the leaderboard can be computed safely and quickly.

#### Acceptance Criteria

1. THE migration `sql/migrations/006_ghost_sessions.sql` SHALL create `xit_ghost_sessions` with `id`, `user_id`, `session_token`, `score`, `ghosts_busted`, `misses`, `max_wave`, `credits_awarded`, `started_at` and `ended_at`, if the table does not already exist.
2. THE `xit_ghost_sessions.user_id` column SHALL be nullable and SHALL reference `xit_users (id)` with `ON DELETE CASCADE`.
3. THE `xit_ghost_sessions.session_token` column SHALL hold 64 hexadecimal characters and SHALL have a unique index.
4. THE `xit_ghost_sessions.credits_awarded` column SHALL accept only 0 or 10, enforced by a CHECK constraint.
5. THE `xit_ghost_sessions.ended_at` column SHALL be NULL while the Run is open and SHALL be set once when the Run is finalized.
6. THE `xit_ghost_sessions` table SHALL have an index on `(user_id, ended_at)` for Reward_Cooldown lookups.
7. THE `xit_ghost_sessions` table SHALL have an index on `score` in descending order for the leaderboard.
8. THE migration SHALL contain only DDL, SHALL be safe to run more than once, and SHALL leave existing data unchanged.
9. THE `sql/schema.sql` file SHALL contain the same table, so a fresh install needs no migration.
10. THE `sql/seed.sql` file SHALL add no Ghost_Sessions and SHALL stay idempotent.

### Requirement 2: Credit and activity entry types

**User Story:** As a Member, I want my Quest_Reward to show up in my credits and activity history, so that my balance stays explainable.

#### Acceptance Criteria

1. THE file `api/lib/entry_types.php` SHALL register the entry type `quest_reward`.
2. THE `ACTIVITY_EVENT_TYPES` list in `api/lib/activity_service.php` SHALL include `quest_reward`.
3. WHEN a Quest_Reward is paid, THE Ghost_Service SHALL write one `xit_credit_ledger` row with amount +10, entry type `quest_reward`, reference type `ghost_session` and the Ghost_Session id as reference id.
4. WHEN a Quest_Reward is paid, THE Ghost_Service SHALL write one `xit_activity_log` row with event type `quest_reward` and amount 10 for the same Member, in the same transaction as the ledger row.
5. THE ledger panel in `public/js/ledger.js` SHALL show a readable label for the `quest_reward` ledger entry and the `quest_reward` activity event.
6. THE schema SHALL stay unchanged for these types, because `entry_type` and `event_type` are plain VARCHAR columns.

### Requirement 3: Start a run

**User Story:** As a player, I want the server to open a run when I start, so that my result can be validated and rewarded later.

#### Acceptance Criteria

1. THE `start` action SHALL accept only POST requests and SHALL answer other methods with HTTP 405.
2. WHEN a Member sends `start`, THE Ghost_Service SHALL insert a Ghost_Session with `ended_at` NULL, score 0 and a fresh Session_Token from a cryptographically secure random source.
3. WHEN a Member sends `start`, THE Quest_Endpoint SHALL return `session_token`, `reward_eligible`, `cooldown_remaining_seconds`, `reward_score` (100), `reward_credits` (10) and `personal_best`. (AMENDED by Requirement 22.11: the answer also carries `next_eligible_at_unix`.)
4. WHILE the Member has a Quest_Reward whose Run ended less than 86400 seconds ago, THE Quest_Endpoint SHALL return `reward_eligible` false and the seconds left in `cooldown_remaining_seconds`.
5. WHILE the Member has no Quest_Reward in the last 86400 seconds, THE Quest_Endpoint SHALL return `reward_eligible` true and `cooldown_remaining_seconds` 0.
6. WHEN a Guest sends `start`, THE Quest_Endpoint SHALL answer HTTP 200 with `guest` true, `session_token` null and `reward_eligible` false, and SHALL write no database row.
7. THE `start` action SHALL ignore any user id in the request and SHALL use only the session user id.
8. THE `start` action SHALL allow at most 20 starts per Member per minute, configurable on the server.
9. IF a Member exceeds the start limit, THEN THE Quest_Endpoint SHALL answer HTTP 429 and SHALL write nothing.
10. WHEN a Member sends `start`, THE Ghost_Service SHALL delete that Member's unfinished Ghost_Sessions that were started more than 2 hours earlier.

### Requirement 4: Finish a run and validate the result

**User Story:** As a maintainer, I want every submitted result checked against what is possible, so that scores on the leaderboard are believable.

#### Acceptance Criteria

1. THE `finish` action SHALL accept only POST requests with a JSON body and SHALL answer other methods with HTTP 405 and other content types with HTTP 415.
2. THE `finish` action SHALL require `session_token` as a 64-character hex string, and `score`, `ghosts_busted`, `misses` and `max_wave` as non-negative integers, and SHALL answer anything else with HTTP 422.
3. IF the request has no logged-in session, THEN THE `finish` action SHALL answer HTTP 401 and SHALL write nothing.
4. IF the Session_Token does not exist or belongs to another user, THEN THE `finish` action SHALL answer HTTP 404 and SHALL write nothing.
5. IF the Ghost_Session already has `ended_at` set, THEN THE `finish` action SHALL answer HTTP 409 and SHALL change nothing.
6. THE Ghost_Service SHALL measure elapsed time as the server time at finish minus `started_at`, and SHALL never use a client-supplied time.
7. THE Ghost_Service SHALL accept a result only when `score` is a multiple of 5 and `max(0, ghosts_busted * 10 - misses * 5) <= score <= ghosts_busted * 10`.
8. SUPERSEDED by Requirement 21.8 (AMENDED). (Former text: THE Ghost_Service SHALL accept a result only when `ghosts_busted` does not exceed the number of Ghosts the Wave schedule could have spawned within the elapsed time plus 2 seconds of network tolerance.) The fixed-timetable spawn ceiling and its total cap of 25 no longer exist, because Requirement 21 lets a Wave spawn early.
9. SUPERSEDED by Requirement 21.10 (AMENDED). (Former text: THE Ghost_Service SHALL accept a result only when `max_wave` is between 1 and `floor((elapsed + 2) / 10) + 1`.)
10. THE Ghost_Service SHALL accept a result only when `ghosts_busted + misses` does not exceed 8 times the elapsed seconds plus 8.
11. IF a result fails validation, THEN THE `finish` action SHALL answer HTTP 422 with a generic message, SHALL change nothing and SHALL leave the Ghost_Session open.
12. WHEN a valid result is submitted, THE Ghost_Service SHALL store `score`, `ghosts_busted`, `misses`, `max_wave` and `ended_at` in one update that applies only while `ended_at` is NULL.
13. WHEN a valid result is stored, THE Quest_Endpoint SHALL return the saved `score`, `ghosts_busted`, `misses`, `max_wave`, `personal_best`, `is_personal_best` and a `reward` object.
14. THE `finish` action SHALL ignore any user id in the request body and SHALL use only the session user id.

### Requirement 5: Reward payout and anti-farming

**User Story:** As a Member, I want to earn +10 credits for a strong run once a day, so that playing is worthwhile, while the credit economy stays safe from farming.

#### Acceptance Criteria

1. WHEN a valid result has a `score` of at least 100, an elapsed time of at least 5 seconds and no Quest_Reward in the last 86400 seconds, THE Ghost_Service SHALL pay a Quest_Reward of 10 credits and set `credits_awarded` to 10.
2. WHEN a Quest_Reward is paid, THE Ghost_Service SHALL update the Ghost_Session, write the `xit_credit_ledger` row, update `xit_wallets.balance` and write the `xit_activity_log` row in one database transaction that commits all of them or none of them.
3. THE Ghost_Service SHALL lock the Member's `xit_wallets` row before it checks the Reward_Cooldown, so two concurrent finish requests cannot both pay.
4. THE Ghost_Service SHALL use the idempotency key `quest_reward:<Ghost_Session id>` for the ledger row, so a replay cannot pay twice.
5. THE Ghost_Service SHALL check the Reward_Cooldown again at finish time, whatever the `start` answer said.
6. IF the elapsed time is under 5 seconds, THEN THE Ghost_Service SHALL save the result, pay nothing and return reward status `too_short`.
7. IF the `score` is under 100, THEN THE Ghost_Service SHALL save the result, pay nothing and return reward status `not_reached`.
8. IF the Member received a Quest_Reward less than 86400 seconds ago, THEN THE Ghost_Service SHALL save the result, pay nothing and return reward status `cooldown` with `cooldown_remaining_seconds`.
9. WHEN a Quest_Reward is paid, THE Quest_Endpoint SHALL return reward status `awarded`, `credits` 10 and the new `balance`.
10. THE Ghost_Service SHALL allow unlimited replays after a Quest_Reward, and a replay SHALL cost no credits.
11. IF the payout transaction fails, THEN THE Ghost_Service SHALL roll back, leave the Ghost_Session open and return an error so the client can retry.
12. THE Ghost_Service SHALL keep `xit_wallets.balance` equal to the sum of the Member's ledger rows after every payout.

### Requirement 6: Launch and HUD

**User Story:** As a player, I want a clear launch button and a compact HUD, so that I can start the game and see my status at a glance.

#### Acceptance Criteria

1. THE site SHALL show the Ghost_Sign as a fixed-position, Neo-Brutalist button at the bottom-right of the viewport on every view, including the landing view, the Catalog_Page and My Space.
2. THE Ghost_Sign SHALL be a native `button` element with a visible text label and an `aria-label` of "Play Ghost Busters", and SHALL be reachable and operable by keyboard.
3. WHEN the player clicks the Ghost_Sign and no Run, Countdown, Info_Box, open modal or open Leaderboard_View blocks it, THE Game_Engine SHALL start the Launch_Sequence. (AMENDED by Requirement 21.1: the click opens the Info_Box on the current view and navigates nothing.)
4. IF the First_Page_Grid holds no card after navigation to the Catalog_Page, THEN THE Game_Engine SHALL show a short message that the catalog needs at least one card and SHALL not start the Countdown or a Run.
5. WHEN a Run starts, THE Game_Engine SHALL keep the existing 6-card grid as the Arena and SHALL mount the HUD as a fixed-position panel on the right side of the viewport, so that the HUD takes no space in the page flow and the Arena does not shift.
6. THE HUD SHALL stack the Score, Active_Ghosts as `X / 25` (AMENDED by Requirement 21.13: `X` is the number of live Ghosts and 25 is the Haunt_Overload limit), the Wave number, the Reward_Meter and a Stop & Save button from top to bottom, with the Stop & Save button at the bottom, in a panel between 150 and 180 pixels wide on viewports wider than 900 pixels.
7. WHILE a Member is eligible for a Quest_Reward, THE Reward_Meter SHALL show progress as `Score / 100 pts = +10 Credits`.
8. WHILE a Member is in the Reward_Cooldown, THE Reward_Meter SHALL show "Daily Reward Claimed".
9. WHILE a Guest plays, THE Reward_Meter SHALL show a Meter_Label of at most 16 characters, for example "Log in to earn", and THE Game_Engine SHALL give the longer explanation that logging in is needed to earn credits only in the Info_Box and the End_Screen.
10. WHEN the Countdown ends, THE Game_Engine SHALL call `start` for a Member and SHALL begin spawning only after the call answers or fails.
11. IF the `start` call fails, THEN THE Game_Engine SHALL run the game locally as a Guest run and SHALL tell the player that the result will not be saved.
12. WHEN the Launch_Sequence reaches the Countdown, THE Game_Engine SHALL make the search and lens filter controls inert until the Run ends or the Countdown is cancelled.
13. SUPERSEDED by Requirement 21.2 and 21.3 (AMENDED). (Former text: WHEN the Ghost_Sign is clicked while another view is shown, THE Game_Engine SHALL navigate to the Catalog_Page through the existing view-switching code in `views.js` before the Countdown begins.) Navigation now happens only when the player presses Start in the Info_Box, and still uses the existing view-switching code in `views.js`.
14. THE HUD SHALL leave the bottom-right corner occupied by the Live_Score_Tracker uncovered, by sitting above that corner with a safe margin and a maximum height that keeps it inside the viewport.
15. WHILE a Run is active, THE HUD SHALL accept pointer events only on the Stop & Save button, so that Ghosts and cards around the HUD stay clickable.
16. WHILE the viewport is 900 pixels wide or narrower, THE HUD SHALL collapse to a smaller panel or a compact stack at the top-right, below the navbar, without covering the Live_Score_Tracker.
17. THE HUD SHALL keep the Neo-Brutalist style, and THE Game_Engine SHALL keep the `aria-live` announcer outside the HUD panel.
18. WHERE the browser reports `prefers-reduced-motion: reduce`, THE HUD SHALL show no animated transitions.
19. THE Meter_Label SHALL stay inside the HUD panel, wrapping onto at most two lines or truncating with an ellipsis, so that no Reward_Meter text overflows the panel width of 150 to 180 pixels at any supported viewport width.
14. WHEN the Catalog_Page is shown for the Launch_Sequence, THE Game_Engine SHALL scroll the page so that the First_Page_Grid with its 6 explainer cards is within the viewport before the Countdown begins. (AMENDED by Requirement 21.3: this happens after Start is pressed, not after the Ghost_Sign click.) (AMENDED by Requirement 24.1: "within the viewport" means the grid's full top edge sits 12 pixels below the sticky header.)
15. WHILE a Run is active, THE Ghost_Sign SHALL be hidden or disabled with `aria-disabled` true and SHALL ignore clicks.
16. WHILE the viewport is 600 pixels wide or narrower, THE Ghost_Sign SHALL shrink to a compact size with a safe-area offset so that it covers no more of the First_Page_Grid, pagination controls or form fields than a single compact button.
17. WHERE the browser reports `prefers-reduced-motion`, THE Ghost_Sign SHALL show no float animation.
18. WHILE the browser does not report `prefers-reduced-motion`, THE Ghost_Sign SHALL show a gentle float animation driven by CSS transform only.

### Requirement 7: Card lock

**User Story:** As a player, I want normal catalog clicks switched off during a run, so that I do not open videos or change pages by accident.

#### Acceptance Criteria

1. WHILE a Run is active, THE Game_Engine SHALL block the click that opens the video modal on every card.
2. WHILE a Run is active, THE Game_Engine SHALL block the pagination buttons.
3. WHEN a Run ends, THE Game_Engine SHALL restore card clicks and pagination at once, before the End_Screen finishes opening.
4. IF the Arena is replaced by a catalog re-render or the Catalog_Page is hidden during a Run, THEN THE Game_Engine SHALL end the Run as Stop & Save.
5. WHEN a Run ends, THE Game_Engine SHALL remove every Ghost, the HUD, the Live_Score_Tracker, the Countdown_Overlay, every `gb-eaten` state and every listener and timer it added.
8. WHILE the Info_Box is open, THE Game_Engine SHALL count no Hit and no Miss and SHALL leave cards, pagination and filters as the Info_Box modal already blocks them.
9. WHEN a Run ends or the Launch_Sequence is cancelled, THE Game_Engine SHALL leave every card focusable and operable by keyboard exactly as before the Launch_Sequence.
6. WHILE the Countdown is running, THE Game_Engine SHALL block the card-open click and the pagination buttons in the same way as during a Run, and SHALL count no Hit and no Miss.
7. WHEN the Countdown is cancelled, THE Game_Engine SHALL restore card clicks, pagination, and the search and lens filter controls at once.

### Requirement 8: Wave spawner and Haunt Overload

**User Story:** As a player, I want the pressure to rise over time, so that the game stays challenging and ends in a clear way.

#### Acceptance Criteria

1. WHEN a Run starts, THE Game_Engine SHALL spawn 2 Ghosts at Game_Time 0.
2. THE Game_Engine SHALL spawn `k + 1` Ghosts at the start of Wave `k` at Game_Time `(k - 1) * 10` seconds, so the waves spawn 2, 3, 4, 5 and so on at 0, 10, 20 and 30 seconds and beyond. (AMENDED by Requirement 21.4 to 21.7: the Wave sizes stay `k + 1`, but a Wave spawns early when no Ghost is alive, and the schedule then shifts, so the fixed clock of 0, 10, 20 seconds no longer holds.)
3. THE Game_Engine SHALL show the current Wave number in the HUD.
4. WHEN Active_Ghosts reaches 25, THE Game_Engine SHALL end the Run as Haunt_Overload.
5. WHEN a Wave would spawn more Ghosts than 25 minus Active_Ghosts, THE Game_Engine SHALL spawn all of them and treat the Run as Haunt_Overload.
6. WHILE the browser tab is hidden, THE Game_Engine SHALL pause Game_Time, spawning and movement.
7. WHEN the browser tab becomes visible again, THE Game_Engine SHALL resume Game_Time from where it paused.
8. THE Game_Engine SHALL record Max_Wave as the highest Wave number that has spawned.
9. THE Game_Engine SHALL keep the Wave schedule, Ghost counts and Haunt_Overload threshold of 25 unchanged by the card-eating mechanic in Requirement 18. (Later amended by Requirement 21 for the early Wave only.)

### Requirement 9: Ghost movement and hiding (hiding superseded by Requirement 19)

**User Story:** As a player, I want ghosts that glide across the grid and stay visible and clickable, so that the game feels alive and fair.

#### Acceptance Criteria

1. THE Game_Engine SHALL draw each Ghost as an inline SVG/CSS element in the Neo-Brutalist Kiroween style, with no external image file.
2. THE Game_Engine SHALL move each gliding or seeking Ghost across the Arena at a speed between 60 and 140 pixels per second and SHALL keep each Ghost inside the Arena bounds. (Amended by Requirement 19.13: a fleeing Ghost moves faster.)
3. SUPERSEDED by Requirement 19.6. (Former text: WHEN the pointer comes within 80 pixels of a Visible_Ghost, THE Game_Engine SHALL make that Ghost duck behind the nearest card.)
4. SUPERSEDED by Requirement 19.5. (Former text: WHEN a Miss lands within 150 pixels of a Visible_Ghost, THE Game_Engine SHALL make that Ghost duck behind the nearest card.)
5. SUPERSEDED by Requirement 19.4. (Former text: WHILE a Ghost is a Hidden_Ghost, THE Game_Engine SHALL draw it below the card's opaque surface and SHALL ignore clicks on it.)
6. SUPERSEDED by Requirement 19.4. (Former text: WHEN a Ghost has been hidden for a random time between 1 and 2 seconds, THE Game_Engine SHALL make it peek out from a card edge and then dart toward a different non-eaten card.)
10. SUPERSEDED by Requirement 19.4, because no hide, peek or dart behavior exists any more. (Former text: THE Game_Engine SHALL limit the duck, hide and peek behavior in criteria 3, 4 and 6 to cards that are not Eaten_Cards.)
11. SUPERSEDED by Requirements 19.4 and 19.19. (Former text: IF every card that could hide a Ghost is an Eaten_Card, THEN THE Game_Engine SHALL keep that Ghost visible and clickable instead of hiding it.)
7. SUPERSEDED by Requirement 19.4, because no Hidden_Ghost exists. THE Game_Engine SHALL count every Ghost in Active_Ghosts.
8. SUPERSEDED by Requirement 19.4. (Former text: THE Game_Engine SHALL never leave a Ghost hidden for more than 2 seconds.)
9. WHERE the browser reports `prefers-reduced-motion`, THE Game_Engine SHALL replace gliding and shake animations with short fades and reduced speed. (Amended by Requirement 19.23.)

### Requirement 10: Scoring and feedback

**User Story:** As a player, I want instant, readable feedback for every click, so that I understand how I am doing.

#### Acceptance Criteria

1. WHEN the player clicks a Visible_Ghost, THE Game_Engine SHALL add 10 to the Score, add 1 to Ghosts_Busted, play a pop animation, show a floating "+10" and remove that Ghost.
2. WHEN the player clicks inside the Arena without hitting a Visible_Ghost, THE Game_Engine SHALL count a Miss, subtract 5 from the Score with a minimum of 0, show a floating "-5" and shake the clicked card.
3. WHEN the player clicks a card while a Run is active, THE Game_Engine SHALL count that click as a Miss.
4. WHEN the Score is 0 and a Miss happens, THE Game_Engine SHALL keep the Score at 0 and still add 1 to Misses.
5. WHEN a click lands on the HUD or outside the Arena, THE Game_Engine SHALL count no Hit and no Miss.
6. WHEN a Hit removes a Ghost, THE Game_Engine SHALL update Active_Ghosts in the HUD at once.
7. THE Game_Engine SHALL handle clicks with pointer events, so mouse, touch and pen all work.

### Requirement 11: End screen

**User Story:** As a player, I want a clear summary when a run ends, so that I know my result and what to do next.

#### Acceptance Criteria

1. WHEN a Run ends by Haunt_Overload or Stop & Save, THE Game_Engine SHALL open the End_Screen as a modal that uses the existing `Modal` helper. (AMENDED by Requirement 25.9: the Game_Over_Overlay is shown first, and the End_Screen opens with `dismissOnBackdrop: false` after it.)
2. THE End_Screen SHALL show Final Score, Ghosts Busted, Misses, Personal Best, the credit reward status, a Play Again button and a View Leaderboard button. (AMENDED by Requirement 25.7 and 25.8: the title states the result and the buttons ignore activation for the first 500 ms.)
3. WHEN a Member's Run ends, THE Game_Engine SHALL send `finish` with the Session_Token, `score`, `ghosts_busted`, `misses` and `max_wave`, and SHALL show a saving state until the answer arrives.
4. WHEN the reward status is `awarded`, THE End_Screen SHALL show "+10 credits earned" and THE Game_Engine SHALL refresh the balance shown in the header.
5. WHEN the reward status is `cooldown`, THE End_Screen SHALL show the time left until the next reward. (AMENDED by Requirement 22.18: the End_Screen also shows the Local_Time from which the prize can be won again.)
6. WHEN the reward status is `not_reached`, THE End_Screen SHALL show how many points were missing to reach 100.
7. WHEN the reward status is `too_short`, THE End_Screen SHALL show that runs under 5 seconds earn no credits.
8. WHEN a Guest's Run ends, THE End_Screen SHALL show a login prompt that explains a Member can earn +10 credits for 100 points.
9. WHERE the player is a Guest, THE Game_Engine SHALL keep the Personal Best in browser local storage, and SHALL show it as a local best.
10. IF the `finish` call fails, THEN THE End_Screen SHALL show the error and a Retry button that sends the same result again.
11. WHEN the player clicks Play Again, THE Game_Engine SHALL close the End_Screen and start a new Launch_Sequence, which shows the Info_Box before the Countdown. (AMENDED by Requirement 27.10: the Skip_Flag no longer exists, so the Info_Box always opens.) (Confirmed by Requirement 21.9: the player is already on the Catalog_Page, so no navigation is needed.)
12. WHEN the player clicks View Leaderboard, THE Game_Engine SHALL close the End_Screen and open the Leaderboard_View on the Top_Ghost_Busters tab.
13. THE End_Screen SHALL be reachable by keyboard and SHALL return focus to the Ghost_Sign when it closes. (AMENDED by Requirement 25.6, then SUPERSEDED in part by Requirement 27.11: the End_Screen closes only through its X button or one of its own action buttons, never through a backdrop click or the Escape key.)
14. WHEN a Guest's Run ends, THE End_Screen SHALL carry the longer login explanation that the Meter_Label leaves out.

### Requirement 12: Leaderboard data

**User Story:** As a viewer, I want rankings of contributors and ghost busters, so that I can see who is most active.

#### Acceptance Criteria

1. THE `leaderboard` action SHALL accept only GET requests and SHALL answer other methods with HTTP 405.
2. THE `leaderboard` action SHALL require `board` to be `contributors` or `ghosts` and SHALL answer anything else with HTTP 422.
3. THE `leaderboard` action SHALL accept an optional `limit` from 1 to 50 with a default of 20.
4. THE `leaderboard` action SHALL need no login, so Guests can read both boards.
5. WHEN `board` is `contributors`, THE Leaderboard_Service SHALL return rows with `rank`, `username`, `explainers`, `collabs` and `points`, where `points = explainers * 2 + collabs`.
6. THE Leaderboard_Service SHALL count `explainers` as the Member's Published_Explainers and `collabs` as the Member's Approved_Collabs, whether the Member requested the collab or created the explainer.
7. THE Leaderboard_Service SHALL leave out Members with 0 points on the contributors board.
8. THE Leaderboard_Service SHALL order the contributors board by `points` descending, then `username` ascending.
9. WHEN `board` is `ghosts`, THE Leaderboard_Service SHALL return rows with `rank`, `username`, `best_score`, `ghosts_busted`, `date` and `ended_at_unix`, taken from each Member's Best_Run. (AMENDED by Requirement 22.1: `ended_at_unix` is added and `date` is kept for backward compatibility.)
10. THE Leaderboard_Service SHALL use only finished Ghost_Sessions with a non-null `user_id` and `score` above 0 on the ghosts board.
11. THE Leaderboard_Service SHALL order the ghosts board by `best_score` descending, then Best_Run `ended_at` ascending, then `username` ascending.
12. WHERE the request has a logged-in session, THE `leaderboard` action SHALL mark that Member's row with `is_me` true, and WHERE that Member is not in the returned rows but has a ranked position, THE action SHALL return a separate `me` row with the Member's real rank.
13. THE `leaderboard` action SHALL return only usernames and counts, and SHALL never return an email, user id, password hash or Session_Token.
14. THE Leaderboard_Service SHALL use PDO prepared statements for every query, and SHALL run the same number of queries for any `limit`.
15. THE `leaderboard` action SHALL make no credit, wallet or ledger change.

### Requirement 13: Leaderboard view

**User Story:** As a viewer, I want a leaderboard button in the navbar that opens a clear two-tab view, so that I can check the rankings quickly.

#### Acceptance Criteria

1. THE site navbar SHALL show a Neo-Brutalist "Leaderboard" button on every view.
2. WHEN the viewer clicks the Leaderboard button, THE Leaderboard_View SHALL open a modal with two tabs: Top Contributors and Top Ghost Busters.
3. THE Top Contributors tab SHALL show the columns Rank, Username, Explainers, Collabs and Total Points.
4. THE Top Ghost Busters tab SHALL show the columns Rank, Username, Best Score, Ghosts Busted and Date. (AMENDED by Requirement 22.12: the Date column becomes "When" and shows the Best_Run's date and time in Local_Time.)
5. WHEN a tab is opened, THE Leaderboard_View SHALL load that tab's data once and show a loading state until it arrives.
6. IF a tab fails to load, THEN THE Leaderboard_View SHALL show an error message and a Retry button.
7. WHEN a board has no rows, THE Leaderboard_View SHALL show an empty-state message.
8. WHERE the viewer is logged in, THE Leaderboard_View SHALL highlight the viewer's row and SHALL show the separate `me` row below the table when it is returned.
9. THE Leaderboard_View SHALL set every API value with `textContent`.
10. THE tabs SHALL use `role="tablist"`, `role="tab"` and `aria-selected`, and SHALL work with the arrow keys.
11. THE Leaderboard_View SHALL state that the rankings are recognition only and pay no credits.
12. WHEN the Leaderboard_View is open, THE Game_Engine SHALL not start a Launch_Sequence or a Run.

### Requirement 14: Privacy, security and performance

**User Story:** As a maintainer, I want the new endpoints and game safe and light, so that they cause no leaks or slowdowns.

#### Acceptance Criteria

1. THE Quest_Endpoint SHALL read the user id only from the session and SHALL answer HTTP 401 on write actions without a logged-in session.
2. THE Quest_Endpoint SHALL use the standard envelope and appropriate HTTP status codes for every answer.
3. THE Quest_Endpoint SHALL limit request bodies to 4096 bytes.
4. THE Ghost_Service SHALL log internal failures to `logs/log.txt` without secrets and SHALL return generic public messages.
5. THE Game_Engine SHALL move Ghosts with CSS transforms and `requestAnimationFrame`, and SHALL stop its animation loop when a Run ends or the tab is hidden.
6. THE Game_Engine SHALL set all server text with `textContent` and SHALL keep the Session_Token only in memory.
7. THE Game_Engine SHALL call no Gemini endpoint and SHALL make no paid request.
8. THE HUD and End_Screen SHALL announce the Score, Wave and Haunt_Overload to assistive technology through an `aria-live` region without spamming per-frame updates.

### Requirement 15: Tests, documentation and cache busting

**User Story:** As a maintainer, I want the behavior covered by tests and documented, so that later changes stay safe.

#### Acceptance Criteria

1. THE `tests/` folder SHALL contain tests for the Ghost_Service that cover the score bounds rule, the Wave schedule bound (AMENDED by Requirement 21.14: now the human-speed ceiling and the early-wave max-wave bound), the minimum 5-second rule, the 24-hour cooldown boundary, replay rejection, token ownership, guest start, and a payout that rolls back as a whole on failure.
2. THE `tests/` folder SHALL contain a test that two concurrent finish requests for one Member pay at most one Quest_Reward, and that the wallet balance equals the ledger sum afterwards.
3. THE `tests/` folder SHALL contain tests for the Leaderboard_Service that cover the point formula, both Approved_Collab sides, the Best_Run choice, tie-breaking, the `me` row, and the absence of email fields.
4. THE `tests/` folder SHALL contain a test that the new migration is idempotent and that `sql/schema.sql` creates the same table.
5. THE `sql/README.md` SHALL list migration 006 and the new table, and SHALL replace the reserved-rule wording `ghost_quest_bonus` with `quest_reward`.
6. THE changed and new scripts and stylesheet SHALL have their `?v=` values set or bumped in `public/index.html` in the same change.
7. THE `deploy/bundle-manifest.json` file SHALL list the new migration under `manual_import_sql` and the new API and JavaScript files, following the existing pattern.
8. WHEN `public/index.html`, `public/js/ghostbusters.js`, `public/js/views.js` or `public/css/styles.css` changes for the follow-up, THE change SHALL bump the `?v=` value of each changed script or stylesheet by 0.1 in `public/index.html` in the same change.

### Requirement 16: Countdown and live score tracker (follow-up)

**User Story:** As a player, I want a short countdown before the game begins and a big live score that stays in view, so that I am ready when the ghosts appear and always see how I am doing.

#### Acceptance Criteria

1. WHEN the First_Page_Grid is within the viewport after the Launch_Sequence navigation that follows the Start press (AMENDED by Requirement 21.3), THE Game_Engine SHALL show the Countdown_Overlay with the numbers 3, 2 and 1, each visible for 1 second.
2. THE Countdown_Overlay SHALL announce each number through an `aria-live="polite"` region.
3. WHILE the Countdown is running, THE Game_Engine SHALL spawn no Ghost, SHALL send no `start` request and SHALL count no score.
4. WHEN the Countdown reaches the end of the number 1, THE Game_Engine SHALL remove the Countdown_Overlay, send `start` for a Member and then begin the Run with Game_Time 0, so that the server `started_at` matches the start of the Wave schedule.
5. WHEN the player presses Escape during the Countdown, THE Game_Engine SHALL cancel the Launch_Sequence, send no `start` request and create no Ghost_Session.
6. IF the view changes or the Catalog_Page is hidden during the Countdown, THEN THE Game_Engine SHALL cancel the Launch_Sequence, send no `start` request and create no Ghost_Session.
7. WHILE the browser tab is hidden during the Countdown, THE Game_Engine SHALL pause the Countdown and SHALL resume it when the tab becomes visible.
8. WHEN play begins after the Countdown, THE Game_Engine SHALL show the Live_Score_Tracker at the same fixed bottom-right position and size as the Ghost_Sign, so that it takes the place of the hidden Ghost_Sign and stays within the viewport while the page scrolls, with the same safe-area offsets on viewports 600 pixels wide or narrower.
9. THE Live_Score_Tracker SHALL show only the current Score as a bare number, with no "Score" label or any other text, in a larger type size than the HUD Score.
10. WHEN a Hit or a Miss changes the Score, THE Game_Engine SHALL update the Live_Score_Tracker in the same frame using `textContent`.
11. THE Live_Score_Tracker SHALL be outside any `aria-live` region and SHALL not be announced for per-click changes, using `aria-hidden="true"` (the HUD carries the accessible Score) or an `aria-label` that is not announced on change.
12. THE Game_Engine SHALL keep the HUD showing Score, Active_Ghosts as `X / 25` (live Ghosts out of the 25 limit, see Requirement 21.13), Wave, Reward_Meter and Stop & Save while the Live_Score_Tracker is shown.
13. WHEN a Run ends, THE Game_Engine SHALL remove the Live_Score_Tracker before the End_Screen finishes opening.
14. THE Launch_Sequence SHALL change none of the credit, validation, cooldown, anti-farming or security rules in Requirements 2 to 5 and 14, and SHALL make no Gemini call.

### Requirement 17: How-to-play Info_Box (revision)

**User Story:** As a player, I want a short explanation of the rules before the countdown, so that I know how to play before the ghosts appear.

#### Acceptance Criteria

1. WHEN the player clicks the Ghost_Sign, THE Game_Engine SHALL open the Info_Box through the `window.Modal` helper on the current view, before any navigation, scroll or Countdown, unless the Skip_Flag is set. (AMENDED by Requirement 27.10: the Skip_Flag no longer exists, so the Info_Box always opens.) (AMENDED by Requirement 21.1 and 21.12. Former text: WHEN the Launch_Sequence has navigated to the Catalog_Page and scrolled the First_Page_Grid into view, THE Game_Engine SHALL open the Info_Box ... before the Countdown begins, unless the Skip_Flag is set.)
2. THE Info_Box SHALL explain in short plain bullets that clicking a ghost busts it for +10 points, that clicking anything else is a miss for -5 points, that ghosts come in waves and eat the explainer cards bite by bite (bullet text amended by Requirement 19.22), that reaching 100 points earns 10 credits once per 24 hours and needs a login, and that Stop & Save ends the run. (AMENDED by Requirement 23.7 to 23.9: the bullets are listed shortest first.)
3. THE Info_Box SHALL show a "Start" button and a "Cancel" button. (AMENDED by Requirement 27.8: the Info_Box holds only the rules list, the guest note or reward callout, and these two buttons.)
4. WHEN the player clicks Start, THE Game_Engine SHALL close the Info_Box, navigate to the Catalog_Page when another view is shown, scroll the First_Page_Grid into view and then begin the Countdown, with no `start` request sent before the Countdown ends. (AMENDED by Requirement 21.3: navigation and scroll now come after Start.) (AMENDED by Requirement 24.1: the scroll leaves the grid's top edge visible below the sticky header.)
5. WHEN the player clicks Cancel, presses Escape or closes the Info_Box, THE Game_Engine SHALL close the Info_Box, cancel the Launch_Sequence, navigate nowhere, scroll nowhere, send no `start` request, create no Ghost_Session and return focus to the Ghost_Sign. (AMENDED by Requirement 21.11: the player stays on the page the click came from.)
6. WHEN a Guest opens the Info_Box, THE Info_Box SHALL show the same bullets plus a short note that logging in is needed to earn credits. (AMENDED by Requirement 23.1 to 23.4: the note reads "Guests can play. Log in to win credits." on one line.)
7. WHEN the Info_Box opens, THE Game_Engine SHALL move focus to the Start button, keep focus inside the Info_Box while it is open, and mark the Info_Box as a dialog with `role="dialog"`, `aria-modal="true"` and an accessible name.
8. WHERE the browser reports `prefers-reduced-motion: reduce`, THE Info_Box SHALL open and close without animation.
9. SUPERSEDED by Requirement 27.9. (Former text: WHERE the Info_Box is opened from the End_Screen Play Again button, THE Info_Box SHALL show a compact "Don't show again this session" checkbox.)
10. SUPERSEDED by Requirement 27.9. (Former text: WHEN the player ticks the checkbox and clicks Start, THE Game_Engine SHALL set the Skip_Flag in `sessionStorage`.)
11. SUPERSEDED by Requirement 27.10. (Former text: WHILE the Skip_Flag is set, THE Game_Engine SHALL skip the Info_Box on Play Again and begin the Countdown at once. Amended earlier by Requirement 21.12.)
12. IF `sessionStorage` is unavailable, THEN THE Game_Engine SHALL show the Info_Box on every Launch_Sequence and SHALL continue without an error. (AMENDED by Requirement 27.10: the Info_Box now always opens, and the stored-flag cleanup runs inside a try/catch.)
13. WHILE the Info_Box is open, THE Game_Engine SHALL spawn no Ghost, send no `start` request and count no score.
14. THE Info_Box SHALL change none of the credit, validation, cooldown, anti-farming or security rules in Requirements 2 to 5 and 14.

### Requirement 18: Card eating and restore, client-side only (revision, timer scheduler superseded by Requirement 19)

**User Story:** As a player, I want the ghosts to slowly eat the cards and give them back when I bust a ghost, so that the game has visible stakes and a clear reward for every Hit.

#### Acceptance Criteria

1. SUPERSEDED by Requirement 19. (Former text: WHILE a Run is active, THE Eat_Scheduler SHALL mark one card at a time as an Eaten_Card, waiting one Eat_Interval of Game_Time between eat events.)
2. SUPERSEDED by Requirement 19. (Former text: THE Eat_Scheduler SHALL shorten the Eat_Interval gently as the Wave number rises and SHALL never let it fall below 8 seconds or rise above 12 seconds.)
3. SUPERSEDED by Requirement 19.19, which allows every card to become an Eaten_Card. (Former text: THE Eat_Scheduler SHALL keep at most N-1 cards eaten at once, where N is the number of cards in the First_Page_Grid, so that at least one card is not eaten until Haunt_Overload.)
4. SUPERSEDED by Requirement 19.3, which pauses all Ghost timers with Game_Time. (Former text: THE Eat_Scheduler SHALL pause with Game_Time while the browser tab is hidden and SHALL resume with the remaining interval.)
5. WHEN a card becomes an Eaten_Card, which Requirement 19.1 defines as all 4 Bites gone, THE Game_Engine SHALL cover it with the `gb-eaten` visual (a darkened or ghosted card with bite marks or an empty slot), set `pointer-events: none` and `aria-hidden="true"` on it, and keep its content and data in the DOM.
6. THE Game_Engine SHALL leave the data, text, links and event listeners of every Eaten_Card unchanged.
7. SUPERSEDED by Requirements 19.4 and 19.19. (Former text: WHILE a card is an Eaten_Card, THE Game_Engine SHALL treat its slot as open space where Ghosts cannot hide, per Requirement 9.10.)
8. SUPERSEDED by Requirement 19.15, which restores one Bite instead of a whole card. (Former text: WHEN the player makes a Hit, THE Game_Engine SHALL restore the most recently Eaten_Card by fading it back in and SHALL show a "+restore" floating feedback near it.)
9. WHEN a Hit happens and no card has a consumed Bite, THE Game_Engine SHALL award the Hit as usual and show no restore feedback. (Amended by Requirement 19.17.)
10. THE Game_Engine SHALL keep the Score, credit reward rule (100 points earns 10 credits once per 24 hours), scoring bounds and Wave schedule unchanged by card eating and restoring.
11. WHEN a Run ends for any reason, THE Game_Engine SHALL restore all cards at once, remove every `gb-eaten` class, bite class, `data-bites` attribute, `aria-hidden` and inline style it added and stop all Ghost timers, before the End_Screen finishes opening. (Amended by Requirement 19.21.)
12. WHERE the browser reports `prefers-reduced-motion: reduce`, THE Game_Engine SHALL apply and remove the `gb-eaten` visual instantly, with no animation. (Extended to bites by Requirement 19.23.)
13. WHILE a Run is active, THE Game_Engine SHALL keep cards unclickable for normal catalog actions as in Requirement 7, and a click on an Eaten_Card area SHALL be counted as a Miss in the same way as a click on any other Arena area.
14. THE card-eating mechanic SHALL make no server request and SHALL change no PHP, SQL, API or database behavior.

### Requirement 19: Ghost-driven bite-by-bite card eating (revision 2, client-side only)

**User Story:** As a player, I want the ghosts themselves to fly to the cards and eat them bite by bite, so that I can see who is doing the damage, scare them off and bust them to win the bites back.

This requirement replaces the timer-based Eat_Scheduler of Requirement 18 and the hide, peek and dart behavior of Requirement 9. The superseded criteria stay in place, marked SUPERSEDED, so that existing numbers remain valid. Nothing here changes any server, credit, scoring-bound, Wave schedule, database or API behavior.

#### Acceptance Criteria

1. THE Game_Engine SHALL divide each card in the First_Page_Grid into 4 Bites, SHALL expose the Bite_Level in the card's `data-bites` attribute from 0 to 4 and SHALL show an increasing bitten or grey overlay through the `gb-bite-1` to `gb-bite-4` classes, and SHALL mark a card as an Eaten_Card with `gb-eaten` when its Bite_Level reaches 4.
2. WHEN a Run starts, THE Game_Engine SHALL set the Bite_Level of every card to 0.
3. WHILE the browser tab is hidden, THE Game_Engine SHALL pause every Ghost state timer, Bite_Duration and Flee timer together with Game_Time and SHALL resume them with their remaining time when the tab becomes visible.
4. (AMENDED by Requirement 20: a Ghost may be briefly near-invisible during a Travel_Fade, but stays clickable.) THE Game_Engine SHALL keep every Ghost clickable in every Ghost state, SHALL keep every Ghost visible except during a Travel_Fade, SHALL provide no hide, peek, dart or hidden state, and SHALL apply no `z-index` or `pointer-events` change that prevents a click on a Ghost.
5. WHEN a Miss lands within the Miss_Scare_Radius of a feeding Ghost, THE Game_Engine SHALL make that Ghost Flee.
6. WHEN the pointer enters the Pointer_Scare_Radius of a feeding Ghost, THE Game_Engine SHALL make that Ghost Flee, and SHALL treat only the moment of entering as a Disturbance, so that a pointer that rests inside the radius does not repeat it.
7. WHEN a Ghost spawns, THE Ghost_State_Machine SHALL place it in the Seek state with a Target_Card, and SHALL place it in the Glide state when no non-eaten card exists.
8. WHILE a Ghost is in the Seek state, THE Game_Engine SHALL move it toward its Target_Card at a speed between 60 and 140 pixels per second, and WHEN it reaches the Target_Card, THE Ghost_State_Machine SHALL change it to the Eat state.
9. WHEN a Ghost chooses a Target_Card, THE Game_Engine SHALL select among the non-eaten cards those with the fewest Ghosts assigned, SHALL pick the nearest of them, and SHALL pick any non-eaten card, excluding the card the Ghost just fled from where another exists, when no such card is found.
10. WHILE a Ghost is in the Eat state, THE Game_Engine SHALL show it sitting on its Target_Card in a feeding pose and SHALL consume one Bite from that card each time a random Bite_Duration of 1 to 2 seconds of Game_Time has passed, drawn anew for each Bite.
11. WHILE several Ghosts feed on one card, THE Game_Engine SHALL run the Bite_Duration of each Ghost independently, so that the card is consumed faster.
12. WHEN the Bite_Level of a Target_Card reaches 4, THE Ghost_State_Machine SHALL make every Ghost feeding on it choose a new Target_Card, and WHEN no non-eaten card exists, THE Ghost_State_Machine SHALL change those Ghosts to the Glide state.
13. WHILE a Ghost is in the Flee state, THE Game_Engine SHALL run it along a path away from the Disturbance for a random 1.5 to 2.5 seconds of Game_Time at 1.5 to 2 times its Glide speed, inside the Arena bounds, and SHALL keep it visible and clickable.
14. WHEN the Flee state ends, THE Ghost_State_Machine SHALL choose a new Target_Card as in criterion 9 and change the Ghost to the Seek state.
15. WHEN the player makes a Hit on a Ghost, THE Game_Engine SHALL add 10 to the Score as before, pop and remove that Ghost, and restore one Bite of the card in the newest entry of the Bite_Log, decreasing its Bite_Level by 1, removing `gb-eaten` when the card was an Eaten_Card, and showing a "+restore" cue on that card.
16. WHEN a Ghost that is in the Eat state is removed by a Hit, THE Game_Engine SHALL stop all further Bites by that Ghost.
17. WHEN a Hit happens and the Bite_Log is empty, THE Game_Engine SHALL award the Hit as usual and show no restore cue.
18. WHEN a card has restored Bites and Ghosts are in the Glide state, THE Ghost_State_Machine SHALL change those Ghosts to the Seek state with a Target_Card.
19. IF every card is an Eaten_Card, THEN THE Game_Engine SHALL keep the grid layout with an empty slot for every card, SHALL let the Ghosts glide and SHALL continue the Run until Haunt_Overload, Stop & Save or a view change.
20. WHILE a card is an Eaten_Card, THE Game_Engine SHALL hide its content from keyboard focus and assistive technology, using `visibility: hidden` on its content or `tabindex="-1"` with `aria-hidden="true"`, and SHALL keep the content and data in the DOM.
21. WHEN a Run ends for any reason, THE Game_Engine SHALL remove every `data-bites` attribute, `gb-bite-*` class, `gb-eaten` class, `gb-restoring` class, `aria-hidden`, `tabindex` change and inline style it added to the cards, and SHALL stop every Ghost timer, before the End_Screen finishes opening.
22. THE Info_Box SHALL state in its bullets that ghosts eat the cards bite by bite, that a miss-click or the pointer near a feeding ghost scares it away, and that busting a ghost restores bites, and SHALL contain no wording about ghosts hiding.
23. WHERE the browser reports `prefers-reduced-motion: reduce`, THE Game_Engine SHALL move a Ghost to its next position by a jump instead of a glide, SHALL change the Bite_Level and `gb-eaten` visuals instantly, and SHALL show no Flee animation, so that a disturbed Ghost jumps to its new Target_Card.
24. THE Game_Engine SHALL keep the HUD, the Reward_Meter, the guest Meter_Label, the Live_Score_Tracker, the Wave schedule, the Haunt_Overload threshold of 25, the Score rules, the Miss rules and the credit reward rule unchanged by ghost-driven eating.
25. THE ghost-driven eating mechanic SHALL make no server request and SHALL change no PHP, SQL, API, credit or database behavior.

### Requirement 20: Travel fade and mouse-approach dash (revision 3, client-side only)

**User Story:** As a player, I want travelling ghosts to sometimes fade out and to dodge my mouse, so that busting them takes more skill, while every ghost stays clickable.

This requirement adds two behaviors to the Ghost_State_Machine in `public/js/ghostbusters.js`. It amends Requirement 19.4 (ghosts no longer stay fully visible at all times) and Requirement 19.13 is unchanged. Nothing here changes any server, credit, scoring, Wave schedule, database or API behavior. The existing Disturbance rules of Requirement 19.5 and 19.6 (60 px pointer, 150 px Miss, leading to Flee) are unchanged.

#### Acceptance Criteria

1. WHILE a Ghost is in the Seek or Glide state, THE Game_Engine SHALL be allowed to start a Travel_Fade on that Ghost at most once per random 3 to 5 seconds of Game_Time of travel, checked on each tick.
2. WHEN a Travel_Fade starts, THE Game_Engine SHALL add the `gb-ghost-faded` class so that the Ghost reaches an opacity of about 0.12, SHALL keep it faded for a random 800 to 1200 milliseconds of Game_Time, and SHALL then remove the class so that the Ghost fades back in.
3. WHILE a Ghost is in the Eat or Flee state, THE Game_Engine SHALL start no Travel_Fade on that Ghost.
4. WHEN a Ghost enters the Eat state, THE Game_Engine SHALL end any Travel_Fade on that Ghost at once, so that a feeding Ghost is fully visible.
5. WHILE a Ghost carries `gb-ghost-faded`, THE Game_Engine SHALL keep it clickable, and WHEN the player clicks it, THE Game_Engine SHALL count a Hit of +10 points as for any other Ghost.
6. THE Game_Engine SHALL time every Travel_Fade, every Dash and every Dash cooldown on Game_Time, so that they pause while the browser tab is hidden and resume with their remaining time.
7. WHILE a Ghost carries `gb-ghost-faded`, THE Game_Engine SHALL keep the Ghost `aria-hidden="true"`, so that a faded Ghost causes no announcement.
8. WHERE the browser reports `prefers-reduced-motion: reduce`, THE `gb-ghost-faded` class SHALL change the opacity instantly with no transition, and WHERE it does not, THE class SHALL change the opacity with a CSS opacity transition.
9. WHILE a Ghost is in the Seek or Glide state and is not fleeing and not in a Dash cooldown, WHEN the pointer enters the Approach_Radius of that Ghost, THE Game_Engine SHALL start a Dash on that Ghost.
10. THE Game_Engine SHALL treat only the moment of entering the Approach_Radius as a trigger, so that a pointer that rests inside the radius does not start another Dash.
11. WHEN a Dash starts, THE Game_Engine SHALL add the `gb-ghost-dashing` class, SHALL end any Travel_Fade on that Ghost, and SHALL move the Ghost directly away from the pointer at 2 to 2.5 times its normal speed for a random 0.6 to 0.9 seconds of Game_Time.
12. WHILE a Ghost is dashing, THE Game_Engine SHALL keep it visible, clickable and inside the Arena bounds, reflecting it off the Arena walls.
13. WHEN a Dash ends, THE Game_Engine SHALL remove the `gb-ghost-dashing` class and return the Ghost to its previous state, and WHEN that state is Seek, THE Game_Engine SHALL recompute the path to the Target_Card.
14. WHEN a Dash ends, THE Game_Engine SHALL start a Dash cooldown of 1.2 seconds of Game_Time, during which that Ghost starts no new Dash.
15. WHILE a Ghost is in the Eat or Flee state, THE Game_Engine SHALL start no Dash on that Ghost.
16. WHEN a Disturbance makes a Ghost Flee, THE Game_Engine SHALL end any Dash and Travel_Fade on that Ghost.
17. WHEN the input is touch or a pointer without hover, THE Game_Engine SHALL start no Dash, using the same rule as the pointer scare of Requirement 19.6.
18. WHERE the browser reports `prefers-reduced-motion: reduce`, THE Game_Engine SHALL move the Ghost a short distance directly away from the pointer by one jump instead of a Dash animation.
19. WHEN a Run ends for any reason, THE Game_Engine SHALL remove `gb-ghost-faded`, `gb-ghost-dashing` and every Travel_Fade and Dash timer before the End_Screen finishes opening.
20. THE Info_Box SHALL contain one added short bullet stating that ghosts sometimes fade out while flying and dodge the mouse, but can still be clicked.
21. THE Game_Engine SHALL keep the HUD, the Reward_Meter, the Live_Score_Tracker, the Wave schedule, the Haunt_Overload threshold of 25, the Score rules, the Miss rules and the credit reward rule unchanged by the Travel_Fade and the Dash.
22. THE Travel_Fade and the Dash SHALL make no server request and SHALL change no PHP, SQL, API, credit or database behavior.
23. WHEN `public/css/styles.css` or `public/js/ghostbusters.js` changes for this revision, THE change SHALL bump the `?v=` value of each changed file by 0.1 in `public/index.html` in the same change.

### Requirement 21: Redirect only when playing, instant next Wave, human-speed validation (revision 4)

**User Story:** As a player, I want the Ghost_Sign to explain the game without moving me away from my page, and I want the next Wave to arrive at once when I clear every ghost, so that I only leave my page when I choose to play and strong play is never held back by a fixed clock.

#### Acceptance Criteria

1. WHEN the player clicks the Ghost_Sign and no Run, Countdown, Info_Box, open modal or open Leaderboard_View blocks it, THE Game_Engine SHALL open the Info_Box on the current view, whichever view that is, and SHALL not navigate, scroll or lock any control before the player acts on the Info_Box.
2. WHEN the player clicks Start in the Info_Box, THE Game_Engine SHALL close the Info_Box and, when another view than the Catalog_Page is shown, SHALL navigate to the Catalog_Page through the existing view-switching code in `views.js`.
3. WHEN the Catalog_Page is shown after the Start press, THE Game_Engine SHALL wait until the First_Page_Grid holds its rendered cards, SHALL scroll the First_Page_Grid with its 6-card first page into the viewport (AMENDED by Requirement 24.1: top edge 12 pixels below the sticky header) and SHALL then run the 3-second Countdown of Requirement 16.
4. WHEN a Run is active and Active_Ghosts becomes 0 before the next scheduled Wave time, THE Game_Engine SHALL spawn the next Wave in the same tick, as an Early_Wave.
5. WHEN an Early_Wave spawns, THE Game_Engine SHALL set the next scheduled Wave time to the Game_Time of that Early_Wave plus 10 seconds (WAVE_MS), so that the Wave schedule shifts instead of keeping a fixed clock.
6. WHEN Wave `k` spawns for any reason, THE Game_Engine SHALL spawn `k + 1` Ghosts and SHALL set Max_Wave to `k`.
7. WHILE Active_Ghosts is above 0 at the next scheduled Wave time, THE Game_Engine SHALL spawn the next Wave on that timer, and the timer spawn SHALL set the following scheduled Wave time to the spawn Game_Time plus 10 seconds.
8. THE Ghost_Service SHALL accept a result only when `ghosts_busted <= floor(3 * elapsed) + 2`, where `elapsed` is the server-measured elapsed seconds. (Replaces Requirement 4.8. This is the Human_Speed_Ceiling: about 3 busts per second plus the 2 Ghosts of Wave 1.)
9. THE Ghost_Service SHALL apply no fixed total cap on `ghosts_busted`, and SHALL bound it only by the Human_Speed_Ceiling of criterion 8 and the click-rate ceiling of Requirement 4.10, because Haunt_Overload limits 25 simultaneous live Ghosts and not the total Ghosts busted over a Run. As a result a Member's best score can exceed 250.
10. THE Ghost_Service SHALL accept a result only when `max_wave >= 1` and `max_wave <= floor((elapsed + 2) / 10) + 1 + W(ghosts_busted)`, where `W(b)` is the largest integer `w >= 0` with `w * (w + 3) / 2 <= b`. (Replaces Requirement 4.9.) The bound is sound because the timer alone reaches at most `floor((elapsed + 2) / 10) + 1` Waves, because the shifted schedule only delays timer Waves, and because every Early_Wave to Wave `n` needs every Ghost of Waves 1 to `n - 1` busted, which takes at least `(n - 1) * (n + 2) / 2` busts, so at most `W(ghosts_busted)` extra Waves can come from clearing early.
11. WHEN the player clicks Cancel, presses Escape or closes the Info_Box, THE Game_Engine SHALL leave the player on the page the click came from, with no navigation, no scroll, no lock change, no `start` request and no Ghost_Session.
12. WHILE the Skip_Flag is set in `sessionStorage`, THE Game_Engine SHALL treat a Ghost_Sign click on any view like a Start press, which means it navigates to the Catalog_Page when needed, scrolls the First_Page_Grid into view and runs the Countdown without showing the Info_Box.
13. THE HUD SHALL show the Ghosts stat as the number of live Ghosts out of the Haunt_Overload limit, for example `Ghosts 3 / 25` for 3 live Ghosts, and SHALL update it at once on every spawn and every Hit. (Amends Requirements 6.6 and 16.12, which counted Ghosts spawned.)
14. THE `tests/` folder SHALL replace the spawn-ceiling and max-wave tests with tests for the Human_Speed_Ceiling, the new max-wave formula and `ghost_waves_clearable()`, and SHALL keep the score-bound and click-rate tests isolating their own rules.
15. WHEN an Early_Wave spawns, THE Game_Engine MAY announce "Wave k!" through the existing `aria-live` announcer, at most once per Wave.
16. THE Game_Engine SHALL keep the Haunt_Overload threshold of 25 simultaneous live Ghosts, the Score rules, the Miss rules, the HUD layout and the credit reward rules unchanged by this requirement.
17. THE Ghost_Service SHALL keep the score bound rule of Requirement 4.7, the click-rate ceiling of Requirement 4.10, the reward rules of Requirement 5 and every database and API behavior unchanged, and this requirement SHALL add no schema change.
18. WHEN `public/js/ghostbusters.js` changes for this revision, THE change SHALL bump the `?v=` value of each changed file by 0.1 in `public/index.html` in the same change.

### Requirement 22: Local time on the Leaderboard and next-reward time in the rules (revision 5)

**User Story:** As a player, I want leaderboard dates shown in my own time zone and the rules box to tell me when I can win the prize again, so that I never have to guess what a server date means or when my 24 hours end.

#### Acceptance Criteria

1. WHEN `board` is `ghosts`, THE Leaderboard_Service SHALL return every row with an integer `ended_at_unix` (seconds since the Unix epoch) for the Member's Best_Run, in addition to the keys of Requirement 12.9.
2. THE Leaderboard_Service SHALL compute `ended_at_unix` in SQL with `UNIX_TIMESTAMP(ended_at)`, so the value is correct whatever the MySQL session time zone.
3. WHERE a separate `me` row is returned on the ghosts board, THE Leaderboard_Service SHALL include `ended_at_unix` in that row as well.
4. THE Leaderboard_Service SHALL keep the existing `date` string field in every ghosts row, for backward compatibility.
5. THE contributors board SHALL stay unchanged, because it has no timestamps.
6. THE Status_Action SHALL accept only GET requests, SHALL answer other methods with HTTP 405, and SHALL need no login.
7. WHEN a Guest calls the Status_Action, THE Quest_Endpoint SHALL answer HTTP 200 with `guest` true and no other Member fields.
8. WHEN a Member calls the Status_Action, THE Quest_Endpoint SHALL return `reward_eligible`, `cooldown_remaining_seconds`, `next_eligible_at_unix` (an integer, or null when no cooldown is active), `reward_score` (100), `reward_credits` (10) and `personal_best`.
9. THE Status_Action SHALL write no database row, SHALL create no Ghost_Session, SHALL spend no credits, SHALL make no wallet or ledger change and SHALL derive the Member only from the session, ignoring any user id in the request.
10. THE Ghost_Service SHALL provide `ghost_next_eligible_at(PDO, int userId): ?int`, which returns `UNIX_TIMESTAMP(ended_at) + 86400` of the Member's latest paid Ghost_Session, and returns null when the Member has no paid Ghost_Session or that time has already passed.
11. THE Ghost_Service SHALL reuse `ghost_next_eligible_at()` for the `start` answer, the `cooldown` reward object of the `finish` answer and the Status_Action, each carrying the value as `next_eligible_at_unix`, and for any Member state `next_eligible_at_unix` SHALL be null exactly when `cooldown_remaining_seconds` is 0, and otherwise SHALL equal the server's current Unix time plus `cooldown_remaining_seconds`, within 1 second.
12. THE Top_Ghost_Busters tab SHALL show the Best_Run time in a column headed "When", formatted from `ended_at_unix` in the viewer's Local_Time by the browser with a medium date style and a short time style. (AMENDED by Requirement 23.14 to 23.18: the formatters must not combine `dateStyle` or `timeStyle` with `timeZoneName`, which broke this display.)
13. THE Leaderboard_View SHALL give each "When" cell a `title` attribute with the full Local_Time timestamp and the time zone name. (AMENDED by Requirement 23.17: the tooltip formatter uses `timeStyle: 'long'` or explicit fields.)
14. IF a ghosts row has no finite `ended_at_unix`, THEN THE Leaderboard_View SHALL show the `date` string instead.
15. WHEN a logged-in Member opens the Info_Box, THE Game_Engine SHALL request the Status_Action and, when the answer arrives while the Info_Box is still open, SHALL show the Reward_Status_Line. (AMENDED by Requirement 23.10 to 23.12: the line is shown in the yellow Callout after the rules list and before the buttons.)
16. WHEN the Status_Action reports `reward_eligible` true, THE Reward_Status_Line SHALL read "The 10-credit prize is available now: reach 100 points."
17. WHEN the Status_Action reports `reward_eligible` false, THE Reward_Status_Line SHALL read "You already won today's prize. You can win 10 credits again from <Local_Time>.", where <Local_Time> is formatted from `next_eligible_at_unix`.
18. WHEN the reward status of a `finish` answer is `cooldown`, THE End_Screen SHALL show the same "from <Local_Time>" text, formatted from the `next_eligible_at_unix` of the reward object.
19. THE Game_Engine SHALL format Local_Time from `next_eligible_at_unix` and SHALL use `cooldown_remaining_seconds` only when `next_eligible_at_unix` is missing.
20. IF the Status_Action call fails or the viewer is a Guest, THEN THE Info_Box SHALL show no Reward_Status_Line (a Guest keeps the Guest_Note of Requirement 17.6, AMENDED by Requirement 23.1) and SHALL stay fully usable, with no error text and no blocked Start button.
21. THE `tests/` folder SHALL cover the `ended_at_unix` row shape, the Status_Action (405, Guest shape, Member shape, no writes) and `ghost_next_eligible_at()` against the Reward_Cooldown.
22. WHEN `public/js/leaderboard.js` or `public/js/ghostbusters.js` changes for this revision, THE change SHALL bump the `?v=` value of each changed file by 0.1 in `public/index.html` in the same change.
23. THE Ghost_Service SHALL keep the rolling 24-hour Reward_Cooldown, the reward rules of Requirement 5 and the validation rules of Requirement 4 unchanged, and this requirement SHALL add no schema change.

### Requirement 23: One-line guest note, shortest-first rules, reward callout, leaderboard time fix (revision 6)

**User Story:** As a player, I want a compact rules box with the shortest rules first and the reward status clearly highlighted, and I want leaderboard times in my own time zone, so that I can read the rules at a glance and trust the dates I see.

#### Acceptance Criteria

1. THE Info_Box SHALL show the Guest_Note text "Guests can play. Log in to win credits." in place of "Log in to earn credits. You can still play without an account." (AMENDED: replaces the Guest_Note text of Requirement 17 and Requirement 22).
2. THE Guest_Note text SHALL contain at most 40 characters.
3. WHILE the viewport is at desktop width and the Info_Box dialog max-width is 480px, THE Guest_Note SHALL render on one line.
4. WHILE the viewport is very narrow, THE Guest_Note SHALL wrap onto a second line with no clipped text and no horizontal scroll bar.
5. THE End_Screen SHALL keep the longer login explanation for Guests (AMENDED: Requirement 11.14 is unchanged and remains the only place for the longer text).
6. THE HUD Meter_Label for Guests SHALL stay "Log in to earn".
7. THE Info_Box SHALL list its rule bullets in ascending order of character length, shortest first and longest last (AMENDED: replaces the bullet order of Requirement 17).
8. THE Info_Box SHALL take the bullets from one fixed array that is pre-sorted by the character length of the final strings, so that the order is the same on every render and a test can verify it.
9. THE Info_Box SHALL contain these bullets in this order (AMENDED by Requirement 26.17: "Turn sound on for spooky effects." is inserted as the second bullet, because it is 33 characters long): "Stop & Save ends the run.", "Click a ghost to bust it: +10 points.", "Every ghost you bust restores one bite.", "Click anything else and it is a miss: -5 points.", "Reach 100 points to earn 10 credits, once every 24 hours. You need to be logged in.", "Ghosts sometimes fade out while flying and dodge your mouse, but you can still click them.", "A miss-click near a feeding ghost, or moving the pointer close to it, scares it away for a moment.", and "Ghosts come in waves, fly to the explainer cards and eat them bite by bite. Four bites and a card is gone." (AMENDED: wording is kept as listed; if the character lengths do not give this order, THE implementation SHALL follow the ascending length of the final strings and update this list in the same change).
10. WHEN a logged-in Member opens the Info_Box, THE Info_Box SHALL show the Reward_Status_Line inside a yellow Callout placed after the rules list and before the buttons (AMENDED: replaces the plain-line placement of Requirement 22).
11. THE Guest_Note and the Reward_Status_Line SHALL share one Callout CSS class and SHALL use the same Neo-Brutalist border, padding and yellow background.
12. WHEN the Reward_Status_Line reports a prize already won, THE Info_Box SHALL show the local date and time of the next available prize in bold inside the Callout.
13. THE Info_Box SHALL write the Guest_Note and the Reward_Status_Line with `textContent` or DOM text nodes only, never `innerHTML`.
14. THE Leaderboard_View SHALL show each "When" cell as a local date and time in the viewer's time zone, for example "Nov 29, 2026, 8:15 PM", and SHALL fall back to the plain `date` string only when the browser cannot format the value (AMENDED: corrects Requirement 22 and Requirement 12).
15. THE Leaderboard_View SHALL create the cell formatter and the tooltip formatter each inside its own try/catch, so that a failure of one formatter does not disable the other.
16. THE Leaderboard_View SHALL create the cell formatter with the options `{ dateStyle: 'medium', timeStyle: 'short' }`.
17. THE Leaderboard_View SHALL create the tooltip formatter with either `{ dateStyle: 'full', timeStyle: 'long' }` or explicit fields (weekday, year, month, day, hour, minute, second, timeZoneName) and no `dateStyle` or `timeStyle`.
18. THE `leaderboard.js` and `ghostbusters.js` files SHALL NOT combine `dateStyle` or `timeStyle` with `timeZoneName` in one `Intl.DateTimeFormat` options object, because browsers throw a TypeError for that combination.
19. WHEN `public/js/ghostbusters.js`, `public/js/leaderboard.js` or `public/css/styles.css` changes for this revision, THE change SHALL bump the `?v=` value of each changed file by 0.1 in `public/index.html` in the same change (`styles.css` 10.6 to 10.7, `ghostbusters.js` 1.9 to 2.0, `leaderboard.js` 1.2 to 1.3).
20. THE Info_Box and Leaderboard_View changes SHALL change no credit, validation, cooldown, anti-farming, schema or security rule.

### Requirement 24: Playing field top visible below the sticky header (revision 7, client-side only)

**User Story:** As a player, I want the whole top edge of the card grid to be visible below the sticky header when the Countdown starts, so that I can see every card from the first second of play.

#### Acceptance Criteria

1. WHEN the Countdown starts and again just before play begins, THE Game_Engine SHALL scroll the First_Page_Grid so that its top edge sits 12 pixels below the bottom of the `.site-header` element (target scroll position = `window.scrollY + grid.getBoundingClientRect().top - headerHeight - 12`, with `headerHeight` read from the `.site-header` bounding rect and 0 when absent, clamped at 0), using smooth scrolling unless the browser reports `prefers-reduced-motion: reduce`, with an instant re-check before play begins that corrects the position only when it is off by more than 4 pixels, and with no scroll while the Run is active; THE `.card-grid` rule SHALL also set `scroll-margin-top` as a fallback for `scrollIntoView`; WHEN `public/js/ghostbusters.js` or `public/css/styles.css` changes for this revision, THE change SHALL bump the `?v=` value of each changed file by 0.1 in `public/index.html` in the same change (`ghostbusters.js` 2.0 to 2.1, `styles.css` 10.7 to 10.8).

### Requirement 25: Game over screen that the player always sees (revision 8, bug fix, client-side only)

**User Story:** As a player, I want to see a clear "GAME OVER" result when my run ends, so that rapid clicking at the end of a run never closes the result screen before I can read it.

Root cause: `showEndScreen()` in `public/js/ghostbusters.js` opens the End_Screen with `window.Modal.open()`, and `public/js/modal.js` closes any modal when a mousedown and a click land on its backdrop. The player is still clicking quickly when the Run ends, so the next click hits the backdrop and closes the End_Screen at once.

#### Acceptance Criteria

1. THE `Modal.open()` helper SHALL accept an option `dismissOnBackdrop` that defaults to true.
2. WHERE `dismissOnBackdrop` is false, THE Modal SHALL ignore a mousedown and click on its backdrop and SHALL stay open.
3. WHEN `Modal.open()` is called without the `dismissOnBackdrop` option, THE Modal SHALL keep closing on a backdrop click as before, so every other modal is unchanged.
4. THE Game_Engine SHALL open the End_Screen with `dismissOnBackdrop: false`.
5. SUPERSEDED by Requirement 27.11. (Former text: WHILE the End_Screen is open, THE End_Screen SHALL close through its buttons, its X button or the Escape key.)
6. WHILE the End_Screen is open, THE End_Screen SHALL stay open when the player clicks the backdrop.
7. THE End_Screen title SHALL read "Game over: Haunt Overload!" when the Run ended by Haunt_Overload and "Game over: Run saved" when the Run ended by Stop & Save.
8. WHEN the End_Screen opens, THE End_Screen SHALL ignore activation of each of its buttons for the first 500 ms (the Input_Guard).
9. WHEN a Run ends, THE Game_Engine SHALL show the Game_Over_Overlay for 1600 ms and SHALL then fade it out and open the End_Screen.
10. THE Game_Over_Overlay SHALL cover the full screen, use the spooky Neo-Brutalist style of the class `gb-gameover`, and show a large "GAME OVER" title, a reason line and the final Score.
11. WHEN the Run ended by Haunt_Overload, THE Game_Over_Overlay SHALL show the reason line "Haunt Overload! 25 ghosts took over."
12. WHEN the Run ended by Stop & Save, THE Game_Over_Overlay SHALL show the reason line "You stopped the run."
13. WHEN the Run ended for any other reason, THE Game_Over_Overlay SHALL show the reason line "Run ended."
14. WHILE the Game_Over_Overlay is shown, THE Game_Over_Overlay SHALL receive every pointer event and SHALL let no click reach the page, the cards or the Arena.
15. WHEN the Game_Over_Overlay appears, THE Game_Over_Overlay SHALL announce its title, reason line and Score once through an `aria-live="assertive"` region.
16. WHERE the browser reports `prefers-reduced-motion: reduce`, THE Game_Over_Overlay SHALL show and hide without animation and SHALL stay visible for the same 1600 ms.
17. WHEN the player presses Escape, or clicks the Game_Over_Overlay at least 600 ms after it appeared, THE Game_Engine SHALL close the Game_Over_Overlay at once and open the End_Screen.
18. WHEN the player clicks the Game_Over_Overlay less than 600 ms after it appeared, THE Game_Over_Overlay SHALL swallow the click and stay shown.
19. WHEN a Run ends, THE Game_Engine SHALL send the `finish` request at once, as in Requirement 11.3, and SHALL NOT wait for the Game_Over_Overlay to finish.
20. IF the `finish` answer arrives while the Game_Over_Overlay is shown, THEN THE Game_Engine SHALL keep the answer and SHALL show it when the End_Screen opens.
21. IF a view change or a new launch happens while the Game_Over_Overlay is shown, THEN THE Game_Engine SHALL remove the Game_Over_Overlay, its timers and its listeners.
22. THE Game_Over_Overlay and the Input_Guard SHALL change no credit, validation, cooldown, scoring, schema or security rule and SHALL make no server or Gemini call of their own.
23. WHEN `public/js/modal.js`, `public/js/ghostbusters.js` or `public/css/styles.css` changes for this revision, THE change SHALL bump the `?v=` value of each changed file by 0.1 in `public/index.html` in the same change.

### Requirement 26: Spooky sound during a run (revision 8, client-side only)

**User Story:** As a player, I want optional spooky sound effects, ambience and voice lines while I play, so that the game feels more alive, and I want to mute them at any time.

The sound layer is synthesized in the browser. It uses no audio files, no network request and no Gemini call, so paid text-to-speech is never used in a loop or per game event, which respects the cost guardrails in `tech.md`.

#### Acceptance Criteria

1. THE Ghost_Sound module SHALL live in the new file `public/js/ghostsound.js` and SHALL expose `window.GhostSound` with the functions `init()`, `setMuted(bool)`, `isMuted()`, `play(name)`, `say(text)`, `startAmbience()`, `stopAmbience()` and `stopAll()`.
2. THE Ghost_Sound module SHALL load no audio file, make no `fetch` or `XMLHttpRequest` call, create no `Audio` element from a URL and call no Gemini endpoint.
3. THE Ghost_Sound module SHALL synthesize every effect with the Web Audio API, using oscillator nodes, gain nodes, biquad filters and a generated noise buffer.
4. THE Ghost_Sound module SHALL route all sound through one master gain of about 0.25.
5. WHEN `play('hit')` is called, THE Ghost_Sound module SHALL play a short bright zap or pop with a rising pitch.
6. WHEN `play('miss')` is called, THE Ghost_Sound module SHALL play a low descending "womp".
7. WHEN `play('bite')` is called, THE Ghost_Sound module SHALL play a soft crunch, and SHALL play at most one bite sound every 250 ms.
8. WHEN `play('eaten')` is called, THE Ghost_Sound module SHALL play a deeper thud.
9. WHEN `play('wave')` is called, THE Ghost_Sound module SHALL play an eerie rising whoosh.
10. WHEN `play('tick')` is called, THE Ghost_Sound module SHALL play a short tick, and WHEN `play('go')` is called, THE Ghost_Sound module SHALL play a higher tone.
11. WHEN `play('overload')` is called, THE Ghost_Sound module SHALL play a slow descending minor-chord sting.
12. WHILE 8 sound voices are already playing, THE Ghost_Sound module SHALL skip a new effect instead of adding a ninth voice.
13. WHILE a Run is playing, THE Ghost_Sound module SHALL play a quiet ambience of two detuned oscillators through a low-pass filter with a slow low-frequency oscillator.
14. WHEN the Run ends or pauses because the tab is hidden, THE Ghost_Sound module SHALL fade the ambience out.
15. WHEN the tab becomes visible again and the Run resumes, THE Ghost_Sound module SHALL restart the ambience.
16. THE Game_Engine SHALL create or resume the audio context only from the player's Start click, so the browser autoplay rules are met.
17. THE Info_Box SHALL show the extra bullet "Turn sound on for spooky effects." (AMENDED by Requirement 27.12: the bullet now reads "Use the speaker button to mute sound.") and SHALL keep its bullets in ascending character length (AMENDS Requirement 23.9).
18. (AMENDED by Requirement 29.4 and 29.5: story lines now use a pitch of about 0.7 and a rate of about 0.9, and hit lines use the Hit_Voice_Settings.) WHEN the Game_Engine speaks a Voice_Line, THE Ghost_Sound module SHALL use the browser SpeechSynthesis API with a pitch between 0.4 and 0.6, a rate of about 0.85 and an English voice when one is available.
19. WHEN play starts, THE Game_Engine SHALL say "Let the haunting begin..."
20. AMENDED by Requirement 27.1 and 27.2. (Former text: WHEN a new Wave N spawns, THE Game_Engine SHALL say "Wave N... they are hungry." with the Wave number in place of N. Now only Wave 1 uses that wording; later Waves say "Wave N.")
21. (AMENDED by Requirement 29.1: the random lines are now "Gotcha!", "Busted!", "Begone, spirit!" and "Back to the grave!", and the same line never plays twice in a row.) WHEN a Hit happens and at least 6 seconds have passed since the last hit Voice_Line, THE Game_Engine SHALL say one of "Gotcha!", "Back to the shadows!" or "One less spirit.", chosen at random.
22. WHEN the player reaches a streak of 3 consecutive Misses, THE Game_Engine SHALL say "You missed... they are laughing."
23. WHEN the Run ends by Haunt_Overload, THE Game_Engine SHALL say "The haunting has won."
24. WHEN the Run ends by Stop & Save, THE Game_Engine SHALL say "You escaped... for now."
25. (AMENDED by Requirement 29.3 and 29.8 for hit lines: a hit line is dropped, never queued, when another line is still speaking at its delayed start.) WHILE the browser is still speaking a Voice_Line, THE Ghost_Sound module SHALL skip a new Voice_Line or cancel the old one, so two lines never overlap.
26. THE Game_Engine SHALL read no Score aloud for individual clicks.
27. IF `speechSynthesis` is unavailable, THEN THE Ghost_Sound module SHALL skip every Voice_Line and keep the effects working.
28. IF the Web Audio API is unavailable or the audio context cannot start, THEN THE Ghost_Sound module SHALL do nothing and THE Run SHALL play silently.
29. (AMENDED by Requirement 27.4: placement moves to the top of the right HUD panel. AMENDED again by Requirement 28.1: the Sound_Toggle is a body-level button in the Corner_Stack above the Live_Score_Tracker, not in the HUD.) THE HUD SHALL show the Sound_Toggle, a speaker icon button of the class `gb-sound-toggle` with `aria-pressed` and the accessible label "Sound on" or "Sound off".
30. SUPERSEDED by Requirement 27.7. (Former text: THE Info_Box SHALL show a checkbox labelled "Sound" whose initial state is the stored Sound_Preference.)
31. THE Ghost_Sound module SHALL store the Sound_Preference in `localStorage` under the key `xit_gb_sound`, with the default on, inside a try/catch so that a storage failure leaves the default.
32. WHEN the player mutes sound, THE Ghost_Sound module SHALL stop the ambience, every effect and any speech at once.
33. THE HUD rule `pointer-events: none` SHALL still let the Sound_Toggle receive clicks, as it does for Stop & Save. (AMENDED by Requirement 28.7: the Sound_Toggle now sits outside the HUD and sets `pointer-events: auto` itself.)
34. WHEN a Run ends, a Run is cancelled or the view changes, THE Game_Engine SHALL stop the ambience, cancel speech and disconnect the audio nodes it created.
35. WHILE no Run is playing, THE Ghost_Sound module SHALL play nothing, except the game over sting at the end of a Run.
36. WHERE the browser reports `prefers-reduced-motion: reduce`, THE Ghost_Sound module SHALL play sound as usual, and THE Game_Engine SHALL never require sound to play.
37. WHEN `public/js/ghostbusters.js` or `public/css/styles.css` changes for this revision, or the new file `public/js/ghostsound.js` is added, THE change SHALL bump the changed `?v=` values by 0.1 and SHALL add `ghostsound.js?v=1.0` before `ghostbusters.js` in `public/index.html`.
38. THE Ghost_Sound feature SHALL change no credit, validation, cooldown, scoring, schema or security rule.

### Requirement 27: Wave voice line, Sound_Toggle placement, checkbox-free Info_Box and strict End_Screen dismissal (revision 9, client-side only)

**User Story:** As a player, I want short wave announcements, a sound button I can find at the top of the HUD, a how-to-play box without extra options, and a result screen that only closes when I choose, so that the game stays quick to play and I never lose my result by accident.

This revision AMENDS Requirement 26.20 (Wave voice line), 26.29 and 26.33 (Sound_Toggle placement), SUPERSEDES Requirement 26.30 (Info_Box Sound checkbox), SUPERSEDES Requirement 17.9 to 17.11 (skip checkbox and Skip_Flag), AMENDS Requirements 17.1, 17.12, 11.11 and 21.12 (the Info_Box always opens), AMENDS Requirement 26.17 (sound bullet), and SUPERSEDES Requirement 25.5 and AMENDS Requirement 11.13 (End_Screen dismissal).

#### Acceptance Criteria

1. WHEN Wave 1 spawns, THE Game_Engine SHALL say "Wave 1... they are hungry." as a Voice_Line. (AMENDS Requirement 26.20.)
2. WHEN a Wave N spawns with N greater than 1, THE Game_Engine SHALL say "Wave N." with the Wave number in place of N, using the same Ghost_Sound voice settings as every other Voice_Line.
3. WHEN any Wave spawns, THE Game_Engine SHALL play the `wave` sound effect exactly as before, with no change to the effect on Wave 1 or on later Waves.
4. THE HUD SHALL place the Sound_Toggle (class `gb-sound-toggle`) at the top of the right HUD panel, above the Score stat as the first item in the stack, right-aligned in its own row. (AMENDS Requirements 26.29 and 26.33 for placement only.) (AMENDED by revision 10, Requirement 28.1: the Sound_Toggle is no longer inside the right HUD panel.)
5. THE Sound_Toggle SHALL keep its `aria-pressed` attribute, its accessible labels "Sound on" and "Sound off", and the Sound_Preference stored in `localStorage` under the key `xit_gb_sound`.
6. THE Sound_Toggle SHALL stay clickable under the HUD rule `pointer-events: none`, through the same exception that Stop & Save uses.
7. SUPERSEDED: THE Info_Box SHALL show no "Sound" checkbox (class `gb-info-sound`). THE Sound_Toggle SHALL be the only control for Ghost_Sound. (Supersedes Requirement 26.30.)
8. THE Info_Box SHALL contain only the rules bullet list, the guest note or the reward callout, and the "Cancel" and "Start" buttons, and SHALL contain no checkbox.
9. THE Info_Box SHALL show no "Don't show again this session" checkbox (class `gb-info-skip`), and THE Game_Engine SHALL no longer set the `sessionStorage` key `xit_gb_skip_info` from any code path. (Supersedes Requirement 17.9 and 17.10.)
10. WHEN the Game_Engine loads, THE Game_Engine SHALL call `sessionStorage.removeItem('xit_gb_skip_info')` inside a try/catch, so that a flag stored by an older session no longer skips the Info_Box. WHEN the player clicks the Ghost_Sign or the End_Screen Play Again button, THE Game_Engine SHALL always open the Info_Box before the Countdown. (Supersedes Requirement 17.11 and AMENDS Requirements 17.1, 17.12, 11.11 and 21.12.)
11. WHILE the End_Screen is open, THE End_Screen SHALL close only when the player clicks its X (close) button or one of its own action buttons (Play Again, View Leaderboard, Retry, or Sign In / OK), and SHALL ignore a backdrop click and the Escape key. (Supersedes Requirement 25.5 and AMENDS Requirement 11.13.)
12. THE Info_Box SHALL replace the bullet "Turn sound on for spooky effects." with "Use the speaker button to mute sound." and SHALL keep its bullets in ascending character length, shortest first. (AMENDS Requirements 26.17 and 23.9.)
13. THE `Modal.open()` helper SHALL accept an option `dismissOnEscape` that defaults to true, and SHALL disable Escape dismissal only when the option is explicitly `false`. WHEN `Modal.open()` is called without the option, every other modal SHALL keep closing on Escape as before.
14. THE Game_Engine SHALL open the End_Screen with `dismissOnBackdrop: false` and `dismissOnEscape: false`, and the Modal focus trap SHALL keep working for it.
15. WHEN the player presses Escape while the Game_Over_Overlay is shown, THE Game_Engine SHALL close the Game_Over_Overlay and open the End_Screen as in Requirement 25.17, and SHALL ensure the same keydown event is not handled a second time by the End_Screen, so that one Escape press never reaches the End_Screen.
16. THE End_Screen SHALL keep the 500 ms Input_Guard on its buttons from Requirement 25.8.
17. WHEN `public/js/modal.js`, `public/js/ghostbusters.js`, `public/css/styles.css` or `public/index.html` changes for this revision, THE change SHALL bump the `?v=` value of each changed script or stylesheet by 0.1 in `public/index.html` in the same change, and SHALL remove the unused `.gb-info-sound` and `.gb-info-skip` rules from `public/css/styles.css`.
18. THE changes in this Requirement SHALL change no credit, validation, cooldown, scoring, schema or security rule and SHALL make no server or Gemini call.
### Requirement 28: Sound_Toggle in a bottom-right Corner_Stack above the Live_Score_Tracker (revision 10, client-side only)

**User Story:** As a player, I want the sound button directly above my score in the bottom-right corner, so that I can mute sound without it sitting in the HUD or covering the game.

This revision AMENDS Requirement 27.4 and Requirements 26.29 and 26.33 for placement only. The Sound_Toggle leaves the right HUD panel.

Additional terms: **Corner_Stack** is the small fixed wrapper `.gb-corner` appended to `document.body` that holds the Sound_Toggle above the Live_Score_Tracker (`.gb-score-tracker`) in one column.

#### Acceptance Criteria

1. THE Sound_Toggle (class `gb-sound-toggle`) SHALL NOT be a child of the right HUD panel. (AMENDS Requirements 27.4, 26.29 and 26.33.)
2. WHILE a Run is playing, THE Game_Engine SHALL show the Sound_Toggle as a fixed, body-level button directly above the bottom-right Live_Score_Tracker, right-aligned with the Live_Score_Tracker.
3. THE Corner_Stack SHALL be a `.gb-corner` element with `position: fixed`, `right: 16px`, `bottom: 16px`, `display: flex`, `flex-direction: column`, `align-items: flex-end` and `gap: 10px`, which is the same corner that the Ghost_Sign uses. The Sound_Toggle SHALL be its first child and the Live_Score_Tracker its second child, so the two never overlap.
4. WHILE the viewport width is 600 px or less, THE Corner_Stack SHALL use `right: max(8px, env(safe-area-inset-right))` and `bottom: max(8px, env(safe-area-inset-bottom))`, with the same column layout and 10 px gap.
5. WHEN the Run begins (the same moment the Live_Score_Tracker is mounted), THE Game_Engine SHALL create the Corner_Stack, append it to `document.body` and mount the Sound_Toggle and the Live_Score_Tracker in it. WHEN the Run ends, is cancelled or the view changes, THE Game_Engine SHALL remove the Corner_Stack with both children.
6. THE Live_Score_Tracker SHALL stay a bare score digit box with no label. THE `.gb-score-tracker` rule SHALL no longer set its own fixed position, because the Corner_Stack positions it. THE Ghost_Sign SHALL keep its own fixed rule at `right: 16px; bottom: 16px` (and the safe-area form at 600 px or less), so it still sits in the same corner while no Run is playing.
7. THE Sound_Toggle SHALL keep `aria-pressed`, the accessible labels "Sound on" and "Sound off", the Sound_Preference stored under `xit_gb_sound`, and `pointer-events: auto`.
8. WHEN the player clicks the Sound_Toggle, THE Game_Engine SHALL NOT count the click as a Hit or a Miss, because the Corner_Stack is outside the arena.
9. THE HUD bottom reserve SHALL keep the HUD clear of both the Live_Score_Tracker and the Sound_Toggle, so that the HUD never covers the Sound_Toggle. THE reserve SHALL be at least the tracker height (44 px minimum), the 10 px gap, the toggle height and the 16 px corner offset, plus the safe-area inset.
10. WHEN `public/js/ghostbusters.js`, `public/css/styles.css` or `public/index.html` changes for this revision, THE change SHALL bump the `?v=` value of each changed script or stylesheet by 0.1 in `public/index.html` in the same change.
11. THE changes in this Requirement SHALL change no credit, validation, cooldown, scoring, schema or security rule and SHALL make no server or Gemini call.

### Requirement 29: Clearer, fresh hit voice lines (revision 11, client-side only)

**User Story:** As a player, I want the hit voice lines to be easy to hear and to vary, so that I notice the spooky commentary instead of missing it under the hit sound.

This revision AMENDS Requirements 26.18, 26.21 and 26.25 for hit lines and voice settings only. Additional terms: **Hit_Voice_Settings** are the options a hit line passes to `GhostSound.say()`: pitch 0.9, rate 1.0, volume 1, `delayMs` 180 and `interrupt` false. **Story_Line** is any Voice_Line other than a hit line (start, Wave, miss streak, Haunt_Overload and Stop & Save).

#### Acceptance Criteria

1. WHEN a Hit happens and at least 6 seconds have passed since the last hit Voice_Line, THE Game_Engine SHALL say exactly one of "Gotcha!", "Busted!", "Begone, spirit!" or "Back to the grave!", chosen at random, and SHALL NOT say "Back to the grave.", "One less haunting." or "Boo to you!". (AMENDS Requirement 26.21.)
2. THE Game_Engine SHALL NOT pick the same hit line twice in a row, and SHALL keep at most one hit line every 6 seconds.
3. THE `GhostSound.say(text, opts)` function SHALL accept an options object with the fields `interrupt`, `pitch`, `rate`, `volume` and `delayMs`, and SHALL treat a boolean second argument as `{ interrupt: <that boolean> }`, so every existing call keeps working. (AMENDS Requirement 26.25.)
4. WHEN the Game_Engine says a hit line, THE Game_Engine SHALL pass the Hit_Voice_Settings, so the hit line uses a pitch of 0.9, a rate of 1.0 and a volume of 1. (AMENDS Requirement 26.18.)
5. WHEN the Game_Engine says a Story_Line, THE Ghost_Sound module SHALL keep the low spooky voice and use a pitch of about 0.7 and a rate of about 0.9, instead of a pitch between 0.4 and 0.6 and a rate of about 0.85. (AMENDS Requirement 26.18.)
6. WHEN `say()` receives a `delayMs` greater than 0, THE Ghost_Sound module SHALL start the line after that many milliseconds, so a hit line starts about 180 ms after the hit sound effect.
7. WHEN a delayed line reaches its start time AND `speechSynthesis` is speaking or has a pending line, THEN THE Ghost_Sound module SHALL drop the delayed line, so lines never queue up.
8. IF a hit line is dropped, THEN THE Game_Engine SHALL still count the 6-second hit line window from the moment the line was requested.
9. WHILE a Voice_Line is speaking, THE Ghost_Sound module SHALL play the `hit` sound effect at a gain about 20 percent lower than normal (a factor of 0.8). The module SHALL return to the normal gain when the line ends or is cancelled.
10. WHEN the player mutes sound, THE Ghost_Sound module SHALL cancel the speech, clear every pending delayed line and stop every effect at once. (Keeps Requirement 26.32.)
11. WHEN a delayed line is pending AND a Run ends, is cancelled or the view changes, THE Game_Engine SHALL clear the pending line through `stopAll()`.
12. WHEN `public/js/ghostsound.js`, `public/js/ghostbusters.js` or `public/index.html` changes for this revision, THE change SHALL bump the `?v=` value of each changed script by 0.1 in `public/index.html` in the same change.
13. THE changes in this Requirement SHALL change no credit, validation, cooldown, scoring, schema or security rule and SHALL make no server or Gemini call.
## Discrepancies to flag (steering and docs left unchanged)

These do not block the spec. Per the request, the steering files are not edited here.

1. `product.md` section 6 still describes a daily CRON payout of 5 credits to the top contributor. That payout was removed, so section 6 and the "CRON" wording no longer match this spec.
2. `product.md` section 6 says the leaderboard ranks "video generations" at 2 points each. This spec ranks Published_Explainers instead, because a generated draft that is never published should not score.
3. `product.md` section 8 marks Side Quest as deferred. This spec defines it as Ghost Busters.
4. `tech.md` says `collab_expire_overdue()` "can be called from the daily CRON (Spec 04)". No CRON script is built, and the function is already called on reads, so the note is out of date.
5. `structure.md` lists `ghost-quest.php` but no leaderboard file. This spec puts the `leaderboard` action there.
6. `sql/README.md` reserved rule 2 names the ledger type `ghost_quest_bonus` and describes a score-based bonus. This spec uses `quest_reward` with a flat +10, and Requirement 15 updates the README line.
7. The request says the score "must equal" `ghosts_busted * 10 - misses * 5` floored at 0. The in-play Score clamps at 0 on every Miss, so a run that hits 0 and then misses again ends with a higher Score than that formula. Requirement 4 therefore uses the formula as a lower bound and `ghosts_busted * 10` as the upper bound. Equality holds whenever the Score never touched 0 before a Miss.
8. "Approved collab" is read as `xit_collab_requests.status = 'completed'`, and both the requester and the explainer creator earn the point. This is an assumption to confirm.
