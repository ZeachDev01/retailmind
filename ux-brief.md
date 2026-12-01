# RetailMind in-app notifications — UX brief

## Approved concept

Use Pending work for Action needed and the header bell, and a chronological timeline for history. The bell is a direct link to Notifications and its count represents the open issues visible to the user's role. Users can check what needs work now and return to history to see what happened.

## Concepts considered

| Concept | Main journey | Strength | Trade-off | Decision |
| --- | --- | --- | --- | --- |
| Pending work | Open the bell, find the most urgent issue, understand the impact, take the role-appropriate step, check status | Fast access to urgent work and one count per issue | Requires issue identity and a consistent priority order | Use for the bell and Action needed |
| Notification timeline | Open the bell, view the latest alert, filter for relevant items, read the next step, return to check status | Easy to retrace past activity | Urgent tasks can be hard to find among new alerts | Use for history and filters |
| Guided review | Start review, read one issue, understand its impact, open the next step, return to the next issue | Helps with complex individual issues | Adds steps and makes the full workload harder to scan | Rejected because users need to check pending work quickly during store operations |

## Journey map

| Stage | Goal and action | User question | Pain and opportunity |
| --- | --- | --- | --- |
| Discover | See the header bell during regular work and open Notifications | Is anything waiting for me or affecting my work? | An unread count alone cannot answer that. Show the pending issue count. |
| Triage | Scan Action needed and start with the most urgent issue | What should I handle first? | Lead with work blockers, then nearest known deadlines. Merge equivalent work into a single pending item. |
| Act | Open the relevant task or check which role can handle it | What can I do now? | Name the action for authorized users. Explain the impact and responsible role to affected users. |
| Verify | Return after acting or after someone else handles the issue | Is the work complete? | Keep pending separate from read status. Show Resolved in history once the underlying issue clears. |
| Repeat | Check the bell during store work and filter history when investigating | Has something changed since I last checked? | Keep the bell and Action needed consistent. Preserve the usefulness of history as notifications accumulate. |

## Core flows

1. **Find the role-appropriate step.** Open Notifications from the bell, review the issue and its effect, then follow the named action to the existing task page. If the user is affected but cannot act, show the responsible role and what is affected. If a destination becomes unavailable, explain whether to retry or contact that role. If the issue cleared before the page opened, show that it is resolved.
2. **Understand the impact.** Read the specific issue, affected record or process, and deadline when available. For example, identify the fiscal period that ends today and explain the effect on transactions. If two alerts concern the same issue and next action, show the work once and count it once. Keep distinct issues separate.
3. **Decide what to prioritize.** Check the bell count, open Notifications, review active work blockers first, then items with the nearest known deadlines. Reading an item leaves it pending. When the pending list is empty, show No actions needed and keep history available. If loading fails, show Try again. If the bell count is unavailable, its link still works.
4. **Check resolution.** Return to Notifications and look up the issue in history by category or status. Show Resolved when its underlying condition clears, including when another user resolved it. If a filter returns no results, offer a way to clear it. Read and unread status continue to describe notification activity.

## Information architecture

- **Global** — Header bell with a pending count and a direct link to Notifications.
- **Notifications** — Action needed first, followed by newest-first history and its category and status filters. History remains available when there are no pending items.
- **Contextual** — Named actions lead to existing RetailMind task pages and the affected record when a direct link exists. The same issue can present different next steps to different roles.

## Screen and state inventory

| Surface | Role in journey | Primary action | Secondary actions | Content in priority order | States |
| --- | --- | --- | --- | --- | --- |
| Header bell | Supporting, find pending work from anywhere | Open notifications | — | Destination, pending count | Positive count, zero pending, count loading or unavailable with an operable link |
| Action needed | Key, identify and act on outstanding work | Follow the item's named action if authorized | Continue to history | Pending count, issue, impact, urgency or deadline, role-appropriate next step | Loading, populated, No actions needed, failed load with Try again, affected user without access to the action |
| History and filters | Supporting, find an alert and check its status | View notification | Apply or clear filters, mark as read where available | Newest first, issue title, category, status and date, alert context | Loading, results, no history, no filter matches with clear action, error with retry |
| Existing task page | Supporting, resolve the underlying issue | Complete the existing task | Return to Notifications to verify status | Affected record, currently available action, current status | Loading, action available, issue already resolved, destination unavailable or permissions changed |

## Hero screen

Design Action needed first. It carries the main jobs of identifying urgent work, understanding its effect, and taking the next step. First-time and returning users use the same route. Returning users can check resolution in history.

## UX principles and tone

- Put the next step in plain English and name the task where the user has permission to act.
- Explain the impact and identify the responsible role when the user is affected and someone else owns the action.
- Prioritize active work blockers, then approaching deadlines. Count equivalent work once.
- Treat reading an alert and resolving the work as independent states. Show Resolved in history.
- Make urgency and status readable as text on phone and desktop. Support keyboard interaction and a visible focus indicator for the bell, filters, and actions.

## Open for later

Success metrics, the delivery timeline, and exact responsive breakpoints remain open. Verify issue identity, priority inputs, and routing for each role and alert type against the existing application before implementation.
