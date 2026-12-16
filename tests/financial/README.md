# Disposable financial HTTP tests

Run `python3 tests/financial/run.py` from the checkout (Docker and Python 3.10+). Pass module names, e.g. `python3 tests/financial/run.py test_lifecycle`, to select tests. No pytest or local PHP needed.

## Adding lifecycle cases

Add `tests/financial/test_lifecycle.py`, discovered by unittest:

```python
from harness import FinancialTest

class Lifecycle(FinancialTest):
    def test_bill(self):
        a, b = self.a, self.b  # fresh independent households per test
        rev = a.snapshot()['revision']
        receipt = a.write('setup', rev, [{'type': 'wallet'}])
        self.assertEqual(receipt['revision'], a.snapshot()['revision'])
```

* `a.checking`, `a.liability`, `a.expense`, `a.budget`, `a.group` are integer native IDs. USD, UTC. Checking $500 opening 2026-01-01. Budget limit Jan 2026.
* `a.api(method, path, body=None, status=200, worker=0)` path relative to `/api/v1/`; returns parsed JSON (None for 204), asserts expected status (int or tuple). Independent HTTP listeners `worker=0..3`.
* `a.snapshot(revision=None, as_of='2026-01-31', through='2026-02-28', worker=0, status=200)`; `a.write(request_id, revision, commands, status=(200,201), worker=0)` returns top-level JSON.
* `a.balance(account_id, date='2026-01-31')` returns native signed integer cents. `self.sql(query)` returns stripped psql text for test instrumentation only. `self.race(*calls)` takes zero-argument functions using distinct workers 0..2; returns results in argument order after blocking household A, verifying contention and household B progress on worker 3. Each call must contend on the household lock, including snapshot readers.
* `a.withdraw(source_id, '35.00', worker=0)` posts a Jan 10 native expense, returns `(group_id, journal_id)`. `a.correct(pair, '40.00')` updates it. `a.spent()` returns signed January native budget consumption in cents.

## Isolation and checks

Use a trusted Git checkout with upstream commit `cd430f8ae0` available. `run.py` streams only changed/new application PHP under app, bootstrap, config, database and routes onto `fireflyiii/core:version-6.7.20`; it does not mount the checkout, `.env`, keys or data. It clears routes, migrates, seeds and generates Passport keys. The CLI-only fixture registers synthetic users; accounts, budgets and movements go through real authenticated HTTP. Four PHP processes listen on container loopback only. No published ports or external service URLs. PostgreSQL (`postgres:16-alpine`) uses tmpfs on a unique internal Docker network. Cleanup removes both containers, their anonymous volumes and that network on success or failure.

`python3 tests/financial/run.py test_native` exercises the native fixture independently of snapshot rendering. The complete suite requires the financial routes, renderers and PostgreSQL migration triggers. Race tests trace blocked sessions back to the held row via `pg_blocking_pids`. The rollback test deliberately rejects a receipt only after observing both native journals; a sequence records that the trigger ran even after rollback. Never run this instrumentation against an existing database.
