# Monthly payables API (experimental)

Run `php artisan migrate` on the modified version. Use the normal Firefly III Bearer token and `Accept: application/json`, `Content-Type: application/json`. Both routes require permission to manage transactions in the default user group. No separate service or UI is required.

## POST /api/v1/payables

Send one JSON object per request. Examples in order (replace numeric IDs with your own):

```jsonl
{"source":"power","kind":"expectation","due":"2026-01-15","cents":9000,"checking":1,"liability":3,"expense":4,"budget":1}
{"source":"jan","kind":"invoice","expectation":"power","due":"2026-01-15","date":"2026-01-10","cents":8200}
{"source":"p","kind":"payment","date":"2026-01-12","cents":3000,"applications":{"jan":3000}}
{"source":"feed:7","kind":"observation","date":"2026-01-12","checking":1,"liability":3,"cents":3000}
{"source":"q","kind":"payment","date":"2026-01-12","cents":4000,"applications":{"jan":4000},"replaces":"p"}
{"source":"feb","kind":"invoice","expectation":"power","due":"2026-02-15","date":"2026-02-10","cents":4800}
{"source":"r","kind":"payment","date":"2026-02-12","cents":9000,"applications":{"jan":4200,"feb":4800}}
```

* `source` is a stable caller-supplied event ID unique across kinds in this group (`[a-z][a-z0-9._:-]{0,99}`). Namespace IDs by origin. Use integer IDs and positive integer cents (up to 999999999) in a single two-place primary currency. Dates are YYYY-MM-DD. Do not send extra fields.
* An expectation starts on `due` and repeats monthly from that anchor, clipping at month end. Supply existing active asset, payable Debt and expense accounts and a budget. It does not create journals or budget limits.
* An invoice replaces one occurrence by exact expectation and due date. It posts a budgeted withdrawal from debt to expense. Payment posts one unbudgeted withdrawal from asset to debt. Its 1–50 positive integer applications must exhaust the payment without exceeding any unpaid invoice, within one expectation, not before invoicing. Posting and recording applications share a database transaction. Rules and outgoing creation webhooks are disabled.
* Correct a current payment with a fresh source, `replaces` and the complete replacement. The original native group is removed and a new one posted atomically. Historical receipts remain; they are not current balances. No invoice or schedule revision endpoint.
* An observation never posts or establishes settlement. It records `candidates` by exact date, amount and account pair and `matched` only for a unique, unclaimed payment at submission. Otherwise `matched` is null. A superseded match becomes unresolved; no automatic reassignment.

200 `data` contains the command plus its receipt (currency for expectation; `group_id` and `journal_id` for postings). Retry the identical command with the original source after uncertain delivery: it returns the historical receipt without reposting. 401 unauthenticated, 422 invalid command or allocation, 409 conflicting reuse, stale replacement, duplicate cycle or detected native journal drift. Do not edit managed journals separately. Conflict after external deletion requires manual reconciliation, not resubmission under another key.

## GET /api/v1/payables?as_of=2026-01-12

Read-only `data`: `as_of`, `checking_cents` and `debt_cents` (positive owed) from native legs through that day across distinct configured accounts, `occurrences` (expectation ID, invoice ID or null, due, remaining_cents), `events` (all receipts including superseded events), `unresolved` (observation IDs). Includes overdue and open items through day +89 inclusive, not zero balances. Do not add liability balance to open invoices: they describe the same debt. This is a date cut of current corrected facts, not a stored historical forecast. History and review status are not date-filtered. Intended for small ledgers; no pagination, mixed currency, or concurrent external journal editing support. Rolling back the migration drops application history without undoing native postings.

## Applying an existing deposit

POST an explicit full replacement for one scheduled income occurrence. `due` is the original occurrence, `date` and `cents` the actual deposit. Use the existing transaction group and journal IDs as JSON integers. Neither command moves money.

```jsonl
{"source":"match:1","kind":"receipt","schedule":"salary","due":"2026-01-31","date":"2026-02-02","cents":26000,"native_group":5,"native_journal":5}
{"source":"undo:1","kind":"unlink","link":"match:1"}
```

Only one active claim per journal and occurrence. Requires an owned single journal with matching signed legs, currency, date and no budget. A receipt suppresses only that due date from the posting date onward. Unlink reopens the occurrence without removing the deposit; use a fresh source to relink. Active links are receipts not targeted by an unlink. Native drift can block reads with 409; unlink the stale receipt by source. Posting and linking separately leaves an intermediate unreconciled state. No automatic discovery, partial receipts or protection against concurrent native edits.

## Reviewing debit evidence

Use the same POST and GET. `events` preserves original commands and receipts; never infer current links by reading an old `matched` or retry response. GET `evidence` lists one row per original observation, with its stable `observation` source, latest `head` (initially that source), last debit fields, `removed`, current `matched` payment source or null and current `candidates`. Candidates include claimed payments; only one observation can claim each payment. `unresolved` lists live unmatched observation sources. This review is current even for earlier `as_of` dates.

Example after the payment correction above, with each `previous` copied from the preceding head:

```jsonl
{"source":"edit:1","kind":"revision","observation":"feed:7","previous":"feed:7","date":"2026-01-12","checking":1,"liability":3,"cents":4000}
{"source":"link:1","kind":"confirmation","observation":"feed:7","previous":"edit:1","payment":"q"}
{"source":"undo:1","kind":"release","observation":"feed:7","previous":"link:1"}
{"source":"drop:1","kind":"removal","observation":"feed:7","previous":"undo:1"}
{"source":"back:1","kind":"revision","observation":"feed:7","previous":"drop:1","date":"2026-01-12","checking":1,"liability":3,"cents":4000}
```

* Each successful command returns the recorded command and advances the head to its fresh `source`. Stale head, missing observation, unavailable target or invalid transition: 409; reload before deciding again. Identical retries return historical success without advancing anything.
* `confirmation` selects or switches to an unclaimed current exact candidate. `release` clears a live match. Payment replacement invalidates the old link without advancing the observation head. A new confirmation must name the active payment, even if its amount and date did not change.
* `removal` withdraws a live observation and frees its claim; the row remains visible but has no candidates. `revision` supplies all debit fields and clears any claim, including when restoring removed evidence. Only initial observation submission can auto-match. Never use a fresh observation ID for a revision.
* None of these commands posts, reverses or reallocates money. They refer only to managed invoice payments, not arbitrary journals or scheduled executions. A provider adapter must map stable identities and explicit deletion notices; missing rows alone do nothing.

## Additional registration and scheduled posting commands

Use the same routes, IDs, currency and source/retry rules. No additional migration. Examples (independent IDs):

```jsonl
{"source":"wallet","kind":"cash","account":5}
{"source":"line","kind":"credit","account":6,"cents":200000}
{"source":"weekly","kind":"spending","budget":7,"due":"2026-01-05"}
{"source":"pay","kind":"schedule","checking":1,"counterparty":8,"due":"2026-01-02","cadence":"fortnightly","cents":90000}
{"source":"receipt","kind":"execution","schedule":"pay","date":"2026-01-02","cents":90000}
{"source":"repay","kind":"schedule","checking":1,"counterparty":9,"due":"2026-01-25","cadence":"monthly","count":3,"cents":6000}
```

* `cash` identifies a physical wallet represented by a non-card asset; `credit` identifies a `ccAsset` and its limit. Register once per account. Keep these separate from checking. The limit is informational, not enforced. Set opening balances through the native accounts API. Snapshot `cash_cents` is separate from checking; `card_debt_cents` is the negative of signed registered card balances; `available_credit_cents` is total registered limits minus that debt, without clamping. Missing registrations contribute zero. Checking includes each distinct checking ID from schedules and expectations once. `debt_cents` still covers **only** liability accounts named by expectations, not all financing.
* `spending` registers an existing active weekly **reset** auto-budget. `due` here is the first Monday. Use a separate budget from invoice budgets. Snapshot `spending` lists unexpired weeks ending within the window, Sunday `due`, current rule `limit_cents`, native budget withdrawals through the cut (`spent_cents`) and nonnegative `remaining_cents`. No rollover. Does not create limits, run cron or honor per-week limit overrides. Assumes no advance postings, refunds, or foreign currencies. Changing the native rule affects later reads, including reads with earlier dates.
* `schedule` records a fixed series, not a journal. `due` anchors `monthly` (month-end clipping) or `fortnightly` (14 days); optional integer `count` 1–1200, otherwise ongoing. Use a non-card asset for checking. `counterparty` determines receipt `posting`: revenue → deposit into checking; expense or Debt → withdrawal from checking; card asset → transfer from checking. Use distinct accounts for installment debt and invoice payables. Do not configure parallel native recurrences. This endpoint neither derives terms from account metadata nor stops payments based on account balances.
* `execution` confirms one exact scheduled date and amount, atomically posting a native unbudgeted journal and recording its IDs. Use one source per execution. Another source for an already executed date conflicts. No partial, shifted or replacement execution. Standalone native journals do not close schedules. Snapshot `income` contains open deposits (`schedule`, `due`, `cents`); `occurrences` additionally contains open scheduled debits (`schedule`, `due`, `remaining_cents`). Both include missed dates and run through day +89. Executions after the cut do not consume earlier rows. Arrays are not necessarily date sorted. This API reports records and open amounts, not future account balances.
