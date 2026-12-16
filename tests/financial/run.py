import io
import secrets
import signal
import subprocess
import sys
import tarfile
import unittest
from contextlib import ExitStack
from pathlib import Path

sys.dont_write_bytecode = True
import harness

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[1]


def overlay():
    def git(*args):
        return subprocess.check_output(['git', *args], cwd=ROOT).decode().split('\0')

    files = set(git('diff', '--name-only', '-z', 'cd430f8ae0') +
                git('ls-files', '-zo', '--exclude-standard'))
    data = io.BytesIO()
    with tarfile.open(fileobj=data, mode='w') as archive:
        for path in sorted(files):
            if path.startswith(('app/', 'bootstrap/', 'config/', 'database/', 'routes/')) and path.endswith('.php'):
                if (ROOT / path).resolve() != ROOT / path:
                    raise ValueError(path)
                archive.add(ROOT / path, arcname=path, recursive=False)
    subprocess.run(['docker', 'exec', '-i', '-u', 'root', harness.APP, 'tar', 'xf', '-'],
                   input=data.getvalue(), check=True)


def main(stack):
    network = harness.DB + '-net'
    docker = harness.docker
    docker('network', 'create', '--internal', network)
    stack.callback(docker, 'network', 'rm', network)

    def start(name, *args):
        cid = docker('run', '-d', '--name', name, '--network', network, *args)
        stack.callback(docker, 'rm', '-fv', cid)

    password = secrets.token_hex(16)
    start(harness.DB, '--tmpfs', '/var/lib/postgresql/data', '-e', 'POSTGRES_DB=financial',
          '-e', 'POSTGRES_PASSWORD=' + password, 'postgres:16-alpine')
    start(harness.APP, '--entrypoint', 'sleep', '-e', 'APP_ENV=testing',
          '-e', 'APP_KEY=' + secrets.token_hex(16), '-e', 'DB_CONNECTION=pgsql',
          '-e', 'DB_HOST=' + harness.DB, '-e', 'DB_PORT=5432', '-e', 'DB_DATABASE=financial',
          '-e', 'DB_USERNAME=postgres', '-e', 'DB_PASSWORD=' + password,
          '-e', 'LOG_LEVEL=error', '-e', 'LOG_CHANNEL=single', '-e', 'MAIL_MAILER=array', '-e', 'TZ=UTC',
          'fireflyiii/core:version-6.7.20', 'infinity')
    overlay()
    docker('exec', harness.DB, 'sh', '-ec',
           'until pg_isready -h 127.0.0.1 -U postgres -d financial; do sleep .2; done')
    docker('exec', harness.APP, 'sh', '-ec', '''
        php artisan route:clear
        php artisan migrate --seed --force
        php artisan passport:keys --force
        php artisan passport:client --personal --name=financial --no-interaction
    ''')
    for port in harness.PORTS:
        docker('exec', '-d', harness.APP, 'php', '-d', 'opcache.enable_cli=1', '-S',
               f'127.0.0.1:{port}', '-t', 'public', 'public/index.php')
    loader = unittest.defaultTestLoader
    suite = loader.loadTestsFromNames(sys.argv[1:]) if sys.argv[1:] else loader.discover(str(HERE))
    if not suite.countTestCases() or not unittest.TextTestRunner(verbosity=2).run(suite).wasSuccessful():
        sys.exit(1)


if __name__ == '__main__':
    signal.signal(signal.SIGTERM, lambda *_: sys.exit(143))
    with ExitStack() as stack:
        main(stack)
