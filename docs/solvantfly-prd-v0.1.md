# SolvantFly · Product requirements v0.1

Proposed release scope · [Implementation plan](solvantfly-implementation-plan-v0.1.md)

## Architectural requirements

**SolvantFly extends Firefly III. Firefly remains the accounting engine.** Financial correctness, preservation of native accounting authority and practical upstream upgrades are all release requirements. Correct numbers from a replacement ledger do not qualify.

Firefly owns account management and ownership, transaction validation, creation, modification and reversal, double-entry journals, account balances, liability accounting, budget consumption, authentication and authorization. SolvantFly adds missing relationships and rules. For example, Firefly records a debt payment; SolvantFly identifies which invoices it satisfies. An allocation is not a second debt balance.

Reuse existing behavior first, then configure it, extend it or make a focused upstream-code change. Prefer a small native patch over a workaround that duplicates the subsystem. If these requirements conflict, stop the affected work and present the demonstrated limitation and alternatives to the project owner. Replacing a native responsibility requires explicit architectural approval before implementation.

## What the product does

A household or an application acting for it can answer **what do we have, what do we owe, what do we still expect, and why?** A bank transaction changes the books once. A related payment reduces the right obligation. A corrected paycheck changes that payday, not every future one. A client can retrieve the whole answer at a single revision without understanding the database.

SolvantFly is a self-hostable, API-first derivative of Firefly III. It must work with manual records alone, with imported observations, or with both. No bank, external decision service, AI model or new UI is required. It records facts, estimates, confirmed arrangements and permitted alternatives. It does not choose a strategy, simulate purchases, forecast cash lows, initiate payments or change an agreement on the household’s behalf.

## Household workflows

### Start with what is known

Create a household with one physical **Cash on hand** account at zero. Do not equate missing bank balances with that wallet. Allow a single estimated bill without a connected account or completed creditor profile. Preserve known details when amount, date, payee or funding source is absent. Return undated items separately rather than dropping them or inventing deadlines.

Record each account’s currency, type, reconciled balance and cutoff, later posted movements and resulting position. Keep a reported balance distinct from an accepted reconciliation. Mapping accounts alone never changes money. Reconciliation explains any adjustment; a backdated change covered by a checkpoint must not be added again. Surface discrepancies for review. Closing an account does not cancel its commitments.

Use exact money with currency and scale. Distinguish reported, confirmed, estimated, derived and unknown values; include source and effective time. Expose a zero contribution for missing amounts in arithmetic without turning unknown into confirmed zero, free borrowing or usable credit. Keep unsupported currencies separate; never silently convert or sum them.

### Follow an expectation through settlement

- Support one-off, weekly, fortnightly, monthly, twice-monthly and explicit irregular dates. Generate requested dates without posting journals. Preserve the household time zone and original cycle anchor: January 31 → February 28 → March 31 in 2026. A moved occurrence retains its identity. A series edit has an explicit start; one exception never edits future cycles.
- Keep payee, agreement, rule, occurrence, invoice, journal and allocation distinct. Preserve original deadline, selected date, initiation, settlement and posting where known. Distinguish essential or required amounts from ordinary discretionary spending.
- An estimate is not booked debt. A recognized invoice replaces only its covered estimate and may establish a liability. A direct payment can satisfy an expectation without an invoice. A due date, a matching merchant or a reconciliation flag alone cannot settle it.
- Accept partial and split payments in either direction. Keep unmet required amounts open past the deadline until satisfied or explicitly released with a reason. Keep missed income visible for review without silently moving it to today. Distinguish an installment received from a confirmed full replacement of a different amount.
- Ending a series stops future generation, not existing arrears. An accepted arrangement supersedes only the covered amount. A proposal does nothing. Return replacement installments, residual obligations and fees without duplicating principal.

### Explain spending and credit

A period expectation describes anticipated spending, not a transaction limit. Debit, cash and card purchases consume it once across instruments. A card purchase increases debt and reduces available credit, not checking. Repayment reduces funds and debt, not the allowance again. Transfers have two account effects, not new earnings or spending.

Return the period, expected amount, qualifying net purchases, positive remainder and variance. Record overspending in full. Unused ordinary spending expires; it is not debt, income or next period’s allowance. Corrected purchases affect their original period. Distinguish a correction from a later refund: link the credit to the purchase, move money on the refund date, restore allowance only within the still-open original period, never create a new allowance after expiry. Flag uncertain attribution instead of guessing.

Represent cards, loans, advances and installment agreements with distinct balances and terms. Include principal, posted interest, fees, limits, reported versus calculated availability, statement dates and balances, minimums, grace conditions, rates and their effective intervals, allocation order and known payment consequences. Identify required, optional and currently selected terms, including coupled date/amount restrictions. Retain all installments, including upfront, uneven and beyond-window amounts. A minimum and the full statement balance are not two independent bills. Preserve unknown or unsupported terms explicitly alongside supported amounts.

### Resolve exceptions, not every transaction

Use stable source identities and revisions. Reimport of the same observation must not repost a movement. Match automatically when evidence uniquely establishes a safe link; return competing candidates and reasons otherwise. A changed amount is not proof of full satisfaction. Keep pending evidence separate from booked money. Never silently turn a possible duplicate into a second payment or present disputed income as an additional certain deposit.

Clients can inspect, confirm, release, split, reassign, correct, withdraw and restore links and evidence. Removing evidence does not erase an independently recorded payment. Reversing a payment reopens affected amounts. Corrected evidence invalidates stale decisions; it does not rewrite the standing expectation. Preserve both the original receipt and the current result.

## What a client can rely on

One authenticated, non-mutating read returns per-account positions, due and overdue items, income, current spending remainders, credit and agreements, allocations, unresolved evidence, sources and missing facts. Include the requested dates and one household revision covering all of them. Separate informational totals from dated movements. A client must be able to distinguish an obligation from its related balance and payments without joining changing account reads. For example, an $82 invoice with $30 paid contributes a single $52 open item, even if the balance sheet also shows $52 owed.

A client can request the state **as known at a revision** or the **latest corrected state effective on a date**. They are different questions. Preserve material revisions, including intervening changes nobody read. Reads, retries and the passage of time do not create postings. A stale write cannot override a newer decision. Failed batches leave no partial movement, allocation or revision.

Require authenticated household isolation, least privilege, encrypted transport and storage including backups, protected keys, redacted logs, export and tested recovery. Preserve upstream license and notices, publish corresponding source for the running modified version and document standalone installation, API use, upgrades and recovery. No internal renaming or visual redesign is required.

## Release acceptance

A fresh installation must support all workflows through documented authenticated HTTP, without database access by clients. Use synthetic households with independent expected values. Check native balances, exact journals, open amounts, identity and prior revisions after each correction, not just totals at the end. The [delivery stages](solvantfly-implementation-plan-v0.1.md) define the numerical cases and failure conditions. A correct balance with an unexplained duplicate, missing obligation or irreversible match is a failure.
