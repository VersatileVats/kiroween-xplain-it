# Requirements Document

## Introduction

The landing page of xplain it! (`#landing` in `public/index.html`) still describes an early version of the product. It has a hero, a "Why I built it" box, a "Made with Kiro" box and four short step cards, and it calls nothing else out. Since then the project has gained illustrated 30-second video explainers, collaboration with frozen credits, reactions, My Space, the activity panel, the Ghost Busters game and the leaderboard. This spec redesigns the landing page so that a first-time visitor sees what the product does today, with more sections and more detail, and so that every statement on the page matches what is built.

The redesign is a front-end content and layout change. It adds no endpoint, no database change and no new feature. The landing stays static HTML, as spec `02-landing-and-generator` required, so it renders for Guests and when the API is down.

### What is built today (the facts the page may state)

| Topic | Fact the landing may state | Source |
| --- | --- | --- |
| Catalog and search | Guests browse, search, filter and watch for free. SQL search runs first. Meaning-based search runs only when SQL finds nothing. Cards sit in a 3-column grid with pagination. Lens filters are Simple, Analogy and Deep Dive. | specs 01, 02 |
| Starter credits | 100 credits, granted once the email is confirmed with a 6-digit code. | `user-onboarding-and-login` |
| Generation | 20 credits. The Member picks a lens, previews the draft and publishes it. An unpublished draft stays in Drafts. | spec 02 |
| Explainer content | Written summary and body, plus a 30-second video with timed illustrated scenes and a voiceover. The browser records the video during preview. | specs 02b, 02c |
| Collaboration | Request Collab freezes 10 credits. The creator has 24 hours to accept or decline. Decline or expiry refunds the 10 credits in full. Accept splits the 20-credit cost 50:50 (requester's 10 frozen credits, creator's 10). The creator needs 10 credits to accept. `v2` publishes after the creator approves, and `v1` stays viewable. | spec 03 |
| Reactions | Love and Applaud, free, one of each per Member per explainer. Counts are public. | spec 05 |
| My Space | Tabs: Created by Me, Collaborated, Drafts, Collab Requests. | `public/js/myspace.js` |
| Activity panel | A private history of generations, collab requests and responses, and credit freezes, refunds and settlements, shown in the credits and activity drawer. | spec 03 |
| Ghost Busters | Launched from the floating Ghost Sign. Ghosts eat the catalog cards bite by bite and the player clicks them. A Member who reaches 100 points earns 10 credits, at most once every 24 hours. Replays are free. Guests can play and earn nothing. | spec 04 |
| Leaderboard | Two tabs: Top Contributors (2 points per published explainer, 1 per approved collab) and Top Ghost Busters (best single run). It shows usernames and counts and pays nothing. | spec 04 |

### Items that are not built and must not appear

| Item | Status | Evidence |
| --- | --- | --- |
| "Explain It Back" credit loop | No endpoint (`api/explain-back.php` does not exist), no frontend. | `api/` listing |
| Daily 5-credit top-contributor reward and CRON | Removed by spec 04. The leaderboard pays nothing. | spec 04 introduction |

`product.md` still lists both items, and the request that started this spec mentions the 5-credit reward. Because the landing may state only built behavior, this spec leaves both out. The Ghost Busters reward (10 credits, once per 24 hours) is the credit-earning mechanism that exists today.

Out of scope: any API call from the landing, live statistics, new images that require the Gemini API, changes to the catalog, generator, player, My Space, drawer or game behavior, and backend changes.

## Glossary

- **Landing_Page**: The `#landing` section of `public/index.html`, shown by default and at `#` with no hash, as managed by `public/js/views.js`.
- **Landing_Section**: One titled block inside the Landing_Page, with its own heading.
- **Hero**: The first Landing_Section, with the eyebrow, the H1, the lead text and the primary call to action.
- **Catalog_View**: The `#catalog-view` section and the workspace shown at `#catalog` or for a `?q=` search.
- **Views_Script**: `public/js/views.js`, which switches between the Landing_Page and the Catalog_View.
- **Stylesheet**: `public/css/styles.css`.
- **Index_Page**: `public/index.html`.
- **Guest**: A visitor without a session user. **Member**: A logged-in user with a confirmed email.
- **Lens**: One of Simple (`eli12`), Analogy (`visual_analogy`) or Deep Dive (`technical_deep_dive`).
- **Credit_Fact**: Any number of credits stated on the Landing_Page, for example 100, 20, 10 or 24 hours.
- **Built_Feature**: A feature that exists in the code and is described by a completed spec, as listed in the facts table above.
- **Unbuilt_Feature**: A feature in the "not built" table above, or any other feature without a completed spec and working code.
- **Ghost_Sign**: The floating button `#ghost-sign` that launches Ghost Busters.
- **Leaderboard_Trigger**: An element with the `data-leaderboard-open` attribute, which opens the Leaderboard modal through the Views_Script.
- **Neo_Brutalist_Style**: The existing look defined by the CSS variables `--paper`, `--ink`, `--amber`, `--lime`, `--coral`, `--cyan`, `--shadow` and `--shadow-sm`, ink borders, hard shadows and the Bricolage Grotesque and JetBrains Mono fonts.
- **Asset_Version**: The `?v=` query string on a stylesheet or script link in the Index_Page.
- **Step_Card**: One `.step-card` list item in a Landing_Section.
- **Feature_Card**: A card in a Landing_Section that names one Built_Feature, with a short title and a description.

## Requirements

### Requirement 1: Hero

**User Story:** As a first-time visitor, I want the top of the page to say what xplain it! is and let me start at once, so that I know whether it is for me.

#### Acceptance Criteria

1. THE Landing_Page SHALL open with a Hero that contains an eyebrow, an H1, a lead paragraph and a primary call to action.
2. THE Hero lead paragraph SHALL state that xplain it! is a community library of 30-second illustrated video explainers, each with a written summary and body.
3. THE Hero SHALL state that watching, browsing and searching are free without an account.
4. THE Hero primary call to action SHALL link to `#catalog`.
5. THE Hero SHALL include a secondary call to action that scrolls to the "How it works" Landing_Section of the Landing_Page.
6. THE Hero SHALL state that new accounts start with 100 credits after the email is confirmed.
7. THE Landing_Page SHALL contain exactly one H1 element.

### Requirement 2: How It Works

**User Story:** As a visitor, I want a clear step-by-step of the whole loop, so that I understand how credits and collaboration work before I sign up.

#### Acceptance Criteria

1. THE Landing_Page SHALL contain a "How it works" Landing_Section made of Step_Cards in this order: Search, Generate, Collaborate, Earn.
2. THE Search Step_Card SHALL state that watching is free and that the catalog is searched before anything is generated.
3. THE Generate Step_Card SHALL state that a Member spends 20 credits, picks a Lens, previews the result and publishes it.
4. THE Collaborate Step_Card SHALL state that requesting a collab freezes 10 credits and that the creator has 24 hours to answer.
5. THE Earn Step_Card SHALL state that a Member earns 10 credits by reaching 100 points in Ghost Busters, at most once every 24 hours.
6. THE "How it works" Landing_Section SHALL show the four Step_Cards in four columns on viewports of 880 pixels or wider, two columns from 560 pixels, and one column below 560 pixels.

### Requirement 3: Explainer Format

**User Story:** As a visitor, I want to see what one explainer actually contains, so that I know what I get when I press play.

#### Acceptance Criteria

1. THE Landing_Page SHALL contain an "Inside an explainer" Landing_Section that names the parts of one explainer.
2. THE "Inside an explainer" Landing_Section SHALL describe a 30-second video made of timed illustrated scenes with a voiceover.
3. THE "Inside an explainer" Landing_Section SHALL describe the written summary and body that can be read without the video.
4. THE "Inside an explainer" Landing_Section SHALL describe the three Lenses as Simple, Analogy and Deep Dive, each with a one-sentence meaning.
5. THE "Inside an explainer" Landing_Section SHALL state that Members can react with Love and Applaud, and that reactions cost nothing.
6. THE "Inside an explainer" Landing_Section SHALL use the Lens display labels only, and SHALL show no stored value such as `eli12`.

### Requirement 4: Search First

**User Story:** As a learner, I want to know that I will not pay for something that already exists, so that I trust the credit system.

#### Acceptance Criteria

1. THE Landing_Page SHALL contain a "Search first, pay only for gaps" Landing_Section.
2. THE Landing_Section SHALL state that a search checks title, tags and summary first and costs nothing.
3. THE Landing_Section SHALL state that meaning-based search runs only when the first search finds no match.
4. THE Landing_Section SHALL state that generation is offered only when no explainer matches.
5. THE Landing_Section SHALL include a link to `#catalog`.

### Requirement 5: Collaboration Explained

**User Story:** As a visitor, I want the collab rules laid out in order, so that I know what a request costs and what happens to my credits.

#### Acceptance Criteria

1. THE Landing_Page SHALL contain a "Collaborate on a better version" Landing_Section that presents the collab flow as an ordered sequence of Step_Cards or list items.
2. THE sequence SHALL state, in this order: a Member sends Request Collab with a reason and what to expand; 10 credits are frozen; the creator is emailed and has 24 hours to accept or decline.
3. THE sequence SHALL state that a decline, or no answer within 24 hours, refunds the 10 frozen credits in full.
4. THE sequence SHALL state that an accept splits the 20-credit cost of `v2` 50:50, with the requester's 10 frozen credits and 10 credits from the creator.
5. THE sequence SHALL state that the creator needs 10 credits to accept and can decline instead.
6. THE sequence SHALL state that `v2` publishes after the creator approves it and that `v1` stays viewable.
7. THE Landing_Section SHALL state that the creator and the requester appear as co-authors of the published `v2`.
8. THE Landing_Section SHALL state that frozen credits are held apart from the spendable balance.
9. IF a collab statement on the Landing_Page names a number of credits or hours, THEN THE statement SHALL equal the value in the facts table of this document.

### Requirement 6: Ghost Busters

**User Story:** As a visitor, I want to see what the game is and how it pays, so that I want to try it.

#### Acceptance Criteria

1. THE Landing_Page SHALL contain a "Ghost Busters" Landing_Section that explains the game in plain words.
2. THE Landing_Section SHALL state that ghosts glide over the catalog cards and eat them bite by bite, and that the player clicks ghosts to bust them.
3. THE Landing_Section SHALL state that a Member who reaches 100 points earns 10 credits, at most once every 24 hours.
4. THE Landing_Section SHALL state that replays are free and that Guests can play but earn no credits.
5. THE Landing_Section SHALL include a "Play Ghost Busters" button that carries the `data-gb-launch` attribute, so that the existing Views_Script click handler launches the game.
6. THE Landing_Section SHALL reference the Ghost_Sign and SHALL state that the sign is on every page.
7. THE Landing_Section SHALL include a Neo_Brutalist_Style ghost illustration made with inline SVG or CSS, with `aria-hidden="true"` WHEN the illustration is decorative.

### Requirement 7: My Space, Activity and Credits

**User Story:** As a returning Member, I want to know where my work and my credit history live, so that I can find them quickly.

#### Acceptance Criteria

1. THE Landing_Page SHALL contain a "Your space" Landing_Section that names the four My Space tabs: Created by Me, Collaborated, Drafts and Collab Requests.
2. THE Landing_Section SHALL state that a generated draft is never lost and stays in Drafts until the Member publishes it.
3. THE Landing_Section SHALL describe the activity panel as a private history of generations, collab requests and responses, and credit freezes, refunds and settlements.
4. THE Landing_Section SHALL state that the credits balance equals the credit ledger and that frozen credits are shown separately.
5. THE Landing_Section SHALL state that the activity panel is visible only to the Member who owns it.

### Requirement 8: Leaderboard

**User Story:** As a visitor, I want to see that contributors get recognition, so that I know the community rewards effort.

#### Acceptance Criteria

1. THE Landing_Page SHALL contain a "Leaderboard" Landing_Section that names the two boards, Top Contributors and Top Ghost Busters.
2. THE Landing_Section SHALL state that Top Contributors scores 2 points per published explainer and 1 point per approved collab.
3. THE Landing_Section SHALL state that Top Ghost Busters ranks each Member's best single run.
4. THE Landing_Section SHALL state that the boards show usernames and counts only.
5. THE Landing_Section SHALL state that the boards are recognition and pay no credits.
6. THE Landing_Section SHALL include a Leaderboard_Trigger button that opens the Leaderboard modal.
7. THE Landing_Page SHALL show no email address and no user id of any user.

### Requirement 9: Credits Overview

**User Story:** As a visitor, I want one place that lists every credit amount, so that I can see the economy at a glance.

#### Acceptance Criteria

1. THE Landing_Page SHALL contain a "Credits at a glance" Landing_Section with a table or Feature_Card list of credit amounts.
2. THE Landing_Section SHALL list these entries and no others: 100 credits starter grant after email confirmation; 20 credits to generate an explainer; 10 credits frozen to request a collab; 10 credits from each side to accept and settle a collab; 10 credits for reaching 100 points in Ghost Busters, once per 24 hours; free browsing, search, watching and reactions.
3. THE Landing_Section SHALL state that the 100-credit starter grant is given once.
4. THE Landing_Section SHALL state the 24-hour collab response window next to the collab entries.
5. FOR ALL Credit_Facts on the Landing_Page, THE value SHALL equal the corresponding value in the facts table of this document.

### Requirement 10: Accuracy and Content Rules

**User Story:** As the project owner, I want the landing page to promise only what exists, so that visitors are not misled.

#### Acceptance Criteria

1. THE Landing_Page SHALL describe only Built_Features.
2. THE Landing_Page SHALL contain no mention of "Explain It Back", of a daily top-contributor reward, of a CRON job, or of any other Unbuilt_Feature.
3. THE Landing_Page SHALL contain no "coming soon" label for any feature.
4. THE Landing_Page SHALL contain no email address, password, API key or secret.
5. THE Landing_Page SHALL contain no statement about the Gemini model names, API keys or server configuration.
6. THE Landing_Page SHALL keep the existing "Why I built it" and "Made with Kiro for Kiroween 2026" Landing_Sections, with their facts unchanged.
7. WHEN a claim on the Landing_Page cites a credit amount, a time window or a point value, THE claim SHALL match the facts table of this document.

### Requirement 11: Calls to Action and Navigation

**User Story:** As a visitor, I want clear next steps throughout the page, so that I can start without hunting for a button.

#### Acceptance Criteria

1. THE Landing_Page SHALL contain a closing call-to-action Landing_Section after the last content section, with a link to `#catalog`.
2. THE closing Landing_Section SHALL state that browsing needs no account and that new accounts start with 100 credits.
3. WHEN a Guest selects a link to `#catalog` on the Landing_Page, THE Views_Script SHALL show the Catalog_View, as it does today.
4. THE Landing_Page SHALL keep the existing header navigation (Catalog, Leaderboard, auth bar) and the Ghost_Sign unchanged.
5. THE Landing_Page SHALL give each Landing_Section an `id` and a heading linked to it through `aria-labelledby`.
6. WHEN a link on the Landing_Page points to a Landing_Section in the same page, THE link SHALL scroll to that Landing_Section without animation WHILE the browser reports `prefers-reduced-motion: reduce`.

### Requirement 12: Visual Design

**User Story:** As a visitor, I want the redesigned page to look like the rest of the app, so that the product feels consistent.

#### Acceptance Criteria

1. THE Landing_Page SHALL use the Neo_Brutalist_Style, with the existing CSS variables, 2-pixel ink borders and hard shadows.
2. THE Landing_Page SHALL render Feature_Cards in a grid of three columns at 880 pixels or wider, two columns from 560 pixels and one column below 560 pixels.
3. THE Landing_Page SHALL stay readable and free of horizontal scrolling at a viewport width of 360 pixels.
4. THE Landing_Page SHALL give body text a contrast ratio of at least 4.5:1 against its background.
5. THE Landing_Page SHALL give each interactive element a visible focus ring.
6. WHILE the browser reports `prefers-reduced-motion: reduce`, THE Landing_Page SHALL show no animated transitions or transforms.
7. THE Landing_Page SHALL use decorative inline SVG or CSS illustrations only, and SHALL load no new image file and no new font.
8. THE Landing_Page SHALL mark each decorative illustration `aria-hidden="true"` and SHALL give each meaningful image a text alternative.
9. THE Landing_Page SHALL use a heading order of one H1, H2 per Landing_Section and H3 per Feature_Card or Step_Card, with no skipped level.
10. THE Landing_Page SHALL keep the Ghost_Sign usable and uncovered on every viewport width.

### Requirement 13: Static Rendering and Compatibility

**User Story:** As a maintainer, I want the landing to stay static and the other views untouched, so that the redesign cannot break search or the game.

#### Acceptance Criteria

1. THE Landing_Page SHALL be static HTML and CSS and SHALL make no API call to render.
2. WHERE a new script is added for the Landing_Page, THE script SHALL live under `public/js/`, SHALL make no API call and SHALL leave the page readable WHEN the script does not run.
3. THE redesign SHALL leave the Views_Script behavior unchanged, so that `#catalog`, a `?q=` search and `#my-space` keep their current view logic.
4. THE redesign SHALL leave the Catalog_View, the generator, the player, My Space, the credits drawer, the Leaderboard modal and Ghost Busters working as before.
5. WHILE the Landing_Page is hidden, THE `.landing[hidden]` rule SHALL keep it hidden.
6. THE redesign SHALL change no file under `api/` or `sql/`, and SHALL add files under `tests/` only as Requirement 15 describes.
7. THE redesign SHALL keep all ids that other scripts query: `landing`, `catalog-view`, `search-section`, `generator`, `results`, `my-space`, `ghost-sign`, `ledger-drawer`, `ledger-panel`, `auth-bar`, `modal-root` and `app-loader`.
8. IF JavaScript fails to load, THEN THE Landing_Page SHALL still show all text content and the `#catalog` links.

### Requirement 14: Cache Busting and Documentation

**User Story:** As a developer, I want changed assets versioned, so that testers never need a hard refresh.

#### Acceptance Criteria

1. WHEN the Stylesheet changes, THE Index_Page SHALL raise the `styles.css` Asset_Version by 0.1 in the same change, from `?v=11.2` to `?v=11.3` unless the value has moved since.
2. WHEN a script under `public/js/` changes, THE Index_Page SHALL raise that script's Asset_Version by 0.1 in the same change.
3. WHERE a new script is added, THE Index_Page SHALL link it with `?v=1.0`.
4. THE redesign SHALL leave the Asset_Version of every unchanged file as it is.
5. WHERE `scripts/make-bundle.php` or `deploy/bundle-manifest.json` lists files explicitly, THE change SHALL add any new file to them.
6. THE `README.md` SHALL describe the redesigned Landing_Page sections WHERE it currently describes the landing page.

### Requirement 15: Accessibility and Content Checks

**User Story:** As a maintainer, I want the content rules checked automatically, so that the page cannot drift from the facts.

#### Acceptance Criteria

1. THE `tests/` folder SHALL contain a check that reads `public/index.html` and asserts that the Landing_Page contains exactly one H1 and that every Landing_Section has an `id` and an `aria-labelledby` heading.
2. THE check SHALL assert that the Landing_Page text does not contain "Explain It Back", "CRON", "coming soon" or "5 credits".
3. THE check SHALL assert that the Landing_Page contains the Credit_Facts "100", "20", "10" and "24 hours".
4. THE check SHALL assert that the Landing_Page contains a `data-gb-launch` button, a `data-leaderboard-open` button and a link to `#catalog`.
5. THE check SHALL assert that every id listed in Requirement 13.7 still exists in `public/index.html`.
6. THE check SHALL assert that the Landing_Page contains no `@` character inside an email-shaped string.
7. FOR ALL `?v=` values in `public/index.html`, THE check SHALL assert that the value matches the pattern `\d+\.\d+`.
