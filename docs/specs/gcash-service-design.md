# GCash service design discussion

## Single-register handover discovery (2026-11-12)

Confirmed decisions:

- Keep one open Cashier Shift per Register. The incoming Cashier does not need to open a second simultaneous shift on an occupied Register.
- For the same Register: the outgoing Cashier closes their POS shift, the incoming Cashier opens a shift on the freed Register, then the outgoing Cashier returns to their own account and reloads GCash to hand over counted Service Cash and the checked Service Wallet balance.
- The outgoing Cashier retains GCash custody until the recorded handover completes; POS shift closure does not transfer custody.
- Clarify this sequence and the next action when no eligible recipient is available, using the existing handover process.
- Pause new GCash customer transactions from outgoing POS shift closure until handover completes, so the funds remain stable while counted and transferred.
- If no Cashier will take over, count Service Cash and check the Service Wallet balance, close the GCash session, then close the POS shift. Handover is only needed when another Cashier takes over.

Code inspection confirms the existing handover permits the outgoing POS shift to be closed and requires an active, unlocked incoming shift. The recipient list is rendered at page load, so it needs a reload after the incoming shift opens.

Shared understanding is confirmed. This record defines the agreed workflow; it does not establish that the application enforces the changeover pause. No application changes are authorized by this discovery record alone; implementation requires a subsequent instruction.

Validation on 2026-11-12:

- The existing Cashier Shift opening contract passed. A temporary SQLite in-memory scenario using the production services, one Register and unique open-shift indexes passed the complete same-register handover sequence, balance continuity, closing differences and audit recording.
- Cash-In and Cash-Out writes were refused for the outgoing Cashier after POS closure and for the incoming Cashier before custody transfer, leaving no transaction records. The incoming Cashier could record an unfinished exchange after handover. Closing GCash before POS with no replacement also passed and preserved that unfinished exchange.
- Headless Chromium confirmed the actual frontend keeps Hand over visible and opens its dialog for an outgoing controller without an open POS shift, using a mocked session response. The existing Open GCash button browser test also passed. Full authenticated account switching and handover submission were not browser-tested.
- The existing emergency handover contract initially failed because its fixture only opens October 2026. A temporary copy extending that fixture period through 2026 passed; the original test file was left unchanged. Temporary harnesses were removed; live Store data was not used.

## Administrator overview discovery (2026-10-23)

Confirmed decisions:

- Put current expected Service Cash and Service Wallet, responsible Cashier, session status, last actual check, and visible unresolved/variance alerts before historical performance.
- Default activity reporting to Today in Philippine time, with Month-to-date and custom dates available. Keep current balances and outstanding issues clearly separate from historical activity filters.
- Retain existing role boundaries: Administrator monitoring and audited Verify & Clear/discrepancy waivers; recording exchanges remains in the Cashier workspace under its existing authority checks.
- Distinguish balance states: open session = Expected; closed session = Last counted with closing time; no recorded count = Not recorded, never an assumed zero. Show Service Cash and Service Wallet separately.
- Landing alerts cover all dates and all Cashiers: unresolved exchanges and unwaived closing discrepancies only. Link each alert to its review section. Historical activity filters cannot narrow these alerts; waived discrepancies stay visible in history.
- Put Today, Month-to-date, custom dates, Cashier selection, and a selected-period label beside summary totals. Period and Cashier selections also apply to Transactions. Search and transaction-type filters affect only transaction rows and their matching-record count, not headline activity totals.

Complete brief confirmed by the user on 2026-10-23:

- Preserve the existing four sections: Balances & Summary, Transactions & Filters, Reconciliation Log, and Unresolved Activity. In the landing section, show separate funds and outstanding alerts first, followed by period activity. A combined total remains secondary and must not imply either fund has enough money for an exchange.
- Period activity shows completed exchange count, Cash-In principal, Cash-Out principal, and gross fees split between cash and wallet. Label the transaction list's count as matching records across its included statuses; do not mix that count with the completed-only summary. Principal is not revenue; gross fees are not net profit.
- Preserve transaction details, references, Cashier/shift attribution, statuses, recorded cash/wallet movements, linked adjustments, legacy labels, pagination, and CSV export. Export follows the transaction list's filters.
- Review views remain all-date, Store-wide records, independent of summary/list filters. Reconciliation keeps counted versus expected cash and wallet, separate signed variances, and waiver attribution/reason. Unresolved exchanges retain recorded partial movements and notes. Verify & Clear must explain that confirmation completes the exchange and records its remaining movements; a waiver never removes the variance.
- Preserve the existing RetailMind styling, responsive four-section layout, keyboard access, native dialogs, authorization, confirmations, CSRF protection, and audit trail. Failed or unavailable data must not appear as zero balances or an all-clear state. No new live GCash synchronization, low-fund thresholds, funding workflows, or net-profit reporting.

Shared understanding is confirmed. No application changes are authorized by this discovery record alone; implementation requires a subsequent instruction.

The confirmed overview design and test approach are captured in the [Administrator overview specification](administrator-gcash-overview.md), published as [GitHub issue #276](https://github.com/ZeachDev01/retailmind/issues/276) with `ready-for-agent`.

## Cashier balance visibility (confirmed 2026-10-21)

- On Cashier → GCash → New Transaction, show Physical Service Cash and GCash App Wallet above the form, each with an Expected badge and last-check time. Keep the section visible when closed or unavailable, using dashes and an explanatory message. Any Cashier can see an open session's recorded balances; only its responsible Cashier can transact.
- Show projected wallet and cash box balances after completion in Exchange summary's collapsed **Balance details**, alongside net balance changes. Recalculate for the entered principal, transaction type, and fee payment method. Saving as Pending does not change balances.
- Exchange summary shows only relevant actions: **Collect cash** and **Send GCash** for Cash-In; **Receive GCash** and **Give cash** for Cash-Out, plus **Collect cash fee** when the fee is paid in cash. Hide irrelevant zero-value movement rows. Show the service fee with its collection method so staff know whether it is included in the cash or GCash received.
- Reuse recorded expected balances and existing exchange calculations. These are not live provider balances or physical counts; show the opening actual-check time and ask staff to check actual funds before exchanging money.

Design discussion in progress. This document records intended behavior, not implemented functionality. Current behavior remains documented in [gcash.md](../guides/gcash.md).

The consolidated specification is [gcash-service-spec.md](gcash-service-spec.md), published as [issue #236](https://github.com/ZeachDev01/retailmind/issues/236). It includes later agreements on overviews and recording, and incorporates operational policies settled in [issue #237](https://github.com/ZeachDev01/retailmind/issues/237).

## Agreed boundaries

Confirmed on 2026-10-19:

- GCash Services use a dedicated physical cash box or pouch, separate from the product-sale drawer.
- One Store-owned GCash Service Wallet is dedicated to these services.
- The GCash workspace handles cash-in and cash-out. Product purchases paid through GCash remain in POS and use a separate product-payment account.
- Service fees are recorded separately. Cash-in fees are added to the physical cash collected. Cash-out supports the two fee-payment options below, superseding the earlier deducted-payout proposal.
- One assigned cashier at a time controls the service cash box and wallet, checking balances at opening and handover.
- Staff perform transfers in the GCash app. RetailMind records completion only after both the wallet transfer and physical cash exchange occur.
- Fees should calculate automatically from the Store's rate schedule, replacing the earlier manual-entry proposal.
- Transaction principal amounts accept whole pesos only. Every amount from 1 through 499 has the same 5 fee; fees follow the posted brackets rather than a percentage within each bracket.
- At opening, the responsible cashier counts the service cash box and enters the actual wallet balance. At closing, both are checked again against expected balances, showing shortages or excesses separately.
- Above 10,000, calculate the 1% fee rounded to the nearest centavo.

## Agreed cash-out fee options

The cashier enters cash requested, which determines the fee, and selects how the fee is paid. The fee itself does not increase the amount used to select the fee bracket.

For cash requested of 1,000 and fee of 10:

| Fee payment | Wallet received | Cash handed over | Counter fee collected | Net service cash change | Net wallet change |
| --- | --- | --- | --- | --- | --- |
| Fee via GCash | 1,010 | 1,000 | 0 | -1,000 | +1,010 |
| Fee in cash | 1,000 | 1,000 | 10 | -990 | +1,000 |

Record the fee payment method with the completed exchange so cash and wallet reconciliation attribute the fee to the correct place. These are the two confirmed options; deduction from a principal-sized transfer is not currently an agreed third option.

## Supplied fee schedule

The Store supplied photographs of its Cash In & Cash Out rate signs. Both services use the same posted schedule:

| Amount (PHP) | Fee (PHP) |
| --- | --- |
| 1–499 | 5 |
| 500–1,000 | 10 |
| 1,001–1,500 | 15 |
| 1,501–2,000 | 20 |
| 2,001–2,500 | 25 |
| 2,501–3,000 | 30 |
| 3,001–3,500 | 35 |
| 3,501–4,000 | 40 |
| 4,001–4,500 | 45 |
| 4,501–5,000 | 50 |
| 5,001–5,500 | 55 |
| 5,501–6,000 | 60 |
| 6,001–6,500 | 65 |
| 6,501–7,000 | 70 |
| 7,001–7,500 | 75 |
| 7,501–8,000 | 80 |
| 8,001–8,500 | 85 |
| 8,501–9,000 | 90 |
| 9,001–9,500 | 95 |
| 9,501–10,000 | 100 |
| Above 10,000 | 1% of amount |

The sign says 10,000 and above is 1%; at exactly 10,000 this also gives 100. The Store confirmed that 1–499 costs 5 and 500–1,000 costs 10, including exactly 500. Principal amounts are whole pesos only; percentage fees round to the nearest centavo.

## Settled operational policies

Operational policies settled on 2026-10-19 for implementation (#237):

### 1. Funding, replenishment, and balance adjustments
- **Authority (revised 2026-11-25)**: The responsible Cashier directly records Service funds movements in an open GCash session without Administrator approval. Preserve balance checks, source/destination and evidence rules, confirmed actual movement, and recorder attribution; historical approvals remain intact.
- **Cashier handoff**: The responsible Cashier may request replenishment when service cash or wallet balances run low, and must confirm actual receipt upon physical cash or wallet handover.
- **Cross-fund transfers (revised 2026-12-06)**: Product Drawer Transfer uses direct Cashier recording with a drawer check and confirmation. Preserve both service-fund and opposite Product-drawer entries with amount, timestamp, recorder, and any optional reason. Direction identifies the two funds.
- **Owner injection/withdrawal**: Owner capital additions or withdrawals must be recorded with external documentation (bank deposit reference, transfer slip, or acknowledgment receipt).
- **Movement form and history (2026-11-11)**: Apply the movement-details and Service Fund Movements history policies in `gcash-service-spec.md`: routine reasons are optional, cash source/destination remains recorded, special explanations and applicable evidence remain required, Administrator sees all recorders and Cashier only their own recorded movements across sessions. Keep customer exchanges distinct and preserve access to the complete money timeline.
- **Audit trail**: Every actual money movement must be logged immediately so expected balances continuously match physical and wallet realities.

### 2. Exceptions, adjustments, and emergency handover
- **Needs checking**: The responsible Cashier can flag an incomplete, interrupted, or uncertain exchange as `Needs checking` with mandatory explanatory notes.
- **Preservation of actual movements**: Completing or resolving a `Needs checking` exchange preserves previously recorded money movements; the system must never repost or duplicate an already recorded cash or wallet movement.
- **Immutable history and corrections**: Finalized (`Completed`) transactions cannot be deleted or overwritten. Any necessary correction requires a linked, audited adjusting record approved by an Administrator.
- **Reconciliation discrepancies**: Shift closing variances (shortages or excesses) cannot be deleted or hidden. Administrators may record an approved reconciliation note or waiver, but the underlying difference remains on record.
- **Emergency handover**: If the responsible Cashier becomes abruptly unavailable or incapacitated, an Administrator performs an emergency handover by counting physical service cash, inspecting current wallet balance in the GCash app, and recording a handover event marking shift transfer or emergency closure.

### 3. Closing, carryover, and unresolved obligations
- **Non-blocking shift close**: Unresolved `Needs checking` exchanges do not block Cashier Shift closing or POS product drawer closing.
- **Approved carryover**: At shift closing, unresolved exchanges must be acknowledged. Approved carryover transfers the unresolved obligation to the incoming shift or leaves it flagged for Administrator resolution.
- **Normal handover follow-up**: The outgoing Cashier's assigned held exchanges, including inherited follow-ups, are listed and automatically transferred on the existing Hand over submission. Earlier money history and shortage responsibility remain intact; later resolution movements belong to current custody without repeating earlier movements. This design does not change emergency handover or service stop; see [discovery status and decisions](../discussions/gcash-held-exchange-handover.md).
- **Transparent reconciliation**: Closing counts reconcile cash and wallet against actual recorded movements. Carryover preserves unresolved obligations in GCash history without altering or masking shift cash counts.

### 4. Amount ceilings and balance checks
- **Operational ceiling**: Principal amounts are restricted to whole pesos from PHP 1 to PHP 50,000 per transaction.
- **Store tracking limit**: The PHP 50,000 ceiling is a Store operational and risk tracking limit, distinct from customer-specific GCash wallet tier limits or provider transaction ceilings.
- **Balance sufficiency**:
  - Cash-Out requires sufficient Service Cash on hand equal to the requested cash payout.
  - Cash-In requires sufficient Service Wallet balance equal to the principal to be transferred.
- **Insufficient balance handling**: Transactions cannot proceed if available service funds are insufficient; the cashier must wait until replenishment is recorded, or mark the exchange `Needs checking` if an external transfer already occurred. Silent negative balance overrides are prohibited.

### 5. Provider charges and fee accounting
- **Provider fee absorption**: Standard provider charges (e.g. bank cash-in fees, wallet top-up fees, or external service deductions), if incurred, are borne by the Store as operational expenses outside customer exchanges.
- **Customer rate integrity**: Customers are charged strictly according to the Store's posted fee schedule without hidden provider fee passthrough or unexpected deductions.
- **Gross fee reporting**: Service revenue is tracked and reported strictly as gross fees earned (separated into cash fee vs wallet fee). Net profit figures are not displayed or claimed in service overviews unless formal cost accounting records are integrated.
