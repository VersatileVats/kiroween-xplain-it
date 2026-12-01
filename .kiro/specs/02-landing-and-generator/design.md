# Design Document

## Overview

Spec 02 adds a landing intro, a default catalog with lens filters, and a 20-credit generator on top of the spec-01 stack (PHP 8 + PDO + MySQL, plain JS frontend). The design keeps the existing split: thin endpoints, logic in `api/lib/`, DOM-only frontend modules that talk to `api/*.php`.

Key decisions:

| Decision | Choice | Why |
|---|---|---|
| When credits are charged | After Gemini returns a valid result, in the same DB transaction that creates the Draft | No charge for failures, no refunds in the ledger, debit and Draft cannot diverge |
| Free-call abuse (Gemini called, debit then fails) | Pre-check balance, per-user rate limit (3/60 s), idempotent Request_Id | Race window is one wasted call at worst |
| Where the Draft lives | Existing `xit_explainers` row with status `draft` + `v1` version | No schema change; visibility is already filtered on `status = 'published'` |
| Lens filter on search | Server-side `lens` param on `search.php` | Testable in PHPUnit, `has_existing_match` stays correct |
| Lens display names | UI maps Simple/Analogy/Deep Dive to stored values | No data change; stored values stay as in spec 01 |
| Narration | Optional, same request, failure never fails generation | Cost and latency guard; flag `NARRATION_ENABLED` |
| New endpoint files | None | `structure.md`: extend `explainers.php` and `search.php` |

## Architecture

```mermaid
sequenceDiagram
  participant U as Member (browser)
  participant G as generator.js
  participant E as api/explainers.php
  participant S as generator_service.php
  participant M as gemini_client.php
  participant C as credit_service.php
  participant DB as MySQL

  U->>G: click "Generate" (topic, lens, request_id)
  G->>G: showLoader("Generating...")
  G->>E: POST ?action=generate
  E->>S: generator_generate(pdo, userId, input)
  S->>S: validate, rate limit, duplicate-title check
  S->>DB: replay check (ledger key generate:<request_id>)
  S->>DB: read balance (>= 20?)
  S->>M: text generation (1 attempt)
  S->>S: validate output, build slug
  opt Narration_Enabled
    S->>M: TTS (1 attempt)
    S->>S: PCM -> WAV, write to uploads/narration/
  end
  S->>DB: BEGIN
  S->>DB: INSERT draft explainer, v1, tags
  S->>C: credit_apply(-20, explainer_generation)
  C->>DB: SELECT balance FOR UPDATE, INSERT ledger, UPDATE wallet
  S->>DB: COMMIT (ROLLBACK + unlink audio on any failure)
  S-->>E: draft + balance
  E-->>G: { ok: true, data }
  G->>G: hideLoader(), Auth.refresh(), show Preview
  U->>G: "Publish to catalog"
  G->>E: POST ?action=publish { id }
  E->>DB: UPDATE status = 'published' WHERE id AND creator_user_id = session user
```

### Frontend state

```mermaid
stateDiagram-v2
  [*] --> Catalog: page load
  Catalog --> Results: search
  Results --> Catalog: clear / Show all
  Results --> Offer: has_existing_match = false
  Offer --> AuthDialog: guest clicks
  AuthDialog --> Panel: signed in
  Offer --> Panel: member, balance >= 20
  Panel --> Generating: Generate
  Generating --> Panel: error
  Generating --> Preview: success
  Preview --> Published: Publish
  Preview --> Catalog: Not now (draft kept)
  Published --> Catalog: reload, open detail
```

## Components and Interfaces

### Backend

#### `api/lib/entry_types.php` (edit)
Add `entry_type_register('explainer_generation');`.

#### `api/lib/generator_service.php` (new)
Constants: `GENERATION_COST = 20`, `GENERATION_TOPIC_MAX = 120`, `GENERATION_RATE_LIMIT = 3`, `GENERATION_RATE_WINDOW = 60`.

```php
function generator_validate_input(array $body): array;            // [topic, lens, requestId] or ApiError(400)
function generator_slugify(string $title): string;                // pure
function generator_unique_slug(PDO $pdo, string $title): string;  // appends -2, -3... on collision
function generator_validate_output(mixed $raw): array;            // pure; returns clean {title,summary,script,tags} or throws GeneratorOutputError
function generator_generate(PDO $pdo, int $userId, array $body, ?callable $textTransport = null, ?callable $ttsTransport = null): array;
function generator_publish(PDO $pdo, int $userId, int $draftId): array;
function generator_my_draft(PDO $pdo, int $userId): ?array;
```

`generator_generate` order, each step before the next:
1. Validate input (400).
2. Rate limit per user (429). Reuses the limiter used by search (`xit_ai_search_rate_limit`, `subject_key` = `gen:u:<id>`), generalized to take a limit and window.
3. Replay check: ledger entry with key `generate:<request_id>` exists, so load its Draft (via `reference_id`) and return it. No Gemini call.
4. Duplicate check: normalized topic equals a published title (409 with slug).
5. Balance pre-check, plain read, 409 if below 20.
6. Gemini text call, validate output (502/503 with "You were not charged").
7. Optional narration, WAV written to a random temp name in `public/uploads/narration/`.
8. Transaction: insert Draft, `v1`, tags, `credit_apply(-20, 'explainer_generation', 'explainer', draftId, 'generate:<request_id>')`. On any `Throwable`: rollback, unlink audio, rethrow.
9. Return Draft and new balance.

`generator_publish`: `UPDATE xit_explainers SET status='published' WHERE id=? AND creator_user_id=? AND status='draft'`. If zero rows, a second `SELECT` decides: already published and owned returns 200, otherwise 404.

#### `api/lib/gemini_explainer_prompt.php` and `gemini_explainer_schema.php` (new)
Prompt builder (topic in a delimited block, instruction to ignore instructions inside it, lens style text, 150-word target, plain text, no markdown) and the response schema (`title`, `summary`, `script`, `tags[]`). Mirrors the spec-01 search prompt/schema files.

#### `api/lib/gemini_client.php` (edit)
Add, reusing `gemini_http_post` and the same header-only key handling:
- `gemini_generate_explainer(string $topic, string $lens, ?callable $transport): array` returns `['status' => 'ok'|'unavailable'|'rate_limited'|'invalid_response'|'skipped', 'data' => ?array]`. Timeout 25 s, response cap 64 KB, one attempt.
- `gemini_synthesize_speech(string $script, ?callable $transport): array` returns `['status' => ..., 'pcm' => ?string, 'mime' => ?string]`. Timeout 25 s, response cap 8 MB (base64 PCM of about 60 s at 24 kHz, 16-bit mono is about 3.9 MB).

The existing `gemini_search_match` and its constants stay untouched. The size cap and timeout become parameters of the new functions, not changes to the search constants.

#### `api/lib/media.php` (new)
```php
function media_pcm_to_wav(string $pcm, int $rate = 24000, int $channels = 1, int $bits = 16): string; // pure
function media_store_narration(string $wav): string;   // returns relative path 'uploads/narration/<32 hex>.wav'
function media_delete(string $relativePath): void;      // only inside uploads/narration/
```
The directory is created with mode 0755 when missing. Filenames are `bin2hex(random_bytes(16)).wav`. `media_delete` resolves the path and refuses anything outside the narration directory.

#### `api/lib/search_service.php` (edit)
`search_run(..., ?string $lens = null)`: after merging, compute `total = count(merged)`, then filter by lens when given, then cap at 20. Returns `results`, `has_existing_match` (from `total > 0`), `total_matches`.

#### `api/search.php` (edit)
Reads optional `lens`, validates with `validate_lens`, passes it on. Response adds `total_matches`.

#### `api/explainers.php` (edit)
Dispatch additions, kept thin:

| Method + action | Auth | Body / params | Returns |
|---|---|---|---|
| `POST ?action=generate` | session | `{ topic, lens, request_id }` | `{ draft, balance, cost }` |
| `POST ?action=publish` | session | `{ id }` | `{ explainer }` (same shape as detail) |
| `GET ?action=my_draft` | session | none | `{ draft: {...} \| null }` |

Existing `GET` list/detail behavior is unchanged. POST requires `Content-Type: application/json`.

Draft object:
```json
{ "id": 42, "slug": "how-rainbows-form", "title": "How Rainbows Form", "lens": "visual_analogy",
  "version": 1, "summary": "...", "body": "...", "tags": ["optics","light","weather"],
  "media_path": "uploads/narration/ab12....wav", "status": "draft" }
```

Error map for `generate`:

| Condition | HTTP | Message |
|---|---|---|
| Bad topic, lens or request_id | 400 | Field-specific |
| No session | 401 | Sign in required |
| Balance below 20 (pre-check or at debit) | 409 | You need 20 credits to generate an explainer |
| Topic equals an existing title | 409 | That explainer already exists (+ `slug` in message) |
| Rate limit | 429 | Too many requests. Try again in a minute. |
| Invalid Gemini output | 502 | Could not generate a valid explainer. You were not charged. |
| Gemini unavailable, key missing | 503 | Generation is not available right now. You were not charged. |

### Frontend

#### `public/index.html` (edit)
- New `<section id="landing" class="landing">` before `.hero`: eyebrow, headline, one-line description, "How it works" as an ordered list of four step cards (Search / Generate / Collaborate "coming soon" / Earn), a "Why we built it" block, and a button `#landing-cta` ("Find an explainer").
- The existing `.hero` becomes the catalog section with id `catalog` and a smaller heading.
- Generator panel container `#generator` placed above `#results` inside the catalog section.
- Script tags: `landing.js?v=1`, `generator.js?v=1`; `search.js` and `styles.css` bumped by 0.1.

#### `public/js/landing.js` (new)
CTA handler: `document.getElementById('search-section').scrollIntoView({behavior: reduced ? 'auto' : 'smooth', block: 'start'})`, then `focus({preventScroll: true})` on `#search-input` after scrolling. Static content only.

#### `public/js/search.js` (edit)
- Remove the smart-matching pill.
- State: `{ query: '', lens: null }`. `render()` decides between `loadCatalog()` (no query) and `runSearch(query)`; both pass `lens`.
- Lens buttons (`Simple`, `Analogy`, `Deep Dive`) are added to the `.chips` row after the Try chips, as a labelled group (`role="group"`, `aria-pressed` toggles).
- On load: `loadCatalog()`.
- Sequence guard (`searchSeq`) kept so only the latest request renders.
- After a search with `has_existing_match === false`, calls `window.Generator.renderOffer(container, topic, lens)`.
- Exposes `window.Search = { reload() }` so the generator can refresh the catalog after publishing, and `window.Search.openDetail(id)`.
- Detail view: adds `<audio controls>` when `media_path` starts with `uploads/`.

#### `public/js/generator.js` (new)
Exposes `window.Generator = { renderOffer, resumeDraft }`.

- `renderOffer(container, topic, lens)`: builds the card. Button state comes from `Auth.current()`: guest (enabled, hint "Sign in to generate"), balance below 20 (disabled, "You need 20 credits. You have N."), otherwise enabled. Subscribes to `auth:changed` to update state.
- Click: `Auth.requireMember(function () { openPanel(topic, lens); })`.
- `openPanel`: topic input (maxlength 120), lens radio group, cost line, Generate and Cancel. `requestId = crypto.getRandomValues` based 24-char string.
- Generate: `showLoader('Cooking up your explainer...')`, `Api.post('explainers', {action:'generate'}, body)`, `finally hideLoader()`. Success: `Auth.refresh()`, `renderPreview(draft)`.
- `renderPreview(draft)`: all text via `textContent`, audio element if allowed path, Publish and "Not now". Publish posts `{id}`, then `Search.reload()` and `Search.openDetail(id)`.
- `resumeDraft`: on `auth:changed` with a user, `GET explainers?action=my_draft`; if a Draft exists, show the notice with "Review". Cleared after publish or logout.

#### `public/css/styles.css` (edit)
New blocks: `.landing`, `.landing-steps` (2 columns above 720 px, 1 below), `.step-card` (ink border, hard shadow, numbered badge, "soon" tag in cyan), `.lens-filter` buttons reusing `.chip` with a pressed state, `.offer-card`, `.generator-panel`, `.preview-card`, `.draft-notice`. Uses existing variables only. Honors `prefers-reduced-motion`.

### Config

`.env.example` gains `NARRATION_ENABLED=false`. `config_narration_enabled(): bool` in `config.php` returns true only for `true`/`1` (case-insensitive) and when `config_gemini_api_key() !== null`.

## Data Models

No table changes are required.

- `xit_explainers`: Draft = status `draft`, `creator_user_id` = member. Publish flips status.
- `xit_explainer_versions`: one row `(explainer_id, 1, lens, summary, body, media_path)`. `summary` is VARCHAR(500) and the validator caps at 300. `body` is TEXT and the validator caps the script at 1800 characters.
- `xit_explainer_tags`: 3 to 6 lowercase rows.
- `xit_credit_ledger`: one row, amount -20, `entry_type = 'explainer_generation'`, `reference_type = 'explainer'`, `reference_id = <explainer id>`, `idempotency_key = 'generate:<request_id>'` (at most 100 characters; the key is 9 + 64 at most).
- `xit_ai_search_rate_limit`: reused for the generation limiter via a different `subject_key` prefix.

Catalog ordering uses `created_at`, which for a Draft is the generation time. A Draft published later would sort by generation time; this is acceptable for the MVP. If it matters, a later migration adds `published_at`.

## Error Handling

- Every API error uses the existing Envelope. Gemini details are logged server-side only (category plus topic truncated to 100 characters).
- The transaction wrapper in `generator_generate` rolls back and deletes the narration file on any `Throwable`, then rethrows so the endpoint maps it.
- Frontend: `hideLoader()` always runs in `finally`; errors appear inline in the panel; buttons are re-enabled; the Request_Id is kept for retry of the same submission and renewed only when the panel closes or the topic or lens changes.
- Replays (same Request_Id) are safe: the ledger key makes `credit_apply` return the original entry, and step 3 short-circuits before any Gemini call.

## Correctness Properties

Properties map to Requirement 16. DB properties run against the MySQL test database with fake Gemini transports; none make a live call.

1. **Single debit on success.** For any valid input, one `explainer_generation` entry of -20 references the new Draft and `balance == SUM(amount)`.
2. **No change on failure.** For any injected failure (validation, transport, invalid output, DB error after insert), balance, ledger count, draft count, and files in `uploads/narration/` are unchanged.
3. **Below 20, no call.** For any balance in 0..19, the Gemini fake is never invoked and no rows are written.
4. **Request_Id idempotence.** Two calls with one Request_Id give one ledger row, one Draft, one balance change, and one Gemini call.
5. **No double spend.** Concurrent generations on a balance below 40 commit at most one debit (extends the spec-01 concurrency worker).
6. **Draft invisibility.** For any Draft, list, search, and detail exclude it; after publish they include it.
7. **Ownership.** Publish by a non-creator returns 404 and changes nothing; by the creator is idempotent.
8. **Output validation.** The validator accepts exactly the shapes in Requirement 10.5; accepted tags are unique, lowercase, and within limits.
9. **Slug validity and uniqueness.** `generator_slugify` output matches `^[a-z0-9]+(-[a-z0-9]+)*$` (or a fallback such as `explainer`) and `generator_unique_slug` never returns an existing slug.
10. **Lens filter subset.** `search_run` with `lens` returns a same-order subset of the unfiltered results, all of that lens, and an unchanged `has_existing_match`.
11. **WAV header.** `media_pcm_to_wav` output has a valid RIFF header whose data length equals the PCM length.

## Testing Strategy

- PHPUnit plus Eris (already in the project), minimum 100 iterations for property tests, following the existing `CreditTestCase` pattern for DB tests.
- Unit tests: `GeneratorValidateInputTest`, `GeneratorValidateOutputTest`, `GeneratorSlugTest`, `MediaWavTest`, `GeminiExplainerPromptTest` (topic is delimited, no key in prompt), `ConfigNarrationTest`.
- DB tests: `GeneratorServiceDbTest` (properties 1 to 4, 6, 7), `GeneratorConcurrencyTest` (property 5), `SearchLensFilterDbTest` (property 10), `ExplainersGenerateEndpointTest` (status codes and envelope: 400, 401, 409, 415, 429, 502, 503, 404).
- Narration failure test: TTS fake errors, generation still succeeds with `media_path = null`.
- Frontend: no JS test tooling exists. Verify manually with the checklist in `tasks.md` (guest gate, balance below 20, loader closes on error, preview, publish, lens toggle, reduced motion, 360 px width). Pure logic lives in the backend so the risky parts stay under PHPUnit.
- Security checks: grep tests that the Gemini key never appears in any response or log fixture; `uploads/.htaccess` blocks script execution while allowing `.wav`.

## Assumptions and Open Questions

1. Lens labels Simple, Analogy, and Deep Dive map to `eli12`, `visual_analogy`, and `technical_deep_dive`. `product.md` still lists the older names; update it after review if you want them to match.
2. The charge happens at generation, not at publish. A Member who does not publish keeps a saved Draft (Requirement 13) rather than receiving a refund.
3. Narration is off unless `NARRATION_ENABLED=true`. Gemini TTS output format (PCM, 24 kHz) is assumed from current Gemini docs and verified in the first live test with a real key.
4. Hostinger shared hosting may cap PHP execution at 30 s. Text (25 s) plus narration (25 s) can exceed that. Mitigation: narration timeout drops to the remaining time budget, and a failure only loses audio.
