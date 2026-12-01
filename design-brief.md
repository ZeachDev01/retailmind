# RetailMind in-app notifications — Design brief

## Product and problem

RetailMind is a web app for store operations. This redesign covers the Notifications page and header bell. Some alerts show a status or threshold without explaining the work it affects or the next step. During store work, users need to know what happened, what to prioritize, and what they can do in their role.

## Audience

Every RetailMind role is in scope. The role responsible for an issue needs a clear action. Other roles see the issue when their work is affected and need to understand the impact and who can handle it.

## Chosen model

Use **Pending work + Notification timeline**. The bell opens Notifications directly and counts unresolved issues visible to the current role. Action needed shows work to handle now. History is a newest-first record of alerts, with category and status filters.

## Core flows

1. Open the bell and review Action needed. Show active work blockers first, followed by the nearest known deadlines. Group alerts that concern the same issue and the same next action into one pending item.
2. Read the issue, impact, deadline if known, and role-appropriate next step. For an authorized user, an action such as **Review fiscal period** leads to the affected record when a direct link exists. For affected staff, explain the impact and name the role that can help.
3. If the action cannot open, say whether to retry or contact the responsible role. If another user already resolved the issue, show that status.
4. Keep the item in Action needed after it is read. Once the underlying issue clears, remove it from the pending count and show **Resolved** in history.

## Navigation and screens

| Screen | Key or supporting | Primary action | Content priority and states |
| --- | --- | --- | --- |
| Header bell | Supporting | Open notifications | Global entry and pending count. The link stays available when the count cannot load. |
| Action needed | **Key, design first** | Follow the item's named action | Issue, effect, urgency or deadline, next step or responsible role. Cover loading, pending, **No actions needed**, load failure with **Try again**, and affected users without action permissions. |
| Notification history | Supporting | View notification | Newest-first alerts with category and read, unread or resolved status where applicable. Cover loading, no history, failed load, and no matches with a clear-filters action. |
| Existing task page | Supporting | Complete the existing task | Affected record and available action. Cover action available, already resolved, and unavailable action with recovery guidance. |

## UI direction for exploration

- Design **Action needed** first because it is where users decide what to handle and how to proceed.
- Use the existing RetailMind app shell and project UI conventions. The current Notifications page provides context for the plain-language improvement. No competitor reference was selected.
- Keep the voice plain, specific, and direct. Use simple English. Give technical values context when they help users act.
- Support phone and desktop. Use readable text for urgency and status, keyboard-operable controls, and visible focus. Follow the repository's view semantics and accessibility checks. Exact breakpoints remain open.

## Scope

**Must have** — Header bell, Action needed, history, filters, permission-aware next steps, one count for equivalent pending work, and a visible resolved state in history.

**Outside this brief** — External notification channels and redesign of the task pages reached from notifications. Use existing task routes when available.

**Open** — Success metrics, delivery timeline, and exact responsive breakpoints.
