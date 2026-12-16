import json
import secrets
import subprocess
import time
import unittest
from concurrent.futures import ThreadPoolExecutor
from decimal import Decimal
from pathlib import Path
from typing import Any
from urllib.parse import urlencode

DB = 'financial-' + secrets.token_hex(8)
APP = DB + '-app'
PORTS = range(8100, 8104)
PSQL = ['psql', '-XqAt', '-v', 'ON_ERROR_STOP=1', '-U', 'postgres', '-d', 'financial']


def docker(*args, stdin=None):
    result = subprocess.run(['docker', *args], input=stdin, text=True, stdout=subprocess.PIPE, timeout=120)
    if result.returncode:
        raise RuntimeError(result.stdout[-1500:])
    return result.stdout.rstrip()


class Household:
    def __init__(self):
        output = docker('exec', '-i', APP, 'php', stdin=Path(__file__).with_name('user.php').read_text())
        self.group, self.token = json.loads(output.splitlines()[-1])
        self.checking = self.account('Checking', 'asset', account_role='defaultAsset',
                                     opening_balance='500.00', opening_balance_date='2026-01-01')
        self.liability = self.account('Payable', 'liability', liability_type='debt',
                                      liability_direction='debit', interest='0', interest_period='monthly')
        self.expense = self.account('Merchant', 'expense')
        self.budget = self.create('budgets', name='Household', active=True)
        self.create(f'budgets/{self.budget}/limits', currency_code='USD', amount='200.00',
                    start='2026-01-01', end='2026-01-31')

    def api(self, method, path, body=None, status: int | tuple = 200, worker=0) -> Any:
        args = ['exec', '-i', APP, 'curl', '-sS', '--max-time', '25',
                '-w', '\n%{http_code}', '-X', method, '-H', 'Accept: application/json',
                '-H', 'Content-Type: application/json', '-K', '-',
                f'http://127.0.0.1:{PORTS[worker]}/api/v1/{path.lstrip("/")}']
        if body is not None:
            args.extend(['--data-binary', json.dumps(body)])
        raw, code = docker(*args, stdin=f'header = "Authorization: Bearer {self.token}"\n').rsplit('\n', 1)
        if int(code) not in (status if isinstance(status, tuple) else (status,)):
            raise AssertionError(f'{method} {path}: expected {status}, got {code}: {raw[:700]}')
        return json.loads(raw) if raw else None

    def create(self, path, **body):
        return int(self.api('POST', path, body, (200, 201))['data']['id'])

    def account(self, name, kind, **body):
        return self.create('accounts', name=name, type=kind, currency_code='USD', **body)

    def withdraw(self, source, amount, worker=0):
        split = dict(type='withdrawal', amount=amount, currency_code='USD', date='2026-01-10',
                     description='Backdated', source_id=source, destination_id=self.expense, budget_id=self.budget)
        data = self.api('POST', 'transactions', {'transactions': [split]}, (200, 201), worker)['data']
        return int(data['id']), int(data['attributes']['transactions'][0]['transaction_journal_id'])

    def correct(self, group, amount):
        self.api('PUT', f'transactions/{group[0]}',
                 {'transactions': [dict(transaction_journal_id=group[1], amount=amount)]})

    def spent(self):
        path = f'budgets/{self.budget}?start=2026-01-01&end=2026-01-31'
        rows = self.api('GET', path)['data']['attributes']['spent']
        return sum(Decimal(row['sum']) * 100 for row in rows)

    def snapshot(self, revision=None, as_of='2026-01-31', through='2026-02-28', worker=0, status=200):
        params = dict(as_of=as_of, through=through)
        if revision is not None:
            params['revision'] = revision
        return self.api('GET', 'financial-snapshot?' + urlencode(params), status=status, worker=worker)

    def write(self, request_id, revision, commands, status=(200, 201), worker=0):
        return self.api('POST', 'commitments', dict(request_id=request_id, expected_revision=revision,
                                                    commands=commands), status, worker)

    def balance(self, account_id, date='2026-01-31', worker=0):
        row = self.api('GET', f'accounts/{account_id}?date={date}', worker=worker)['data']['attributes']
        if row['currency_code'] != 'USD':
            raise AssertionError(row['currency_code'])
        cents = Decimal(row['current_balance']) * 100
        if cents != int(cents):
            raise AssertionError(cents)
        return int(cents)


class FinancialTest(unittest.TestCase):
    def setUp(self):
        self.a, self.b = Household(), Household()

    def sql(self, query):
        return docker('exec', DB, *PSQL, '-c', query)

    def race(self, *calls):
        # Follow indirect blockers too: a queued worker can block another waiter.
        self.assertIn(len(calls), (1, 2, 3))
        other = self.b.balance(self.b.checking, worker=3)
        with ThreadPoolExecutor(max_workers=4) as pool:
            with subprocess.Popen(['docker', 'exec', '-i', DB, *PSQL], stdin=subprocess.PIPE,
                                  stdout=subprocess.PIPE, text=True) as lock:
                try:
                    print(f'BEGIN; SELECT pg_backend_pid() FROM user_groups WHERE id={self.a.group} FOR UPDATE;',
                          file=lock.stdin, flush=True)
                    pid = int(lock.stdout.readline())
                    pending = [pool.submit(call) for call in calls]
                    deadline = time.monotonic() + 10
                    while True:
                        for task in pending:
                            if task.done():
                                self.fail(f'writer bypassed lock: {task.result()}')
                        count = self.sql(f'''WITH RECURSIVE blocked(pid) AS (
                            SELECT {pid} UNION SELECT a.pid FROM pg_stat_activity a JOIN blocked b
                            ON b.pid = ANY(pg_blocking_pids(a.pid)) WHERE a.wait_event_type = 'Lock'
                        ) SELECT count(*) - 1 FROM blocked''')
                        if int(count) == len(calls):
                            break
                        self.assertLess(time.monotonic(), deadline, f'only {count} blocked writers')
                        time.sleep(.05)
                    progress = pool.submit(self.b.balance, self.b.checking, worker=3)
                    self.assertEqual(other, progress.result(timeout=8))
                finally:
                    lock.communicate('ROLLBACK;\n', timeout=5)
            return [task.result() for task in pending]
