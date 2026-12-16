# SolvantFly · Implementation plan v0.1

Proposal · [Product requirements](solvantfly-prd-v0.1.md) · Documentation only

Build one independently installable accounting service. The first usable path is a household entering a bill, paying part, importing the same payment and reading the exact remainder. Extend that path rather than starting with a new ledger or a replacement for the entire API.

## Binding constraints for every stage

**Extend Firefly III; do not build another accounting engine inside it.** Financial correctness, native accounting authority and practical upstream upgrades are independent acceptance criteria. These constraints take precedence over suggested implementation details below.

For each capability, trace the existing Firefly path and use the first adequate option:

1. **Reuse** the existing models, services and operations unchanged.
2. **Configure** supported behavior where defaults differ.
3. **Extend** with only the missing facts, relationships or behavior.
4. **Modify narrowly** where a focused native change is simpler or safer than an external workaround. Preserve existing validation and authorization. Minimize divergence, not the number of upstream files touched.
5. **Stop before replacement.** If the above cannot meet the financial or maintenance requirements, show the project owner the failing workflow, alternatives and upgrade impact. Obtain explicit architectural approval before replacing, bypassing or disabling native functionality. Do not silently relax the financial requirement either.

Firefly remains authoritative for accounts and ownership, transaction creation, edits and reversals, journals and double entry, balances, liabilities, budget consumption, authentication and authorization. Attach allocations to native journals rather than maintaining a second liability balance. Extend native spending totals with expiration rules rather than building a budgeting engine. Preserve revision history without making an event log a competing ledger. Neither a new endpoint nor a working prototype grants an exception.

**Review each substantial change in its PR:** identify the native path reused, the demonstrated gap, any upstream edits and why they are necessary, and how the change affects future merges. Trace one representative write through native processing and compare native journal identities, balances and relevant budget totals with the extension response. Check that normal native operations still work and that no second authority exists. Passing financial examples alone is insufficient.

## Starting point and API decisions

Baseline: [Firefly III 6.7.20 routes](../routes/api.php) at `cd430f8`. The [initial experiment](https://github.com/0xwejustwhat/solvantfly/pull/1) and [review and receipt experiment](https://github.com/0xwejustwhat/solvantfly/pull/2) are unmerged references, not dependencies on main. Port useful behavior and examples; do not ship the experimental controller unchanged. [Prototype semantics at be9771d](https://github.com/0xwejustwhat/solvantfly/blob/be9771d222f5c1a783642168615a9061cbd0cda0/docs/payables-api.md).

| Existing surface under `/api/v1` | Reuse | What still needs work |
|---|---|---|
| `accounts`, `transactions`, `transaction-journals`, `transaction-links` | Authentication, group ownership, accounts, double-entry posting, liability settlement, native detail reads | A journal link alone does not carry an allocated remainder. Coordinate financial mutations with allocations and revisions. |
| `budgets`, `budget-limits` | Period limits, reset behavior and native expense totals | Distinguish expiring ordinary spending from mandatory commitments; account for refunds and corrections. |
| `bills`, `recurrences`, rules | Labels, candidate associations and supported date calculations | A paid flag is not an allocation. Triggering a recurrence posts money. Expand dates read-only; never use a capped preview as a complete schedule. |
| `summary`, dated account reads | Individual totals and independent cross-checks | Separate reads cannot promise one revision or identify all outstanding items. |
| Experimental `GET/POST payables` | Atomic invoice applications, source receipts, reversible debit review and explicit deposit linkage | Fixed horizon, aggregate balances, separate native writes, exact matching and incomplete input restrictions prevent direct adoption. |

**Minimal extension:** evolve the experimental read into `GET /api/v1/financial-snapshot?as_of=YYYY-MM-DD&through=YYYY-MM-DD[&revision=…]`. Evolve the experimental write into `POST /api/v1/commitments` for one command or an atomic batch. Names are proposed, not live routes. Use existing resource endpoints where they satisfy the same guarantees. No duplicate CRUD suite, application-specific endpoints, event bus or parallel public compatibility surface for the experiment.

### Read and write contract

- `as_of` is the household-local cutoff including posted activity through that date; `through` is inclusive. Include open arrears before the window once, current-day open items, known future movements not in opening balances and distinct unresolved missed income. No implicit horizon cap. Return an explicit range error rather than a truncated success. Retain later contractual terms separately from in-range cash requirements.
- Return `revision`, `as_of`, `through`, `timezone`, `accounts`, `occurrences`, `spending_periods`, `agreements`, `allocations`, `review` and `incomplete`. Include stable IDs, signed account balances, positive amounts owed, explicit flow direction, currency and integer minor units. For each account return reconciliation cutoff, opening basis, intervening movement references and resulting position. Mark actuals already reflected. Each dated item identifies its original cycle, funding account if known, remaining amount, status, source, applicable terms and replacement links. Flag mutually exclusive disputed flows so they cannot be summed as independent commitments. Unknowns retain null fact values and separately identified arithmetic defaults.
- Omit `revision` for latest. A supplied revision pins **all** data, not just receipts. Return an explicit unavailable-history error for an inaccessible historical version, never today’s data. A later correction to an old date changes the latest view, not archived views.
- Writes carry `request_id`, `expected_revision`, typed `commands[]` and the reviewed evidence version when applicable. Authenticate and authorize before replay. Same scoped request and payload returns the original receipt; conflicting reuse or stale state returns 409. Validate amounts, ownership, dates, roles, units and allocation bounds; invalid input returns 422 with command index and field. Missing optional facts are valid. Return previous/new revision, changed IDs, effective dates, unresolved items and receipt references. Unchanged reimports are no-ops. Never leak foreign IDs.
- Clients must be able to identify and retrieve intervening household revisions without assuming a numbering scheme. Publish the schema and runnable examples with each increment. Commit each batch atomically, including native posting and known allocation. Do not require two client writes.

## 1 · Account, bill and payment in one consistent view

Start from a clean fork branch. Trace a native invoice and settlement through Firefly’s validation, repositories and journal readback. Add only missing occurrence, allocation, receipt and revision information, referencing native identities. Prefer additive migrations where storage is needed. Initialize the physical wallet once, including on repeated setup. Support unknown amounts and incomplete funding details before requiring balanced posting data.

Each material batch advances the household revision once. Check replay, stale state, references and allocation bounds at commit. A concurrent reader sees the complete before or after state, never a mixture. Snapshot GET does not write. Recover the prior view after backdating, replacement or deletion, even when nobody read it at the time. First inspect what Firefly retains and where it commits changes. Capture only the missing history. No particular lock, storage model or copy of every native entity is required.

Trace account, transaction, budget, import, rule, recurring job, UI and API writers to their native mutation points. Extend shared points where necessary so every material write participates in revision tracking without forcing all callers through the commitments endpoint. Cover corrections, closures, balance checkpoints and deletes. Ensure native scheduled posting and expectation expansion cannot duplicate a movement. An extension event cursor alone misses native edits. If a writer can change the books without advancing the revision, the stage fails acceptance. That failure does not authorize disabling the writer.

**Accept over HTTP:** $500 checking, $90 estimate → $82 invoice → $30 payment leaves $470 and $52 due. Matching import adds no journal. Correct to $40, leaving $42 due. Add another $48 invoice and apply one $90 payment across both: $370 checking, zero debt, $130 consumption, no repayment expense. A fresh client can explain every amount. Save a bill with unknown amount; it remains visible without a fake journal. Deny a foreign household. For a separate $100 account, backdate a $35 expense between reads of the same date: $100 at the old revision, $65 now. Reject a stale edit. Repeat with two changes between reads and recover the intermediate revision.

## 2 · Reconcile income and payments without double posting

Use the same movement operation for manual and imported facts. Store provider/account/source identity separately from request IDs. Correlate pending → posted, revised, removed and restored observations. Prefer a verified source or receipt link; otherwise check account, direction, amount, counterparty and cycle against all competing candidates. Do not break ties by insertion order. Where a new movement is certain but the cycle is not, post it once and expose the contested occurrence and reason. Where even movement identity is ambiguous, hold the observation for review. Return candidates and current links independently of historical retries.

Support direct fulfillment, partial and split allocations, confirmation, release, reassignment, reversal and explicit full replacement. Validate the current evidence and target versions. A corrected or withdrawn observation must not silently reverse an independent manual payment. Give clients a repair path even after native drift. Never let an obsolete match block unrelated reads.

**Accept:** automatically reconcile an unambiguous duplicate import without a caller-supplied payment ID. Two indistinguishable payments require review. Release, revise, withdraw and restore evidence without changing cash. On a $200 payday with $70 received and $120 rent, confirmed replacement leaves one $70 deposit, no second $200 and $50 uncovered; explicitly partial receipt instead leaves $130 expected. Link a $260 late deposit to January’s $410 without changing February. Reject reuse against another month; unlink and relink without another deposit. Race a read against a known match: only the complete before or after state may appear. A raw ambiguous observation must never look like confirmed extra income.

## 3 · Complete schedules and spending across instruments

Generalize the initial monthly occurrence expansion to the PRD cadences. Key cycles by rule and original local anchor. Separate edits to one cycle from prospective changes. Expand from the relevant anchor or last resolved cycle, not application wall time. Reuse native budget totals for eligible purchases, exclude settlements, and reconcile linked refunds and corrections by original period. Derive credit positions per instrument, not as pooled cash.

**Accept:** January 31 clips to February 28 and returns to March 31; include day 90 but not day 91 in a 90-day request. Move one payday and retain the next anchor. Keep an overdue item once across successive windows. Against $100 weekly groceries, $20 checking and $60 card leave $20 expected, $60 more debt and $60 less available credit. A repayment consumes no groceries. Correct a purchase, refund within the week and again in a separate closed-period case. Check $20-only and $120-spent weeks both reset to $100, with no carry or invented income.

## 4 · Record contractual choices without choosing for the client

Attach effective-dated card, loan, advance and installment terms to native accounts and obligations. Model statement balances, grace, rates, fee triggers, caps, minimums, allocation order, due windows and conditional alternatives separately from active commitments. Record known charges once. For calculated charges require the stated basis, rate period, precision and rounding rule; distinguish estimates from assessed amounts. Preserve unsupported clauses and unknowns. Confirm arrangements atomically against the covered cycle and expose remaining principal and all future installments.

**Accept:** an unconfirmed proposal leaves $600 rent due. A confirmed replacement of two $300 installments plus a separate $10 fee yields $610, not another $600. Check a partial arrangement, uneven installments with an upfront amount and a final date beyond the read window. On $250 principal with a stated 2% single-period charge, a $3 fee and a $50 payment, reconcile $5 interest and $208 total remaining. Reject alternatives violating a coupled total. Never infer zero APR or guaranteed available credit.

## 5 · Qualify the integrated release

Use synthetic data throughout development. Apply isolation, secret redaction and secure connections from the first stage. Before real records, require encrypted live data, temporary storage and backups, keys outside the data volume, restricted access and a tested independent off-host restore. Verify a copied disk cannot be read without its key. Restore the database, attachments, configuration and authentication keys on a fresh host; test wrong keys and tampering. Document key rotation, export, retention, recovery and upgrade steps. Preserve license notices and make matching source and build instructions accessible to remote users.

Run the complete candidate on PostgreSQL with independent HTTP workers: race identical retries, competing allocations, stale corrections, permitted native edits and reads. Inject failure after journal creation, verify rollback of every effect, then retry once. Confirm another household can progress. Repeat the lifecycle on SQLite if supported. Rehearse a populated upgrade containing a real schema change, verify identities and balances, and preserve successor writes on recovery. A clean patch between 6.7.19 and 6.7.20 did not exercise new schema conversion.

**Accept:** from a fresh install, an independent client uses only published HTTP to run six months of mixed manual and imported activity plus previously unseen stressed households. Compare every checkpoint to independently specified positions, obligations, spend, credit, conflicts and earlier revisions. Block release on lost or duplicated money, stale acceptance, cross-household access, irrecoverable history or a required fact absent from the response. No production migration is part of this plan.
