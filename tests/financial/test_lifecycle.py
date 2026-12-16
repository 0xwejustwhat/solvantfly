from harness import FinancialTest


class Lifecycle(FinancialTest):
    def test_partial_import_correct_split(self):
        a = self.a
        initial = a.snapshot()
        invoice = dict(type='invoice', ref='inv', source_id=a.liability, destination_id=a.expense,
                       budget_id=a.budget, date='2026-01-01', due='2026-01-10', amount=8200, description='Power')
        move = dict(source_id=a.checking, destination_id=a.liability,
                    date='2026-01-02', amount=3000, description='Payment')
        payment = dict(move, type='payment', ref='p', allocations=[dict(target='inv', amount=3000)])
        batch = [dict(type='schedule', ref='power', anchor='2026-01-01', amount=9000,
                      direction='out', account_id=a.checking, name='Power'),
                 dict(invoice, occurrence_id='power@2026-01-01'), payment]
        receipt = a.write('start', initial['revision'], batch)
        partial = a.snapshot()
        self.assertEqual(receipt['revision'], partial['revision'])
        self.assertEqual([5200], [row['remaining'] for row in partial['occurrences']])
        self.assertEqual((47000, -5200, -8200), (a.balance(a.checking), a.balance(a.liability), a.spent()))
        observation = dict(move, type='observe', ref='bank1', provider='bank', source='item1',
                           version=1, status='posted', description='Debit')
        imported = a.write('import', partial['revision'], [observation])
        self.assertEqual(partial['journals'], a.snapshot()['journals'])
        self.assertEqual(imported['revision'], a.write('repeat', imported['revision'], [observation])['revision'])
        correction = dict(payment, type='correct_payment', amount=4000,
                          allocations=[dict(target='inv', amount=4000)])
        corrected = a.write('correct', imported['revision'], [correction])
        self.assertEqual([4200], [row['remaining'] for row in a.snapshot()['occurrences']])
        self.assertEqual(46000, a.balance(a.checking))
        a.write('finish', corrected['revision'], [dict(invoice, ref='second', amount=4800),
                dict(payment, ref='split', amount=9000, allocations=[dict(target='inv', amount=4200),
                                                                    dict(target='second', amount=4800)])])
        final = a.snapshot()
        self.assertEqual((37000, 0, -13000), (a.balance(a.checking), a.balance(a.liability), a.spent()))
        self.assertEqual([0, 0], [row['remaining'] for row in final['occurrences']])
        self.assertEqual(partial, a.snapshot(partial['revision']))
        self.assertEqual(initial, a.snapshot(initial['revision']))

    def test_six_months(self):
        a = self.a
        start = a.snapshot()
        rev = a.write('setup', start['revision'], [dict(type='schedule', ref='water', name='Water',
                      direction='out', account_id=a.checking, anchor='2026-01-31', cadence='monthly', amount=2000),
                      dict(type='schedule', ref='unknown', name='Heating', direction='out')])['revision']
        dates = ['2026-01-31', '2026-02-28', '2026-03-31', '2026-04-30', '2026-05-31', '2026-06-30']
        history = []
        for i, date in enumerate(dates):
            move = dict(date=date, amount=2000, source_id=a.checking, destination_id=a.expense, description='Water')
            rev = a.write('pay'+date, rev, [dict(move, type='payment', ref='manual'+date,
                          allocations=[dict(target='water@'+date, amount=2000)]),
                          dict(move, type='observe', ref='bank'+date, provider='bank', source=date,
                               version=1, status='posted')])['revision']
            view = a.snapshot(as_of=date, through=dates[-1])
            self.assertEqual(50000 - (i+1)*2000, a.balance(a.checking, date))
            self.assertEqual([0]*(i+1)+[2000]*(5-i), [r['remaining'] for r in view['occurrences']])
            self.assertEqual(dates, [r['date'] for r in view['occurrences']])
            self.assertIsNone(view['undated'][0]['amount'])
            self.assertEqual([], view['review'])
            history.append((date, view))
        for date, view in history:
            self.assertEqual(view, a.snapshot(view['revision'], as_of=date, through=dates[-1]))
