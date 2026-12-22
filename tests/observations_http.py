"""Observation identity checks against a disposable authenticated API."""
import json
from urllib.error import HTTPError
from urllib.request import Request, urlopen
from uuid import uuid4


def run(server):
    assert __debug__
    get = server.get

    def write(body, path='observations', status=200, key=None, pin=None, method='POST'):
        before = get('ledger')
        request = Request(server.base + path, json.dumps(body).encode(), {
            'Accept': 'application/json', 'Content-Type': 'application/json',
            'Authorization': 'Bearer ' + server.token, 'Idempotency-Key': key or str(uuid4()),
            'If-Match': pin or before['revision']}, method=method)
        try:
            with urlopen(request, timeout=10) as response:
                receipt = json.load(response)
        except HTTPError as exc:
            assert exc.code == status, (body, exc.code, exc.read()[:300])
            assert get('ledger') == before
            return before
        assert status == 200, body
        if method != 'DELETE':  # Deleted native resources no longer resolve by route ID.
            with urlopen(request, timeout=10) as replay:
                assert json.load(replay) == receipt
        after = get('ledger')
        assert receipt['revision'] == after['revision'] != before['revision']
        assert get('ledger?revision=' + after['revision']) == after
        return after

    def asset(name):
        state = write(dict(name=name, type='asset', currency_code='USD', account_role='defaultAsset'), 'accounts')
        return next(a['id'] for a in state['accounts'] if a['name'] == name)

    account, other = asset('Current'), asset('Secondary')
    day = '2028-05-10'
    row = dict(account=account, date=day, name='Stationery', cents=-845, status='posted')
    tx = dict(type='withdrawal', date=day, amount='8.45', description=row['name'],
              currency_code='USD', source_id=str(account), destination_name='Shop')
    before = write(dict(transactions=[tx]), 'transactions')
    original, = before['journals']
    new = dict(row, reference='entry-a', identity='new')
    key = str(uuid4())
    after = write(new, key=key)
    assert len(after['journals']) == 2 and original in after['journals']
    created, = after['observations']
    assert created['created_journal'] and created['identity'] == 'new'
    payment, = [j for j in after['journals'] if j['id'] == created['journal']]
    assert payment != original and payment['type'] == 'Withdrawal'
    assert sorted(t['cents'] for t in payment['legs']) == [-845, 845]
    assert dict(account=account, cents=-845) in payment['legs']
    assert get('ledger?revision=' + before['revision']) == before
    write(dict(new, reference='changed'), key=key, pin=before['revision'], status=409)
    write(dict(new, reference='stale'), pin=before['revision'], status=409)
    write(new, status=422)
    for change in (dict(status='pending'), dict(cents=845), dict(identity=None), dict(splits=[])):
        write(dict(new, reference='invalid') | change, status=422)
    write(dict(row, reference=new['reference'], status='removed'), status=422)

    candidates = write(dict(transactions=[tx]), 'transactions')
    selected, = [j for j in candidates['journals'] if j not in after['journals']]
    bind = dict(row, reference='entry-b', identity='existing', journal_id=selected['id'])
    for change in (dict(account=other), dict(date='2028-05-11'), dict(cents=-846),
                   dict(journal_id=payment['id']), dict(journal_id=999999),
                   dict(journal_id=str(selected['id'])), dict(journal_id=True),
                   dict(identity='new'), dict(identity=None), dict(identity='auto'),
                   dict(status='pending'), dict(cents=845), dict(pending_reference='auth'),
                   dict(splits=[])):
        write(bind | change, status=422)
    write(dict(row, reference='missing', identity='existing'), status=422)
    write(dict(row, reference='implicit', journal_id=selected['id']), status=422)
    link_key = str(uuid4())
    linked = write(bind, key=link_key)
    assert linked['journals'] == candidates['journals']
    first, second = linked['observations']
    assert first == created and second['identity'] == 'existing'
    assert second['journal'] == selected['id'] and not second['created_journal']
    write(dict(bind, reference='another'), status=422)
    write(dict(bind, journal_id=original['id']), status=422)
    legacy = write(dict(row, reference='import'))['observations'][-1]
    assert legacy['journal'] == original['id'] and not legacy['created_journal'] and 'identity' not in legacy
    write(dict(bind, reference='claimed', journal_id=original['id']), status=422)

    bill = write(dict(name='Monthly dues', date=day, amount_min='20.00', amount_max='20.00', active=True,
                      currency_code='USD', repeat_freq='monthly', account_id=account), 'bills')['bills'][0]['id']
    budget = write(dict(kind='spending', account_id=account, name='Supplies', date=day,
                        cents=2000), 'expectations')['limits'][0]['budget']
    for field, value in [('bill_id', bill), ('budget_id', budget), (None, None)]:
        data = tx | ({field: str(value)} if field else {})
        journal = write(dict(transactions=[data]), 'transactions')['journals'][-1]
        if field:
            assert journal['bill'] == bill if field == 'bill_id' else journal['budgets'] == [budget]
        else:
            write(dict(kind='allocation', journal=journal['id'], bill=bill, date=day, cents=100), 'terms')
        write(dict(bind, reference='ineligible', journal_id=journal['id']), status=422)

    # Native edits must not carry a trusted binding to a changed payment.
    edited = write(dict(transactions=[dict(transaction_journal_id=str(selected['id']), description='Revised')]),
                   'transactions/' + str(selected['group']), method='PUT')
    stale = edited['observations'][1]
    assert stale['identity'] == 'existing' and stale['status'] == 'ambiguous' and stale['journal'] is None
    assert get('ledger?revision=' + linked['revision']) == linked
    reversed_state = write({}, 'transactions/' + str(payment['group']), method='DELETE')
    reversed_row = reversed_state['observations'][0]
    assert reversed_row['status'] == 'ambiguous' and reversed_row['journal'] is None
    for body, request_id, prior, result in [(new, key, before, after), (bind, link_key, candidates, linked)]:
        retry = Request(server.base + 'observations', json.dumps(body).encode(), {
            'Accept': 'application/json', 'Content-Type': 'application/json',
            'Authorization': 'Bearer ' + server.token, 'Idempotency-Key': request_id,
            'If-Match': prior['revision']})
        with urlopen(retry, timeout=10) as response:
            assert json.load(response) == {'revision': result['revision']}
        assert get('ledger') == reversed_state
    print('Observation identity HTTP checks passed')
