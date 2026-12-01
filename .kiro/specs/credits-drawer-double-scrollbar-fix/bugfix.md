# Bugfix Requirements Document

## Introduction

When the "Credits & activity" slide-in drawer is open, its ledger list (entries such as "Ghost Busters reward", "Collab accepted", "Video generated") shows its own vertical scrollbar at the right edge of the window, next to the page's native scrollbar. Two scrollbars side by side look odd. The page behind the drawer can also scroll, so wheel input at the end of the ledger scrolls the page instead (scroll chaining). The ledger scrollbar should be hidden visually while scrolling by mouse wheel, touch and keyboard keeps working, and the page behind the drawer should stay still while the drawer is open. Other scrollable areas must not change.

## Bug Analysis

### Current Behavior (Defect)

1.1 WHEN the Credits & activity drawer is open and its ledger content is taller than the drawer THEN the system shows a visible vertical scrollbar for the drawer next to the page's own scrollbar, so two scrollbars appear side by side.

1.2 WHEN the Credits & activity drawer is open and the user scrolls the ledger to its top or bottom edge THEN the system passes the remaining scroll to the page behind the drawer, which scrolls.

1.3 WHEN the Credits & activity drawer is open THEN the system leaves the page behind the drawer scrollable (by wheel, touch or keyboard outside the drawer).

### Expected Behavior (Correct)

2.1 WHEN the Credits & activity drawer is open and its ledger content is taller than the drawer THEN the system SHALL hide the drawer's scrollbar visually, so only the page's native scrollbar (if any) is visible, and SHALL keep the ledger scrollable by mouse wheel, touch drag and keyboard (arrow, Page Up/Down, Home/End, Space).

2.2 WHEN the Credits & activity drawer is open and the user scrolls the ledger to its top or bottom edge THEN the system SHALL NOT scroll the page behind the drawer.

2.3 WHEN the Credits & activity drawer is open THEN the system SHALL prevent the page behind it from scrolling, without a visible layout shift when the page scrollbar is removed, and SHALL restore the page's scrolling and scroll position when the drawer closes.

### Unchanged Behavior (Regression Prevention)

3.1 WHEN the Credits & activity drawer is closed THEN the system SHALL CONTINUE TO let the page scroll normally with its native scrollbar.

3.2 WHEN the user opens, closes (close button, backdrop click, Escape) or refreshes the drawer THEN the system SHALL CONTINUE TO show the same ledger entries, balance and activity content, with working links from entries to explainers.

3.3 WHEN other scrollable areas are used (the explainer video modal, collab panel, My Space lists, catalog, tab bars, text areas and any other element that scrolls) THEN the system SHALL CONTINUE TO behave and look as they do now, including their scrollbars.

3.4 WHEN the drawer content fits without overflow THEN the system SHALL CONTINUE TO display it unchanged, with no scrolling.

3.5 WHEN another overlay (such as the video modal) is opened or closed while the drawer is closed THEN the system SHALL CONTINUE TO manage page scrolling for that overlay exactly as it does now.

3.6 WHEN the user navigates the drawer by keyboard (Tab focus on entries and the close button) THEN the system SHALL CONTINUE TO show the focus outline and scroll the focused entry into view.

## Bug Condition

```pascal
FUNCTION isBugCondition(X)
  INPUT: X of type DrawerState
  OUTPUT: boolean

  // The drawer is open: its own scrollbar is shown and the page behind it can still scroll
  RETURN X.drawerOpen = true
END FUNCTION
```

```pascal
// Property: Fix Checking
FOR ALL X WHERE isBugCondition(X) DO
  result ← renderAndScroll'(X)
  ASSERT result.drawerScrollbarVisible = false
     AND result.drawerScrollableByWheelTouchKeyboard = true
     AND result.pageScrollable = false
     AND result.layoutShift = false
END FOR
```

```pascal
// Property: Preservation Checking
FOR ALL X WHERE NOT isBugCondition(X) DO
  ASSERT renderAndScroll(X) = renderAndScroll'(X)
END FOR
```
