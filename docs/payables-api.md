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
