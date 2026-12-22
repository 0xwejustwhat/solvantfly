"""Authenticated contract checks for an empty disposable API fixture."""
import json
from urllib.error import HTTPError
from urllib.request import Request, urlopen
from uuid import uuid4


def run(server):
    assert __debug__
    get = server.get

    def post(body, path='terms', status=200, revision=None):
        before = get('ledger')
        request = Request(server.base + path, json.dumps(body).encode(), {
            'Accept': 'application/json', 'Content-Type': 'application/json',
            'Authorization': 'Bearer ' + server.token, 'Idempotency-Key': str(uuid4()),
            'If-Match': revision or before['revision']})
        try:
            with urlopen(request, timeout=10) as response:
                receipt = json.load(response)
        except HTTPError as exc:
            assert exc.code == status, (body, exc.code, exc.read()[:300])
            assert get('ledger') == before
            return before
        assert status == 200, body
        with urlopen(request, timeout=10) as replay:
            assert json.load(replay) == receipt
        after = get('ledger')
        assert receipt['revision'] == after['revision'] != before['revision']
        assert get('ledger?revision=' + after['revision']) == after
        return after

    def asset(name, credit=False):
        data = dict(name=name, type='asset', currency_code='USD', account_role='defaultAsset')
        if credit:
            data.update(account_role='ccAsset', credit_card_type='monthlyFull', monthly_payment_date='2028-05-10')
        accounts = post(data, 'accounts')['accounts']
        return next(a['id'] for a in accounts if a['name'] == name)

    bank, pocket, card = asset('Current'), asset('Pocket'), asset('Charge', True)
    day = '2028-05-10'
    bill = post(dict(name='Dues', date=day, amount_min='75.00', amount_max='75.00', active=True,
                     currency_code='USD', repeat_freq='monthly', account_id=bank), 'bills')['bills'][0]['id']
    post(dict(kind='statement', account=card, source=bank, date='2028-04-29', cents=6200))
    election = dict(kind='election', bill=bill, date=day, cutoff='2028-05-09T15:15', first=3100,
                    second='2028-05-16', amounts=[3100, 4100], dates=['2028-05-16', '2028-05-18'])
    payoff = dict(kind='payoff', account=card, date=day, time='13:25', minimum=None,
                  close='2028-05-15', due='2028-06-10', release_min=1, release_max=5,
                  available=3200, observed='2028-05-08')
    tender = dict(kind='tender', bill=bill, date=day, cutoff='2028-05-11T09:30', cards=[card],
                  fee=125, stops=None, continuous=True)
    provision = dict(kind='provision', account=pocket, source=bank, use='food', date=day,
                     cents=2300, reload=8100, reload_day=1)
    cases = [
        (election, dict(first=4100), [dict(first=1), dict(amounts=[3100, 7501]), dict(second=day),
                                    dict(dates=[day, '2028-05-16']), dict(amounts=[3100, True])]),
        (payoff, dict(available=9000, observed='2028-05-12'), [dict(time='25:00'), dict(release_min=6),
                    dict(account=bank), dict(date='2028-05-12'), dict(minimum=6201)]),
        (tender, dict(stops=False), [dict(cards=[bank]), dict(cards=[card, card]), dict(stops=1),
                                    dict(cutoff='2028-02-31T12:00'), dict(date='2028-05-11')]),
        (provision, dict(use='cash', reload=0), [dict(source=pocket), dict(source=card), dict(use='cash'),
                                               dict(use='other'), dict(reload_day=32)])]
    failures = []
    for term, _, _ in cases:
        try:
            post(term)
        except AssertionError as error:
            failures.append(str(error))
    assert not failures, failures
    original = get('ledger')
    for term, change, invalid in cases:
        key = term['kind'] + 's'
        row, = original[key]
        expected = dict(term, id=row['id'])
        del expected['kind']
        assert row == expected
        post(term, status=422)
        for fields in invalid:
            post(dict(term, id=row['id'], **fields), status=422)
        edit = dict(term, id=row['id'], **change)
        assert post(edit)[key] == [dict(expected, **change)]
        post(edit, status=409, revision=original['revision'])
        assert get('ledger?revision=' + original['revision']) == original
        assert post(dict(kind=term['kind'], id=row['id'], remove=True))[key] == []
        print(key, 'OK', flush=True)
