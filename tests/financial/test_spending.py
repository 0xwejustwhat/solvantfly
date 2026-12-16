from harness import FinancialTest


class Spending(FinancialTest):
    def post(self, kind, source, destination, amount, date):
        split = dict(type=kind, source_id=source, destination_id=destination, amount=amount,
                     currency_code='USD', date=date, description='Spending test')
        data = self.a.api('POST', 'transactions', {'transactions': [split]}, (200, 201))['data']
        return int(data['id']), int(data['attributes']['transactions'][0]['transaction_journal_id'])

    def test_credit_and_native_correction(self):
        a = self.a
        card = a.account('Visa', 'asset', account_role='ccAsset', credit_card_type='monthlyFull',
                         monthly_payment_date='2026-01-20')
        terms = dict(type='credit', ref='visa', account_id=card, limit=10000, reported_available=3700)
        a.write('terms', a.snapshot()['revision'], [terms, dict(type='credit', ref='other', account_id=a.liability)])
        debit = a.withdraw(a.checking, '20.00')
        purchase = a.withdraw(card, '60.00')
        before = a.snapshot()
        period, = before['spending_periods']
        self.assertCountEqual([debit[1], purchase[1]], period['journal_ids'])
        self.assertEqual((8000, 12000), (period['spent'], period['remaining']))
        self.assertEqual(-period['gross'], a.spent())
        cards = {c['account_id']: c for c in before['credit']}
        self.assertIsNone(cards[a.liability]['available'])
        self.assertEqual(dict(ref='visa', account_id=card, balance=-6000, debt=6000, limit=10000,
                              available=4000, reported_available=3700), cards[card])
        self.post('transfer', a.checking, card, '15.00', '2026-01-11')
        paid = a.snapshot()
        self.assertEqual(period, paid['spending_periods'][0])
        self.assertEqual((46500, -4500), (a.balance(a.checking), a.balance(card)))
        self.assertEqual(5500, next(c['available'] for c in paid['credit'] if c['ref'] == 'visa'))
        a.correct(purchase, '190.00')
        corrected = a.snapshot()
        period, = corrected['spending_periods']
        self.assertEqual((21000, 0, 1000), (period['spent'], period['remaining'], period['variance']))
        a.write('replace', corrected['revision'], [dict(terms, limit=None, reported_available=0)])
        self.assertIsNone(next(c['available'] for c in a.snapshot()['credit'] if c['ref'] == 'visa'))
        self.assertEqual(before, a.snapshot(before['revision']))

    def test_refund_cutoff_expiry_and_deleted_link(self):
        a = self.a
        a.create(f'budgets/{a.budget}/limits', currency_code='USD', amount='200.00',
                 start='2026-02-01', end='2026-02-28')
        revenue = a.account('Returns', 'revenue')
        purchase = a.withdraw(a.checking, '60.00')
        first = self.post('deposit', revenue, a.checking, '10.00', '2026-01-31')
        late = self.post('deposit', revenue, a.checking, '5.00', '2026-02-01')
        link = dict(type='refund', ref='first', purchase_id=purchase[1], journal_id=first[1])
        a.write('links', a.snapshot()['revision'], [link, dict(link, ref='late', journal_id=late[1])])
        self.assertEqual(6000, a.snapshot(as_of='2026-01-30')['spending_periods'][0]['spent'])
        jan = a.snapshot()
        self.assertEqual(15000, jan['spending_periods'][0]['remaining'])
        feb = a.snapshot(as_of='2026-02-01')
        old, new = feb['spending_periods']
        self.assertEqual((6000, 1000, 5000, 0, True), tuple(old[k] for k in ('gross', 'refunded', 'spent', 'remaining', 'expired')))
        self.assertEqual(20000, new['remaining'])
        self.assertEqual({'first': True, 'late': False}, {r['ref']: r['restored'] for r in feb['refunds']})
        a.write('duplicate', feb['revision'], [dict(link, ref='again')], status=422)
        self.assertEqual(45500, a.balance(a.checking, '2026-02-01'))
        a.api('DELETE', f'transactions/{first[0]}', status=204)
        after = a.snapshot()
        self.assertEqual(6000, after['spending_periods'][0]['spent'])
        self.assertTrue(any(r.get('ref') == 'first' for r in after['review']))
        self.assertEqual(jan, a.snapshot(jan['revision']))

    def test_invalid_or_foreign_links_are_atomic(self):
        a = self.a
        purchase = a.withdraw(a.checking, '10.00')
        foreign = self.b.withdraw(self.b.checking, '10.00')
        revenue = a.account('Refunds', 'revenue')
        deposit = self.post('deposit', revenue, a.checking, '15.00', '2026-01-11')
        before = a.snapshot()
        credit = dict(type='credit', ref='card', account_id=a.liability)
        link = dict(type='refund', ref='return', purchase_id=purchase[1], journal_id=deposit[1])
        for i, bad in enumerate([dict(credit, account_id=self.b.checking), dict(credit, limit=1.5),
                                 dict(credit, reported_available=-1), dict(credit, ref='another'),
                                 link, dict(link, purchase_id=foreign[1]), dict(link, journal_id=purchase[1])]):
            a.write(f'invalid-{i}', before['revision'], [credit, bad], status=422)
        self.assertEqual(before, a.snapshot())
