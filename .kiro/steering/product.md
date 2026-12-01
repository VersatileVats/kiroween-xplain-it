---
inclusion: always
---

# Product Overview: xplain it!

**xplain it!** is a community-owned micro-learning web application built for **Kiroween 2026**. Learners search existing explainers first to save time and credits, generate new **30-second video explainers** when gaps exist, collaborate on versioned upgrades (`v1` -> `v2`), earn credits through contribution, "Explain It Back", and a side quest mini-game, and compete on a public leaderboard.

## Core User Loops

### 1. Landing & Catalog
- The homepage opens with a clean, scrolling intro that explains what xplain it! is and why it was built, then flows smoothly into the search and catalog section.
- **Search-first, cost-effective:** Direct MySQL search (title, tags, summary) always runs first and is free. Only when it returns zero matches does the app fall back to semantic search with Gemini embeddings. Users can watch relevant existing explainers for free instead of spending credits.
- **Filter by lens:** The catalog can be filtered by the 3 lens labels: *Simple*, *Analogy*, *Deep Dive*. (Stored values stay `eli12`, `visual_analogy`, `technical_deep_dive`.)
- **Card grid, not a list:** The catalog and search results show a clean **3-column card grid with pagination** (fewer columns on small screens). There is no infinite vertical list.
- **Video player modal:** Clicking a card opens a Neo-Brutalist modal with a 16:9 HTML5 video player plus the explainer's written summary and body.
- Guests can browse, search, filter, and watch explainers freely without logging in.

### 2. Credits & Explainer Generation
- New users receive **100 credits** once they confirm their email with the code sent at sign-up.
- If a search has no matching explainer, the user can log in and spend **20 credits** to generate a new explainer (`v1`). The user picks a lens, previews the result, and explicitly approves it before it publishes to the public catalog.
- **Every explainer version contains both:**
  - **Written content:** a meaningful summary and body that can be read without the video.
  - **A 30-second video:** a fresh video script with timed visual scenes, plus a Gemini TTS voiceover.
- **Preview builds the video:** during the preview, the browser plays the timed scenes with the synced voiceover, records them into a real playable video file, and uploads it. The saved file is what every viewer later plays in the 16:9 video player.
- A generated draft is never lost. If the user does not publish it right away, it stays in their **Drafts** tab (see My Space) because the credits were already spent.

### 3. Collaboration & Frozen Credits
- Every existing explainer shows a **Request Collaboration** button (logged-in users, not on their own explainers).
- The button opens a form asking: **why** the requester wants to collaborate, and **what should be expanded** (or corrected).
- Submitting the form **freezes 10 credits** from the requester's wallet. The freeze exists so people cannot spam requests.
- The system sends a **PHP email** (`mail()` or configured SMTP) to the original creator with a link to that explainer's **collab panel**, where the creator can accept or decline.
- **24-hour response window:** If the creator does not respond within 24 hours, the request expires, the requester is notified (in-app and by email), and the frozen credits are handled cleanly: refunded in full to the requester through the ledger, with the expiry recorded in the activity panel. An expiry job (CRON) enforces this.
- **Decline or no response in 24 hours:** the 10 frozen credits are refunded in full to the requester.
- **Accept:** the generation cost of `v2` (the normal 20 credits) is split 50:50. The requester's 10 frozen credits are spent, and the creator pays the other 10 credits. If the creator cannot cover their 10 credits, the acceptance is rejected and the request stays pending until it expires. The collab panel must show the creator a clear message explaining this: they need 10 credits to accept, and they can either earn more credits before the 24 hours are up or decline the request. Once the creator approves the result, `v2` publishes while `v1` stays viewable.
- Frozen credits are held in `xit_wallets.frozen_balance`, outside the spendable `balance`, and `balance` still equals the ledger sum. They are always moved through the credit ledger inside transactions, so they cannot be double-spent or lost.

### 4. My Space
Every logged-in user has a private **My Space** view with three tabs:
- **Created by Me:** published explainers the user created.
- **Collaborated:** explainers the user upgraded through an accepted collab.
- **Drafts:** generated but unpublished explainers, which the user can preview and publish later.

### 5. Activity Panel
Every user has a private activity panel that records:
- Video generations
- Collab requests (sent and received)
- Collab responses (accepted, declined, expired)
- Frozen credits (freeze, release, settlement)
- Completed collabs

### 6. Leaderboard & Daily CRON
- A **public dashboard** shows the most active users, ranked by **video generations** and **approved collabs**. It exposes usernames and counts only, never emails.
- A **daily server CRON job** awards the top contributor of the day **5 credits** through the ledger (once per day, idempotent).
  - **Scoring:** 2 points per video generated, 1 point per approved collab.
  - **Tie-break:** the user who reached the winning score earliest in the day.
  - **No activity:** if nobody has any points that day, no reward is given.

### 7. "Explain It Back" Credit Loop
Viewers explain a concept back in their own words without peeking. An AI clarity grader evaluates accuracy, flags unexplained jargon, and awards credits atomically upon passing. It is optional and is one way to earn credits.

### 8. Side Quest (deferred)
Users can also earn free credits through a side quest mini-game (ghost-themed, powered by catalog concepts). Its design and rules are **not finalized** and will be defined in a later spec. Do not build it until that spec exists.

**Puzzled Pixels** is a credit source in this section. A logged-in, email-verified Member who completes a valid puzzle round earns credits by Score tier:
- Score below 600: 1 credit.
- Score 600 to 849: 2 credits.
- Score 850 or higher: 3 credits.

Puzzled Pixels pays at most **10 credits per Member per calendar day** (the Daily_Cap). Once the cap is reached, further rounds still record the Score and appear on the "Top Puzzlers Today" board but pay 0 credits. Guests can play but earn nothing.

## Identity & Access Model
- **Guests** can browse, search, filter, and watch explainers freely without logging in. Actions that spend or earn credits, create explainers, or collaborate require an account.
- **Every registered user is a normal member.** There are no fixed "creator" or "collaborator" roles. Ownership is based only on who created an explainer. Anyone can create explainers and request collaboration on someone else's.
- **Sign-up** requires an email, a unique username and a password (no OAuth). Email is the basis of account creation and is unique. **Login** accepts either email or username plus password.
- **Email verification:** sign-up emails a 6-digit code. The account cannot sign in or use credits until the code is confirmed.
- **Starter credits:** each new user receives 100 starter credits, written atomically to their wallet and ledger when the email is confirmed.
- **Forgot password:** the user enters their email and receives a 6-digit code, then sets a new password with it. Other sessions are signed out.
- Test multi-user flows (such as collab requests and responses) with separate real accounts, for example in two browser profiles.

## Seed Data
- The seed creates one default member account:
  - Username: `Vats`
  - Email: `vats@xplainit.test`
  - Password: stored only as a `password_hash()` hash, never in plain text in the database or in any tracked file
  - 100 starter credits with a matching `welcome_grant` ledger row, so the wallet reconciles with the ledger.
- All 9 seeded explainers belong to Vats (`creator_user_id` set to Vats's user id, never `NULL`).
- Vats is a demo account. Change its password (or skip this seed user) on any public production deployment.

## MVP Scope Discipline
- Keep the interface clean, fast, and focused on core workflows rather than over-engineering secondary features.
- Never hardcode secrets, API keys, or production credentials in client-side code or tracked Git files.