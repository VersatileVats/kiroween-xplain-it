# xplain it! Project Story

> **A note on "we":** I am the only developer on xplain it!, but I use "we" throughout this story on purpose. Kiro planned, wrote, tested and debugged this project alongside me. Without Kiro, this project would not have been possible.

<hr>
<br>
## Inspiration

Short explainer videos are everywhere, but the same questions get explained again and again, and each new AI video costs time and money. We wanted a place where a concept is explained once, and then the community keeps improving it instead of starting over.

That idea shaped the whole product. Search comes first and is free, so a learner can often watch an existing explainer instead of spending credits. When there is a real gap, a learner can generate a new 30-second explainer. Other people can then help upgrade it. We wanted learning to feel like a shared, community-owned library rather than a pile of one-off AI outputs.

<hr>
<br>
## What It Does

xplain it! is a community-owned micro-learning web app.

- **Search and catalog.** Anyone, including guests, can browse a paged card grid, filter by lens (Simple, Analogy, Deep Dive) and watch explainers in a 16:9 video player. Search checks titles, tags and summaries in MySQL first. Only when that finds nothing does it fall back to meaning-based search with Gemini embeddings.
- **Generate a 30-second video explainer.** A member spends 20 credits and picks a lens. Gemini writes the article, the narration script and timed scenes, and draws an illustration for each scene. Gemini text-to-speech adds the voiceover. The browser then plays the scenes with the voiceover and records them into a real video file. The member previews it and publishes it. Unpublished drafts wait in My Space, so paid work is never lost.
- **Collaboration.** A member can request to upgrade someone else's explainer from `v1` to `v2`. The request freezes 10 credits as an anti-spam deposit and gives the creator 24 hours to respond. If the creator accepts, the cost of `v2` is split 50:50. If they decline, or the window passes, the deposit is refunded. `v1` stays viewable after `v2` publishes.
- **Credits and ledger.** New members get 100 credits after confirming their email with a 6-digit code. Every credit movement is written to a ledger inside a database transaction, so balances reconcile and can never go negative or be spent twice.
- **My Space and activity.** Each member has private tabs for Created by Me, Collaborated and Drafts, plus an activity panel.
- **Community.** Viewers can react with a heart or applause. A public leaderboard ranks active contributors by username only. Two mini-games, Ghost Busters and Puzzled Pixels, let members earn small amounts of credit. Puzzled Pixels scores each round on the server and caps rewards at 10 credits per day.
- **Presentation.** The landing page is a scrolling intro with a light and dark theme.

<hr>
<br>
## Why Only 30-Second Explainers?

It was a decision shaped by our limits, and it turned out to be the right one.

- **Cost.** Every explainer calls Gemini for the text, the voiceover and one illustration per scene. A longer video means more scenes, more images and more narration, so the cost per explainer grows quickly. At 30 seconds, one explainer costs a fixed 20 credits.
- **Hosting.** We deploy on shared hosting, which cannot encode video. The browser records the video itself, so a shorter video means a smaller file and a faster upload.
- **Learning.** A 30-second explainer covers one idea, so a learner can watch it, understand it and move on.

**What we tried first.** We first planned for a collaboration to grow the original explainer into a longer version. Each accepted request would add to `v1`, and `v2` would be longer and more detailed. That meant sending the whole original, plus everything already added, to the AI server with each new request. The input kept growing with every version, and so did the cost. It was too expensive to run, so we dropped the idea.

**What we do now.** `v2` stays at 30 seconds. When a creator accepts, Gemini receives the title and lens, which stay fixed, the current explainer's summary, body and script, and the requester's proposal. It rewrites the explainer so that it reflects what the requester asked to expand or correct. The result is a fresh 30-second explainer with its own written content, voiceover and illustrations. The input size stays about the same however many versions exist, the credit cost is the same 20 credits split 50:50, and `v1` stays viewable next to `v2`.

<hr>
<br>
## How We Built It

We built it spec-first with Kiro. The project has 19 specs in `.kiro/specs/`, each with requirements, design and tasks. They cover the catalog, the generator, scene illustration, collaboration, the leaderboard, reactions, Puzzled Pixels, onboarding and the landing page. Bugs got their own small bugfix specs.

Three steering files (`product.md`, `tech.md`, `structure.md`) held the product rules, the stack guardrails and the folder layout, so Kiro stayed consistent from one session to the next. Task sub-agents built the database, server and screen pieces and ran the tests. The design docs define correctness properties, such as ledger reconciliation and frozen-credit handling, and these became property-based tests in PHPUnit.

The stack is deliberately simple, because the target is Hostinger shared hosting:

- **Backend:** PHP 8 with PDO and prepared statements, MySQL, plain PHP sessions, and PHP `mail()` for verification and notification emails.
- **Frontend:** plain HTML, CSS and JavaScript with no build step.
- **AI:** Gemini for text, text-to-speech, embeddings and scene images. The API key stays on the server.
- **Video:** drawn on a canvas and recorded in the browser with `MediaRecorder`, since shared hosting cannot encode video.

We also kept a progress diary, `kiro_ai_logs.md`, written by a manual steering file that we call as a slash command from any chat. We first tried a manual hook. Each run opened a new chat session that could not see earlier work, so we moved the same instructions into steering.

<hr>
<br>
## Challenges We Ran Into

- **Video without a video server.** Shared hosting cannot run an encoder, so the browser has to draw the scenes, play the voiceover and record the result. Getting that to play in every browser, including Safari, needed its own investigation.
- **Money-like credits.** Freezing, refunding and splitting credits across two users had to be exact. We designed it around one ledger and transactions, and let property-based tests try to break it.
- **Real hosting surprises.** The first live deployment hit problems that never showed up locally. The status page stayed hidden until enabled in server settings. The app failed to find its API when it sat in a subfolder. Illustrations went missing because the host blocks one file command. We added a server log, and Kiro used it to trace each problem to its cause. Later, the live site served stale copies of some files, which led to a cache-busting rule in our steering.
- **Paying for AI only once.** Image generation costs money, so each image is requested one at a time, never retried automatically and never deleted after it is paid for.
- **No scheduler.** We did not use a CRON job. Overdue collaboration requests are expired when the relevant endpoints are called, so credits are still refunded without a background task.
- **Design by feedback.** We tried a storybook mode for the landing page, a spiral-bound sketchbook with turning pages. After three rounds of redesign from screenshots and a reference photo, we decided it did not fit the product and removed it. A voiceover click at the end of the audio resisted one fix, so we rolled that change back.

<hr>
<br>
## Accomplishments That We're Proud Of

- A complete loop from search to generation to publishing to collaboration, with a real 30-second video, voiceover and illustrations for every explainer.
- A credit system that stays reconcilable. Balances equal the ledger, frozen credits are held separately, and every change happens in a transaction.
- A search that costs nothing in the common case and only uses embeddings when the free search finds nothing.
- 19 specs and a large automated test suite that includes property-based tests, all produced in one structured workflow with Kiro.
- Polish in the details: a flowing glass loader, dark mode, reactions, a scrolling landing page, reduced-motion support and a clear explanation of pricing.

<hr>
<br>
## What We Learned

- Specs and steering make long projects manageable. Writing the rules down once meant Kiro made consistent choices across dozens of sessions.
- Property-based tests catch the bugs that matter most in money-like logic, such as double spends and unbalanced ledgers.
- Constraints help design. Shared hosting ruled out server-side video and a scheduler, and the browser-side rendering and on-request expiry we built instead turned out simpler.
- Logs beat guessing. A server log solved the missing-image problem faster than any amount of speculation.
- Tooling choices matter. A manual hook that opened a new chat was the wrong fit, and manual steering invoked by a slash command was the right one.

<hr>
<br>
## Meet the Ghost, the Palette and Two Little Games

Two small icons float in the bottom-right corner of every page. The palette drips four drops of paint onto the little ghost, which turns from white to fully painted and gets sadder with each coat. Then it shakes, fades back to white and starts again with a new color. Now and then it blocks a drop with a striped umbrella and laughs. It talks too, with lines like "Stop gazing, go read the explainers!" when it is happy and "I hate colors!" when it is covered in paint. Read them.

These two icons are also buttons. The **ghost** opens **Ghost Busters** and the **palette** opens **Puzzled Pixels**. Both are optional side quests that let members earn a few extra credits. Guests can play both, but only logged-in members earn credits.

### Ghost Busters (click the ghost)

- **How to play.** Ghosts come in waves, fly to the explainer cards in the catalog and eat them bite by bite. Four bites and a card is gone. Click a ghost to bust it for +10 points and restore a bite. Click anything else and it counts as a miss for -5 points. Stop & Save ends the run.
- **Credits.** Reach 100 points to earn 10 credits, once every 24 hours.
- **Leaderboard.** The Top Ghost Busters board shows the best scores, with usernames only.

### Puzzled Pixels (click the palette)

- **How to play.** The game takes one of the illustrations from our explainer scenes, tears it into 12 jigsaw pieces and shuffles and turns them. Drag each piece onto the board and turn it in quarter turns (the Turn buttons in UI, or R on a keyboard) until it snaps into place. A small preview shows the finished picture.
- **Score.** A round starts at 1000 points. Time, extra turns and wrong drops each cost points, down to a floor of 100. The server works out the score, never the browser.
- **Credits.** A score below 600 earns 1 credit, 600 to 849 earns 2 and 850 or more earns 3. A member can earn at most 10 credits a day from this game. After that, rounds still count on the board but pay nothing.
- **Leaderboard.** Top Puzzlers Today ranks the best scores of the day, with usernames only.

Neither game calls Gemini, so they cost nothing to run. They also give a reason to come back, since credits earned there can pay for the next explainer.

<hr>
<br>
## What's Next

- Add a scheduled daily reward for the top contributor, and a scheduler to expire overdue collaboration requests.
- Define the pricing and credit-purchase model after the hackathon. Credits cannot be bought during the hackathon; they're earned through contributions and games.

<hr>
<br>
## Why Gemini APIs and Not AWS?

Late in the project we asked whether AWS AI services would have been a better choice. We compared the two honestly and kept Gemini. These are the reasons.

- **One service covers every AI feature.** xplain it! needs structured JSON for the article, script and scenes, text-to-speech narration, scene illustrations, search embeddings and the Explain It Back grader. Gemini provides all of them through one API with one server-side key. On AWS the same features would be split across several services, such as Bedrock for text, images and embeddings and Polly for voice. That would mean more setup, more permissions and more places to fail.
- **It suits shared hosting.** Our target is Hostinger shared PHP. A Gemini call is a plain HTTPS request from PHP, so there is nothing heavy to install. AWS requests normally need signed requests or the AWS SDK, which adds weight and configuration that shared hosting handles poorly.
- **Structured output fits our rules.** Every explainer must return a validated JSON structure, with a set number of scenes whose timings add up to about 30 seconds. Gemini's schema-based JSON output lets the server enforce this directly.
- **Cost control stayed simple.** Our credit system depends on knowing what each explainer costs. With one provider and a small set of model settings, we could cap image calls, rate-limit embeddings and keep the 20-credit price predictable.
- **Familiarity and available credits.** We already knew the Gemini API well, and we had Gemini credits to build and test the whole project. That let us test the full loop of generation, voiceover, illustration and search repeatedly without worrying about the bill.
- **Switching had no benefit for users.** The project was finished and working. Moving to AWS would have meant rewriting the AI client and prompts, re-testing the voiceover and video recording, and risking new bugs, with no visible gain for learners.

AWS is a strong platform, and it offers advantages such as fine-grained access control and enterprise features that this project does not need. Because all Gemini code lives in one place on the server (`api/lib/`), the app could move to another provider later if it ever needs to. For xplain it! today, Gemini was the simplest, most complete and most affordable fit.

<hr>
<br>
## Closing Note

The interface is clean and consistent, with a Neo-Brutalist look, light and dark themes, a playful ghost and smooth loading and video playback, so it feels easy to use from the first visit. The idea is fresh and practical: explain a concept once, search for it for free, and let the community improve it together, which keeps AI video learning affordable to run.

xplain it! is not just a quick MVP built for a hackathon. It has real accounts with email verification, a transaction-safe credit ledger, a full collaboration flow, generated video with voiceover and illustrations, community features, a themed and accessible interface, and a deployment guide for shared hosting. It is polished enough to grow into a real-world learning platform.

![](https://hackathonmaverick.in/images/xit-built-with-kiro.png)