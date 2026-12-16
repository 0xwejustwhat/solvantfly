# Spending and credit

Create budgets and dated limits with native `budgets` and `budget-limits`. Assign `budget_id` on native withdrawals. Correct purchases by editing the native journal. Use native transfers for card repayments. The commitments commands add relationships, not postings:

```json
{"type":"credit","ref":"visa","account_id":12,"limit":100000,"reported_available":90000}
{"type":"refund","ref":"return-1","purchase_id":31,"journal_id":44}
```

IDs are positive native integers; money uses household integer minor units. `credit` identifies a credit instrument (negative signed balance means debt); limit and reported availability are independently nullable and optional. Reuse its ref to replace terms. `refund` links a posted deposit to a budgeted withdrawal; post the money via native transactions first. Use one ref per deposit.

Snapshot `spending_periods[]`: `id` (limit), `budget_id`, `name`, `start`, `end` inclusive, `expected`, `gross`, `refunded`, `spent` (net), `remaining`, `variance` (spent minus expected), `expired`, `journal_ids`. `credit[]`: `ref`, `account_id`, `balance`, `debt`, `limit`, `available` (calculated, not guaranteed), `reported_available`. `refunds[]` identifies both journals and whether the credit restored allowance. No carry between limits or adjustment of account balances by this adapter.
