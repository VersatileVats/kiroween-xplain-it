# macos-video-playback-fix: Task 1 exploration results (UNFIXED code)

All automated exploration tests were run on unfixed code and fail as expected. No code was fixed.

Run:
- PHP: `php vendor/bin/phpunit --exclude-group db,live --filter ExplorationTest`
- JS: `node --test tests/js/studio-exploration.test.js`

## Automated counterexamples

| Test file | Counterexample on unfixed code | Root cause |
|---|---|---|
| `tests/MediaVideoExtensionExplorationTest.php` | `media_validate_video_head('video/webm', <MP4 head>, ...)` throws `ApiError 400` "not a valid video of the declared type" | Extension comes from the declared MIME; sniff is only a check (`media.php:427`) |
| same | `media_validate_video_head('', <MP4 head>, ...)` throws `ApiError 415` | Empty declared type is unsupported (`media.php:421`) |
| same | `media_validate_video_head('video/mp4', <WebM head>, ...)` throws `400` | Same as above |
| same | `media_sniff_video` returns `mp4` for `ftypqt  `, `ftypheic`, `ftyp3gp4` | Any `ftyp` at offset 4 counts as MP4 |
| `tests/RouterRangeExplorationTest.php` | `GET /uploads/video/<hex>.mp4` with `Range: bytes=0-99` returns `HTTP/1.1 200 OK`, `Content-Length: 2016`, no `Accept-Ranges`, no `Content-Range` | `router.php` returns `false`, so the PHP built-in server ignores `Range` |
| `tests/UploadsHtaccessExplorationTest.php` | No `RewriteRule` scoped to `mp4\|webm`; no `Sec-Fetch-Dest: video` or `bytes=` Range exemption | One guard covers `mp4\|webm\|wav\|png\|jpe?g\|webp`; a Referer-less media request gets 403 |
| `tests/MediaProbeExplorationTest.php` | A WebM with only an `A_OPUS` track is stored by `media_store_video_stream` with no error (expected 400) | No codec probe exists |
| `tests/js/studio-exploration.test.js` | `pickMimeType` candidates include bare `video/mp4` (list: avc1.42E01E, avc1, **video/mp4**, webm vp9, webm vp8, webm) | `MIME_CANDIDATES` has a bare MP4 entry |
| same | `Studio.isSafariPlayable` is not a function | Helper does not exist |

PHPUnit summary: 10 tests, 3 errors (ApiError thrown) and 7 failures. JS: 2 tests, 2 failures.

The root cause hypotheses for causes 2 (Referer guard text), 3 (dev router Range), 4 (extension from declared MIME, loose sniff), 1 (bare `video/mp4`, no video-track check) are confirmed at the code level. Cause 5 (player has no failure message) has no automated exploration test in this task.

## Pending manual exploration (cannot run here; for the user)

1. **Live Referer-less request:** `curl -I -H "Range: bytes=0-1" https://<host>/uploads/video/<hex>.mp4` with no `Referer`. Expected on unfixed code: `403`. Also record whether the live host returns `Accept-Ranges: bytes` and `206` for the same request with a same-host `Referer` (decides whether `Header set Accept-Ranges bytes` is needed in task 3.1).
2. **WebM in Safari (macOS):** open an explainer whose file is `.webm`. Expected: no picture or audio only.
3. **Fragmented MP4 in Safari (macOS and iOS):** open an `.mp4` recorded by Chrome on Windows. Check the picture, the shown duration and seeking. If Safari shows no duration or cannot seek, task 3.9 (browser-side `mvhd` duration remux) is needed; otherwise mark 3.9 skipped.

Results of these three checks should be added here before task 3.9 is decided.
