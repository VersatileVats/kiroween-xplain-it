# Implementation Plan: Landing and Generator

## Overview

Implementation is PHP 8.x (PDO, MySQL) plus plain HTML/CSS/JS, extending spec 01. The plan builds the backend bottom-up (config and entry type, pure helpers, Gemini client, generator service, endpoints), then the frontend (catalog and filters, landing, generator UI), then verification. Backend tests use PHPUnit with Eris against the MySQL test database, with fake Gemini transports and no live calls. Every change to a stylesheet or script bumps its `?v=` in `public/index.html` by 0.1 in the same change.

## Tasks

- [x] 1. Config, entry type, and shared helpers
  - [x] 1.1 Register the ledger entry type and config flag
    - Add `entry_type_register('explainer_generation')` to `api/lib/entry_types.php`
    - Add `config_narration_enabled()` to `api/lib/config.php` (true only for `true`/`1` and when a Gemini key is set)
    - Add `NARRATION_ENABLED=false` to `.env.example`
    - _Requirements: 9.5, 11.7, 15.6_
  - [x] 1.2 Write unit tests for config and entry type
    - `ConfigNarrationTest`: unset, `false`, `TRUE`, `1`, key missing
    - Assert existing entry types are unchanged
    - _Requirements: 9.5, 11.1_
  - [x] 1.3 Implement `api/lib/media.php`
    - `media_pcm_to_wav`, `media_store_narration` (random 32-hex name, directory created at 0755), `media_delete` (refuses paths outside `uploads/narration/`)
    - _Requirements: 11.2, 11.6_
  - [x] 1.4 Write tests for media helpers
    - **Property 11: WAV header validity**
    - Test `media_delete` rejects `../` and absolute paths
    - _Requirements: 11.2, 16.2_

- [x] 2. Gemini prompt, schema, and client additions
  - [x] 2.1 Implement `api/lib/gemini_explainer_prompt.php` and `gemini_explainer_schema.php`
    - Prompt: delimited topic block, ignore-instructions line, lens style text, 150-word target, plain text only
    - Schema: object with `title`, `summary`, `script`, `tags[]`
    - _Requirements: 10.2, 10.3, 10.4_
  - [x] 2.2 Extend `api/lib/gemini_client.php`
    - Add `gemini_generate_explainer` (25 s timeout, 64 KB cap, one attempt) and `gemini_synthesize_speech` (timeout from a parameter, 8 MB cap, returns PCM and mime)
    - Reuse `gemini_http_post`; key only in the `x-goog-api-key` header; leave search constants and `gemini_search_match` untouched
    - Return statuses `ok`, `unavailable`, `rate_limited`, `invalid_response`, `skipped`; log category and topic truncated to 100 characters
    - _Requirements: 10.1, 10.8, 10.9, 11.1, 11.4, 14.3, 14.4_
  - [x] 2.3 Write tests with fake transports
    - Prompt delimits the topic and contains no key
    - Timeout, 429, 5xx, malformed JSON, oversize map to the right statuses
    - Existing `GeminiClientTest` still passes
    - _Requirements: 10.3, 10.8, 14.4_

- [x] 3. Generator service (pure parts)
  - [x] 3.1 Implement `generator_validate_input`, `generator_validate_output`, `generator_slugify`
    - Input rules from Requirement 8.6; output rules from Requirement 10.5 (lowercase unique tags, no HTML tags, length bounds)
    - _Requirements: 8.6, 10.5, 10.11_
  - [x] 3.2 Write property tests
    - **Property 8: Output validation accepts exactly the documented shapes**
    - **Property 9: Slug validity**
    - **Validates: Requirements 16.8, 16.9**
  - [x] 3.3 Generalize the rate limiter
    - Make the limiter used by search accept subject key, limit, and window; keep search behavior and tests unchanged
    - _Requirements: 10.13_

- [x] 4. Generator service (database parts)
  - [x] 4.1 Implement `generator_unique_slug`, `generator_generate`, `generator_publish`, `generator_my_draft` in `api/lib/generator_service.php`
    - Order of steps exactly as in the design: validate, rate limit, replay, duplicate title, balance pre-check, Gemini, narration, transaction (draft, v1, tags, `credit_apply` -20), return
    - Narration timeout uses the remaining time budget; narration failure sets `media_path` NULL and does not fail the request
    - On any `Throwable` in the transaction: roll back and `media_delete` the temp audio
    - Map failures to `ApiError` 409, 429, 502, 503 with the "You were not charged" messages
    - Define `GENERATION_COST = 20` once and use it everywhere
    - _Requirements: 9.1, 9.2, 9.3, 9.4, 9.6, 9.7, 9.10, 10.6, 10.7, 10.12, 11.3_
  - [x] 4.2 Write DB property tests (`GeneratorServiceDbTest`)
    - **Property 1: Single 20-credit debit on success, ledger-sum holds**
    - **Property 2: No change on any failure (include a DB error injected after the draft insert, and a file-count check)**
    - **Property 3: Balance below 20 makes no Gemini call and writes nothing**
    - **Property 4: Request_Id idempotence**
    - **Property 6: Drafts are invisible until published**
    - **Property 7: Publish ownership and idempotence**
    - **Validates: Requirements 16.1, 16.2, 16.3, 16.4, 16.6, 16.7**
  - [x] 4.3 Write the concurrency test (`GeneratorConcurrencyTest`)
    - **Property 5: Parallel generations on a balance below 40 commit at most one debit**
    - Follow the `CreditConcurrencyTest` and worker pattern
    - _Requirements: 9.8, 16.5_

- [x] 5. Search lens filter and endpoints
  - [x] 5.1 Add the `lens` filter to `search_run` and `api/search.php`
    - Validate with `validate_lens`; filter after merge and before the 20-item cap; compute `has_existing_match` and `total_matches` from the unfiltered list
    - _Requirements: 3.5, 3.6, 3.7, 3.8_
  - [x] 5.2 Write `SearchLensFilterDbTest`
    - **Property 10: Lens filter returns an ordered subset and does not change `has_existing_match`**
    - Invalid lens returns 400
    - _Requirements: 16.10_
  - [x] 5.3 Add `generate`, `publish`, and `my_draft` actions to `api/explainers.php`
    - Thin handlers: require session user, require JSON content type on POST, call the service, return the Envelope
    - Existing GET list and detail behavior unchanged
    - _Requirements: 6.4, 8.5, 12.5, 12.6, 12.7, 13.2, 13.3, 14.5_
  - [x] 5.4 Write `ExplainersGenerateEndpointTest`
    - Status codes: 400, 401, 404, 409, 415, 429, 502, 503, 200
    - No key or email in any response
    - _Requirements: 8.7, 14.4, 14.6_
  - [x] 5.5 Update spec-01 tests that assert superseded behavior
    - `EndpointsTest` or `EndpointsDbTest` if they assert "no write operation on explainers"
    - _Requirements: Introduction (supersedes 8.10)_

- [x] 6. Checkpoint: backend
  - Run `composer test` (or `vendor/bin/phpunit`) and fix failures before starting the frontend. Ask the user if questions come up.

- [x] 7. Catalog, lens filters, banner removal (`public/js/search.js`)
  - [x] 7.1 Add default catalog load
    - `loadCatalog()` calls `explainers` list on page load; loading, error with "Try again", and "Show all explainers" states
    - Catalog items reuse the result item layout without a source badge
    - _Requirements: 2.1, 2.2, 2.3, 2.4, 2.5, 2.6, 2.7_
  - [x] 7.2 Add Lens_Filter buttons to the Try chips row
    - Simple, Analogy, Deep Dive with `aria-pressed`, toggle-to-clear, keep selection when a Try keyword is used
    - Route to `explainers?lens=` (no search) or `search?q=&lens=` (search active); `searchSeq` guard so the last action wins
    - Empty-after-filter message using `total_matches`, with a clear-filter control
    - _Requirements: 3.1, 3.2, 3.3, 3.4, 3.5, 3.9, 3.10, 3.11_
  - [x] 7.3 Remove the smart-matching pill
    - Delete the `ai_status` notice rendering; keep source badges
    - _Requirements: 4.1, 4.2, 4.3_
  - [x] 7.4 Add audio playback to the detail view
    - `<audio controls>` only when `media_path` starts with `uploads/`; text via `textContent`
    - _Requirements: 11.5, 14.7_
  - [x] 7.5 Expose `window.Search = { reload, openDetail }`
    - Used by the generator after publish
    - _Requirements: 12.4_

- [x] 8. Landing intro
  - [x] 8.1 Add the landing markup to `public/index.html`
    - Section `#landing` with headline, description, four-step "How it works" (collaboration step marked coming soon), 100-credit starter line, "Why we built it", CTA button
    - Move the existing hero into a `#catalog` section; add `#generator` container
    - _Requirements: 1.1 to 1.6, 1.10_
  - [x] 8.2 Implement `public/js/landing.js`
    - Smooth scroll to the search box (instant under `prefers-reduced-motion`), then focus `#search-input`
    - _Requirements: 1.7, 1.8_
  - [x] 8.3 Add landing styles to `public/css/styles.css`
    - Study-Zine look using existing variables; two-column steps above 720 px, one column below; readable at 360 px
    - _Requirements: 1.9_

- [x] 9. Generator UI (`public/js/generator.js`)
  - [x] 9.1 Implement the Generation_Offer
    - Shown only when `has_existing_match === false` on a successful search; guest, balance below 20, and normal states; updates on `auth:changed`
    - _Requirements: 5.1 to 5.7_
  - [x] 9.2 Implement the guest gate and generator panel
    - `Auth.requireMember` then the panel: topic field (120 max), lens radios (preselect active filter or Analogy), cost line, Generate, Cancel; Request_Id per panel open
    - _Requirements: 6.1, 6.2, 6.3, 7.1 to 7.6_
  - [x] 9.3 Implement generation call and loader
    - `showLoader` before the POST, `hideLoader` in `finally`, inline error with state kept, `Auth.refresh()` on success
    - _Requirements: 8.1 to 8.4_
  - [x] 9.4 Implement Preview and publish
    - Preview content with `textContent`, audio when available, spent-credits line, Publish and Not now; publish then `Search.reload()` and `Search.openDetail(id)`
    - _Requirements: 12.1 to 12.4, 12.9_
  - [x] 9.5 Implement draft resume
    - On `auth:changed` with a user, call `my_draft`; show notice with Review; clear on publish or logout
    - _Requirements: 13.1, 13.4_
  - [x] 9.6 Add generator styles to `public/css/styles.css`
    - `.offer-card`, `.generator-panel`, `.preview-card`, `.draft-notice`, lens filter pressed state
    - _Requirements: 3.2, 5.2, 12.1_
  - [x] 9.7 Wire scripts and bump cache versions in `public/index.html`
    - Add `landing.js?v=1`, `generator.js?v=1`; bump `search.js` 2 to 2.1 and `styles.css` 5.1 to 5.2 (bump again for any later edit to the same file)
    - _Requirements: 15.3, 15.4_

- [x] 10. Deployment and docs
  - [x] 10.1 Update the bundle and uploads rules
    - Add new files to `scripts/make-bundle.php` / `deploy/bundle-manifest.json`; confirm `public/uploads/.htaccess` blocks script execution and allows `.wav`; update `DeploymentBundleTest` if it lists files
    - Add a short "Enable narration" note to `DEPLOY.md`
    - _Requirements: 11.6, 15.5_
  - [x] 10.2 Update `product.md` lens labels if approved
    - Only after the user confirms the label change
    - _Requirements: Glossary (Lens)_

- [x] 11. Final checkpoint and manual test pass
  - Run the full PHPUnit suite.
  - Manual checklist with a real key and two accounts:
    - Page opens with seeded catalog, no banner, three lens buttons beside Try chips
    - Lens toggle works with and without a search; clearing returns to the catalog
    - Search for an unknown topic as a guest: offer shows, click opens the Sign In / Join dialog, then continues to the panel after sign-up
    - Member with under 20 credits: button disabled with balance text; server still returns 409 if called directly
    - Generate: loader shows and always closes (also on forced error), preview correct, balance drops by 20, ledger drawer shows `explainer_generation`
    - Publish: appears first in the catalog and in search; not visible before publish; second account cannot see the draft
    - "Not now" then reload: draft notice appears with Review
    - Narration on and off; failed narration still charges 20 and shows "No audio for this one"
    - Landing CTA scrolls smoothly, reduced-motion respected, layout fine at 360 px
  - Ask the user if questions come up.

## Notes

- Tasks marked as tests are required, not optional, because they protect credit math.
- Out of scope for this spec: collaboration requests, emails, the collab panel, `v2`, activity panel, leaderboard, CRON, Explain It Back, Side Quest.
- Do not hand-edit `dist/`; regenerate it with the bundle script.
