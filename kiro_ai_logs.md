# Kiro AI Logs
A plain-language diary of how **xplain it!** was built with Kiro.


## 2026-11-26 17:44 — Search catalog and credit wallet built

The first feature of xplain it! is complete. Learners can search a catalog of explainers, and an AI matcher (Gemini) suggests related ones, so they can watch what already exists instead of paying to generate something new. Every user has a credit wallet with a full history, and the balance can never go negative or be spent twice. A one-click persona switcher speeds up testing. A health check and a deployment guide prepare the app for shared hosting.

**How Kiro helped**
- Spec-driven development: requirements → design → 17 task groups, all done.
- Steering rules kept the tech stack, folder layout, and credit-safety rules consistent.
- The agent wrote and ran 160 automated checks, including property-based tests, and fixed the bugs they caught.

**Up next:** Run the database-backed tests against a real MySQL server.


## 2026-11-26 17:47 — Progress log made readable

This diary got a rework. The first logger ran in a separate chat that couldn't see earlier work, so it recorded nothing useful. The next version overcorrected and listed every file. The logger now checks what changed since the last entry and sums it up in a few plain sentences.

**How Kiro helped**
- A manual steering file replaced an agent hook, so logging runs inside the current chat.

**Up next:** Add an entry after each milestone.


## 2026-11-26 19:23 — First test deployment to a live server

The app was uploaded to a real web server for the first time. Two setup problems surfaced and were solved: the status check page stays hidden until it is switched on in the server settings, and the app now finds its data service when it sits inside a subfolder instead of the site's main address. This matters because the demo can now run on shared hosting under any folder name, and the persona switcher can load there.

**How Kiro helped**
- Debugging in chat: Kiro traced each symptom to its cause and made the one-line fix in both the source and the upload folder.

**Up next:** Re-upload the fixed file and confirm the personas appear on the live site.


## 2026-11-26 22:49 — Real accounts replace test personas

Visitors can now browse and search freely, then join with an email, username and password. New members get 100 starting credits, recorded in their wallet history in one all-or-nothing step. The old "Demo Creator / Demo Collaborator" switcher is gone, so every user is an ordinary member. The sign-in window checks passwords for strength without nagging, showing one line of requirements that turns green as they are met. The database setup is now just one schema file and one starter-data file.

**How Kiro helped**
- Spec-driven development: a new spec and its task list ran through to completion, with follow-up tasks added as the plan changed.
- Steering rules were rewritten first so the new sign-in model and a cache-refresh rule guide later work.
- The agent wrote and ran around 175 automated checks, and fixed leftovers they found.

**Up next:** Reset the live database with the new setup files and try sign-up on the server.


## 2026-11-27 17:00 — Video explainers and My Space arrive

Explainers are now 30-second videos. Gemini writes the article, narration script and timed scenes. The browser draws the scenes, records them with the voiceover, and saves the video for everyone to play in a pop-up viewer. Search checks titles and tags first, and only falls back to AI meaning-matching when nothing is found. Members get a My Space page for drafts and published work, and the catalog is now a paged card grid. Sample content belongs to a demo member.

**How Kiro helped**
- Spec-driven development: a new spec ran through all its task groups.
- The agent wrote around 40 new automated checks, including property-based tests, but the database ones have not run yet.

**Up next:** Run the database tests and try the video studio in two browsers.


## 2026-11-28 07:48 — AI illustrations bring videos to life

Each scene in a 30-second video now gets its own AI-drawn picture that slowly zooms and pans, with smooth fades and a caption bar. The pictures also become the catalog thumbnails, and every card now has the same height. Images are saved in a folder per explainer and are never thrown away once paid for. A new server log revealed why they first went missing: the web host blocks one file command, and saving now works without it. An attempt to remove a click at the end of the voiceover did not help and was rolled back. The starter data now holds only the demo account.

**How Kiro helped**
- Spec-driven development: a new spec grew through three rounds of requirements, design and tasks.
- Debugging in chat: Kiro added logging, read the server log and traced the missing images to their cause.
- Steering rules were updated so paid images are never deleted.

**Up next:** Find where the voiceover click comes from, the audio file or the video recording.

## 2026-11-28 15:26 — Flowing glass loader wordmark

The loading screen now shows the "xplain it!" name in glossy cursive letters, with soft pastel colors flowing through them and a light shine sweeping across. It replaces the static logo, so waits for video generation feel more polished. The animation pauses for visitors who prefer reduced motion.

**How Kiro helped**
- Agent turned a reference image into a working animated loader in one chat request.
- Kiro also showed a quick way to preview the loader without starting a real request.

**Up next:** Fine-tune the loader's speed, colors and size if needed.

## 2026-11-28 19:18 — Thumbnail picker and catalog fixes

When a creator accepts a collaboration, the upgraded version now has to rewrite its narration, not just its pictures. Creators can pick which scene becomes their explainer's thumbnail. The catalog reloads when you come back to it, and clearing the search box brings every explainer back without pressing Enter. The loading logo is smoother and half again as large, and the collaboration countdown has more breathing room. The live site kept serving old copies of some files, so those fixes still need confirming there.

**How Kiro helped**
- Bugfix spec: Kiro wrote the requirements, design and tasks, then sub-agents completed all 11 tasks.
- The agent wrote tests that failed before each fix and passed after it.
- Debugging in chat: browser tests showed the code worked and that the live site was showing stale files.

**Up next:** Clear the hosting cache and confirm the fixes on the live site.

## 2026-11-28 23:26 — Love and Applaud reactions arrive

Viewers can now react to any explainer with a heart or a clapping-hands emoji. Counts show on every catalog card and in the pop-up viewer. Guests can see them, and signed-in members can add or remove their own reaction. Reactions stay gray until someone uses them, then turn colorful. They cost no credits. The style tweaks (emoji buttons, the category tag moved inside the card's top-left corner) came from the author's screenshots and chat feedback.

**How Kiro helped**
- Spec-driven development: requirements, design and tasks, with all 14 required tasks done (the optional test tasks were skipped)
- Task sub-agents built the database, server and screen pieces, and ran the automated checks
- Chat feedback became new spec tasks, which the agent then carried out

**Up next:** Try reactions with two real accounts and run the database-backed tests.

## 2026-11-29 18:37 — Ghost Busters, leaderboard and Puzzled Pixels

Members can now play Ghost Busters, a ghost-catching mini-game, and a public leaderboard ranks contributors. The home page was redesigned as a scrolling intro. Today's fixes covered a double scrollbar in the credits drawer, images that could be dragged during games, and Ghost Busters failing to launch with an empty catalog. A second game, Puzzled Pixels, is built: a catalog picture is torn into 12 pieces that players turn and drag into place. It costs nothing and awards no credits. It has not been tried in a browser yet.

**How Kiro helped**
- Spec-driven development: new specs for the games, the landing page and three bug fixes. All 15 required Puzzled Pixels tasks are done, and its optional test tasks were skipped.
- Sub-agents built the server, game screen and page wiring, and the agent ran the automated checks.
- Two older video-playback tests still fail, because that earlier fix appears to have been rolled back.

**Up next:** Play Puzzled Pixels in a browser and decide on the video-playback fix.

## 2026-11-30 00:03 — Puzzle rewards and storybook tour

Puzzled Pixels now pays signed-in members 1 to 3 credits per finished puzzle, based on a score the server works out itself, with at most 10 credits a day. A new "Top Puzzlers Today" board ranks the best scores. The home page also gained a storybook mode: one button turns it into a landscape spiral-bound sketchbook whose pages bend as they turn, with page-flip sounds. It took three design rounds after the author's screenshot feedback, and the latest version is still waiting for the author's own browser check.

**How Kiro helped**
- Spec-driven development: sub-agents finished every required rewards task, and the optional test tasks were skipped.
- The storybook spec was rewritten twice from the author's screenshots and a reference photo.
- The agent drove a hidden browser to screenshot the page turn, until the author chose to test it personally.

**Up next:** Try storybook mode on the live site and send feedback.

## 2026-11-30 13:46 — Readable paragraphs and clearer rendering

Explainer text now comes out as short, readable paragraphs, and summaries are kept to two sentences, for both new explainers and upgraded collaboration versions. If the tidying ever fails, the original text is saved and no credits change. Clicking "Render video" now scrolls up to the video, so the sound no longer seems to come from nowhere. Around 15 new automated checks guard the paragraph rules, and the live-site upload bundle was rebuilt. A second spec, to stop collaboration versions from copying the original, is planned but not built.

**How Kiro helped**
- Spec-driven development: all paragraph tasks done, with the optional test tasks included this time.
- The agent fixed the render scroll from one line of feedback in chat.

**Up next:** Try the paragraph layout and render scroll on the live site.

## 2026-11-30 22:58 — Dark mode and landing page finishing touches

The home page now has a light and dark theme with a toggle in the bottom-left corner. The ghost on the landing page is a single three-colored ghost, with a matching test. The bottom of the page gained a "Planned for the future" box that explains the pricing: new users get welcome credits, credits cannot be bought during the hackathon, and more can be earned through the games. The "Made with Kiro" box now shows the Frankenstein theme, an AI credits counter (2600 of 4000), and the closing call-to-action became a slim strip.

**How Kiro helped**
- Spec-driven development: a small spec finished all 6 of its tasks.
- Chat feedback became quick layout edits, such as reordering sections and matching box styles.

**Up next:** Check dark mode and the new sections in a browser, then upload the rebuilt bundle.


## 2026-12-02 20:50 — Showcase images for the judges

Two presentation images are ready for the documentation carousel. One shows how xplain it! works, from search to video to collaboration to earning credits, and why it is different. The other shows how Kiro was used to build it, with "Approve for me" highlighted as the biggest time saver. The second image states that it was itself made with Kiro. The live-site upload bundle was also rebuilt, and a Devpost project story draft was added.

**How Kiro helped**
- Steering rules and the 19 specs supplied the facts for both images, so the claims match the project.
- The agent drew each image, looked at its own render, and fixed text that overflowed its boxes.

**Up next:** Drop both images into the carousel and review the Devpost story.