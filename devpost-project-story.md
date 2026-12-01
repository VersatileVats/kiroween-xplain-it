# xplain it! Project Story

> **A note on "we":** I am the only developer on xplain it!, but I use "we" throughout this story on purpose. Kiro planned, wrote, tested and debugged this project alongside me. Without Kiro, this project would not have been possible.

## Inspiration

Short explainer videos are everywhere, but the same questions get explained again and again, and each new AI video costs time and money. We wanted a place where a concept is explained once, and then the community keeps improving it instead of starting over.

That idea shaped the whole product. Search comes first and is free, so a learner can often watch an existing explainer instead of spending credits. When there is a real gap, a learner can generate a new 30-second explainer. Other people can then help upgrade it. We wanted learning to feel like a shared, community-owned library rather than a pile of one-off AI outputs.

## What It Does

xplain it! is a community-owned micro-learning web app.

- **Search and catalog.** Anyone, including guests, can browse a paged card grid, filter by lens (Simple, Analogy, Deep Dive) and watch explainers in a 16:9 video player. Search checks titles, tags and summaries in MySQL first. Only when that finds nothing does it fall back to meaning-based search with Gemini embeddings.
- **Generate a 30-second video explainer.** A member spends 20 credits and picks a lens. Gemini writes the article, the narration script and timed scenes, and draws an illustration for each scene. Gemini text-to-speech adds the voiceover. The browser then plays the scenes with the voiceover and records them into a real video file. The member previews it and publishes it. Unpublished drafts wait in My Space, so paid work is never lost.
- **Collaboration.** A member can request to upgrade someone else's explainer from `v1` to `v2`. The request freezes 10 credits as an anti-spam deposit and gives the creator 24 hours to respond. If the creator accepts, the cost of `v2` is split 50:50. If they decline, or the window passes, the deposit is refunded. `v1` stays viewable after `v2` publishes.
- **Credits and ledger.** New members get 100 credits after confirming their email with a 6-digit code. Every credit movement is written to a ledger inside a database transaction, so balances reconcile and can never go negative or be spent twice.
- **My Space and activity.** Each member has private tabs for Created by Me, Collaborated and Drafts, plus an activity panel.
- **Community.** Viewers can react with a heart or applause. A public leaderboard ranks active contributors by username only. Two mini-games, Ghost Busters and Puzzled Pixels, let members earn small amounts of credit. Puzzled Pixels scores each round on the server and caps rewards at 10 credits per day.
- **Presentation.** The landing page is a scrolling intro with a light and dark theme.

## How We Built It

We built it spec-first with Kiro. The project has 19 specs in `.kiro/specs/`, each with requirements, design and tasks. They cover the catalog, the generator, scene illustration, collaboration, the leaderboard, reactions, Puzzled Pixels, onboarding and the landing page. Bugs got their own small bugfix specs.

Three steering files (`product.md`, `tech.md`, `structure.md`) held the product rules, the stack guardrails and the folder layout, so Kiro stayed consistent from one session to the next. Task sub-agents built the database, server and screen pieces and ran the tests. The design docs define correctness properties, such as ledger reconciliation and frozen-credit handling, and these became property-based tests in PHPUnit.

The stack is deliberately simple, because the target is Hostinger shared hosting:

- **Backend:** PHP 8 with PDO and prepared statements, MySQL, plain PHP sessions, and PHP `mail()` for verification and notification emails.
- **Frontend:** plain HTML, CSS and JavaScript with no build step.
- **AI:** Gemini for text, text-to-speech, embeddings and scene images. The API key stays on the server.
- **Video:** drawn on a canvas and recorded in the browser with `MediaRecorder`, since shared hosting cannot encode video.

We also kept a progress diary, `kiro_ai_logs.md`, written by a manual steering file that we call as a slash command from any chat. We first tried a manual hook. Each run opened a new chat session that could not see earlier work, so we moved the same instructions into steering.

## Challenges We Ran Into

- **Video without a video server.** Shared hosting cannot run an encoder, so the browser has to draw the scenes, play the voiceover and record the result. Getting that to play in every browser, including Safari, needed its own investigation.
- **Money-like credits.** Freezing, refunding and splitting credits across two users had to be exact. We designed it around one ledger and transactions, and let property-based tests try to break it.
- **Real hosting surprises.** The first live deployment hit problems that never showed up locally. The status page stayed hidden until enabled in server settings. The app failed to find its API when it sat in a subfolder. Illustrations went missing because the host blocks one file command. We added a server log, and Kiro used it to trace each problem to its cause. Later, the live site served stale copies of some files, which led to a cache-busting rule in our steering.
- **Paying for AI only once.** Image generation costs money, so each image is requested one at a time, never retried automatically and never deleted after it is paid for.
- **No scheduler.** We did not use a CRON job. Overdue collaboration requests are expired when the relevant endpoints are called, so credits are still refunded without a background task.
- **Design by feedback.** We tried a storybook mode for the landing page, a spiral-bound sketchbook with turning pages. After three rounds of redesign from screenshots and a reference photo, we decided it did not fit the product and removed it. A voiceover click at the end of the audio resisted one fix, so we rolled that change back.

## Accomplishments That We're Proud Of

- A complete loop from search to generation to publishing to collaboration, with a real 30-second video, voiceover and illustrations for every explainer.
- A credit system that stays reconcilable. Balances equal the ledger, frozen credits are held separately, and every change happens in a transaction.
- A search that costs nothing in the common case and only uses embeddings when the free search finds nothing.
- 19 specs and a large automated test suite that includes property-based tests, all produced in one structured workflow with Kiro.
- Polish in the details: a flowing glass loader, dark mode, reactions, a scrolling landing page, reduced-motion support and a clear explanation of pricing.

## What We Learned

- Specs and steering make long projects manageable. Writing the rules down once meant Kiro made consistent choices across dozens of sessions.
- Property-based tests catch the bugs that matter most in money-like logic, such as double spends and unbalanced ledgers.
- Constraints help design. Shared hosting ruled out server-side video and a scheduler, and the browser-side rendering and on-request expiry we built instead turned out simpler.
- Logs beat guessing. A server log solved the missing-image problem faster than any amount of speculation.
- Tooling choices matter. A manual hook that opened a new chat was the wrong fit, and manual steering invoked by a slash command was the right one.

## What's Next

- Add a scheduled daily reward for the top contributor, and a scheduler to expire overdue collaboration requests.
- Define the pricing and credit-purchase model after the hackathon. Credits cannot be bought during the hackathon and are earned through contribution and games.

## Closing Note

xplain it! is not just a quick MVP built for a hackathon. It has real accounts with email verification, a transaction-safe credit ledger, a full collaboration flow, generated video with voiceover and illustrations, community features, a themed and accessible interface, and a deployment guide for shared hosting. It is polished enough to grow into a real-world learning platform.


