"""Parent-owned authenticated native write/correction test in an EMPTY local Fly.

Uses existing authentication, installs nothing, and never invokes Net. The output
files are exact HTTP response bytes for the parent's independent wire/Net checks.
"""
import copy
import ipaddress
import json
import os
import sys
import uuid
from pathlib import Path
from urllib.error import HTTPError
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
close = '2026-12-31T23:59:59Z'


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


def refuse(payload, label):
    before = ledger()
    try:
        call('POST', 'financial-records', payload, close)
    except HTTPError as error:
        assert error.code in (409, 422), (label, error.code, error.read())
    else:
        raise AssertionError('Expected rejection: ' + label)
    assert ledger() == before, 'Rejected command mutated the ledger: ' + label


initial = ledger()
assert not initial['accounts'] and not initial['journals'] and not initial['bills']
assert not initial.get('financial_records'), 'Refusing a nonempty native household'
accounts = {}
for key, name, amount in [(1, 'Clearing bank', 10000), (2, 'Clearing reserve', 8000), (3, 'Clearing facility', 5000)]:
    payload = dict(name=name, currency_code='USD')
    if key != 3:
        payload.update(type='asset', account_role='defaultAsset', opening_balance=f'{amount // 100}.{amount % 100:02d}', opening_balance_date='2026-12-31')
    else:
        payload.update(type='liability', liability_type='loan', liability_direction='credit', interest='0', interest_period='monthly')
    call('POST', 'accounts', payload)
    accounts[key] = next(a['id'] for a in ledger()['accounts'] if a['name'] == name)
    position = dict(account=accounts[key], date='2026-12-31', cents=amount, confirmed=True, source='manual',
                    reference='Synthetic posted clearing position', payments=[])
    if key == 3:
        position['payer'] = accounts[1]
    call('POST', 'positions', position)
bills = {}
for key, amount, day in [(7, 6000, '2027-01-05'), (8, 2000, '2027-01-01'), (9, 1000, '2027-01-02')]:
    name = 'Clearing bill ' + str(key)
    cents = f'{amount // 100}.{amount % 100:02d}'
    call('POST', 'bills', dict(name=name, amount_min=cents, amount_max=cents, currency_code='USD',
                             date=day, repeat_freq='monthly', skip=0, active=True, account_id=accounts[1], partial=False))
    bills[key] = next(b['id'] for b in ledger()['bills'] if b['name'] == name)
call('POST', 'status-context', dict(zone='Etc/UTC', reference='Synthetic native clearing agreements'), origin)


def remap(value, field=''):
    if isinstance(value, dict):
        return {key: remap(child, key) for key, child in value.items()}
    if isinstance(value, list):
        return [remap(child, field) for child in value]
    if type(value) is int and field in ('account', 'repay_from', 'destination', 'apply_from'):
        return accounts[value]
    if type(value) is int and field == 'bill':
        return bills[value]
    return value


writes = remap(json.loads(Path(__file__).with_name('clearing_writes.json').read_text()))
(output / 'native-commands.json').write_text(json.dumps(writes, indent=2) + '\n')
before = ledger()
# A complete upload of the wire vocabulary is not a native financial command.
refuse(dict(clearing=dict(access=[]), contract='solvant.snapshot/04'), 'wire upload')
call('POST', 'financial-records', writes, close)
route = 'status?' + urlencode(dict(cutoff=close))
original = call('GET', route)
(output / 'clearing-original.json').write_bytes(original)
a = json.loads(original)
revision = a['revision']
assert a['householdDate'] == close and len(a['clearing']['facilities']) == 1
assert len(a['clearing']['invoices']) == 1 and len(a['conditions']) == 1
assert not a['claims'], 'Clearing invoices were duplicated as core claims'
after = ledger()
for key in ('accounts', 'positions', 'journals', 'bills', 'allocations'):
    assert before[key] == after[key], 'Evidence write changed native ' + key

correction = copy.deepcopy(next(v for v in writes['changes'] if v['key'] == 'bank-access'))
refuse(correction, 'stale expected version')
correction.update(replaces=1, reference='Corrected allowance: one daily submission')
correction['facts']['daily_count'] = 1
bad = copy.deepcopy(correction)
bad['facts']['send'] = ['arbitrary-wire-alias']
refuse(bad, 'wire alias instead of native rail identity')
call('POST', 'financial-records', correction, close)
changed = call('GET', route)
(output / 'clearing-corrected.json').write_bytes(changed)
b = json.loads(changed)
assert a['resources'] == b['resources'] and a['revision'] != b['revision']
assert a['clearing']['access'][0]['count'] == 4 and b['clearing']['access'][0]['count'] == 1
assert any(s.get('supersedes') for s in b['sources'])
assert call('GET', 'status?' + urlencode(dict(revision=revision))) == original
(output / 'clearing-saved-original.json').write_bytes(call('GET', 'status?' + urlencode(dict(revision=revision))))
# A new native position invalidates the attested closure, without silently renewing it.
position = dict(account=accounts[1], date='2026-12-31', cents=9999, confirmed=True, source='manual',
                reference='Corrected bank closing position: one cent less', payments=[])
call('POST', 'positions', position, close)
stale = call('GET', route)
(output / 'clearing-stale.json').write_bytes(stale)
s = json.loads(stale)
assert 'clearing' not in s and any(g['field'] == 'clearing' and g['reason'] == 'conflict' for g in s['gaps'])
refresh = copy.deepcopy(next(v for v in writes['changes'] if v['key'] == 'daily-close'))
refresh.update(replaces=1, reference='Reconciled closed daily evidence after position correction')
call('POST', 'financial-records', refresh, close)
renewed = call('GET', route)
(output / 'clearing-reconciled.json').write_bytes(renewed)
r = json.loads(renewed)
assert r['clearing']['access'][0]['count'] == 1
assert sorted(x['value'] for x in r['resources']) == [8000, 9999]
assert call('GET', 'status?' + urlencode(dict(revision=revision))) == original
# Evidence versions remain append-only identities visible through the native ledger.
versions = {x['id']: x['version'] for x in ledger()['financial_records']}
assert versions['bank-access'] == versions['daily-close'] == 2
assert all(versions[x['key']] == 1 for x in writes['changes'] if x['key'] not in ('bank-access', 'daily-close'))
print('Native clearing recording, rejection rollback, correction, stale basis and saved revision checks passed:', output)
