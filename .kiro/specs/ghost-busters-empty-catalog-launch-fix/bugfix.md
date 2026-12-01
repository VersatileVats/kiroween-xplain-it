# Bugfix Requirements Document

## Introduction

Ghost Busters (spec `04-leaderboard-and-ghost-busters`) needs a rendered 6-card grid as its Arena. When the player searches for a keyword with no match, the catalog shows the "generate explainer" offer and no `.card-grid`. If the player then presses Start in the Ghost Busters Info_Box, the Launch_Sequence waits 3 seconds for a grid, finds none, cancels, and shows "The catalog needs at least one card to haunt. Search or browse first, then try again." The player is blocked from playing even though the full catalog has cards. The same happens when an active lens filter leaves no cards, and any search or filter result (even one with 6 or more cards) is not the normal catalog page the game is designed to be played on.

The fix has two parts. First, the default catalog first page (6 cards, no search keyword, no lens filter, no generate-explainer offer) is always the playing field. Whenever Start is pressed and the catalog is not already in that default state, Start dismisses the extra UI (clears the search keyword, resets the lens filter, closes the generate-explainer offer without generating or spending credits), restores the default catalog first page, and then continues the Launch_Sequence. If the default state is already showing, Start does nothing extra. The "needs at least one card" message stays for the case where the full catalog really has no cards or fails to load. Second, the Ghost Busters launch button (`#ghost-sign`) is unclickable only while AI processing (explainer generation, including the collab accept generation flow) is underway, and clickable at all other times.

Affected code: `public/js/ghostbusters.js`, `public/js/search.js`, `public/js/generator.js`, `public/js/views.js`, `public/index.html` (cache-busting `?v=` bumps). Frontend only. No PHP, SQL, API, credit or Gemini change.

## Bug Analysis

### Current Behavior (Defect)

1.1 WHEN a search returns zero matching explainers (so the generate-explainer offer is shown and no card is rendered) and the player presses Start in the Ghost Busters Info_Box THEN the system waits 3 seconds, cancels the launch and shows "The catalog needs at least one card to haunt." even though the full catalog has published explainers.

1.2 WHEN a lens filter leaves no explainer in the catalog or search results (the "No ... explainer has been published yet" or "Clear filter" note is shown) and the player presses Start THEN the system cancels the launch with the same "needs at least one card" message.

1.3 WHEN a search keyword or lens filter is active and shows any number of cards (for example 1 to 5, exactly 6, or more than 6 across pages) and the player presses Start THEN the system starts the Countdown on that filtered grid, so the Arena is not the default catalog first page.

1.4 WHEN the generate-explainer offer or its form is open and the player starts Ghost Busters THEN the system leaves the offer in the page and leaves the search keyword and lens filter set, so the catalog is not restored.

1.5 WHEN no explainer generation is underway THEN the Ghost Busters launch button can still end in a blocked launch (see 1.1 and 1.2), and WHEN a generation is underway THEN the button is not disabled, so the player can start a Run that competes with the full-page generation loader.

### Expected Behavior (Correct)

2.1 WHEN a search returns zero matching explainers and the player presses Start in the Info_Box THEN the system SHALL dismiss the generate-explainer offer, clear the search keyword, load the normal first catalog page of 6 cards, and then continue the Launch_Sequence with that grid.

2.2 WHEN a lens filter leaves no explainer and the player presses Start THEN the system SHALL clear the lens filter (and the search keyword if one is set), load the normal first catalog page, and then continue the Launch_Sequence.

2.3 WHEN the catalog is not in its default state (any search keyword, any lens filter, the generate-explainer offer or form, a zero-result view, or a page other than the first) and the player presses Start, regardless of how many cards are shown THEN the system SHALL clear the keyword and lens filter, close the offer, load the default catalog first page, and then continue the Launch_Sequence.

2.4 WHEN the system restores the catalog for the Launch_Sequence THEN the system SHALL close the generator form and offer without starting any generation, spending credits or calling Gemini, SHALL empty the search input, SHALL reset the lens filter buttons to unpressed, and SHALL finish the restore before the scroll, card lock and 3-second Countdown begin.

2.5 WHEN the restored full catalog has no cards, or the catalog request fails, or the grid does not render within the existing 3-second wait THEN the system SHALL cancel the launch, remove every lock, send no `start` request, create no Ghost_Session, and show the message "The catalog needs at least one card to haunt. Search or browse first, then try again."

2.6 WHILE an explainer generation is underway (the generator form is submitting, or the collab-accept generation flow is running) THEN the system SHALL disable the Ghost Busters launch button with `disabled` or `aria-disabled="true"` and SHALL ignore clicks on it, and WHEN the generation ends, succeeds or fails THEN the system SHALL enable it again at once.

2.7 WHEN no explainer generation is underway THEN the system SHALL keep the Ghost Busters launch button enabled and clickable on every view, including with an empty search result, an open generator form, an active lens filter and a pending search.

2.8 WHEN the launch button is clicked while the generate-explainer offer is shown but no generation is running THEN the system SHALL open the Info_Box as usual, and the offer SHALL be dismissed only after the player presses Start, so Cancel leaves the page unchanged.

### Unchanged Behavior (Regression Prevention)

3.1 WHEN the catalog is already in its default state (first page, no search keyword, no lens filter, no generate-explainer offer) with at least one card THEN the system SHALL CONTINUE TO run the existing Launch_Sequence with no catalog reload and no change to the page.

3.2 WHEN the player presses Cancel, Escape or closes the Info_Box THEN the system SHALL CONTINUE TO navigate nowhere, scroll nowhere, lock nothing, send no `start` request, create no Ghost_Session and leave the search, filter and generator state untouched.

3.3 WHEN the Launch_Sequence reaches the Countdown THEN the system SHALL CONTINUE TO scroll the grid 12 pixels below the sticky header, lock cards, pagination, search and filters, run the 3, 2, 1 Countdown with the `aria-live` announcement, and send `start` for a Member only after the Countdown ends.

3.4 WHEN a Run is active THEN the system SHALL CONTINUE TO apply the card lock, the HUD, the Live_Score_Tracker, Waves, Ghost behavior, scoring, Haunt_Overload, the End_Screen and sound exactly as before.

3.5 WHEN a Guest or a logged-in Member plays THEN the system SHALL CONTINUE TO follow the existing guest local run, Member `start` and `finish` flow, the 100-point reward rule, the 24-hour Reward_Cooldown and the credit ledger, with no change to credits or server validation.

3.6 WHEN a Run, Countdown, Info_Box, game-over overlay or another modal is open THEN the system SHALL CONTINUE TO ignore a Ghost_Sign click.

3.7 WHEN the player searches, filters, paginates or generates an explainer outside the Ghost Busters Launch_Sequence THEN the system SHALL CONTINUE TO behave as before, including search-first matching, the generate-explainer offer for a no-match search, the 20-credit generation cost and the preview and publish flow.

3.8 WHEN the player leaves the Launch_Sequence by a view change, a hash change or an Arena re-render THEN the system SHALL CONTINUE TO cancel it and remove every lock.

## Bug Condition

```pascal
FUNCTION isBugCondition(X)
  INPUT: X of type LaunchAttempt  // state when Start is pressed in the Info_Box
  OUTPUT: boolean

  RETURN X.startPressed
     AND NOT X.catalogIsDefaultState
     AND X.fullCatalogCardCount > 0
END FUNCTION

// catalogIsDefaultState = first page AND searchKeyword = "" AND lensFilter = none
//                         AND NOT generatorOfferShown AND grid rendered

FUNCTION isButtonBugCondition(X)
  INPUT: X of type ButtonState
  OUTPUT: boolean

  RETURN X.generationUnderway AND NOT X.launchButtonDisabled
END FUNCTION
```

```pascal
// Property: Fix Checking - Launch restores the full catalog
FOR ALL X WHERE isBugCondition(X) DO
  result <- launch'(X)
  ASSERT result.searchInput = "" AND result.lensFilter = none
     AND result.generatorOfferShown = false
     AND result.gridCardCount = min(6, X.fullCatalogCardCount)
     AND result.countdownStarted AND NOT result.needsCardMessage
END FOR

// Property: Fix Checking - Button disabled only during AI processing
FOR ALL X of type ButtonState DO
  ASSERT launchButtonDisabled'(X) = X.generationUnderway
END FOR
```

```pascal
// Property: Preservation Checking
FOR ALL X WHERE NOT isBugCondition(X) DO
  ASSERT launch(X) = launch'(X)
END FOR
// Includes: full catalog truly empty or failing to load still shows the
// "needs at least one card" message with no request and no session.
```
