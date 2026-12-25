# Payment observations

Use `observations.sql` for a new table or apply `payment-evidence.sql` to an existing PostgreSQL table. POST authenticated JSON to `/api/v1/observations` with the current `If-Match` revision and a new `Idempotency-Key` per event. Retry with the same key and body.

```json
{"reference":"start-1","account":4,"date":"2026-03-01","name":"Water","cents":-2500,"status":"initiated","splits":[{"bill":7,"date":"2026-03-05","cents":2500}]}
```

Use the observation date for the event and each split date for the bill occurrence. Positive integer splits must total the debit and identify distinct active USD bill occurrences on that account.

- `initiated` records a reported payment, not a journal or settlement.
- `pending` uses a new reference and `pending_reference: "start-1"`. Omit splits to carry them forward or repeat them. A pending observation may also start with explicit splits and no predecessor. Neither stage posts funds.
- `posted` uses another new reference, points `pending_reference` at the pending row and must repeat the same ordered splits. Only this stage matches or creates a journal and applies allocations.
- `removed` uses the current reference and unchanged account and amount. Splits may be omitted. This cancels open evidence or invokes normal posting reversal checks; it does not reopen earlier stages.

Each successor keeps the same account and signed cents. The predecessor remains visible as `removed` and cannot be replaced twice. Ordinary pending observations without splits or a predecessor remain supported.

Apply the migration before lifecycle writes, including on installations with the earlier status constraint. The nullable prior_stage is omitted when absent; older removals are not backfilled. A removed row retains the preceding status and date in prior_stage. Its end is replacement (follow the successor reference for the boundary), release (the removal date), or correction (the original standalone unsplit pending entry was erroneous). Send removal=correction explicitly for that last case. Use a new reference for a successor. A superseded reference cannot be inserted late or reused (422); retry identical deliveries with the original idempotency key. A missing predecessor is not inferred. Dates must not run backwards. Read back the pinned result.

On removal, `prior_stage.journal` and `prior_stage.created_journal` identify the original link and its origin when present. These are historical metadata, not a current association. Verify the journal still exists by ID on the requested revision. Existing rows are not backfilled. A release or correction ends the reference. An independent later posting needs its own reference without that predecessor. A replaced stage may still be referenced by its original successor. Retry an identical delivery with its original idempotency key.
