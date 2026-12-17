# SolvantFly development API

Synthetic use only. Based on Firefly III 6.7.20. No separate ledger or bank connection. PostgreSQL required for history; the new endpoints do not support SQLite. Use Firefly's Passport bearer token for an owner or full member in the active default group. Send `Accept: application/json` and `Content-Type: application/json`. Use the native API for accounts, transaction details, budgets and limits.

Bind clients to their expected active group using `user_group_id` (positive decimal query parameter for reads, positive JSON integer in the body only for writes). If omitted the authenticated default applies. Verify the integer `user_group_id` in every snapshot and batch receipt, including replays. The expectation never grants access or switches the active group.

## Initialize and read

Use `BASE` ending in `/api/v1` on a trusted HTTPS host and a protected curl config `$AUTH` containing the authorization header. Disable shell tracing. Do not put tokens in URLs. Use a fresh request ID for each new action and reuse the exact payload on uncertain delivery.

```sh
snapshot="$BASE/financial-snapshot?as_of=2026-01-31&through=2026-04-30"
rev=$(curl -fsS -K "$AUTH" -H 'Accept: application/json' "$snapshot" | jq -er .revision)
body=$(jq -nc --argjson rev "$rev" '{request_id:"initialize-1", expected_revision:$rev, commands:[{type:"wallet"}]}')
curl -fsS -K "$AUTH" -H 'Accept: application/json' --json "$body" "$BASE/commitments"
curl -fsS -K "$AUTH" -H 'Accept: application/json' "$snapshot&revision=$rev"
```

Initialize the wallet explicitly once during household setup. GET never initializes an account. `as_of` and `through` are inclusive native dates in the configured installation timezone. `revision` is an optional integer from `revisions`; do not increment it locally. Unavailable versions fail rather than falling back to latest. Pin the installation timezone, primary currency and precision throughout the history. Use a single two-decimal currency. No FX conversion.

The snapshot is a JSON object, not a paginated list. Signed `accounts[].balance` is in minor units. `opening` is the native virtual balance; opening journals are movements, not another starting amount. `movement_ids` reference `journals[].id`; native transaction group IDs are separate. A reconciled leg alone is not a dated account checkpoint. `future_movements` is a subset of journals not yet reflected at cutoff. Do not add a liability position to the same invoices, or count informational journal records again as requirements. Inspect `review`, `incomplete` and `undated` before relying on any totals.

## Writes

`POST commitments` takes a request ID (1–100 ASCII letters, digits, dot, colon, underscore or hyphen), `expected_revision` (integer) and ordered `commands` (1–100 objects). Each command has a `type`. Fact references share one household namespace. Response: `request_id`, `previous_revision`, `revision`, `changes` (command index, kind, ref and data). A retry returns the original response, not today's links. Re-read the snapshot for current state. On 409 refresh before making a new decision. On 422 correct the indicated field. A batch commits or rolls back together. No automatic retry of ambiguous posts with a different ID.

For a new `payment` withdrawal allocated to one or more outgoing schedule occurrences, supply **either** an existing `destination_id` **or** `new_payee`, never both (even null). Example command:

```json
{"type":"payment","ref":"first","source_id":1,"new_payee":"City Water","date":"2026-01-31","amount":1000,"description":"Water","allocations":[{"target":"water@2026-01-31","amount":1000}]}
```

`new_payee` explicitly creates an active native expense account in the authenticated group. Use a nonblank string of at most 1024 characters after trimming, without control or format characters. Names changed by native conversion or matching any existing group account (ignoring case and whitespace runs) fail with 422; never guess an ID. Reads and schedule creation do not create payees. The account, verified journal and allocations commit together. The normal payment change returns `data.journal_id`, `data.allocations` and `data.movement` with the numeric `destination_id`, not `new_payee`. Reuse that ID on subsequent payments; for a retry resend the original request unchanged.

- [Balance reports and reconciliation](checkpoints.md)
- [Schedules](schedule.md)
- [Invoices, payments and evidence](settlement.md)
- [Spending](spending.md)
- [Terms and arrangements](agreement.md)
- [Revision storage](history.md)
- [Standalone HTTP tests](../tests/financial/README.md)
