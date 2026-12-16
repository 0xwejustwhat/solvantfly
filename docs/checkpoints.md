# Account balance checkpoints

Use `POST /api/v1/commitments` with the usual `expected_revision`, unique `request_id` and `commands`. Example commands (independent evidence, not a required pair):

```json
[
  {"type":"report_balance","ref":"bank-jan","account_id":12,"cutoff":"2026-01-31","balance":49000,"source":"Bank feed"},
  {"type":"reconcile_balance","ref":"checked-jan","account_id":12,"cutoff":"2026-01-31","balance":50000,"source":"Corrected January statement"}
]
```

All fields required. Use signed integer minor units in the household currency, inclusive end-of-day dates, and a nonblank source (up to 500 bytes). One reference per account, kind and cutoff. Correct it by resubmitting the same identity with updated evidence at a fresh revision. Earlier revisions retain the prior evidence.

A report is an observation, even if it matches. Acceptance checks the dated Firefly Steam balance under the batch lock; a mismatch rejects the batch (409). Investigate missing or incorrect entries in Firefly, document any real correction there and cite it in the source before retrying. Neither command posts an adjustment, changes native reconciliation flags or settles commitments.

`GET /api/v1/financial-snapshot` shows `accounts[].checkpoints` through `as_of`, with the latest `reported_balance` / `reported_cutoff` and `reconciled_balance` / `reconciliation_cutoff` separately (null when absent). Each comparison uses the requested revision. `difference` is native at cutoff minus recorded balance. A nonzero difference appears in `review` as `reported_balance_mismatch` or `reconciliation_changed`; restoring agreement clears it. An independent report is not overwritten by acceptance.

With a reconciliation, `opening_basis` is `native_at_cutoff`: `opening` is the native position at the latest accepted cutoff, not necessarily the historical accepted amount. `movement_ids` includes only subsequent journals through `as_of`. The signed effects of these journals plus `opening` explain the native `balance`. Never add a discrepancy or a covered journal again. Without reconciliation the normal native virtual opening and movement list remain unchanged.

Run `python3 tests/financial/run.py test_checkpoint` with Docker for disposable authenticated HTTP checks.
