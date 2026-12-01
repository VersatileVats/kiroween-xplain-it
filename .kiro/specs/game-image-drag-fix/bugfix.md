# Bugfix Requirements Document

## Introduction

While playing the Ghost Busters game, players click rapidly on ghosts floating over the explainer card grid (the Arena). If the mouse moves slightly while the button is pressed, the browser starts a native drag of the explainer's thumbnail image, so a ghost copy of the picture follows the pointer. Rapid clicking can also select text on the cards. This interrupts play and looks broken. The fix applies only while a run is active, from the countdown through cleanup. Outside a run, cards must behave as before.

## Bug Analysis

### Current Behavior (Defect)

1.1 WHEN a run is active and the player presses the mouse on a card thumbnail inside the Arena and moves the pointer THEN the system starts a native image drag and shows a ghost copy of the explainer's image following the pointer

1.2 WHEN a run is active and the player presses and moves the mouse over other draggable Arena content (for example card links or ghost images) THEN the system starts a native drag of that content

1.3 WHEN a run is active and the player clicks rapidly or drags across the Arena THEN the system selects text on the cards (for example double-click or drag selection highlights)

### Expected Behavior (Correct)

2.1 WHEN a run is active (countdown through cleanup) and the player presses the mouse on a card thumbnail inside the Arena and moves the pointer THEN the system SHALL NOT start a native drag and SHALL NOT show any ghost image following the pointer

2.2 WHEN a run is active and the player presses and moves the mouse over any other Arena content, including card links and ghost images THEN the system SHALL NOT start a native drag

2.3 WHEN a run is active and the player clicks rapidly or drags across the Arena THEN the system SHALL NOT select text inside the Arena

2.4 WHEN a run ends, is cancelled, or is cleaned up THEN the system SHALL restore normal drag and text selection on the Arena content

### Unchanged Behavior (Regression Prevention)

3.1 WHEN no run is active THEN the system SHALL CONTINUE TO allow normal image dragging and text selection on explainer cards

3.2 WHEN no run is active THEN the system SHALL CONTINUE TO open card links and the video modal on click and keep cards reachable and operable by keyboard

3.3 WHEN a run is active and the player clicks a ghost THEN the system SHALL CONTINUE TO register a hit and update the score, HUD and corner stack as before

3.4 WHEN a run is active and the player clicks empty Arena space or a card THEN the system SHALL CONTINUE TO register a miss exactly as before

3.5 WHEN a run is active THEN the system SHALL CONTINUE TO leave drag and text selection unchanged outside the Arena (for example the page header, forms and inputs)

## Bug Condition

```pascal
FUNCTION isBugCondition(X)
  INPUT: X of type PointerInteraction
  OUTPUT: boolean

  RETURN X.runActive = true
     AND X.target INSIDE Arena
     AND (X.type = "mousedown-then-move" OR X.type = "rapid-click" OR X.type = "drag-select")
END FUNCTION
```

```pascal
// Property: Fix Checking
FOR ALL X WHERE isBugCondition(X) DO
  result ← handleInteraction'(X)
  ASSERT result.nativeDragStarted = false
     AND result.textSelected = false
END FOR
```

```pascal
// Property: Preservation Checking
FOR ALL X WHERE NOT isBugCondition(X) DO
  ASSERT handleInteraction(X) = handleInteraction'(X)
END FOR
```
