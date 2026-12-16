# Settlement commands

Inside the revision-checked command batch. All commands take `type` and a household-unique string `ref` (reuse for mutations). Dates are YYYY-MM-DD. Movement fields: `source_id`, `destination_id`, `amount` (positive integer minor units), `date`, `description`, optional `budget_id`, optional `posting` (withdrawal by default; deposit for income, transfer for transfers).

- `invoice`: movement from liability to expense, `due`, optional `occurrence_id` (schedule@original-date) and `account_id` (paying account). Target the invoice by its ref.
- `payment`: movement plus `allocations` list of `{target,amount,full?}`. Target is invoice ref or original occurrence ID. `full:true` confirms a replacement amount, not a partial payment. Empty list leaves movement for review.
- `correct_payment`: same as payment with existing ref. `reverse_payment`: existing ref only. `allocate`: existing payment ref and replacement `allocations` (empty unlinks). `link_payment`: new ref, existing `journal_id`, `allocations`.
- `observe`: movement plus `provider`, `source` (stable provider event key), `version` (positive increasing integer), `status` (pending, posted, withdrawn). Keep ref and identity across corrections and restores. No cash effect. Exact unique posted matches link automatically on first posting; ambiguous cases require review.
- `review`: observation ref, current `version`, `action` (release, confirm or post). Confirm requires `journal_id`; post requires a fresh `payment_ref` and `allocations`, and explicitly establishes a distinct new movement. Release unlinks only evidence.

Example commands:
```json
[
 {"type":"invoice","ref":"inv","occurrence_id":"bill@2026-01-01","source_id":3,"destination_id":4,"amount":8200,"date":"2026-01-01","due":"2026-01-10","description":"Power","budget_id":1},
 {"type":"payment","ref":"p","source_id":1,"destination_id":3,"amount":3000,"date":"2026-01-02","description":"Payment","allocations":[{"target":"inv","amount":3000}]},
 {"type":"observe","ref":"bank1","provider":"bank","source":"item1","version":1,"status":"posted","source_id":1,"destination_id":3,"amount":3000,"date":"2026-01-02","description":"Debit"}
]
```
