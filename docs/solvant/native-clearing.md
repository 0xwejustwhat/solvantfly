# Native closed daily clearing

This adds Contract 05 B and B2 producer mappings to the existing native financial
assertion path. It does not execute payments or Net. PHP lint, PHP tests, migration
and HTTP execution remain parent-owned: this sandbox has no PHP binary and no
Docker command was run. The nine unchanged shared checks passed; their output is
in `clearing-shared-checks.log`. This document is the clearing implementation
notebook and handoff, not a claim of demonstrated interoperability.

## Recording and correction

Use the existing `POST /api/v1/financial-records` endpoint, authenticated household,
UUID `Idempotency-Key`, current ledger `If-Match`, and explicit `Effective-At`.
The existing finance/history migrations suffice; there is no new migration,
authentication change or rewrite of legacy data. `GET /api/v1/ledger` exposes
current assertion versions. Corrections append rows in `solvant_finance` and
retain source supersession; saved status revisions retain their stored bytes.

`tests/solvant/clearing_writes.json` is a batch of **native commands**. Replace its
placeholder account and bill IDs with actual native IDs, as the HTTP script does.
No wire document, projected balance, action plan or continuation is accepted.
The source reference is required on every assertion. For example:

```json
{
  "key": "bank-access",
  "kind": "clearing_access",
  "reference": "Provider agreement: shared daily outgoing allowance",
  "replaces": 0,
  "facts": {
    "account": 1,
    "send": ["instant", "slow"],
    "receive": ["instant"],
    "daily_count": 4,
    "daily_cents": 10000
  }
}
```

The rail keys refer to other native financial records, not arbitrary export IDs.
Account 1 must be an existing USD asset with a confirmed nonnegative posted
position on the close date; a credit-card asset is not accepted as spendable
cash. Its balance comes from that position, not this access assertion.

Create initial members and their `clearing_close` together in one native batch.
The close supplies `day`, `convention: "contract05-B"`, affirmative `no_pending`,
`no_holds`, `unused_allowances`, the complete active `members` list, and `months`
when monthly series exist. The convention is an explicit assertion of the
**entire fixed B policy**: submission debit, positive-outgoing shared count and
gross limits, daily reset, partial/repeat permission, zero floor, full recognized
settlement, mandated phase order, once-at-close assessment and the stated minimum
and interest rounding conventions. It is not a default inferred from a bank name.
Do not use it when any of those terms or the opening coverage are unknown.

Write at the exact UTC `day` close, `23:59:59Z`, with household zone `Etc/UTC`.
Equivalent zero-fraction instants normalize exactly; nonzero fractions are not
rounded. The close stores a canonical image of underlying native evidence,
including numeric native journal precedence. Record array order is immaterial;
nested ordered sequences remain ordered. Changed evidence invalidates the close.
A fresh export then retains ordinary native holdings/claims and a clearing
conflict gap, without the stale B permissions. Refresh the close by an explicit
versioned correction after reconciliation, optionally in the same batch as other
assertion corrections. New/corrected commands cannot be admitted under a stale,
inactive or wrong-date close.

A correction supplies the exact prior `replaces` and complete replacement facts.
The record kind and the account/bill identity of access, facility and bill records
cannot be reassigned. New identities need new keys; a new term version may replace
membership through a corrected close while the old row and source remain stored.
The close's member list determines which retained records are operative. These
writes never post a journal, release cash, consume a future allowance or edit an
instruction at the provider. B's `clearing_change` describes the evidenced future
edit right and triggered retry; it is not itself a performed edit.

## Mapping

| Native kind | Underlying evidence and exported meaning |
| --- | --- |
| `clearing_rail` | Explicit `calendar_days`; no implicit reverse rail or inferred provider delay. |
| `clearing_access` | Real asset account and confirmed position; native rail keys in `send`/`receive`, optional `daily_count`/`daily_cents`. Zero caps forbid positive use; absence is unlimited only under the affirmed B convention. |
| `clearing_invoice` | Existing active USD `bill`; independently attested actual unpaid `face_cents`, `late_fee_cents`, rail keys in `via`. Deadline comes from that native bill occurrence. Native min/max remains an expectation, never the source of actual debt. |
| `clearing_series` | Explicit `type` receipt/bill/auto, `month_day`, `amount_cents`; outgoing series bind a real monthly bill and verify its first occurrence, no skips/end. Auto also supplies native account, rail and priority. Receipt supplies native account. |
| `clearing_facility` | Real liability account; principal comes from its confirmed same-day position, whose payer must match `repay_from`. Explicit ceiling, draws, recognition/restoration delays, optional component allocation and billing periods. It is never another cash resource. |
| `clearing_financing` | Native invoice and rail keys and application account; filing fee, reply delay, expiry, debt, deadline and exact possible replies. Optional native `reply_condition` preserves joint evidence. |
| `clearing_fallback` | Native auto-series key, manual booking point and competing debit. |
| `clearing_change` | Different native auto-series key, facility key, edit date and separate opening arrears. |
| `clearing_receivable` | Native account, face, monthly day and explicit indexed amounts, including zero; the affirmed B convention forgives the remaining amount at month end. |
| `clearing_condition` | Joint external alternatives, native reference bindings and dated signals or an explicit label-disclosure date. No household selection or constructed balances. |
| `clearing_opening` | Native invoice key and its delayed opening date. |

Amount ranges use native `low_cents`, `high_cents`, `disclose_on`, optional
`joint_key` and `total_cents`. Each monthly group's bounds and common total are
checked without enumerating realized amounts. Conditions bind native invoice
`face_cents`, facility `draw_allowed`/`recognition_days` (including `failed`),
series `month_day`, rail `calendar_days`, or financing `reply`. Alternatives must
bind identical dimensions exactly once; dimensions cannot belong to two domains.
The producer validates positive financed faces, immediate standing rails, compatible
clamped priorities, signal order, reply ownership/support and all native references.
It neither reveals a selected alternative nor interprets failed acknowledgment as
a refund. B's fixed convention supplies the defined fallback, edit, disclosure and
forgiveness constants only where the corresponding record is explicitly present.

Matched native bills are represented once in B, replacing their generic unresolved
core placeholders and accounting bill rows **in the export only**. Native bills
remain unchanged. Facility principal likewise appears once as B principal;
underlying account, position and descriptive liability metadata remain accounting
evidence. Any legacy card statements/periods on that facility are rejected pending
an explicit cross-form identity mapping. A validated two-leg native `Opening balance`
journal against an `Initial balance account` is summarized by the confirmed posted
closing; its journal and operation are omitted from this closed export, not deleted
from native storage. Ordinary movements are never treated as initialization.

## Parent verification

Run in the parent's authorized disposable PHP runtime, with the existing finance
and history migrations installed. No Docker command is needed in this clone.

```sh
php -l app/Solvant/Clearing.php
php -l app/Solvant/Finance.php
php -l tests/solvant/clearing.php
php tests/solvant/contract.php /root/pair05/wire /tmp/clearing-base.json
php tests/solvant/finance.php /root/pair05/wire /tmp/clearing-finance.json
php tests/solvant/clearing.php /root/pair05/wire /tmp/clearing-unit.json
python -B tests/solvant/check_export.py /root/pair05/wire /tmp/clearing-unit.json
SOLVANT_SYNTHETIC=1 FLY_SYNTHETIC_URL=http://127.0.0.1:8080/api/v1 \
  python -B tests/solvant/native_clearing_example.py /tmp/new-native-clearing
```

Supply the existing synthetic token in `FLY_SYNTHETIC_TOKEN`. The script requires
an empty local household, creates actual accounts/positions/bills, records the
native batch, rejects wire-shaped and stale-version inputs, checks failed-write
rollback, corrects the bank count, changes a position, observes the stale-close
gap, reconciles the close and rereads the saved revision byte for byte. It checks
that financial evidence writes leave native accounts, bills, positions, journals
and allocations unchanged. Export files are exact HTTP bytes; pass them unchanged
to the shared checker and installed Net. No consumer is invoked by this test.

PHP checks cover mapping, fixed and linked terms, zero versus absent caps, same
native identity corrections, source supersession, top-level record reorder,
initialization journals, stale closure, fractional/later effective dates, malformed
references, unknown principal, contradictory native cycles, failed acknowledgment,
non-overlapping billing periods and same-domain versus colliding conditional
priorities. Passing them would not certify Net behavior.

## Residual limits

- One active daily-close record per household, USD and UTC only. B cannot represent
  opening pending items, holds, outstanding historic submissions or consumed
  future allowances. This path conservatively rejects all native observations,
  allocations and payment attestations when admitting an operative close.
- It does not reconstruct later-day positions. A later *requested* cutoff keeps the
  latest established household date under History; a later *effective* status
  causes a clearing gap until a new appropriate close is recorded. Backdated
  clearing writes after a later effective status remain constrained by Finance's
  existing current-image admission rule.
- Mixed finance assertions, existing terms on a mapped bill, mapped bill cycles,
  bill-linked journals, facility journal history, overlapping transfer terms, and
  ordinary included journals on clearing bank accounts are rejected. Unrelated
  legacy records remain stored and exported by the existing paths. General mixed
  B/P composition and arbitrary historical amortization are not implemented here.
- The close image deliberately covers more native records than the minimal
  dependency set. Even an unrelated source change can require reconciliation;
  it cannot silently renew an old attestation. On staleness B-specific claims as
  well as permissions are withheld with a gap; generic native bill evidence remains.
- No UI was added. This is native API evidence recording. No PHP lint, PHP unit
  tests, authenticated write, database upgrade or Fly-to-Net run was executed here.
  The parent must perform those checks and independent review before acceptance.

Clone HEAD is `4cd76ce1b47165f6949a55862332f380499670af`. Approved shared digests:
Contract `e949a5dde421faea44c89c78170e16a58593702136a227865a7a867573604300`;
schema `42469286bfeff50b90c7694666a80cb9d3c63f8b43c4632ff775ac57340d021b`.
Pre-existing staged work was preserved. This increment is unstaged: `Clearing.php`,
five Finance integration lines plus kind admission, the test bootstrap, clearing
PHP/native-write tests and their command fixture, and this documentation/log.
No commit, staging, remote action, delegation or authentication change was made.
