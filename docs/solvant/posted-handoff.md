# Posted observation correction notebook

Changes are unstaged, on base `4cd76ce1b47165f6949a55862332f380499670af`. The pre-existing staged implementation and index are unchanged. Copies of changed originals and the index are in `/tmp/fly-post-originals`; the staged blobs also retain the original implementation. No shared inputs or other clones were edited.

## Behavior

`payable.attempt` and `debit_basis.observation` can now resolve a posted observation to its existing unique asset leg, verifying native journal identity, date, normalized description, observed account and signed amount. They do not create another movement or retarget general policy references. A direct full attempt cannot belong to two claims, another tagged bill, or an allocation to another occurrence. Attached ambiguous or mismatched evidence cannot establish this binding. Accounting still retains observed and native images independently.

For an explicit posted debit basis, export the confirmed reported balance itself. Classify **all** that account's journals against its position date: included through the closing date, excluded afterward. Do not roll the same balance forward and also exclude the posting. The inclusion assertion must agree with this cutoff; known inclusion is deduplicated. Other accounts retain their existing mapping. Detached unresolved observations retain their existing source-backed inclusion semantics.

`status` describes the bound movement. Under `fulfillment=acknowledged`, a complete bank movement can retain outstanding creditor debt. Only accepted live receipts count; accepted amounts must agree with the explicit outstanding assertion. Unknown acceptance time stays unknown. No payment permission, retry, return or recognition is manufactured. Under `fulfillment=complete`, completed movement still requires zero outstanding.

New payable attempt and debit-basis assertions anchor observation and journal images; corrections disclose stale assertions instead of rebinding them. New creditor evidence anchors the allocation **and** journal. A changed journal or allocation cannot inherit acceptance. Historical creditor rows without journal anchors remain stored but export a conflict gap pending explicit re-attestation. An outstanding assertion relying on stale recognition is refused rather than silently fulfilled. Saved export reads are untouched.

Missing, null, non-integer, nonpositive and duplicate journal IDs fail validation rather than raising an undefined-key notice.

## Validation and parent commands

`git diff --check` passes. PHP is not installed (`php: command not found`, exit 127), so PHP syntax/runtime and authenticated HTTP checks were **not run** here. No Docker or network was used. Run in the parent's PHP environment with mbstring:

```sh
php -l app/Solvant/Export.php
php -l app/Solvant/Finance.php
php -l app/Solvant/Evidence.php
php tests/solvant/contract.php /root/pair05/wire
php tests/solvant/finance.php /root/pair05/wire
php tests/solvant/posted.php /root/pair05/wire /tmp/posted-export.json
python3 -B tests/solvant/check_export.py /root/pair05/wire /tmp/posted-export.json
```

The new source-mapper tests exercise the production anchor builder but do not claim HTTP, database rollback, immutable saved-byte or Net interoperability verification. Parent HTTP checks should record an acknowledged payable with full outstanding before acceptance, then record acceptance and explicitly correct outstanding. Reread the saved pre-acceptance revision unchanged. For excluded posting, use a confirmed closing dated **before** the posting; for included posting, use a closing including it. Verify journal correction makes the old recognition stale, then explicitly re-attest only if supported.

The old ledger-lab request uses acknowledged fulfillment and zero outstanding without a receipt; that remains contradictory. The original debit-lab same-day excluded request also remains contradictory. Neither should be made to pass by inventing recognition or subtracting cash twice.

## Meaning and limits

No additional shared meaning was needed for the verified full direct attempt. Native positions only carry a civil closing date; they cannot establish an intraday exclusion on the same date. Legacy unanchored creditor evidence lacks a provable journal image and needs re-attestation. Multiple independent/partially allocated direct attempts, unmatched attached observations and more general policy references need their own evidenced mapping, not automatic promotion to this full direct form.

Frozen input SHA-256:

- Contract: `e949a5dde421faea44c89c78170e16a58593702136a227865a7a867573604300`
- Schema: `42469286bfeff50b90c7694666a80cb9d3c63f8b43c4632ff775ac57340d021b`
- Preserved index: `a65f1b48f03ee9aa88f932f6fc1eed45bfb0bc75c2bfa60b10f919dd92ee39cb`
