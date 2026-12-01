# xplain it!

A community-owned micro-learning web app built for Kiroween 2026. Learners search a catalog of short explainers before spending credits, and the same credit wallet later funds generation, "Explain It Back" rewards, collaboration, and a ghost mini-game.

This repository holds the first slice (spec `01-catalog-and-search`): the explainer catalog, search (direct match plus Gemini relational match), the credit wallet and ledger, username and password accounts, and an optional deployment health endpoint. Later specs add generation, Explain It Back, collabs, and the Ghost Side Quest.

Deploying to Hostinger: see [DEPLOY.md](DEPLOY.md). To see how it was built with Kiro, read the [specs](.kiro/specs/), the [steering rules](.kiro/steering/) and the [AI build log](kiro_ai_logs.md).

<br>

## Structure

| Path | Contents |
| --- | --- |
| `api/` | PHP JSON endpoints: `credits.php`, `explainers.php`, `search.php`, `health.php` |
| `api/lib/` | Shared helpers: config, PDO connection, credit service, Gemini client/prompt/schema, search, merge, validation, session, envelope |
| `public/` | Web root: `index.html`, `css/`, `js/`, `uploads/` (generated media) |
| [`sql/`](sql/) | `schema.sql`, `seed.sql`, and `migrations/`; see [`sql/README.md`](sql/README.md) |
| [`tests/`](tests/) | PHPUnit and Eris tests; [`bootstrap.php`](tests/bootstrap.php) documents the test environment |
| `scripts/` | `check-extensions.php`, `make-bundle.php` (production bundle) |
| `deploy/` | `bundle-manifest.json` (what goes to the host) |
| `docker/`, `docker-compose.yml` | Local MySQL 8.0 only (dev tooling, never uploaded) |
| `router.php` | Local `php -S` router (dev tooling, never uploaded) |
| [`.kiro/`](.kiro/) | [Steering rules](.kiro/steering/) and [specs](.kiro/specs/) |
| [`kiro_ai_logs.md`](kiro_ai_logs.md) | Plain-language diary of how Kiro built the project |

<br>

## Local setup

Local testing used PHP 8.1+ (with `pdo_mysql`, `curl`, `json` and `mbstring`), Composer and Docker for MySQL.

1. Run `composer install`, then `docker compose up -d` to start the local MySQL 8.0 container (see `docker-compose.yml`).
2. Import `sql/schema.sql` and `sql/seed.sql` into the `xplainit_dev` database (see [`sql/README.md`](sql/README.md)).
3. Set the `DB_*` variables, and optionally `GEMINI_API_KEY`, as listed in [`.env.example`](.env.example). Then run `php -S localhost:8000 -t public router.php` and open http://localhost:8000/.

For a live server, see [DEPLOY.md](DEPLOY.md). To run the tests, see [Tests](#tests).

<br>

## Configuration

Keys (see [`.env.example`](.env.example); copy values into one of the sources below, never commit them):

| Key | Purpose | Default |
| --- | --- | --- |
| `GEMINI_API_KEY` | Server-side Gemini key | none (AI matching off) |
| `GEMINI_TEXT_MODEL` | Search/JSON model | `gemini-3.5-flash-lite` |
| `GEMINI_NARRATION_MODEL` | Narration (TTS) model | `gemini-3.8-flash-lite-tts` |
| `DB_HOST`, `DB_PORT` | Database host and port | `localhost`, `3306` |
| `DB_NAME`, `DB_USER`, `DB_PASS` | Database name and credentials | required |
| `NARRATION_ENABLED` | Narration switch. Unset or blank means on (it still needs `GEMINI_API_KEY`); set `false`, `0`, `off` or `no` to disable. | on |
| `GEMINI_EMBEDDING_MODEL` | Embedding model for semantic search | `gemini-embedding-001` |
| `GEMINI_EMBEDDING_DIMENSIONS` | Embedding vector size (128 to 3072) | `768` |
| `SEARCH_SIMILARITY_THRESHOLD` | Minimum cosine similarity for a semantic hit (0 to 1) | `0.60` |
| `MEDIA_MAX_VIDEO_BYTES` | Video upload size cap in bytes (1 MB to 64 MB) | `15728640` (15 MB) |
| `GEMINI_IMAGE_MODEL` | Scene illustration model (`generateContent`, image output, 16:9) | `gemini-3.1-flash-lite-image` |
| `SCENE_IMAGES_ENABLED` | Illustration switch. Unset or blank means on (needs `GEMINI_API_KEY`); set `false`, `0`, `off` or `no` to disable. | on |
| `SCENE_IMAGE_MAX_BYTES` | Scene image size cap in bytes (256 KB to 8 MB) | `4194304` (4 MB) |
| `SIGNUPS_ENABLED` | New-account onboarding switch. Unset or blank means open; set `false`, `0`, `off` or `no` to pause sign-up and email confirmation. Sign-in for existing accounts keeps working. | on |
| `APP_LOG_ENABLED` | Diagnostic log switch. Unset or blank means on; set `false`, `0`, `off` or `no` to disable. | on |
| `APP_LOG_PATH` | Log file path | `<project root>/logs/log.txt` |
| `HEALTH_ENABLED` | Turns `api/health.php` on (`true`, `1`, `yes`, `on`) | off |
| `HEALTH_TOKEN` | Optional; when set, requests need an `X-Health-Token` header | none |

Resolution order for each key; the first source that defines it wins:

1. Real environment variables
2. `config.local.php` or `.env` in the Private_Root (one level above the web root)
3. `config.local.php` inside `api/` (fallback)

<br>

## How a single Kiro hook turned into another spec 

At the start of the project we set up a manual (user-triggered) Kiro agent hook, [`.kiro/hooks/log-session.kiro.hook`](.kiro/hooks/log-session.kiro.hook), for AI logging. When triggered, it asked the agent to append a plain-language progress entry to [`kiro_ai_logs.md`](kiro_ai_logs.md).

It did not work well for us. Triggering the hook by hand opened a new chat session with no memory of the earlier work, which we did not want. We discontinued it (the file is kept for reference and is set to `"enabled": false`) and moved the same instructions into a manual steering file, [`.kiro/steering/log-session.md`](.kiro/steering/log-session.md). We now call it with a slash command from any chat, so the log entry is written in the session we are already working in. Every entry so far is in [`kiro_ai_logs.md`](kiro_ai_logs.md).

<br>

## Search

Search is SQL first. A direct MySQL match over title, tags, and summary always runs and makes no Gemini call. Only when it returns zero matches does the app embed the short query and rank published explainers by cosine similarity against the stored embeddings, keeping hits at or above `SEARCH_SIMILARITY_THRESHOLD`. If the embedding call fails, search returns the empty SQL result.

Embeddings are computed when an explainer publishes (helpers in [`api/lib/embedding_service.php`](api/lib/embedding_service.php); spec [`01-catalog-and-search`](.kiro/specs/01-catalog-and-search/)). After deploying to a database with existing explainers, backfill them once (CLI only, never over HTTP):

```
php scripts/backfill-embeddings.php [--force] [--limit=N] [--pause-ms=N]
```

| Option | Effect |
| --- | --- |
| `--force` | Re-embed explainers that already have an embedding. |
| `--limit=N` | Process at most N explainers. |
| `--pause-ms=N` | Delay between Gemini calls (default 300, max 60000). |

It needs `GEMINI_API_KEY` and the `DB_*` settings, and prints processed, failed, and skipped counts.

<br>

## Videos

Each explainer version has a 30-second video (specs [`02b-video-search-and-studio`](.kiro/specs/02b-video-search-and-studio/) and [`02c-illustrated-scene-video`](.kiro/specs/02c-illustrated-scene-video/)). The browser renders it during preview and uploads it. Files are saved under `public/uploads/video/` with server-generated names, up to `MEDIA_MAX_VIDEO_BYTES` (15 MB by default). `uploads/.htaccess` blocks script execution there.

Scene illustrations are generated one per request (`explainers.php?action=scene_image`) for drafts you already paid for. They cost no extra credits and are saved in one folder per explainer, `public/uploads/scenes/<slug>/`, as `v<version>-scene-<n>.<ext>` (an 8-hex suffix is added only if that name is taken). No database migration is needed.

#### Seed authors: scene `image_url` format

A scene in `scenes_json` may carry an `image_url`. It must match:

```
uploads/scenes/<slug>/v<version>-scene-<n>[-<8 hex>].<ext>
```

- `<slug>` must equal the explainer's slug.
- `<version>` is the version number (1 to 999). `<n>` is the 1-based scene number (1 to 99).
- `<ext>` is `png`, `jpg` or `webp`. The `-<8 hex>` suffix is optional (lowercase hex).
- Place the file at `public/uploads/scenes/<slug>/v<version>-scene-<n>.<ext>`.
- The old flat names (`uploads/scenes/<random hex>.<ext>`) are no longer accepted.
- The card thumbnail is the first scene's image. A scene with a null or missing `image_url` falls back to the card layout.

Example scene object:

```json
{
  "start": 0,
  "duration": 6,
  "heading": "Why the sky is blue",
  "text": "Sunlight is a mix of colors.",
  "items": ["Sunlight", "Scattering"],
  "theme": "cyan",
  "image_prompt": "Sunbeam passing through the atmosphere, flat illustration",
  "image_url": "uploads/scenes/why-the-sky-is-blue/v1-scene-1.png"
}
```

<br>

## Scene image troubleshooting

**Log file.** Scene image steps and failures are written as one JSON line each to `logs/log.txt` in the project root (the folder that contains `api/`; on Hostinger that is `public_html/logs/log.txt`). Set `APP_LOG_ENABLED=false` to turn it off, or `APP_LOG_PATH` to move the file. When the file passes about 1 MB it is renamed to `logs/log.1.txt` (replacing the previous one) and a new `log.txt` starts. `logs/.htaccess` denies all web access, so the log cannot be opened by URL. Read it in the Hostinger File Manager (hPanel > Files > File Manager). Log writes never break a request. The log never contains API keys, passwords, emails, cookies, session ids or tokens (these are replaced by `[redacted]`), image bytes (only their size), or more than 80 characters of a prompt. Long strings and large arrays are truncated.

**Paid images are kept.** An image that Gemini returned is never deleted, even if saving it to the database fails. The next **Illustrate** click on that draft first looks in `uploads/scenes/<slug>/` for a matching `v<version>-scene-<n>` file. If it finds one, it attaches it and returns `recovered` with no Gemini call and no use of the call cap.

**Browser console.** Each Illustrate run logs to the browser developer console under the prefix `[xplain-it illustrate]`. It shows one request and one response line per scene (status, reason, image URL, milliseconds), warnings for failures, and a summary table.

**Reset a stuck draft's cap.** Each draft version allows `scene_count + 2` Gemini image calls. If a draft hit that cap (`limit_reached`) and you want to allow more, delete its counter row in phpMyAdmin:

1. Find the explainer id: `SELECT id FROM xit_explainers WHERE slug = '<slug>';`
2. Run: `DELETE FROM xit_ai_search_rate_limit WHERE subject_key = 'img:v:<id>:<version>';` with that id and the draft's version number (for example `img:v:42:1`).

Resetting the cap allows new paid Gemini calls for that draft, so check the log first to see why the earlier calls failed.

<br>

## Database setup

- Fresh install: `sql/schema.sql`, then `sql/seed.sql`.
- Existing install: `sql/migrations/001_video_search_and_studio.sql`, then `sql/migrations/002_email_verification.sql`, then `sql/migrations/003_collab_and_activity.sql`, then `sql/migrations/004_thumbnail_scene_index.sql`, then `sql/seed.sql`. Fresh installs do not need the migrations.

<br>

## Collaboration and activity

Set `APP_BASE_URL` (public site address, no trailing slash) so collab emails can link to the creator's collab panel (`APP_BASE_URL/?collab=<id>`).

- **Request:** a member who does not own an explainer sends a reason and a proposal (`POST api/collabs.php?action=request`). 10 credits move from `xit_wallets.balance` to `xit_wallets.frozen_balance`, and the creator is emailed.
- **Accept (50:50):** within 24 hours the creator accepts (`action=accept`). The 20-credit `v2` cost is split: the requester's 10 frozen credits are spent and the creator pays 10. With fewer than 10 credits the accept is rejected and the request stays pending until it expires. `v2` publishes after the creator approves it, and `v1` stays viewable.
- **Decline:** (`action=decline`) refunds the 10 frozen credits to the requester.
- **24-hour expiry:** an overdue pending request is expired, the credits are refunded and the requester is notified. `collab_expire_overdue()` in `api/lib/collab_service.php` runs lazily on collab, wallet and My Space reads. No CRON job is used.
- **Activity panel:** `GET api/collabs.php?action=activity` returns the member's own history from `xit_activity_log` (generations, collab requests sent and received, responses, freezes, releases, settlements).

Frozen credits are held outside `balance`, so `balance` still equals the sum of the member's ledger rows. Spec: [`03-collab-and-activity`](.kiro/specs/03-collab-and-activity/). Code: [`api/collabs.php`](api/collabs.php) and [`api/lib/collab_service.php`](api/lib/collab_service.php).

<br>

## Ghost Busters

Ghost Busters is the ghost-themed side quest. Members earn a flat 10 credits for a qualifying run (`quest_reward` ledger entry). The leaderboard has two boards, Contributors and Ghost Busters. Both live in [`api/ghost-quest.php`](api/ghost-quest.php) (`start`, `finish`, `leaderboard`, `status`), and the schema is in migration `006_ghost_sessions.sql`.

The Top Ghost Busters board shows its "When" column in the viewer's local time, with a tooltip holding the full date and time. The rules box shows whether the 10-credit prize is available now or from what local time, and the end screen shows the same status. The status comes from `GET api/ghost-quest.php?action=status`, which is read-only: it creates no session, and it changes no wallet or ledger row. Guests get a guest-shaped reply.

GAME OVER screen and sound (frontend only): when a run ends, a full-screen GAME OVER overlay shows the reason and score before the end screen opens. The end screen no longer closes on a stray click, because `Modal.open()` takes a `dismissOnBackdrop: false` option (and `dismissOnEscape: false`, so Escape does not close it either; the end screen closes only through its X button or its own buttons). `public/js/ghostsound.js` adds an optional sound layer made with the Web Audio API and the browser's built-in speech synthesis. It uses no audio files, no network call and no paid TTS. A speaker button in the bottom-right corner, right above the score box, mutes it, and the choice is kept in `localStorage` under `xit_gb_sound`.

Rules box and time fix (revision 6, frontend only): Guests see a one-line note, "Guests can play. Log in to win credits." The rules are listed shortest first from one fixed array. The note and, for Members, the prize status line share a yellow callout (`gb-info-callout`), and the prize time inside it is shown in bold local time. The leaderboard local-time bug came from `Intl.DateTimeFormat` throwing a TypeError when `dateStyle` or `timeStyle` was combined with `timeZoneName`, which made every cell fall back to the plain date. Each formatter is now built separately without that combination, and a test guards it.

How a run starts and plays (frontend only):

- **Ghost_Sign:** a floating ghost button fixed at the bottom-right of every view. It replaces the old catalog-header button. Clicking it opens the how-to-play box on the current page. Start takes you to the catalog, scrolls the first page of cards into view and starts the countdown. Cancel stays on the current page. While a run or countdown is active the sign is hidden or `aria-disabled`.
- **How-to-play box:** when the Ghost_Sign is clicked and before the catalog and countdown, a dialog lists the rules, with Start (default focus) and Cancel. Cancel or Escape aborts with no `start` request and returns focus to the Ghost_Sign. Guests also see a login note. The box has no checkboxes, so every Play Again shows it before the countdown. The old `xit_gb_skip_info` `sessionStorage` flag is no longer used and is cleared on load.
- **First-Wave line:** the voice line "Wave 1... they are hungry." is said only in the first Wave. Later Waves say just "Wave N."
- **Hit voice lines (revision 11):** a busted ghost says one of four lines: "Gotcha!", "Busted!", "Begone, spirit!" or "Back to the grave!". The pick is random and never repeats the previous line, and at most one hit line is requested every 6 seconds. The voice is clearer: `say(text, opts)` in `ghostsound.js` takes `{ interrupt, pitch, rate, volume, delayMs }` with defaults pitch 0.7, rate 0.9, volume 0.8 and delayMs 0. Hit lines use pitch 0.9, rate 1.0, volume 1 and a 180 ms delay, and the delayed line is dropped if the sound is muted or another line is still speaking or queued. The hit sound effect is quieter (0.8 of its peak) while a line is being spoken. This is frontend only.
- **Bite-by-bite card eating:** during a run, ghosts fly to a catalog card and eat it in 4 bites (about 1 to 2 seconds each). The card greys out and shows bite marks as it goes. After the fourth bite it looks gone but keeps its place in the grid, ignores the pointer and is hidden from assistive tech. A miss-click near a feeding ghost, or the pointer moving close to it, scares it away to another card. Busting a ghost restores one bite. Ghosts never hide, so they stay visible and clickable in every state. All cards may end up eaten. Every card is restored when the run ends or is cancelled. This is client-side only. It changes no PHP, SQL, API, scoring or credit behavior.
- **Travel fade:** while flying, ghosts sometimes fade out to near-invisible for a moment (`gb-ghost-faded`) and then return. A faded ghost stays clickable and hidden from assistive tech. The fade ends when the ghost starts eating, dashes or flees.
- **Mouse-approach dash:** a ghost that is not eating and sees the pointer come within `APPROACH_RADIUS_PX` dashes away at a higher speed for a short time (`gb-ghost-dashing`), with a cooldown before it can dash again. Fade and dash are client-side only and use Game_Time, so they pause with the hidden tab.
- **Info box text:** the how-to-play box includes the line "Ghosts sometimes fade out while flying and dodge your mouse, but you can still click them." This matches `ghostbusters.js`.
- **Short guest label:** the HUD reward meter shows "Log in to earn" (16 characters or fewer) for guests so it fits the narrow panel. The longer login text appears only in the how-to-play box and the end screen.
- **Countdown:** a 3, 2, 1 countdown (3 seconds) runs before play. Cards, pagination and filters are locked from the first step, no ghosts spawn and nothing is scored. Escape, a view change or a grid re-render cancels it cleanly. The `start` request is sent when the countdown ends, not before.
- **Live_Score_Tracker:** a bare score number with no label, fixed at the same bottom-right position as the Ghost_Sign. It appears when play begins, is updated on every hit (+10) and miss (-5, floor 0). It is removed when the run ends.
- **HUD:** a compact vertical panel fixed on the right of the viewport, above the bottom-right score tracker. It shows Score, Ghosts, Wave and the reward meter, with Stop & Save at the bottom. The Ghosts stat is the number of live ghosts out of 25.
- **Waves:** clearing all ghosts brings the next wave instantly. There is no maximum score (no 250 cap). The server checks a human-speed limit (about 3 busts per second) instead of the wave timetable. It is click-through except for the Stop & Save button.

Guests can play. Their runs are not saved or rewarded, and only a local best is kept. Animations respect `prefers-reduced-motion`.

<br>

## Tests

Run from the repo root.

| Command | What it runs |
| --- | --- |
| `composer test` | Default suite, including database tests. Excludes the `live` group. |
| `composer test:nodb` | Everything that needs no database (`--exclude-group db,live`). |
| `composer test:live` | Optional live Gemini call (`--group live`). Needs `GEMINI_API_KEY`; skipped without it. |

Database tests need these variables pointing at the test database:

Bash:

```
export TEST_DB_DSN="mysql:host=127.0.0.1;port=3306;dbname=xplainit_test;charset=utf8mb4" TEST_DB_USER=xplainit TEST_DB_PASS=xplainit_local
```

PowerShell:

```
$env:TEST_DB_DSN="mysql:host=127.0.0.1;port=3306;dbname=xplainit_test;charset=utf8mb4"
$env:TEST_DB_USER="xplainit"; $env:TEST_DB_PASS="xplainit_local"
```

Rules:

- The database name must end in `_test`. Any other name aborts the run, so tests never touch a real database.
- The test bootstrap imports `sql/schema.sql` and `sql/seed.sql` into the test database on every run.
- Database tests fail, not skip, when `TEST_DB_DSN` is missing or the database is unreachable. The message names the missing setting. Use `composer test:nodb` to opt out explicitly.
- Outside the live group, `GEMINI_API_KEY` and local config files are ignored and Gemini calls use stubbed transports, so the default run makes no network calls.

<br>

## Accounts

Sign up with an email (unique, stored lowercase, never returned by the API), a username (3 to 30 letters, digits or underscores, unique ignoring case) and a password (8 to 72 bytes). Sign in with either the email or the username plus the password. Sign-up emails a 6-digit code; confirming it creates the wallet and the one-time 100-credit `welcome_grant` ledger entry in one transaction and signs the user in. "Forgot password?" emails a reset code. Email needs `MAIL_FROM` (a mailbox on your domain); set `MAIL_TRANSPORT=file` locally to write emails to `logs/mail/` instead. Guests can browse and search; wallet endpoints need a logged-in session. Spec: [`user-onboarding-and-login`](.kiro/specs/user-onboarding-and-login/).

<br>

## API

All endpoints return `{ "ok": true, "data": ... }` or `{ "ok": false, "error": "..." }` with a matching HTTP status.

| Endpoint | Method | Description |
| --- | --- | --- |
| `/api/search.php?q=` | GET | Direct match plus AI relational match over published explainers. Needs no active user and never touches credits. |
| `/api/explainers.php?lens=&limit=&offset=` | GET | Catalog list of published explainers (max 50 per page). |
| `/api/explainers.php?slug=` or `?id=` (`&version=N`) | GET | One explainer with its versions. |
| `/api/credits.php?action=balance` | GET | Active user's balance. |
| `/api/credits.php?action=ledger&limit=&offset=` | GET | Active user's ledger, newest first (max 100). |
| `/api/credits.php?action=me` | GET | `{ user: { id, username, balance } }`, or `{ user: null }` for guests (HTTP 200). |
| `/api/credits.php?action=signup` | POST | JSON `{ email, username, password }`. Returns `{ user }` and starts a session. 400 invalid, 409 email already registered or username taken. |
| `/api/credits.php?action=login` | POST | JSON `{ identifier, password }` where `identifier` is an email (contains `@`) or a username. Returns `{ user }`. Uniform 401 on failure, 429 when throttled. |
| `/api/credits.php?action=logout` | POST | Ends the session. |
| `/api/health.php[?probe=gemini]` | GET | Deployment diagnostics. Returns 404 unless `HEALTH_ENABLED` is true. Disable or delete it after verifying a deployment. |

<br>

## Security notes

- No secrets in the repo. `.env`, `config.local.php`, and real keys are git-ignored; [`.env.example`](.env.example) holds placeholders only.
- `GEMINI_API_KEY` is read on the server only and never reaches browser code.
- All SQL uses PDO prepared statements; credit changes run in database transactions and are recorded in the ledger.
- The Docker credentials are non-secret local defaults. Do not reuse them elsewhere.
- Keep config files in the Private_Root, not under the web root.
