# Schedule commands

Flat commands. All dates are household-local YYYY-MM-DD. Examples in batch order:

```json
[
  {"type":"schedule","ref":"pay","name":"Payday","direction":"in","anchor":"2026-01-31","cadence":"monthly","amount":41000,"account_id":null},
  {"type":"schedule_exception","ref":"pay","original_date":"2026-02-28","date":"2026-02-27","amount":26000},
  {"type":"schedule_change","ref":"pay","effective_from":"2026-03-01","amount":42000},
  {"type":"schedule_end","ref":"pay","effective_from":"2026-06-01"},
  {"type":"schedule","ref":"power","name":"Power","direction":"out","anchor":null,"amount":null}
]
```

Each returns one `schedule` fact upsert under `ref`. `cadence` defaults to `once`; also `weekly`, `fortnightly`, `monthly`, `twice_monthly` (supply `days` like `[15,31]`), `irregular` (supply `dates` including first anchor). IDs use original dates, e.g. `pay@2026-02-28`. Ending excludes original dates from effective_from onward. Amounts are nonnegative integer minor units of the household currency. Missing amounts remain null; `arithmetic_amount` is the schedule's initial arithmetic input, not a balance after settlement.

- Create requires a new `ref` and `direction`. Only a one-off can omit `anchor`. Optional terms: `name`, `payee`, `source`, `required` (boolean), `amount`, `account_id` (native integer account ID belonging to the group). Irregular dates must increase strictly. Twice-monthly days must increase and the first must precede day 28 so clipping never merges two cycles.
- `schedule_change` patches terms starting with the first original cycle on or after `effective_from`. To date an undated one-off, supply `anchor` equal to `effective_from` on that command. An existing anchor cannot be overwritten. `schedule_exception` patches terms or selects a `date` for one existing `original_date`. Explicit null clears a nullable term. An exception wins over series terms even if the series changes later. To change cadence, end the old rule and create a new ref.
- `render` appends original cycles with selected dates through the inclusive cutoff. Before `asOf`, outflows are `overdue` and inflows `missed_income`; neither status proves settlement. The caller applies allocations and replacements separately. Undated items go to `undated` under the schedule ref, not `occurrences`. `incomplete` lists `{id,missing}` for missing date, amount or account. Render does not post transactions or save snapshots.
