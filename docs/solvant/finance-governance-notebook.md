# Finance governance notebook

Scope: unstaged additions over the approved staged Fly baseline. No index change,
commit, remote action, other clone edit, runtime, migration, Docker or delegate.
History.php, Evidence.php, Export.php, authentication and frozen inputs are unchanged.

## Native write distinctions

Existing `facts` commands remain source corrections: exact `replaces`, complete
replacement facts, appended storage version and source supersession. They do not
constitute contractual amendment authority. Policy family and predecessor identity
cannot change through a correction. The write now records a native `change`
discriminator (`record`, `correction`, `policy_version`, `amendment`). Old rows need
no migration and remain readable.

A future grant, permission, counter, fee or accrual version uses a **new native
key**, `replaces: 0`, and optional `facts.amends` naming its predecessor key.
The predecessor must already end on or before the successor starts; no overlapping
replacement or changed subject is allowed. Only one immediate successor is allowed.
Both policies remain exported. Concurrent independent counters/prices still apply
together; they are not implicitly replacements. New amendments must start strictly
after their write's Effective-At. No earlier terms are shortened automatically.

A `lock` retains its policy key and subject. Both pre-write and candidate locks are
checked, so moving a lock in the same batch cannot enable a rewrite. Governing
facts under the retained policy are immutable. Recorded histories may be corrected
with new source evidence and must still pass financial integrity checks. Retained
P5 version prefixes cannot be rewritten; accepted later account edits may append.
This deliberately does not implement a repair protocol for mistakenly recorded
locked terms. Such a case needs an explicit design, not an implicit unlock.

For an accepted P5 account amendment use the same policy key and expected storage
version with `amendment` **instead of** `facts`:

```json
{
  "key": "automatic-bill",
  "kind": "policy",
  "reference": "Synthetic documented accepted account edit",
  "replaces": 1,
  "amendment": {
    "property": "account",
    "account": 1,
    "edited_at": "2026-12-31T13:00:00Z",
    "attempt": {"outcome": "failed", "requested_cents": 1000}
  }
}
```

Effective-At must equal edited_at. The account must be allowed, edit time within
editUntil inclusive, and the appended operative version follows the previous
version by the contractual delay. `attempt` is source evidence, accepted only for
an immediate collect-on-edit; omit it for delayed or futureOnly edits. Missing
already-due attempt evidence fails admission. A collected result also requires the
matching native payable status in the same batch and actual accounting evidence
through the parent-owned paths; this command never posts money. Delayed attempt
evidence must subsequently be recorded explicitly. Initial activation is never an
edit attempt. These are recorded accepted edits, not an endpoint invoking a bank.

## Integrity and reconciliation

The new helper checks settlement component ownership and units, globally reused
policy event IDs, surrender authority/time, pool-to-settlement ownership,
restoration balances, draw membership versus grants, purchase portions and bounds,
fee/accrual units, inquiry exercise/status, self-claim waiver authority and P5
versions/failures/edit attempts. Existing counter and conservation checks continue.
Multi-operation grants now reconcile each settlement ledger against that operation's
uses, preserving all shared counter history.

`party.facts.creditor_id` can explicitly link an existing native arrangements
creditor. ID, name and aliases must agree. The export retains one creditor identity
and both evidence sources. A typed payable cannot silently replace an existing
creditor with an unlinked same-name party.

An identical typed schedule corroborates the existing claim schedule: keep its ID,
constraints, change permission and recurrence, merge evidence and optional explicit
allocation. Conflicting amounts, statuses, mode or allocation fail admission.
Neither correction nor reconciliation adds a second debt or posts money.

## Checks and parent handoff

Executed here:

```sh
python -B tests/solvant/check_native_samples.py /root/pair05/wire
git diff --check
```

The ten existing policy samples pass shape validation. This is not PHP validation.
No PHP lint or execution was performed; PHP runtime belongs to the parent.

Parent checks:

```sh
php -l app/Solvant/Finance.php
php -l app/Solvant/FinanceGovernance.php
php -l app/Solvant/PolicyIntegrity.php
php -l tests/solvant/finance_governance.php
php tests/solvant/finance_governance.php /root/pair05/wire /tmp/fly-governance.json
python -B tests/solvant/check_export.py /root/pair05/wire /tmp/fly-governance.json
```

The targeted suite includes the prior contract/finance checks, locked correction
versus successor, same-batch lock reassignment, effective account amendments,
missing/mislinked edit attempts, pool ownership/restoration mismatch, inquiry and
waiver controls, multi-operation grant histories, reordered versions, and native
creditor/schedule corroboration. It writes the baseline test export, not an
application-generated export. The parent must additionally run authenticated writes,
rollback/idempotency/version conflicts, future cutoffs and saved-revision rereads.

## Remaining gaps

- General property edits and overlapping historical fulfillment/facility policy
  versions remain unsupported. P5 account amendments are the supported property
  case; no new wire semantics were invented.
- Arbitrary legacy position `contract` JSON and legacy funding-link migration still
  retain their existing unsupported gaps. This patch reconciles identified
  creditors and exact schedules; it does not reinterpret arbitrary prose or clear
  unrelated gaps. Partial/unknown schedule corroboration is not implemented.
- Complete P3/P4 charge-to-journal reconciliation, P2 statement/acknowledgment and
  guarantee verification, rejection/full-amount interactions, and atomic stage-group
  consistency need further work. Current checks are narrower than full Contract 05
  semantic admission. In particular P5 success assertions are not yet independently
  matched to posted journals by this helper.
- Locked pool purchase-history evolution is conservative: changing nested facility
  facts currently requires a separate supported governance design. No silent unlock.
- This patch does not prove producer readiness, runtime correctness or Net
  interoperability. Parent runtime and joint review remain required.
