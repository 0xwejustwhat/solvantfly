from harness import FinancialTest


class Income(FinancialTest):
    def setUp(self):
        super().setUp()
        a = self.a
        self.cash = a.account('Payroll checking', 'asset', account_role='defaultAsset')
        self.employer = a.account('Employer', 'revenue')
        self.schedule = dict(type='schedule', ref='pay', name='Payday', direction='in', account_id=self.cash)
        self.deposit = dict(type='payment', ref='actual', posting='deposit', description='Payroll',
                            source_id=self.employer, destination_id=self.cash)

    def assert_deposit(self, view, date, amount):
        balance, = [row['balance'] for row in view['accounts'] if row['id'] == self.cash]
        self.assertEqual(amount, balance)
        self.assertEqual(amount, self.a.balance(self.cash, view['as_of']))
        journal, = [row for row in view['journals'] if row['destination_id'] == self.cash]
        self.assertEqual(('deposit', self.employer, date, amount, True),
                         (journal['type'], journal['source_id'], journal['date'], journal['amount'], journal['reflected']))
        self.assertEqual([], view['future_movements'])
        return journal['id']

    def test_late_january_deposit_does_not_replace_february(self):
        a = self.a
        january, february = 'pay@2026-01-31', 'pay@2026-02-28'
        date = '2026-02-03'
        link = dict(target=january, amount=26000, full=True)
        allocate = dict(type='allocate', ref='actual', allocations=[link])
        a.write('late', a.snapshot()['revision'], [dict(self.schedule, anchor='2026-01-31', cadence='monthly',
                amount=41000), dict(self.deposit, date=date, amount=26000, allocations=[link])])
        linked = a.snapshot(as_of=date)
        journal = self.assert_deposit(linked, date, 26000)
        self.assertEqual(0, a.balance(self.cash, '2026-01-31'))
        self.assertEqual([(january, 0, 'settled'), (february, 41000, 'open')],
                         [(r['id'], r['remaining'], r['status']) for r in linked['occurrences']])
        self.assertEqual([dict(link, ref='actual', journal_id=journal, reflected=True, date=date)], linked['allocations'])
        self.assertEqual([], linked['review'])
        a.write('reuse', linked['revision'], [dict(type='link_payment', ref='duplicate', journal_id=journal,
                allocations=[dict(link, target=february)])], status=422)
        self.assertEqual(linked, a.snapshot(as_of=date))
        a.write('unlink', linked['revision'], [dict(allocate, allocations=[])])
        unlinked = a.snapshot(as_of=date)
        self.assertEqual([], unlinked['allocations'])
        self.assertEqual([(january, 41000, 'missed_income'), (february, 41000, 'open')],
                         [(r['id'], r['remaining'], r['status']) for r in unlinked['occurrences']])
        self.assertEqual([('unallocated', journal)], [(r['reason'], r['journal_id']) for r in unlinked['review']])
        self.assertEqual(journal, self.assert_deposit(unlinked, date, 26000))
        a.write('relink', unlinked['revision'], [allocate])
        restored = a.snapshot(as_of=date)
        for key in ('accounts', 'journals', 'occurrences', 'allocations', 'review'):
            self.assertEqual(linked[key], restored[key], key)
        self.assertEqual(journal, self.assert_deposit(restored, date, 26000))
        self.assertEqual(unlinked, a.snapshot(unlinked['revision'], as_of=date))

    def test_reduced_paycheck_partial_then_full_replacement(self):
        a = self.a
        day = '2026-01-15'
        partial = dict(target='pay@' + day, amount=7000, full=False)
        a.write('received', a.snapshot()['revision'], [dict(self.schedule, anchor=day, amount=20000),
                dict(type='schedule', ref='rent', name='Rent', direction='out', account_id=self.cash,
                     amount=12000, anchor='2026-01-17'),
                dict(self.deposit, amount=7000, date=day, allocations=[partial])])
        first = a.snapshot(as_of=day)
        journal = self.assert_deposit(first, day, 7000)
        for full in (False, True):
            if full:
                a.write('replace', first['revision'], [dict(type='allocate', ref='actual',
                        allocations=[dict(partial, full=True)])])
            for cutoff in (day, '2026-01-16'):
                view = a.snapshot(as_of=cutoff)
                self.assertEqual(journal, self.assert_deposit(view, day, 7000))
                self.assertEqual([], view['review'])
                self.assertEqual([dict(partial, full=full, ref='actual', date=day, reflected=True,
                                       journal_id=journal)], view['allocations'])
                pay, rent = view['occurrences']
                status = 'settled' if full else ('open' if cutoff == day else 'missed_income')
                self.assertEqual((partial['target'], 20000, 0 if full else 13000, status),
                                 (pay['id'], pay['amount'], pay['remaining'], pay['status']))
                self.assertEqual(('rent', self.cash, 12000), (rent['ref'], rent['account_id'], rent['remaining']))
                if full:
                    cash = next(row['balance'] for row in view['accounts'] if row['id'] == self.cash)
                    self.assertEqual(5000, rent['arithmetic_amount'] - cash - pay['arithmetic_amount'])
        self.assertEqual(first, a.snapshot(first['revision'], as_of=day))
