# Native household wallet

Call `FireflyIII\Financial\Native::wallet($group)` during authenticated setup, not on snapshot reads. It returns a native account ID. The current user must be an owner or full member of the selected household. The setup transaction locks the household row and joins an existing caller transaction.

For a new household the Firefly account repository creates an active **Cash on hand** asset with role `cashWalletAsset`, in the household primary currency. No opening journal is needed for zero. Repeated setup reuses the physical wallet by role even after a rename, without resetting its balance. Multiple candidates, a conflicting name, an inactive wallet or a currency mismatch cause a conflict rather than silently creating another account.

## Native journals

`Native::post($group, $cmd)` returns the journal ID, not its transaction group ID. Supply `type`, `source_id`, `destination_id`, positive integer `amount` in household minor units, `date` (YYYY-MM-DD) and `description`. A withdrawal to an expense may include an active household `budget_id`. Use withdrawal for asset or liability → expense and asset → liability, deposit for revenue → asset, and transfer for distinct assets. Assets and liabilities must use the household primary currency.

Both journal operations require transaction management, full or owner access in the selected household. Posting uses Firefly’s transaction request normalizer and repository and verifies the stored journal, signed legs and budget. `Native::reverse($group, $journalId)` destroys the native single-journal group and checks that its journal and legs are no longer active. Wrap reversal and replacement in one caller transaction for atomic correction.

Run `sh tests/native.sh` from the checkout with Docker and OpenSSL. This starts an isolated Firefly III 6.7.20 container with a disposable SQLite database and synthetic owner. It checks wallet setup, a budgeted liability invoice, checking payment, deletion and corrected payment against native signed balances.
