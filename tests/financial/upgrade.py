"""Opt-in, synthetic PostgreSQL upgrade and forward recovery. See docs/upgrade.md."""
import secrets
import signal
import subprocess
import sys
from contextlib import ExitStack, contextmanager
from decimal import Decimal

sys.dont_write_bytecode = True
import run
from harness import Household, PSQL, docker
import harness


@contextmanager
def environment(key):
    with ExitStack() as stack:
        network = harness.DB + '-net'
        docker('network', 'create', '--internal', network)
        stack.callback(docker, 'network', 'rm', network)

        def start(name, *args):
            cid = docker('run', '--pull=never', '-d', '--name', name, '--network', network, *args)
            stack.callback(docker, 'rm', '-fv', cid)

        password = secrets.token_hex(16)
        start(harness.DB, '--tmpfs', '/var/lib/postgresql/data', '-e', 'POSTGRES_DB=financial',
              '-e', 'POSTGRES_PASSWORD=' + password, 'postgres:16-alpine')
        start(harness.APP, '--entrypoint', 'sleep', '-e', 'APP_ENV=testing', '-e', 'APP_KEY=' + key,
              '-e', 'DB_CONNECTION=pgsql', '-e', 'DB_HOST=' + harness.DB, '-e', 'DB_PORT=5432',
              '-e', 'DB_DATABASE=financial', '-e', 'DB_USERNAME=postgres', '-e', 'DB_PASSWORD=' + password,
              '-e', 'LOG_LEVEL=error', '-e', 'LOG_CHANNEL=single', '-e', 'MAIL_MAILER=array', '-e', 'TZ=UTC',
              'fireflyiii/core:version-6.7.20', 'infinity')
        docker('exec', harness.DB, 'sh', '-ec',
               'until pg_isready -h 127.0.0.1 -U postgres -d financial; do sleep .2; done')
        yield


def serve():
    docker('exec', harness.APP, 'php', 'artisan', 'route:clear')
    docker('exec', '-d', harness.APP, 'php', '-S', f'127.0.0.1:{harness.PORTS[0]}',
           '-t', 'public', 'public/index.php')


def binary(*args, data=None):
    return subprocess.run(['docker', 'exec', '-i', *args], input=data, stdout=subprocess.PIPE,
                          check=True, timeout=120).stdout


def checkpoint():
    return binary(harness.DB, 'pg_dump', '-Fc', '-U', 'postgres', 'financial')


def tables():
    return set(docker('exec', harness.DB, *PSQL, '-c',
                      "SELECT tablename FROM pg_tables WHERE schemaname='public' AND left(tablename,3)='sf_'").splitlines())


def native(a, purchase, debt=0):
    assert (a.balance(a.checking), a.balance(a.liability), a.spent()) == (46500, -debt, -3500-debt)
    row = a.api('GET', f'transactions/{purchase[0]}')['data']
    split, = row['attributes']['transactions']
    assert (int(row['id']), int(split['transaction_journal_id'])) == purchase
    assert (int(split['source_id']), int(split['destination_id']), int(split['budget_id'])) == (
        a.checking, a.expense, a.budget)
    assert Decimal(split['amount']) == 35


def rehearse():
    key = secrets.token_hex(16)
    with environment(key):
        docker('exec', harness.APP, 'sh', '-ec', """
            php artisan migrate --seed --force
            php artisan passport:keys --force
            php artisan passport:client --personal --name=financial --no-interaction
        """)
        serve()
        a = Household()
        purchase = a.withdraw(a.checking, '35.00')
        native(a, purchase)
        assert not tables()
        docker('stop', '-t', '1', harness.APP)
        predecessor = checkpoint()
        docker('start', harness.APP)
        keys = binary(harness.APP, 'tar', 'cf', '-', 'storage/oauth-private.key', 'storage/oauth-public.key')
        run.overlay()
        docker('exec', harness.APP, 'php', 'artisan', 'migrate', '--force')
        assert {'sf_history_heads', 'sf_history_versions', 'sf_facts', 'sf_receipts'} <= tables()
        serve()
        initial = a.snapshot()
        assert initial['revision'] == 0
        assert {r['id']: r['balance'] for r in initial['accounts']}[a.checking] == 46500
        assert (purchase[0], purchase[1]) in [(j['group_id'], j['id']) for j in initial['journals']]
        native(a, purchase)
        revision = a.snapshot()['revision']
        batch = [dict(type='invoice', ref='inv', source_id=a.liability, destination_id=a.expense,
                      budget_id=a.budget, date='2026-01-11', due='2026-01-20', amount=8200, description='Power')]
        receipt = a.write('successor', revision, batch)
        successor = a.snapshot()
        assert successor['revision'] == receipt['revision'] == revision + 1
        assert [r['remaining'] for r in successor['occurrences']] == [8200]
        assert len(successor['journals']) == len(initial['journals']) + 1
        native(a, purchase, 8200)
        latest = a.snapshot()
        docker('stop', '-t', '1', harness.APP)
        # The predecessor is no longer a valid restore point after accepting writes.
        recovery = checkpoint()
        assert recovery != predecessor

    harness.DB += '-restore'
    harness.APP = harness.DB + '-app'
    with environment(key):
        binary(harness.DB, 'pg_restore', '--exit-on-error', '-U', 'postgres', '-d', 'financial', data=recovery)
        run.overlay()
        binary(harness.APP, 'tar', 'xf', '-', data=keys)
        serve()
        native(a, purchase, 8200)
        assert a.snapshot() == latest
        assert a.snapshot(0) == initial
        assert a.snapshot(receipt['revision']) == successor
        assert a.write('successor', revision, batch) == receipt
        assert a.snapshot() == latest


if __name__ == '__main__':
    if not __debug__:
        sys.exit('Run without Python optimization; assertions are required.')
    signal.signal(signal.SIGTERM, lambda *_: sys.exit(143))
    rehearse()
    print('PASS: populated upgrade, successor recovery, pinned history and receipt replay')
