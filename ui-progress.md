# RetailMind in-app notifications — UI progress

## Round 1 · Directions

The user picked **C · Urgency groups**. The [HTML comparison](designs/round-1/index.html) preserves the three directions. The [picked direction](designs/final/action-needed-direction.html) is the baseline for variations.

- [A · Action queue](designs/round-1/a-action-queue.html) — Shows every pending issue and its next step in one list.
- [B · Focus pane](designs/round-1/b-focus-pane.html) — Keeps the full queue visible while opening details for one issue at a time.
- [C · Urgency groups](designs/round-1/c-urgency-groups.html) — Separates the blocker from deadline-driven work.

The mocks use the existing RetailMind visual system. The fiscal-period notices are shown as one illustrative item, assuming they refer to the same issue and next action. The resolved history entry is illustrative.

## Round 2 · Variations

The user picked **A + B**, combining the emphasized blocker with shortcuts to urgency groups. [Compare all three](designs/round-2/index.html).

- [A · Priority first](designs/round-2/a-priority-first.html) — Emphasizes the blocker and makes its action the first visual priority.
- [B · Quick jump](designs/round-2/b-quick-jump.html) — Adds links with group counts for navigation in longer queues.
- [C · Compact groups](designs/round-2/c-compact-groups.html) — Aligns group headers, descriptions, and actions in one compact list.

## Round 3 · Critique

[Review the selected A + B design and its states](designs/final/index.html). The user approved the three critique fixes and deferred production integration.

1. High — Design the empty, loading, and failed-load states for Action needed. Keep history accessible and give failed loads a Try again action.
2. High — Design the affected-staff and unavailable-action states. State who can help or show a retry when appropriate.
3. Medium — Keep group shortcuts in the long-queue phone preview and hide them in the short-queue phone preview. The long fixture uses four illustrative issues. The fixture does not set a production cutoff.

## RetailMind implementation

The user approved implementation of A + B. [Notifications](src/frontend/components/notification/notifications.php) uses the existing RetailMind theme, with pending work grouped by urgency and distinct from notification history. The bell uses the same pending work as the page.

The implementation shows shortcuts when work spans multiple urgency groups. On screens 560 pixels wide or narrower, shortcuts appear from four pending items onward.
