# Native financial evidence — second Fly patch

This patch records source assertions, not a financial snapshot or a projected
world. It is not yet a claim of full Contract 05 conformance. See the notebook
for the precise remaining blockers and unexecuted runtime checks.

## Recording and correction

Install `2027_01_01_000002_create_solvant_finance.php` after the staged history
migration, in the parent's disposable instance. Existing authentication and the
native `If-Match`, UUID `Idempotency-Key` and offset `Effective-At` headers apply.
Enroll through `status-context` first.

`POST /api/v1/financial-records` accepts one native change:

```json
{
  "key": "utility-payable",
  "kind": "payable",
  "reference": "Synthetic creditor statement, occurrence January 5",
  "replaces": 0,
  "facts": {
    "bill": 7,
    "payer": 1,
    "creditor": "utility",
    "face_cents": 6000,
    "outstanding_cents": 6000,
    "binding": "actual",
    "status": "open",
    "fulfillment": "complete",
    "due_at": "2027-01-05T12:00:00Z",
    "boundary": "closed"
  }
}
```

The account, bill and creditor must already exist, or the creditor must be
created in the same native batch. The sample IDs are placeholders for actual
native IDs. A batch is `{"changes":[change,...]}`, with 1–100 distinct native
keys. Batches permit an atomic correction of settlement history and its matching
grant-use history. They contain the same native commands as single writes;
wire collections, wire aliases, computed alternatives and continuation data are
not accepted.

`replaces: 0` creates a key. A correction supplies its exact prior version and
complete replacement facts. It appends a storage row; previous rows remain.
Changing the record kind is rejected. Sources retain an acyclic `supersedes`
chain without exporting record clocks. These corrections do not post journals,
return cash, consume permissions or invoke a provider. The receipted response
remains the ledger revision; read `GET /api/v1/ledger` for native record versions.
Saved status revisions retain their saved bytes under the staged history path.

A correction replaces an assertion about the same financial identity. A genuine
new instrument term version needs a new key and its actual effective interval;
a correction is not a contractual amendment. General overlapping historical
fulfillment-policy versions remain unsupported. Do not edit a locked policy to
model an amendment.

## Native kinds

| Kind | Recorded meaning |
| --- | --- |
| `party` | Creditor name and aliases. Wire party identity is native-owned; the name is retained in source scope and aliases in bill accounting. |
| `payable` | Actual or potential bill obligation, source account, creditor, original face, reported outstanding amount, status, deadline/boundary, optional commitment, and explicit fulfillment criterion. `attempt` binds a detached observation to this claim instead of manufacturing another movement. |
| `payment_right` | One immediate bill-payment right with explicit `from`, inclusive `until`, floor and partial permission (`allowed`, `forbidden`, `unknown`). Both competing bills can have their own rights against the same bank. |
| `debt` | Liability account, payer, creditor, face and current principal. Requires the matching confirmed native position, amount and payer. Repayment uses an explicit settlement policy; no raw legacy contract JSON is interpreted. |
| `schedule` | Fixed native installment members and optional submission/posting/recognition allocation order. Members refer to one claim, not additional principal. |
| `funding` | Debt-to-bill occurrence linkage, amount, settlement date, planned/confirmed/reconciled state, permission, principal inclusion and debt-schedule prerequisites. It does not create cash or borrowing rights. |
| `debit_basis` | A detached debit's inclusion/exclusion/unknown against one confirmed position reference. The write saves exact observation and position images. Changed images invalidate the inclusion assertion and produce a conflict gap. |
| `joint_domain` | Documented linked status outcomes for unresolved native observations, without alternative balances. Optional `disclose_at`; omit it when a paid-disclosure policy controls observation. |
| `action` | An identified draw, inquiry or reserve operation on a native holding. Definition alone is not permission. Reserve creates a self-claim rather than external debt. |
| `policy` | Closed, typed P1–P8 terms with native references: grant/permission, counter, settle, fee, accrual, instruction, pool, disclosure, selfClaim. Histories and instrument purchases remain evidence, never new postings. |
| `stage` | Operative point, phase, time, optional atomic group and explicit successor stages. |
| `lock` | Subject-to-retained-policy linkage. |
| `priority` | An evidenced ordering between two native subjects. |

`policy.facts` has `type` and `terms`. The scalar and nested term fields are the
approved policy vocabulary, with **native reference objects** in reference
slots. For example `{"account":1}`, `{"bill":7}`, `{"bill_payment":7}`,
`{"payable":7}`, `{"debt":"loan-a"}`, `{"debt_payment":"loan-a"}`,
`{"party":"utility"}`, `{"policy":"repay-terms"}`,
`{"action":"inquiry"}`, `{"self_claim":"reserve"}`,
`{"variable":"linked-outcomes"}`, `{"source":"record-key"}`,
`{"household":true}` and `{"external":true}`.
A policy's own ID and evidence come from its native record, not from input.
Nested evidence lists use source reference objects. Local instrument, purchase,
event and parent-event keys stay local; a settlement submission's parent is a
native payment reference. Dates, delays and histories must be supplied explicitly.

The source-backed complete policy form must not be used to claim unknown history
is empty or unknown charges are zero. Missing authority does not become a grant.
Absent material authority and fulfillment are exported as gaps. All supported
term variants have typed storage/translation; semantic admission is narrower
than the complete contract (listed below and in the notebook).

Direct full settlement has one original face. An open partly repaid obligation
uses a P2 settlement policy and principal resource, not a smaller invented full
payment or a second debt. Two one-cent submissions have distinct event IDs;
repeat permission, amount permission and shared count/gross quotas remain
separate. Recorded quota checks include civil-day/rolling windows, independent
carry lots and evidenced rejection consumption. They check past evidence, not
future plans.

## Examples and parent-owned execution

`tests/solvant/financial_writes.json` contains 25 native changes with placeholders:
USD bank 1 reports 10000 cents; bills 7 and 8 require 6000/7000 cents with full-only
rights; bill 9 is the one unresolved 30-cent attempt; liabilities 3 and 4 report
60000/30000 principal. The example includes conditional 3000-cent funding,
repayment grants, a two-use/two-cent counter, two facilities, fees/accrual,
automatic collection, joint observations, paid disclosure and a protected
self-claim. Zero prices and empty histories are **synthetic source facts**, not
application defaults.

The native script creates these accounts, positions, bills and observations,
substitutes their real IDs, and sends the native batch. It records an independent
supported status domain, corrects the quota to one use and then corrects debit
inclusion. It saves exact response bytes and rereads the original revision.
There is no wire upload and no consumer invocation.

Parent commands, inside its authorized disposable runtime (not executed here):

```sh
php tests/solvant/contract.php /root/pair05/wire /tmp/fly-base-unit.json
php tests/solvant/finance.php /root/pair05/wire /tmp/fly-finance-unit.json
python -B tests/solvant/check_export.py /root/pair05/wire /tmp/fly-finance-unit.json
SOLVANT_SYNTHETIC=1 FLY_SYNTHETIC_URL=http://127.0.0.1:8080/api/v1 \
  python -B tests/solvant/native_finance_example.py /tmp/new-fly-finance-example
```

Supply the existing synthetic token in `FLY_SYNTHETIC_TOKEN`. The script requires
an empty household, refuses external hosts and never modifies authentication.
The PHP checks cover source translation, stale inclusion, correction lineage,
record-order invariance, malformed references, duplicate rights, principal
conflicts and two same-instant one-cent uses versus one-use/nonrepeatable
controls. They do not prove that Net executes the permitted futures.

Executed in this clone: Python AST checks, the ten sample policy shape checks
(`check_native_samples.py`), and `git diff --check`. No PHP binary is installed;
no PHP lint/tests, migration, HTTP writes or application exports ran here. No
Docker command, other worker, external action, staging or commit was used.

## Closed daily clearing extension

The isolated clearing increment adds native B/B2 evidence kinds through the same
versioned `financial-records` path. See [the clearing notebook](native-clearing.md)
for actual account/bill/position mapping, closure reconciliation, parent-owned PHP
and native-write checks, and residual limits. The existing kinds and stored rows
are unchanged; arbitrary mixed B/P evidence is not admitted as operative clearing.
