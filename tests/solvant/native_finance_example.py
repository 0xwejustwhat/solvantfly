"""Record native financial evidence in a NEW disposable local Fly instance.

No wire document is accepted or uploaded. Authentication is supplied unchanged.
Run by the parent only after installing both new migrations and baseline tables.
"""
import copy
import ipaddress
import json
import os
import sys
import uuid
from pathlib import Path
from urllib.parse import urlparse, urlencode
from urllib.request import Request, urlopen

base = os.environ.get('FLY_SYNTHETIC_URL', 'http://127.0.0.1:8080/api/v1').rstrip('/')
parsed = urlparse(base)
assert parsed.scheme == 'http' and ipaddress.ip_address(parsed.hostname).is_loopback
assert not parsed.username and not parsed.password and not parsed.query and not parsed.fragment
assert os.environ.get('SOLVANT_SYNTHETIC') == '1', 'A new disposable synthetic instance is required'
token = os.environ['FLY_SYNTHETIC_TOKEN']
output = Path(sys.argv[1])
output.mkdir(parents=True, exist_ok=False)
origin = '2026-12-31T12:00:00Z'
cutoff = '2026-12-31T23:59:59.999999Z'


def call(method, route, payload=None, effective=None):
    headers = {'Authorization': 'Bearer ' + token, 'Accept': 'application/json'}
    if payload is not None:
        headers.update({'Content-Type': 'application/json', 'Idempotency-Key': str(uuid.uuid4()),
                        'If-Match': json.loads(call('GET', 'ledger'))['revision']})
    if effective:
        headers['Effective-At'] = effective
    data = None if payload is None else json.dumps(payload, separators=(',', ':')).encode()
    with urlopen(Request(base + '/' + route, data=data, method=method, headers=headers), timeout=30) as reply:
        return reply.read()


def ledger():
    return json.loads(call('GET', 'ledger'))


assert not ledger()['accounts'] and not ledger()['journals'], 'Refusing a nonempty native household'
accounts = {}
for key, name, amount in [(1, 'Synthetic bank', 10000), (3, 'Synthetic loan A', 60000), (4, 'Synthetic loan B', 30000)]:
    payload = dict(name=name, currency_code='USD')
    if key == 1:
        payload.update(type='asset', account_role='defaultAsset', opening_balance='100.00', opening_balance_date='2026-12-31')
    else:
        payload.update(type='liability', liability_type='loan', liability_direction='credit', interest='0', interest_period='monthly')
    call('POST', 'accounts', payload)
    accounts[key] = next(a['id'] for a in ledger()['accounts'] if a['name'] == name)
    position = dict(account=accounts[key], date='2026-12-31', cents=amount, confirmed=True, source='manual',
                    reference='Synthetic posted bank' if key == 1 else 'Synthetic loan statement', payments=[])
    if key != 1:
        position['payer'] = accounts[1]
    call('POST', 'positions', position)
bills = {}
for key, amount in [(7, 6000), (8, 7000), (9, 30), (10, 1000)]:
    name = 'Synthetic bill ' + str(key)
    call('POST', 'bills', dict(name=name, amount_min=f'{amount / 100:.2f}', amount_max=f'{amount / 100:.2f}',
                             currency_code='USD', date='2027-01-05', repeat_freq='monthly', skip=0,
                             active=True, account_id=accounts[1], partial=False))
    bills[key] = next(b['id'] for b in ledger()['bills'] if b['name'] == name)
call('POST', 'status-context', dict(zone='Etc/UTC', reference='Synthetic native finance example'), origin)
for reference, amount in [('uncertain', -30), ('coupled-a', -1), ('coupled-b', -1)]:
    call('POST', 'observations', dict(reference=reference, account=accounts[1], name=reference,
                                    date='2026-12-31', cents=amount, status='ambiguous',
                                    question='Provider has not confirmed the debit'), cutoff)


def remap(value, field=''):
    if isinstance(value, dict):
        return {key: remap(child, key) for key, child in value.items()}
    if isinstance(value, list):
        return [remap(child, field) for child in value]
    if type(value) is int and field in ('account', 'payer'):
        return accounts[value]
    if type(value) is int and field in ('bill', 'bill_payment', 'payable'):
        return bills[value]
    return value


writes = remap(json.loads(Path(__file__).with_name('financial_writes.json').read_text()))
(output / 'native-writes.json').write_text(json.dumps(writes, indent=2) + '\n')
call('POST', 'financial-records', writes, cutoff)
route = 'status?' + urlencode(dict(cutoff=cutoff))
without = call('GET', route)
(output / 'unknown-without-domain.json').write_bytes(without)
call('POST', 'status-evidence', dict(kind='attempt_domain', observation='uncertain',
                                 supported=['pending', 'complete', 'terminated'], disclose_at='unknown',
                                 reference='Synthetic documented provider outcomes'), cutoff)
original = call('GET', route)
(output / 'two-use-excluded.json').write_bytes(original)
revision = json.loads(original)['revision']
# Correct evidence, not a financial event. Balances must stay identical.
correction = copy.deepcopy(next(v for v in writes['changes'] if v['key'] == 'two-use-limit'))
correction.update(replaces=1, reference='Corrected source: one use allowed')
correction['facts']['terms']['maxUses'] = 1
call('POST', 'financial-records', correction, cutoff)
changed = call('GET', route)
(output / 'one-use-corrected.json').write_bytes(changed)
saved = call('GET', 'status?' + urlencode(dict(revision=revision)))
assert saved == original, 'Saved revision changed'
(output / 'saved-two-use.json').write_bytes(saved)
a, b = json.loads(original), json.loads(changed)
assert a['resources'] == b['resources'], 'A permission correction moved money'
assert a['revision'] != b['revision']
assert next(p for p in a['policies'] if p['kind'] == 'counter')['maxUses'] == 2
assert next(p for p in b['policies'] if p['kind'] == 'counter')['maxUses'] == 1
assert any(s.get('supersedes') for s in b['sources'])
# Same reported amount, different attested inclusion: Net applies the effect once.
inclusion = copy.deepcopy(next(v for v in writes['changes'] if v['key'] == 'bank-basis'))
inclusion.update(replaces=1, reference='Corrected statement coverage: attempt already included')
inclusion['facts']['inclusion'] = 'included'
call('POST', 'financial-records', inclusion, cutoff)
(output / 'one-use-included.json').write_bytes(call('GET', route))
assert call('GET', 'status?' + urlencode(dict(revision=revision))) == original
print('Native financial writes and corrections completed; exact exports saved to', output)
