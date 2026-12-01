# Deploying xplain it! to Hostinger shared hosting

This guide covers a manual deployment: build a bundle on your machine, import the SQL through phpMyAdmin, upload the bundle with File Manager or FTP, and put the configuration file outside the web root. No Composer, build server, or command line access on the host is needed.

Terms used below:

- **Web_Root**: the `public_html` folder of your domain on Hostinger.
- **Private_Root**: the folder one level above `public_html` (the domain folder that contains `public_html`). Files there are not served over HTTP.
- **Bundle**: the `dist/` folder produced by `scripts/make-bundle.php`.

`DEPLOY.md` is not part of the bundle and is never uploaded.

## 1. Prerequisites

- A Hostinger hosting plan that supports PHP 8.1 or later and MySQL.
- A MySQL database, user, and password (created in step 3).
- These PHP extensions enabled on the host: `pdo_mysql`, `curl`, `json`, `mbstring` (step 4).
- A Gemini API key (optional). Without it the app works, and search returns direct matches only.
- On your own machine: PHP 8.1 or later with the CLI, to run the bundle script. Composer and Docker are not needed for deployment.

## 2. Build the bundle

From the repository root:

```
php scripts/make-bundle.php
```

The script reads `deploy/bundle-manifest.json`, copies the listed files into `dist/` (recreated on each run), prints each file, and exits 1 without copying if a secret-looking file or a Google API key pattern would be bundled. Optional: `--out=<dir>` writes to another empty directory.

The bundle layout:

```
dist/
  index.html, css/, js/, .htaccess      from public/
  uploads/.htaccess                     from public/uploads/ (only this file)
  api/*.php                             credits, explainers, search, health
  api/lib/*.php, api/lib/.htaccess      helpers, denied over HTTP
```

The bundle excludes `sql/`, `tests/`, `.kiro/`, `DEPLOY.md`, `.env`, `.env.*`, `config.local.php`, `vendor/`, `composer.*`, Docker files, `scripts/`, and `router.php`. The app uses plain `require` of files in `api/lib/`, so no `vendor/` directory is needed on the host.

## 3. Create the MySQL database and user

1. Log in to hPanel and open **Databases > Management** (MySQL Databases).
2. Under **Create a New MySQL Database And Database User**, enter a database name, a user name, and a strong password. Click **Create**.
3. Write down the three values exactly as hPanel shows them. Hostinger prefixes both the database name and the user name (for example `u123456789_xplain`). Use the prefixed names in the configuration.
4. The database host is `localhost` unless hPanel shows another host.

## 4. Select the PHP version and enable extensions

1. In hPanel open **Websites**, choose your site, and open **Advanced > PHP Configuration**.
2. On the **PHP version** tab, select PHP 8.1 or later (8.2 or 8.3 is fine) and save.
3. Open the **PHP extensions** tab and make sure `pdo_mysql` (also listed as `mysqli`/`pdo_mysql` under the database group), `curl`, `json`, and `mbstring` are ticked. Save.
4. Wait a minute for the change to apply. The health check in step 11 confirms the result.

## 5. Import the SQL through phpMyAdmin

1. In hPanel open **Databases > Management**, find your database, and click **Enter phpMyAdmin**.
2. Click the database name in the left tree so it is selected. The SQL files contain no `CREATE DATABASE` or `USE` statement, so the selected database is the target.
3. Open the **Import** tab, choose `sql/schema.sql` from your machine, and click **Import**. Wait for the success message.
4. Import `sql/seed.sql` the same way. Always import the schema first.
5. Open the `xit_explainers` table. You should see the seeded catalog explainers. `xit_users` holds only the demo member `Vats` until someone signs up in the app.

**Existing install** (database created before the video/search/studio spec): do not import `schema.sql`. Import `sql/migrations/001_video_search_and_studio.sql` first, then `sql/migrations/002_email_verification.sql`, then `sql/migrations/003_collab_and_activity.sql`, then `sql/migrations/004_thumbnail_scene_index.sql`, then `sql/seed.sql`. The migrations are additive and is imported by hand; it is not part of the bundle. Fresh installs use `schema.sql` then `seed.sql`, which already include its changes.

**Warning: demo account.** `seed.sql` creates a demo member (`Vats`) with a known password. On a public production site, change that password or delete the Vats user (and its wallet and ledger rows) right after importing.

Notes:

- Every table name starts with `xit_` (`xit_users`, `xit_wallets`, `xit_credit_ledger`, `xit_explainers`, `xit_explainer_versions`, `xit_explainer_tags`, `xit_ai_search_rate_limit`). This lets the app share a database with other apps that already have tables such as `users`. The import creates only `xit_*` tables and does not touch any others.
- Re-importing is safe. Every table uses `CREATE TABLE IF NOT EXISTS`, seed rows use `INSERT IGNORE` or `ON DUPLICATE KEY UPDATE`. A second import leaves one copy of each row and table.
- Each SQL file is under 2 MB, which fits the phpMyAdmin default upload limit.
- If phpMyAdmin reports a timeout or size limit, split nothing by hand; retry, or ask Hostinger support to raise the limit.
- `sql/` holds exactly two files, `schema.sql` and `seed.sql`. See `sql/README.md`.

## 6. Upload the bundle

Upload the **contents** of `dist/` into the Web_Root (`public_html`), keeping the folder layout. Do not upload the `dist` folder itself.

| Repository path | Bundle path | Destination on the host |
| --- | --- | --- |
| `public/index.html`, `public/css/`, `public/js/` | `dist/index.html`, `dist/css/`, `dist/js/` | `public_html/index.html`, `public_html/css/`, `public_html/js/` |
| `public/.htaccess` | `dist/.htaccess` | `public_html/.htaccess` |
| `public/uploads/.htaccess` | `dist/uploads/.htaccess` | `public_html/uploads/.htaccess` |
| `api/*.php` | `dist/api/*.php` | `public_html/api/*.php` |
| `api/lib/*.php` and `api/lib/.htaccess` | `dist/api/lib/` | `public_html/api/lib/` |
| `sql/`, `tests/`, `.kiro/`, `scripts/`, `deploy/`, `vendor/`, `composer.*`, Docker files, `router.php`, `DEPLOY.md` | not in the bundle | do not upload |
| `.env`, `config.local.php` | not in the bundle | Private_Root only (step 7) |

Using File Manager:

1. In hPanel open **Files > File Manager** and go to `public_html`. Delete the default placeholder `index.html` or `default.php` if present.
2. Turn on **Show hidden files** in the File Manager settings so `.htaccess` files are visible.
3. Upload the contents of `dist/`. The easiest route is to zip the contents of `dist/` (not the folder), upload the zip into `public_html`, and use **Extract**. Then delete the zip.
4. Confirm that `public_html/.htaccess`, `public_html/uploads/.htaccess`, and `public_html/api/lib/.htaccess` exist.

Using FTP:

1. In hPanel open **Files > FTP Accounts** to get the host, user name, and password.
2. Connect with an FTP client in binary or auto mode. Enable hidden files in the client so `.htaccess` is transferred.
3. Upload the contents of `dist/` into `public_html`, preserving folders.

## 7. Create the configuration file in the Private_Root

Config is read in this order, and the first source that defines a key wins:

1. Real environment variables.
2. `config.local.php` or `.env` in the Private_Root (one level above `public_html`).
3. `config.local.php` in `public_html/api/` (fallback; protected by the deny rules, but the Private_Root is preferred).

Steps:

1. In File Manager go to the folder that contains `public_html` (not into it).
2. Create a new file named `.env` (or `config.local.php`) there.
3. Paste the content below and replace every placeholder with your real values.
4. Save. Do not create this file inside `public_html`, do not upload it into any folder under it, and do not commit it to Git.

Sample `.env` (placeholders only):

```
GEMINI_API_KEY=your-gemini-api-key-here
GEMINI_TEXT_MODEL=gemini-3.5-flash-lite
GEMINI_NARRATION_MODEL=gemini-3.8-flash-lite-tts
NARRATION_ENABLED=true
GEMINI_EMBEDDING_MODEL=gemini-embedding-001
GEMINI_EMBEDDING_DIMENSIONS=768
SEARCH_SIMILARITY_THRESHOLD=0.60
MEDIA_MAX_VIDEO_BYTES=15728640
GEMINI_IMAGE_MODEL=gemini-3.1-flash-lite-image
SCENE_IMAGES_ENABLED=true
SCENE_IMAGE_MAX_BYTES=4194304
APP_BASE_URL=https://your-domain.example
DB_HOST=localhost
DB_NAME=your_database_name
DB_USER=your_database_user
DB_PASS=your_database_password
DB_PORT=3306
HEALTH_ENABLED=true
HEALTH_TOKEN=choose-a-long-random-string
```

Equivalent `config.local.php` (the file must return an array):

```php
<?php
return [
    'GEMINI_API_KEY' => 'your-gemini-api-key-here',
    'GEMINI_TEXT_MODEL' => 'gemini-3.5-flash-lite',
    'GEMINI_NARRATION_MODEL' => 'gemini-3.8-flash-lite-tts',
    'NARRATION_ENABLED' => 'true',
    'GEMINI_EMBEDDING_MODEL' => 'gemini-embedding-001',
    'GEMINI_EMBEDDING_DIMENSIONS' => '768',
    'SEARCH_SIMILARITY_THRESHOLD' => '0.60',
    'APP_BASE_URL' => 'https://your-domain.example',
    'MEDIA_MAX_VIDEO_BYTES' => '15728640',
    'GEMINI_IMAGE_MODEL' => 'gemini-3.1-flash-lite-image',
    'SCENE_IMAGES_ENABLED' => 'true',
    'SCENE_IMAGE_MAX_BYTES' => '4194304',
    'DB_HOST' => 'localhost',
    'DB_NAME' => 'your_database_name',
    'DB_USER' => 'your_database_user',
    'DB_PASS' => 'your_database_password',
    'DB_PORT' => '3306',
    'HEALTH_ENABLED' => 'true',
    'HEALTH_TOKEN' => 'choose-a-long-random-string',
];
```

Keys:

| Key | Purpose | Notes |
| --- | --- | --- |
| `GEMINI_API_KEY` | Server-side Gemini key | Optional. Without it, search returns direct matches only. |
| `GEMINI_TEXT_MODEL` | Search and JSON model | Default `gemini-3.5-flash-lite`. |
| `GEMINI_NARRATION_MODEL` | Narration (TTS) model | Default `gemini-3.8-flash-lite-tts`. |
| `NARRATION_ENABLED` | Narration switch | Default on when unset or blank (needs `GEMINI_API_KEY`). Set `false` to disable. |
| `GEMINI_EMBEDDING_MODEL` | Embedding model for semantic search | Default `gemini-embedding-001`. |
| `GEMINI_EMBEDDING_DIMENSIONS` | Embedding vector size | Default `768`, range 128 to 3072. |
| `SEARCH_SIMILARITY_THRESHOLD` | Minimum cosine similarity for a semantic hit | Default `0.60`, range 0 to 1. |
| `MEDIA_MAX_VIDEO_BYTES` | Video upload size cap in bytes | Default `15728640` (15 MB), range 1 MB to 64 MB. Also keep PHP `upload_max_filesize` and `post_max_size` at or above this. |
| `GEMINI_IMAGE_MODEL` | Scene illustration model | Default `gemini-3.1-flash-lite-image`. |
| `SCENE_IMAGES_ENABLED` | Scene illustration switch | Default on when unset or blank (needs `GEMINI_API_KEY`). Set `false` to disable. |
| `SCENE_IMAGE_MAX_BYTES` | Scene image size cap in bytes | Default `4194304` (4 MB), range 256 KB to 8 MB. |
| `APP_LOG_ENABLED` | Diagnostic log switch | Default on when unset or blank. Set `false` to disable. |
| `APP_LOG_PATH` | Log file path | Default `public_html/logs/log.txt` (the folder that contains `api/`, plus `logs/log.txt`). |
| `DB_HOST` | Database host | Default `localhost`. |
| `DB_NAME`, `DB_USER`, `DB_PASS` | Database name and credentials | Required. Use the prefixed names from hPanel. |
| `DB_PORT` | Database port | `3306`. |
| `HEALTH_ENABLED` | Turns `api/health.php` on (`true`, `1`, `yes`, `on`) | `.env.example` ships it as `false`. Set `true` only while verifying. |
| `HEALTH_TOKEN` | Optional token for the health endpoint | When set, requests need the `X-Health-Token` header. |

### Search and embeddings

Search is SQL first: a direct MySQL match over title, tags, and summary runs on every search and makes no Gemini call. Only when it returns zero matches does the app embed the query and rank published explainers by cosine similarity against stored embeddings. Without a Gemini key, or when the embedding call fails, search returns the SQL result only.

New explainers are embedded when they publish. Explainers already in the database (including seeded ones) need a one-time backfill after deploying. The script is CLI only (it returns 404 and exits over HTTP) and is not in the bundle, so run it from your machine with the production `DB_*` and `GEMINI_API_KEY` values set as environment variables (Hostinger needs remote MySQL access enabled for your IP), or over SSH if your plan has it:

```
php scripts/backfill-embeddings.php [--force] [--limit=N] [--pause-ms=N]
```

- `--force` re-embeds explainers that already have an embedding.
- `--limit=N` processes at most N explainers.
- `--pause-ms=N` sets the delay between Gemini calls (default 300).

It prints processed, failed, and skipped counts. Re-running without `--force` only handles explainers still missing an embedding.

### Video uploads

Rendered videos are saved under `public_html/uploads/video/` with server-generated names. The upload is rejected above `MEDIA_MAX_VIDEO_BYTES` (15 MB by default). `uploads/` must stay writable (step 8), and `uploads/.htaccess` blocks script execution there.

### Scene illustrations

Scene images are saved under `public_html/uploads/scenes/<slug>/` as `v<version>-scene-<n>.<ext>` (`<ext>` is png, jpg or webp; an 8-hex suffix is added only if the name is taken). Each explainer folder is created on first use, so `uploads/` must stay writable.

Seed authors: a scene `image_url` in `scenes_json` must be `uploads/scenes/<slug>/v<version>-scene-<n>[-<8 hex>].<ext>`, where `<slug>` matches the explainer's slug and `<n>` starts at 1. Upload the file to `public_html/uploads/scenes/<slug>/` with that exact name. The old flat names (`uploads/scenes/<random hex>.<ext>`) are no longer accepted. The card thumbnail is the first scene's image. Example: `"image_url": "uploads/scenes/why-the-sky-is-blue/v1-scene-1.png"`. They cost no extra credits. Set `SCENE_IMAGES_ENABLED=false` to turn them off. No database migration is needed.

### Scene image troubleshooting

**Log file.** The app writes one JSON line per scene image step or failure to `public_html/logs/log.txt` (override with `APP_LOG_PATH`, disable with `APP_LOG_ENABLED=false`). When the file passes about 1 MB it is renamed to `log.1.txt` (replacing the previous one) and a new `log.txt` starts. The bundle ships only `logs/.htaccess`, which denies all web access, so the log cannot be opened by URL. Read it in hPanel > Files > File Manager (open `public_html/logs/log.txt`, turn on **Show hidden files** if needed). Check that `logs/` is writable by the app; if the folder cannot be created or written, logging is silently skipped and requests still work. Never logged: API keys, passwords, emails, cookies, session ids or tokens (shown as `[redacted]`), image bytes (only their size), and more than 80 characters of a prompt. Long strings and large arrays are truncated.

**Paid images are never deleted.** If Gemini returns an image but saving it to the database fails, the file stays in `public_html/uploads/scenes/<slug>/`. The next **Illustrate** click on that draft finds the matching `v<version>-scene-<n>` file on disk and attaches it (status `recovered`) with no Gemini call and no use of the call cap.

**Browser console.** Open the browser developer console while clicking Illustrate. Lines start with `[xplain-it illustrate]` and show per-scene requests, responses (status, reason, image URL, ms), warnings, and a summary table.

**Reset a stuck draft's cap.** Each draft version allows `scene_count + 2` Gemini image calls. If a draft shows `limit_reached` after failed runs, reset its counter in phpMyAdmin (select your database, open the **SQL** tab):

1. Find the explainer id from its slug: `SELECT id FROM xit_explainers WHERE slug = '<slug>';`
2. Delete the counter row, using that id and the draft's version number (for example `img:v:42:1`):

   ```sql
   DELETE FROM xit_ai_search_rate_limit WHERE subject_key = 'img:v:<id>:<version>';
   ```

Resetting the cap allows new paid Gemini calls for that draft. Read `logs/log.txt` first to see why the earlier calls failed.

### Enable narration

Narration audio is optional. To turn it on:

1. Set `GEMINI_API_KEY` and `NARRATION_ENABLED=true` in the Config file (the narration model defaults to `gemini-3.8-flash-lite-tts`). `NARRATION_ENABLED` defaults to on when unset; set it to `false` to turn narration off.
2. Make sure `public_html/uploads/` is writable (step 8). Narration is saved there as `.wav` files, which `uploads/.htaccess` serves as static audio while still blocking script execution.
3. Do not delete `uploads/` contents when updating; the bundle never overwrites them.

Without a key or a writable `uploads/`, explainers still generate and publish without audio.

Warning: never commit real values, never put them in any file under `public_html`, and never paste the real Gemini key or database password into shared notes. `.env`, `config.local.php`, and real keys are git-ignored; `.env.example` holds placeholders only.

### Collaboration and expiry

- **`APP_BASE_URL`** is the public site address without a trailing slash (for example `https://your-domain.example`). Collab emails use it to build the link `APP_BASE_URL/?collab=<id>` that opens the creator's collab panel. If it is unset, the request still works and is recorded, but the email has no link and a warning is written to `logs/log.txt`.
- **Migration 003** (`sql/migrations/003_collab_and_activity.sql`) adds `xit_wallets.frozen_balance`, the version `status`, `collab_request_id` and `collaborator_user_id` columns, and the `xit_collab_requests` and `xit_activity_log` tables. Existing versions keep the status `published`.
- **Flow:** a member requests a collab on someone else's explainer and 10 credits move from `balance` to `frozen_balance`. The creator has 24 hours to accept or decline. Decline or expiry refunds the 10 credits. Accept splits the 20-credit `v2` cost 50:50 (the requester's 10 frozen credits plus 10 from the creator). If the creator has fewer than 10 credits the accept is rejected and the request stays pending until it expires.
- **Expiry needs no cron job for now.** Overdue requests are expired when the affected member calls the collab, wallet or My Space endpoints. The daily CRON arrives with Spec 04 (leaderboard); it can call `collab_expire_overdue($pdo)` from `api/lib/collab_service.php` to sweep all overdue requests in one run.

## 8. File permissions

Set permissions in File Manager (right-click, **Permissions**) or in your FTP client.

| Path | Permission | Reason |
| --- | --- | --- |
| `public_html/uploads/` | 755 (775 only if the health check reports it is not writable) | The app writes generated media here. `uploads/.htaccess` blocks script execution. |
| `public_html/` files | 644 | Normal for static files and PHP. |
| `public_html/` folders | 755 | Normal. |
| `.env` or `config.local.php` in the Private_Root | 600 or 640 | Not world-readable. Use 644 only if the app cannot read the file and the health check fails. |

Never use 777.

## 9. Verify the deny rules

Replace `example.com` with your domain. Each request must return 403 (404 is also acceptable for files that do not exist).

```
curl -I https://example.com/api/lib/health.php
curl -I https://example.com/api/lib/config.php
curl -I https://example.com/.env
curl -I https://example.com/config.local.php
curl -I https://example.com/sql/schema.sql
curl -I https://example.com/composer.json
```

Expected: `HTTP/... 403` (or 404) for every line.

Check that PHP cannot run from `uploads/`. In File Manager, create a temporary file `public_html/uploads/probe.php` containing `<?php echo "executed";`, then request it:

```
curl -i https://example.com/uploads/probe.php
```

Expected: 403, and the body must not contain `executed`. Delete `probe.php` afterwards.

If any file is served (HTTP 200) or the response body shows file contents, stop. Remove the file from the Web_Root and check that the `.htaccess` files from step 6 were uploaded. Hostinger runs LiteSpeed or Apache and honors `.htaccess` files by default.

## 10. Confirm the health endpoint is enabled

The health endpoint returns 404 unless `HEALTH_ENABLED` is true. The sample in step 7 sets it to true for verification. If you set `HEALTH_TOKEN`, every request must send it in the `X-Health-Token` header.

## 11. Verify the deployment with the health endpoint

1. Request the endpoint:

   ```
   curl -H "X-Health-Token: choose-a-long-random-string" https://example.com/api/health.php
   ```

   Omit the header if you did not set `HEALTH_TOKEN`.

2. Read the JSON `data` object. Expected values:

   | Field | Expected | Meaning |
   | --- | --- | --- |
   | `ready` | `true` | PHP version, extensions, database, and uploads are all fine. |
   | `php_version` | 8.1 or later | The version selected in step 4. |
   | `extensions` | all `true` | `pdo_mysql`, `curl`, `json`, `mbstring`. |
   | `db_ok` | `true` | The app connects with your `DB_*` values. |
   | `uploads_writable` | `true` | `public_html/uploads/` accepts writes. |
   | `gemini_configured` | `true` if you set a key | Reports only whether a key is set, never the key. |
   | `gemini_reachable` | `skipped` | Set by default; probed only on request (next step). |

3. Optional Gemini check:

   ```
   curl -H "X-Health-Token: choose-a-long-random-string" "https://example.com/api/health.php?probe=gemini"
   ```

   `gemini_reachable` is one of `ok`, `unreachable`, `unauthorized`, `not_configured`, or `skipped`. The probe is one metadata request with a 5 second timeout and no retry. It does not generate content and has no per-token cost. The result is cached for 60 seconds, so repeated requests inside that window do not call Gemini again.

4. If `ready` is `false`, use the troubleshooting table below before continuing.

Responses never include secrets, file paths, or database or Gemini error text. The endpoint creates no ledger entries and changes no balances.

## 12. Post-deploy smoke test

1. Open `https://example.com/`. The catalog page loads with styles and scripts, and the seeded explainers are listed.
2. Check the header. A guest sees a single **Sign In / Join** button and no credit pill. Choose **Join** in the dialog and sign up with an email, a new username and a password of 8 to 72 bytes. The header shows your username and a balance of 100 credits.
3. Run a search for a seeded topic, or request the API directly:

   ```
   curl "https://example.com/api/search.php?q=test"
   ```

   The response is `{ "ok": true, ... }`. Without a Gemini key, or when Gemini is unreachable, the results contain direct matches only and the request still succeeds.
4. Open the wallet ledger. You should see the `welcome_grant` entry of 100 credits. You can also request `https://example.com/api/credits.php?action=ledger` from a logged-in browser session.
5. Open an explainer from the catalog and confirm it displays.

## 13. Disable the health endpoint

Do this once verification passes.

1. Edit the Config file in the Private_Root: set `HEALTH_ENABLED=false` (or remove the line) and remove the `HEALTH_TOKEN` line.
2. Request `https://example.com/api/health.php`. It must return 404 with a JSON error.
3. Optional and stronger: delete `public_html/api/health.php`. No other endpoint depends on it.
4. Remove `HEALTH_TOKEN` from any notes, chat messages, or shared documents.

## 14. Update and rollback

Update:

1. On your machine, pull the new code and run `php scripts/make-bundle.php`.
2. Back up first. In File Manager, compress `public_html` into a zip (or download it by FTP) and keep it outside `public_html`. In phpMyAdmin, open the database and use **Export** (SQL format) to save a copy.
3. If the release changes `sql/schema.sql`, apply the change to your database in phpMyAdmin (see `sql/README.md`). For an install that predates the video/search/studio spec, import `sql/migrations/001_video_search_and_studio.sql`, then `sql/migrations/002_email_verification.sql`, then `sql/migrations/003_collab_and_activity.sql`, then `sql/migrations/004_thumbnail_scene_index.sql`, then `sql/seed.sql`, add the new config keys from step 7, and run the embedding backfill (step 7, Search and embeddings).
4. Upload the new `dist/` contents over `public_html`, replacing files. Do not delete `public_html/uploads/` contents; the bundle contains only `uploads/.htaccess`, so existing media stays in place.
5. Do not touch the Private_Root Config file unless a release note says new keys are needed.
6. Re-run the smoke test (step 12). Enable the health endpoint temporarily if you need it, then disable it again (step 13).

Rollback:

1. Restore the previous `public_html` from the backup zip, keeping `public_html/uploads/` contents.
2. If you must restore the database, import the backup SQL in phpMyAdmin.
3. Re-run the smoke test.

## 15. Troubleshooting

Use the health endpoint (enable it temporarily) to see which check fails.

| Symptom | Health field | Likely cause and fix |
| --- | --- | --- |
| Blank page or HTTP 500 | `php_version`, `ready` | PHP version below 8.1: select 8.1 or later (step 4). Also check that `.htaccess` files were uploaded intact and that all of `api/lib/` was uploaded. If the health endpoint itself returns 500, look at the error log in hPanel (**Advanced > Error logs** or the `error_log` file in `public_html`). |
| Health endpoint returns 404 | none | `HEALTH_ENABLED` is not true in the Config file, or the Config file is in the wrong folder. It must be one level above `public_html`. |
| Health endpoint returns 403 | none | `HEALTH_TOKEN` is set and the `X-Health-Token` header is missing or wrong. |
| Database connection failure; API returns a JSON error about the database | `db_ok: false` | Wrong `DB_NAME`, `DB_USER`, or `DB_PASS`. Use the prefixed names from hPanel and confirm the user is assigned to the database. Check `DB_HOST` (default `localhost`) and `DB_PORT`. Confirm the Config file location and spelling of the keys. Confirm `schema.sql` was imported into that database. |
| Missing PHP extension | `extensions.<name>: false` | Enable `pdo_mysql`, `curl`, `json`, or `mbstring` in hPanel (step 4), save, wait a minute, and recheck. |
| `uploads/` not writable | `uploads_writable: false` | Confirm `public_html/uploads/` exists (it is created by uploading `uploads/.htaccess`). Set its permission to 755, and to 775 only if 755 fails. Check that the disk quota is not full. |
| Gemini unreachable or unauthorized | `gemini_reachable: unreachable` or `unauthorized` | `unauthorized`: the key is wrong or revoked; replace `GEMINI_API_KEY`. `unreachable`: outbound HTTPS is blocked or Gemini is down; confirm `curl` is enabled and retry after 60 seconds (the result is cached for 60 seconds). `not_configured`: no key is set. The app keeps working and search falls back to direct matches only. |
| `gemini_configured: false` after adding a key | `gemini_configured` | The key line is in the wrong file or has a typo. Config sources are checked in the order in step 7, and a real environment variable overrides file values. |
| Search returns only direct matches | `gemini_reachable`, `gemini_configured` | Expected when Gemini is not configured, unreachable, or rate limited. The search request still returns `ok: true`. |
| `.htaccess` deny check returns 200 | none | `.htaccess` files were not uploaded (hidden files were not shown or transferred). Re-upload them (step 6). |
| Login does not stick | `db_ok` | The session or database is failing. Confirm `db_ok` is true and that the site is served over one consistent hostname (with or without `www`) so the session cookie is sent back. |

## 16. Manual QA checklist: onboarding dialog and login

The project has no JavaScript test runner, so the frontend behavior of the Onboarding_Dialog, the gated flow, and logout are checked by hand. Run this list after each deployment that changes `public/js/`, `public/index.html`, or `public/css/`, and before a release. Use a private browser window so no earlier session cookie is present. Test on the production URL, and repeat sections A to D on a local setup if you changed dialog code.

Record the result of each line as pass or fail. Any fail blocks the release.

### A. Dialog keyboard behavior (Requirement 7.9)

1. As a Guest, click **Sign In / Join**. The dialog opens and focus moves into it (first field or the dialog itself).
2. Press **Tab** repeatedly. Focus visits every control in the dialog (fields, submit button, form-switch control, close control) in a logical order.
3. Press **Shift+Tab** from the first control. Focus wraps to the last control in the dialog.
4. Reach the form-switch control with the keyboard and activate it with **Enter** or **Space**. The dialog switches between the sign-up form (email, username, password) and the log-in form (email or username, password).
5. Submit the form with **Enter** from a text field. The request is sent (an invalid entry shows an error in the dialog).
6. Press **Escape**. The dialog closes.
7. After closing, focus returns to the control that opened it (the **Sign In / Join** button or the gated control).
8. Open the dialog from each trigger (**Sign In / Join**, a gated action, the ledger control) and repeat steps 6 and 7 for each.
9. Every field has a visible text label, not only placeholder text. Click each label and confirm it focuses its field.

### B. Focus trap (Requirement 7.9)

1. With the dialog open, press **Tab** 20 times. Focus never reaches the page behind the dialog (search box, catalog links, header buttons).
2. With the dialog open, press **Shift+Tab** 20 times. Focus never leaves the dialog.
3. Click on the page behind the dialog (if it is clickable). Focus does not move to controls behind the dialog, or the dialog stays open and keyboard focus remains inside it.
4. With a screen reader or by inspecting the page, confirm the dialog has an accessible name and the page behind it is not reachable by keyboard while it is open.

### C. Guest-to-Member gated flow (Requirements 7.1 to 7.3, 7.6, 7.7, 7.8)

1. In a fresh private window, open the site. The header shows only a **Sign In / Join** button, and no credit pill.
2. Search for a seeded topic and open an explainer. Both work without any dialog, redirect, or sign-in prompt.
3. Activate a gated action (for example generate, explain back, or collab). The dialog opens. In the browser developer tools Network tab, confirm no request for the gated action was sent.
4. Activate the credit ledger control. The dialog opens.
5. In the Join form, confirm the text "New accounts get 100 starter credits once the email is confirmed." is shown, and that the form has email, username and password fields (no display-name field).
6. Submit the sign-up form with a username that is already taken (try a different letter case), then with an already registered email. Each error names which one is taken. The dialog stays open, the error shows next to the form, the username field keeps its value, and the password field is cleared.
7. While a request is in progress (throttle the network in developer tools if needed), the submit button is disabled.
8. Complete sign-up with a real inbox you can read, a new username (3 to 30 letters, digits or underscores) and a password of 8 characters or more. The dialog switches to "Check your email" and an email from `MAIL_FROM` arrives with a 6-digit code (check spam if needed). Enter it: the dialog closes, the header shows the credit pill with the starter balance, and the gated action that opened the dialog resumes. A wrong code shows how many tries are left; "Resend code" unlocks after 60 seconds.
8a. Sign out, choose "Forgot password?" on the Sign In form and enter the same email. A reset email arrives; enter its code and a new password. You are signed in, and any other browser that was signed in to this account is signed out on its next request.
9. Open the ledger. It shows the `welcome_grant` entry and the balance matches the pill.
10. In the Network tab, confirm the password appears only in the JSON body of the `signup` and `login` POST requests, never in a URL. In the Application tab, confirm `localStorage` and `sessionStorage` contain no password.
11. Confirm the session cookie has the HttpOnly and SameSite=Lax attributes, and Secure on HTTPS.

### D. Logout and log-in again (Requirements 4.5, 7.6, 7.10, 7.11)

1. As the signed-in Member, activate **Log Out** in the header (next to the credit pill and `@username`).
2. The header returns to the Guest state (**Sign In / Join** only, no credit pill), and the ledger widget is cleared.
3. Reload the page. The header still shows the Guest state, which confirms the server session was destroyed.
4. Request `https://example.com/api/credits.php?action=balance` in the same window. The response is HTTP 401 with the text "Please log in to continue".
5. Log in with the Member credentials. The dialog closes, the credit pill and ledger show the same balance as before logout, and the header shows the credit pill, `@username` and **Log Out**.
6. Log in with a wrong password. The response is HTTP 401 and the text is "Invalid email/username or password". Use an unknown email or username and confirm the same text.
7. Reload while signed in. The header still shows the pill and balance without asking for login.
