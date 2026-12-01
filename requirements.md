# RetailMind in-app notifications — Requirements

## Summary

Improve the Notifications page and header bell so users in every RetailMind role can tell what happened, what needs attention first, and what they can do next. This covers Action needed, history, and filters.

## Problem framing

### Problem statement

RetailMind users need to understand an alert's impact, urgency, and next step because current alerts can show a status or threshold without enough context to act on it.

### Primary user snapshot

Users see notifications while doing store work. A user responsible for an issue needs to know what to do next. Staff whose work is affected need to know why it is blocked and which role can help.

### Key scenarios

- A fiscal period is ending or overdue. The responsible user can identify the affected period and what to review. Staff can understand the impact on their work and who can act.
- Several issues need attention. The user can identify work blockers and approaching deadlines first. Alerts for the same issue and next action count as one pending item.
- A user reads an alert while the issue is still pending. It remains in Action needed. If someone else resolves it, the user can see the resolved status in history.

### How might we

- How might we make the next step clear for every affected role?
- How might we help users spot the issues that most urgently need attention?
- How might we make it clear when an issue is still pending or has been resolved by another user?

## Goals and success metrics

Users can identify the issue, its impact, its urgency, and their next step from the notification. The team has yet to define measurable targets.

## Users

### Roles and permissions

All RetailMind roles are in scope. Show an alert to the role that can act and to other roles when the issue affects their work. Give affected staff enough information to understand the impact and identify the responsible role.

## Core jobs (ranked)

1. Identify the next step for the user's role.
2. Understand the issue and its impact on store work.
3. Decide what to address first.
4. Check whether an issue is still pending or resolved.

## Scope

The Notifications page, including Action needed, history, and filters, and the notification bell in the RetailMind header.

## Content and data

Use the issue context that helps the user act, such as the affected fiscal period, what the issue blocks, when action is due, and which role can handle it. Count two alerts as one pending item when they describe the same issue and the same next action.

## Platform and integrations

Existing RetailMind web app. Mobile requirements are open.

## Constraints

The next step must fit the user's role and permissions. Timeline and accessibility requirements are open.

## Brand and tone

Use simple English in notifications. Explain the issue and the next step in terms store staff can understand.

## Lifecycle

An outstanding issue remains in Action needed after the user reads it. It leaves Action needed when the underlying issue is resolved. History shows that the issue was resolved, including when another user handled it.

## Edge cases and states

The requirements cover equivalent alerts, read but outstanding work, and work resolved by another user. The experience when there are no pending items or when an action cannot be opened remains open.

## Assumptions (signed off)

No additional assumptions were approved. Unanswered items are listed below.

## Open questions

- What measurable outcomes should the redesign target?
- How should blockers and deadlines rank when both are present?
- What should users see when there are no pending items or an action cannot be opened?
- What mobile and accessibility requirements apply?
- Is there a delivery timeline?

## Decision log

| Decision | Chosen | Why |
| --- | --- | --- |
| Audience | Every role, with visibility based on responsibility or impact | Affected staff need to know why their work is blocked. |
| Main priority | Make the next step clear | Users need to know what to do after reading the alert. |
| Scope | Notifications page and header bell | Includes both entry points, plus history and filters. |
| Priority order | Work blockers or approaching deadlines first | Surface the issues that need attention soonest. |
| Duplicate alerts | One pending item for the same issue and next action | The count reflects the work to handle. |
| Pending and resolved | Keep pending until resolved and show resolution in history | Reading does not complete the work. |
| Language | Simple English | Fits the current app and makes the next step easier to understand. |
