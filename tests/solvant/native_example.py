"""Native recording/correction exercise against a NEW disposable local Fly instance.

Uses existing authentication unchanged. Never uploads Wire JSON. Must run inside
an isolated --network none container when following the assignment restrictions.
"""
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


ledger = json.loads(call('GET', 'ledger'))
assert not ledger['accounts'] and not ledger['journals'], 'Refusing a nonempty native household'
call('POST', 'accounts', {'name': 'Synthetic Harbor', 'type': 'asset', 'account_role': 'defaultAsset',
                         'currency_code': 'USD', 'opening_balance': '100.00',
                         'opening_balance_date': '2026-12-30'})
ledger = json.loads(call('GET', 'ledger'))
account = next(a['id'] for a in ledger['accounts'] if a['name'] == 'Synthetic Harbor')
position = {'account': account, 'date': '2026-12-30', 'cents': 10000, 'confirmed': True,
            'source': 'manual', 'reference': 'Synthetic statement', 'payments': []}
call('POST', 'positions', position)
origin = '2026-12-30T23:59:59.999999Z'
cutoff = '2026-12-31T23:59:59.999999Z'
call('POST', 'status-context', {'zone': 'Etc/UTC', 'reference': 'Disposable native example'}, origin)
call('POST', 'observations', {'reference': 'supplies', 'account': account, 'name': 'Supplies',
                            'date': '2026-12-31', 'cents': -100, 'status': 'posted'}, cutoff)
call('POST', 'observations', {'reference': 'uncertain', 'account': account, 'name': 'Unconfirmed purchase',
                            'date': '2026-12-31', 'cents': -30, 'status': 'ambiguous',
                            'question': 'Did the bank post this debit?'}, cutoff)
route = 'status?' + urlencode({'cutoff': cutoff})
old = call('GET', route)
(output / 'unknown-without-domain.json').write_bytes(old)
revision = json.loads(old)['revision']
call('POST', 'status-evidence', {'kind': 'attempt_domain', 'observation': 'uncertain',
                               'supported': ['pending', 'complete', 'terminated'],
                               'disclose_at': 'unknown', 'reference': 'Synthetic provider support'}, cutoff)
(output / 'unknown-with-domain.json').write_bytes(call('GET', route))
position['cents'] = 10001
position['reference'] = 'Corrected synthetic statement'
call('POST', 'positions', position, origin)
fresh = call('GET', route)
(output / 'fresh-past-cutoff.json').write_bytes(fresh)
saved = call('GET', 'status?' + urlencode({'revision': revision}))
(output / 'saved-old-revision.json').write_bytes(saved)
assert old == saved, 'Saved revision changed'
assert json.loads(fresh)['revision'] != revision, 'Fresh past pull did not change'
old_resource = json.loads(old)['resources'][0]
new_resource = next(r for r in json.loads(fresh)['resources'] if r['id'] == old_resource['id'])
assert old_resource['value'] == 9900 and new_resource['value'] == 9901
assert json.loads(fresh)['householdDate'] == cutoff
print('Native example passed; exact response bytes saved to', output)
