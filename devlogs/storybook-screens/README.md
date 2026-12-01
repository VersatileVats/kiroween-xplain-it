# Story Book verification harness

Screenshots and a JSON summary of the Story Book mode, captured in a real browser (installed Microsoft Edge, fallback Chrome) through `playwright-core`. Nothing here is installed into the repository.

## Install (once, outside the repo)

```powershell
$d = "$env:TEMP\sb-verify"; New-Item -ItemType Directory -Force $d | Out-Null; Set-Location $d
npm.cmd init -y; npm.cmd i playwright-core      # no browser download
```

(`npm.cmd` is used because PowerShell script execution may be disabled for `npm.ps1`.)

## Server

From the repository root (leave it running; the database is not needed for the landing page, `api/*` returns 500 and the header shows "Internal server error", which is expected):

```powershell
php -S localhost:8000 -t public router.php
```

## Run

```powershell
Set-Location "<repo root>"
$env:SB_VERIFY_DIR = "$env:TEMP\sb-verify"
node devlogs/storybook-screens/verify-storybook.mjs
```

Optional env: `SB_PREFIX` (default `before-`), `SB_BASE_URL`, `SB_OUT_DIR`.

## Files

- `verify-storybook.mjs`: the harness.
- `before-cover-<size>.png`, `before-page-rest-<size>.png`, `before-mid-turn-40-<size>.png`, `before-mid-turn-70-<size>.png`: baseline of the old build at 1280x720 and 390x844.
- `before-summary.json`: audio request statuses, AudioContext probe, warnings, errors.

## Baseline result (old build, 2026-11-29, Edge 158)

- `/audio/page-flip-{1,2,3}.mp3`: HTTP 200, `audio/mpeg`, 6730 / 4013 / 2341 bytes.
- AudioContext was created in the toggle click and reported `running`; two `AudioBufferSourceNode.start()` calls after open plus one turn.
- No `audioStatus()` and no `sb-build` measure exist yet (old build).
- Only console errors: HTTP 500 from `api/credits.php?action=me` and `api/explainers.php` (no database).
