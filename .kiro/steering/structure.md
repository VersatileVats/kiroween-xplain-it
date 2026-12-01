---
inclusion: always
---

# Project Structure: xplain it!

Keep responsibilities separated so features stay modular, easy to test, and easy to reskin later.

## Directory Layout
- `.kiro/steering/`: Project-wide steering rules (`product.md`, `tech.md`, `structure.md`).
- `.kiro/specs/`: Feature specs, one folder per feature (`requirements.md`, `design.md`, `tasks.md`).
- `.kiro/hooks/`: Event-driven automation hooks for Kiro IDE/CLI.
- `sql/`: MySQL schema and seed data (`schema.sql`, `seed.sql`). Express schema changes as new migration files or additive edits, never ad-hoc SQL in endpoints.
- `api/`: PHP JSON endpoints grouped by domain: `search.php`, `explainers.php`, `explain-back.php`, `collabs.php`, `ghost-quest.php`, `credits.php`. Account actions (sign-up, login, logout, current user) live in `credits.php` and call `api/lib/` helpers. Explainer generation, publishing, video upload, and the My Space lists (Created by Me, Collaborated, Drafts) are actions in `explainers.php` (`?action=...`).
- `api/lib/`: Shared helpers (database connection, Gemini client, credit/escrow math, session and auth helpers, validation, JSON response envelope).
- `public/` (or web root): Frontend pages, styles, scripts, and generated media under `uploads/`.
- `tests/`: Automated checks for credit math, validation, and API helpers.
- `devlogs/`: Optional session/milestone logs.

## Placement Rules
- Put database connection logic, Gemini client helpers, and credit/escrow calculations in `api/lib/`. Do not duplicate SQL or cURL code across endpoints.
- Keep endpoints thin: parse and validate input, call `api/lib/` helpers, return the standard JSON envelope (`{ "ok": true, "data": ... }` or `{ "ok": false, "error": "..." }`).
- Keep Gemini prompt construction and JSON schemas in `api/lib/`, not in endpoints or frontend code.
- Keep UI presentation and state separate from raw SQL and Gemini prompt formatting. The frontend talks only to `api/*.php`, never to the database or Gemini directly.
- Add one endpoint file per domain listed above. Extend an existing domain file before creating a new one.
- Put new tests for credit math, validation, and helpers in `tests/`, mirroring the `api/lib/` file they cover.
- Put session handling and password/sign-up logic in `api/lib/` (for example `session.php`, `auth_service.php`). Endpoints read the current user from the session, never from request input. Frontend auth UI lives in `public/js/auth.js`.
- Store generated media only under `public/uploads/` and serve it via clean URLs.
- Put the video upload action in `explainers.php` next to generate and publish. Keep upload validation (ownership, MIME type, size cap, server-generated filenames) in `api/lib/media.php`.
- Put the My Space actions in `explainers.php` rather than a new endpoint file, since they list the session user's own explainers. Frontend My Space UI lives in its own script under `public/js/`.
- Put embedding helpers (Gemini embedding call, cosine similarity) in `api/lib/` and cover cosine math with tests in `tests/`.

## Secrets and Git
- Never commit `.env`, `config.local.php`, or real API keys. Keep them in `.gitignore` and provide a placeholder example file (such as `.env.example`) with no real values.
- Always keep `/.kiro/` committed in the public repository.
- Never place secrets in `public/` or any client-side code.

## Cache Busting
- Every time a stylesheet or script under `public/` is changed, bump its `?v=` query string in `public/index.html` (and any other page that links it) by 0.1, for example `auth.js?v=4.1` becomes `auth.js?v=4.2`. Bump only the files that changed.
- Do this in the same change as the edit so the user never has to hard-refresh while testing.
