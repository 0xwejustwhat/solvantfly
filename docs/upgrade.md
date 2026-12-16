# Populated upgrade and recovery rehearsal

Run `python3 tests/financial/upgrade.py` from a full checkout with Docker, Python 3.10+, `postgres:16-alpine` and `fireflyiii/core:version-6.7.20` already available. Synthetic, isolated containers only. No live credentials or existing volumes are used.

The test posts an expense before installing the extension, stops the app, takes a predecessor dump, overlays the fork and migrates. It compares revision zero, transaction IDs and native balances. After writing an invoice it stops writers again and checkpoints the successor. A new database and application restore that checkpoint and Passport keys, reuse the test application key, authenticate with the original token and verify both snapshots, journal identity, budget, balances and receipt replay. A predecessor-only recovery loses the invoice and fails these checks.

This is local recovery, not an off-host backup or encrypted disk test. Follow [operations](financial-operations.md) for the separate release requirements, including attachments, protected configuration, key recovery and independent restore.
