---
inclusion: always
---

# Technical Stack & Guardrails: xplain it!

## Hosting & Backend Stack
- **Hosting Target:** Hostinger Shared PHP + MySQL.
- **Backend Language:** Modern PHP 8.x using **PDO** with prepared statements for all MySQL queries.
- **Frontend:** Clean web frontend (HTML/CSS/JavaScript or lightweight bundled frontend) served from the web root, communicating with backend PHP JSON endpoints (`api/*.php`).
- **Media Storage:** Generated audio and video files are stored on server disk under `public/uploads/` and served via clean URLs. The path is saved in the version's `media_path`. Scene images are stored under `public/uploads/scenes/`, validated by magic bytes and served as static files.

## Gemini API Usage & Cost Guardrails
- Authenticate server-side using `GEMINI_API_KEY` loaded from environment/server config (never exposed to browser JavaScript).
- Default text/JSON generation and "Explain It Back" grading to `gemini-3.5-flash-lite` unless explicitly configured otherwise.
- Default narration synthesis to `gemini-3.8-flash-lite-tts`.
- Default semantic search embeddings to `gemini-embedding-001`, configurable through server config like the other model names.
- Always enforce explicit input validation, request caps, and structured JSON schemas on AI responses.
- Default scene illustrations to `gemini-3.1-flash-lite-image` (Nano Banana 2 Lite) through the standard `generateContent` endpoint with `responseModalities ["IMAGE"]` and a 16:9 aspect ratio. Do not use retired Imagen models. The model is configurable with `GEMINI_IMAGE_MODEL`, and `SCENE_IMAGES_ENABLED` (default true) switches illustrations off. `SCENE_IMAGE_MAX_BYTES` caps the stored image size.
- Never trigger paid image/video generation inside loops, unauthenticated requests, or automatic retries without explicit user action and credit checks. The one exception is scene illustrations, which follow these guardrails:
  - One image per request through `api/explainers.php?action=scene_image`, never inside the generate request.
  - Only for a draft (or own explainer without a video) whose owner is logged in and already paid the 20-credit generation cost. No extra credits and no ledger row.
  - Idempotent per scene: a scene that already has an `image_url` makes no Gemini call.
  - Limited by a per-Member rate limit and a per-version cap of `scene_count + 2` calls.
  - Never retried automatically; the user retries explicitly.
  - A paid image is never deleted after Gemini returns it. Failures are logged to the server log file (`logs/log.txt`), never with secrets.

## Search (SQL First, Embeddings Fallback)
- Never send the whole catalog to a Gemini text model on a search.
- **Step 1, always:** direct MySQL search over published explainers' title, tags, and summary, with prepared statements. It makes no Gemini call.
- **Step 2, only when step 1 returns zero matches:** embed the user's short query with the Gemini embedding model, then rank published explainers by cosine similarity in PHP. Return only results above a configured similarity threshold, capped at the normal result limit.
- Store each explainer's embedding in a JSON column on `xit_explainers`. Compute it when an explainer publishes (and backfill seeded explainers); never recompute the whole catalog during a search.
- Query embeddings are rate limited and fail quietly: if the embedding call fails, the search returns the empty SQL result and never charges credits.

## 30-Second Video Explainers
- Each explainer version stores:
  - Written content: `summary` and `body`.
  - Video content: `video_script` (narration text for about 30 seconds) and `scenes_json` (timed visual scenes, each with start time, duration, and on-screen content).
  - `media_path`: the uploaded video file under `public/uploads/`.
- Gemini returns the written content, the video script, and the scenes in one structured JSON response validated against a schema (scene count, timings that add up to about 30 seconds, length limits, no HTML).
- Each scene also has `image_prompt` (from the model) and `image_url` (set by the server after a scene image is generated, null otherwise). The canvas draws scene illustrations with Ken Burns motion, crossfades and a caption bar, and falls back to the card layout for any scene without an image.
- The voiceover is synthesized server-side with Gemini TTS. The API key never reaches the browser.
- **Rendering happens in the browser during preview:** the page draws the timed scenes onto a 16:9 canvas, plays the voiceover in sync, and records both with `MediaRecorder` (canvas capture plus audio stream) into a video file. Check `MediaRecorder.isTypeSupported()` and prefer `video/mp4` when the browser supports it, so Safari can play the result; otherwise fall back to `video/webm`. Shared hosting runs no server-side video encoding.
- **Upload rules:** the upload endpoint requires a logged-in user who owns the draft, accepts only allowed video MIME types up to a configured size cap, writes a server-generated filename under `public/uploads/`, and never trusts the client filename or path. `public/uploads/` must not execute scripts.
- Viewers play the saved file in a standard 16:9 HTML5 `<video controls>` player.

## Authentication & Sessions
- Use plain PHP sessions with email, username and password. Hash with `password_hash()` and check with `password_verify()`. No OAuth. Emails are stored lowercase and unique; never expose them in other users' data.
- Set session cookies HttpOnly and SameSite=Lax (Secure on HTTPS), and regenerate the session id on login and sign-up.
- Never store or return password hashes. Return a uniform error for failed logins so usernames cannot be probed, and throttle repeated failures.
- Guests may use read-only endpoints (browse, search, read explainers). Every endpoint that spends credits, creates content, uploads media, or touches a wallet must require a logged-in user and derive the user id from the session, never from client input.
- Sign-up creates an unverified user and emails a 6-digit code; it starts no session and grants no credits. Confirming the code (`verify_email`) sets `email_verified_at`, creates the wallet and writes the 100-credit starter grant in one transaction (all or nothing, grant applied once), then starts the session. Logging in to an unverified account sends a code instead of starting a session.
- Email codes (verification and password reset) are 6 digits, stored only as `password_hash()` hashes in `xit_email_codes`, valid 10 minutes, 5 wrong tries each, with a 60-second resend cooldown and an hourly cap. Forgot password always gives the same reply, so it never reveals whether an email has an account. A reset bumps `xit_users.auth_version`, which signs out older sessions.
- Emails are HTML (plus a plain-text part) built from the shared template in `api/lib/email_templates.php` and sent with PHP `mail()` from `MAIL_FROM` through `api/lib/mailer.php`. `MAIL_TRANSPORT=file` writes them to `logs/mail/` for local development only.
- My Space endpoints (Created by Me, Collaborated, Drafts) return only the session user's own data.

## Seed Data
- `sql/seed.sql` creates the default member `Vats` (`vats@xplainit.test`). Its password is stored as a precomputed `password_hash()` hash in the seed file, never as plain text.
- The seed creates Vats's wallet with 100 credits and a matching `welcome_grant` ledger row, so the balance reconciles with the ledger.
- All 9 seeded explainers set `creator_user_id` to Vats's id. The seed stays idempotent (safe to re-run without duplicating the user, grant, or explainers).

## Database & Credit Integrity
- Use database transactions (`BEGIN` / `COMMIT` / `ROLLBACK`) for all credit deductions, 50:50 collab escrow locks/settlements, and credit rewards.
- Record balance changes with clear auditability so balances cannot go negative or double-spend under concurrent requests.
- Return consistent JSON envelopes (`{ "ok": true, "data": ... }` or `{ "ok": false, "error": "..." }`) with appropriate HTTP status codes.
- Frozen collab credits live in `xit_wallets.frozen_balance`, outside `balance`. `balance` always equals the sum of the user's ledger rows; `balance + frozen_balance` is the total held. Freeze, release and settlement move credits between the two columns and write ledger rows in one transaction.
- Collab emails link to `APP_BASE_URL`. `collab_expire_overdue()` (in `api/lib/collab_service.php`) expires overdue requests and can be called from the daily CRON (Spec 04).
- Credit the 100-credit starter grant through the same ledger path as other credit changes, so balances always reconcile with the ledger.
- Express new columns (`embedding`, `video_script`, `scenes_json`) as additive migrations in `sql/`, never as ad-hoc SQL in endpoints.

## Puzzled Pixels Rewards
- Each round is stored in the `xit_puzzle_rounds` table, added by an additive migration in `sql/migrations/`. The payout transaction locks the round row and the wallet row, and pays at most once per round.
- Payouts use the ledger entry type `puzzle_reward`, registered in `api/lib/entry_types.php` like `quest_reward`, and are written through the helpers in `api/lib/credit_service.php`. The Daily_Cap of 10 credits per Member per day is enforced inside that transaction.
- The server alone computes the Score, from its own round timestamps and the validated move data. The browser never supplies a score, and the UI shows only the score returned by the finish response.
- Puzzled Pixels makes no Gemini call, so it has no model setting and no AI cost.
