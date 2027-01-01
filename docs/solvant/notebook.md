# Fly implementation notebook — Contract 05 / Wire 04

Status: **partial implementation, not ready for joint acceptance**. No commits,
remote actions, other workers, original-tree writes, authentication changes or
existing-container access were performed. Parent owns historical runs, joint
verification, independent review and delivery.

The approved inputs are read directly from `/root/pair05/wire`. The producer
checks Contract SHA-256
`e949a5dde421faea44c89c78170e16a58593702136a227865a7a867573604300`
and schema SHA-256
`42469286bfeff50b90c7694666a80cb9d3c63f8b43c4632ff775ac57340d021b`.
Set `SOLVANT_WIRE_DIRECTORY` when restoring elsewhere; use the same files.

## First staged patch (retained; extended below)

- Additive migration creates effective native-record versions, context,
  creditor evidence and immutable export pins. It does not update or delete
  existing ledger pins, receipts, records or payment attestations.
- `POST /api/v1/status-context` accepts only household zone and source reference.
  `Effective-At` explicitly dates enrollment of existing records. It cannot
  import a financial snapshot. Subsequent receipted native writes carry
  `Effective-At`; old receipt fingerprints without that header retain their
  original algorithm.
- `GET /api/v1/status?cutoff=<offset instant>` selects the most recent known
  effective version of each native record, using records available at retrieval.
  Equal effective dates use the latest recorded correction. The greatest
  effective date at or before cutoff becomes `householdDate`. Storage clocks
  are not copied into the wire. `?revision=<saved revision>` returns saved bytes.
- Out-of-band native changes are detected by source fingerprint. Fresh export
  refuses them until an explicit `status-context` write dates their changes.
  This is detection at retrieval, not capture of every GUI or background write.
- Export maps native holdings, journals, bill expectations, allocations,
  observations, ownership images, income decisions, account/card metadata,
  recurring templates, bill terms, schedules and transfer descriptions.
  Missing openings remain unknown. No balance is invented by starting at zero.
  Native bill expectations do not establish outstanding principal or grants.
- Current payment evidence maps applications, returns, holds and authority only
  when its source basis matches. Otherwise it is stale. No knowledge timestamp
  enters `paymentEvidence`.
- Native journal IDs are checked against the source query before aliasing.
  Inferred bill-allocation order includes only tagged withdrawals, sorted by
  native numeric ID; aliases are never used as chronological evidence.
- New native creditor evidence attaches to bill/allocation IDs. Recognition
  retains its allocation image. An on-time verdict contradicted by definitive
  full recognition at an exclusive cutoff is rejected in either write order.
  Deadline results are reports, not a balance-derived verdict.
- Detached unresolved observations can be recorded without posting a journal.
  An optional source-backed status domain attaches to such an observation;
  absence of a domain does not manufacture alternatives.
- For enrolled households, source precision is checked rather than truncating sub-cent amounts. Partial
  reconciliation and suppressed income-review evidence survive capture.
  Schedule step bases, bill account force and transfer day basis are recordable.
  Mandate validation checks timezone folds/gaps and stated account restrictions.

## Reproduction

All commands below are for disposable synthetic instances only. Existing native
extension tables from `database/ledger.sql`, `terms.sql`, `observations.sql`,
`payment_links.sql` must already be installed using the baseline procedure.
Apply the new Laravel migration to that disposable database. Do not apply it to
an original or user database. Authentication setup remains the baseline setup.
The application requires the approved wire directory to be readable.

Pure PHP mapping/schema/precision checks and lint, using only the allowed cached
image, with no network and no existing container:

```sh
cd /root/pair05/fly
./tests/solvant/offline.sh
```

This script never pulls an image. It creates fresh disposable containers and a
new `/tmp/fly-solvant-check.*` output directory. Its unit source arrays are **not
an application demonstration**. `tests/solvant/check_export.py` checks the
resulting producer bytes with the unchanged approved checker.

For authenticated native application recording, execute the following inside a
new isolated instance running the modified application. Supply its existing
synthetic token through the environment; the script never prints it or changes
authentication. It refuses a nonempty household and an external hostname.

```sh
SOLVANT_SYNTHETIC=1 FLY_SYNTHETIC_URL=http://127.0.0.1:8080/api/v1 \
  python tests/solvant/native_example.py /tmp/new-fly-native-example
python -B tests/solvant/check_export.py /root/pair05/wire \
  /tmp/new-fly-native-example/fresh-past-cutoff.json
```

The script uses native account, position and observation writes, records an
unknown debit with and without a supported domain, corrects the earlier reported
position by one cent, and compares a fresh past pull with exact saved old bytes.
Expected confirmed balance: 9900 → 9901 cents; the unconfirmed 30-cent attempt
remains unresolved. It never submits a wire snapshot to Fly.

## Executed evidence and limits

`shared-checks.log` records all nine required frozen checks, each exit 0. Those
check the shared input package, **not this PHP implementation**. Shared digests
match the assignment. `git diff --check` passes. Python harness files compile.

`runtime-check.log` records the actual runtime failure:

> permission denied while trying to connect to the docker API at unix:///var/run/docker.sock

No local PHP executable is installed. No PHP lint, producer unit test, migration,
native application example, disposable database test or real export was run.
No native behavior or interoperability is certified. Legacy seals may become stale when newly captured evidence changes the source image; their stored rows and old pins are retained, and re-attestation is required. The repository requests
PHP 8.5; compatibility with the allowed cached image still needs verification.
No attempt was made to change socket permissions, authentication, sandboxing or
use another image/provider.

## Second patch — native financial recording (working tree only)

The first staged patch remains byte-identical in the index. Its binary diff
SHA-256 is `097dc6b5524d594de5b04df037af24d4d5b4efb2b044e815dd7fed0a1bdf2ce5`.
This continuation changes only this clone, adds no commits or staging, and uses
no Docker, external actions, auth changes or other workers. Parent retains
runtime, history upgrades and joint demonstration ownership.

See [native-finance.md](native-finance.md) for request formats, source semantics,
25 sample native writes and parent execution commands.

- `financial-records` adds receipted single/batch native writes, append-only
  corrections with expected prior versions, native reference resolution and
  source supersession. No wire document or projected state is accepted.
- Actual payable claims and ordinary full-only payment rights are now explicitly
  recordable. Competing bills share the actual account resource. A bill can bind
  the existing detached debit rather than create a duplicate movement.
- Typed debt assertions link confirmed native principal and payer to claims,
  fixed schedules, allocation rules and funding prerequisites. Conditional
  funding is not treated as cash or an unconditional borrowing grant.
- Debit inclusion is tied to exact position/observation source images. A changed
  image produces a gap; it never silently inherits inclusion. Independent and
  joint supported status evidence remain separate from reported balances.
- All P1–P8 policy variants have typed storage/translation using native identity
  references. Grants and shared counters remain distinct. Recorded submission,
  settlement conservation and quota checks preserve two same-instant one-cent
  uses, count-stage selection, rejection consumption, rolling windows and
  independent civil carry. Policy histories are not posted to native journals.
- Source-backed instruction versions, stages, ordering and policy-lock links
  are recordable. Corrections retain lineage but do not constitute contractual
  edits or returns.
- Arrangement creditors/aliases, flow overrides and receipt reconciliation now
  project into accounting evidence. These records do not grant rights.

Executed here: Python syntax/AST checks, ten native policy sample shapes against
approved schema, and whitespace checks. No installed PHP binary was found.
`tests/solvant/finance.php` and the native example are supplied for parent
execution, not reported as passing. No real producer export exists from this
continuation. Earlier logs above remain historical evidence of the first patch.

## Remaining implementation gaps — blocking acceptance

1. **Original gap 1 narrowed, not closed.** P1–P8 native recording now exists,
   including instrument purchases, but complete cross-policy semantic admission
   is not implemented. In particular P2 guarantee/acknowledgment/statement checks,
   all P5 failure/edit-history constraints, P6 purchase/occupancy reconciliation,
   and atomic-stage contraction/time consistency need further implementation and
   runtime counterexamples. Closed clearing/B2 domains and arbitrary effective
   property amendments still have no native API. Joint status domains are
   supported; conditional clearing dimensions are not. Multiple successive
   fulfillment-policy versions for one claim currently conflict rather than
   being selected by governed stage. A lock records identity but is not a full
   version-governance mechanism.
2. **Original gap 2 closed for the new typed path, legacy bridge remains.** New
   debt/funding/schedule records map through actual receipted writes. Opaque old
   `position.contract` and old arrangement funding remain preserved and flagged
   unsupported; there is no automatic conversion or identity reconciliation
   between those old descriptions and new typed records. Do not enter both as
   independent assertions of the same funding. Partial source coverage must not
   be presented as complete instrument history.
3. **Original gap 3 closed for documented direct and P2 forms.** Actual face,
   outstanding principal, creditor, binding, deadline, criterion and payment
   permission are recordable. Native expectations alone still confer none of
   these. Ordinary direct payments have one source and one face; multiple
   payment routes, potential binding triggers and mixed settlement forms need
   further handling. New tests and native scripts are unexecuted here.
4. **Original gap 4 narrowed.** Creditor/alias, flow override and receipt linkage
   projections plus explicit correction chains are implemented. The schema and
   local semantic checks are still not a full admission checker. Historical
   ownership/attestation combinations, cross-form duplicate effects, receipt
   conservation, arbitrary partial returns and source-order behavior need the
   parent's native correction tests and independent review.
5. Effective history starts at enrollment, with no invented legacy dates.
   Intermediate untracked UI/background changes cannot be recovered. The parent
   owns history upgrade/preservation and concurrent-write validation.
6. Multi-currency, future-dated posted journals and precision beyond six decimal
   places of a second still refuse export/input rather than lose evidence.
   Source opening reconciliation is not a confirmed reported position.
7. PHP lint, migration, transactional rollback, native API execution, old-pin
   stability and Net consumption remain unexecuted here. The static sample shape
   checks are not Fly readiness or interoperability evidence.

No delivery approval is requested here. Parent review and acceptance remain
blocked by the specified implementation gaps and pending runtime verification.
