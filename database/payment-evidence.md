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
