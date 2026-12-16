# Contract facts

Send flat commands under the normal request/revision boundary. Use a unique `ref` per fact. Dates are local ISO days, money integer minor units in the schedule currency. Example commands (after saving an outgoing schedule `rent`):

```json
[
  {"type":"arrangement","ref":"split","occurrence":"rent@2026-01-01","status":"proposed","covered":60000,"installments":[{"date":"2026-01-02","amount":30000},{"date":"2026-02-02","amount":30000}],"fee":{"date":"2026-01-02","amount":1000}},
  {"type":"confirm_arrangement","ref":"split"}
]
```

Alternatively send `status: confirmed` directly. Only confirmation replaces covered principal. Installments must sum exactly to covered; optional fee is separate. Confirmation takes only the saved proposal ref and must persist all returned facts together. One-off schedules use `<ref>-part-0`, `<ref>-part-1`, etc., and `<ref>-fee`. Allocate against their ordinary occurrence IDs. Render schedules first. `agreements` retains all rows beyond `through`; only sum `remaining` on dated occurrences, not agreement totals. `replaced_by` links the original to confirmed arrangements.

`agreement` takes `product` (`card`, `loan`, `advance`, `installment`), an outgoing `schedule` ref and/or owned native `account_id`, inclusive `effective_from` and optional inclusive `effective_to`. Use a new ref per interval. `active` uses `as_of`; `agreement_refs` use original cycle dates. Optional nonnegative integer fields: `principal`, `posted_interest`, `fees`, `limit`, `reported_available`, `calculated_available`, `minimum`, `statement_balance`, `apr_bps`, `fee_cap`. Missing values remain null. `statement_date`, `earliest`, `latest` are dates. Grace conditions, allocation order, triggers and unsupported clauses are descriptive only. The schedule remains the selected obligation. An `alternatives` list describes choices, e.g. `[{"total":25000,"condition":"requires approval","earliest":"2026-01-01","latest":"2026-02-01","installments":[{"date":"2026-01-01","amount":5000},{"date":"2026-02-01","amount":20000}]}]`. Each option must balance and respect its own window. No option initiates an arrangement.

`charge` records an additional `interest` or `fee` against an outgoing cycle. Do not include an embedded amount again. `estimated` is informational; `assessed` creates `<ref>-charge` once. Supply either positive `amount` or a calculation with positive integer basis and rate in basis points for one period, minor-unit precision and `half_up`, `up` or `down` rounding. No automatic accrual. Examples after saving `card`:

```json
[
  {"type":"agreement","ref":"cardJan","schedule":"card","product":"card","effective_from":"2026-01-01","statement_balance":25000,"minimum":5000,"apr_bps":null},
  {"type":"charge","ref":"interestJan","occurrence":"card@2026-01-31","category":"interest","status":"assessed","date":"2026-01-31","calculation":{"basis":25000,"rate_bps":200,"period":"single","precision":"minor","rounding":"half_up"}},
  {"type":"charge","ref":"feeJan","occurrence":"card@2026-01-31","category":"fee","status":"assessed","date":"2026-01-31","amount":300}
]
```
