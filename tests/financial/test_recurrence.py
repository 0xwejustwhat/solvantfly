from harness import FinancialTest


class Recurrence(FinancialTest):
    def monthly(self):
        return dict(type='schedule', ref='water', direction='out', required=True,
                    account_id=self.a.checking, anchor='2026-01-31', cadence='monthly', amount=5000)

    def test_partial_arrears_survive_end_and_rolling_windows(self):
        a = self.a
        payment = dict(type='payment', ref='partial', date='2026-02-28', amount=1200,
                       source_id=a.checking, destination_id=a.expense, description='Water',
                       allocations=[dict(target='water@2026-02-28', amount=1200)])
        rev = a.write('setup', a.snapshot()['revision'], [self.monthly(), payment])['revision']
        end = dict(type='schedule_end', ref='water', effective_from='2026-02-28')
        a.write('orphan', rev, [end], status=422)
        a.write('end', rev, [dict(end, effective_from='2026-04-01')])
        for day in ['2026-03-01', '2026-03-31']:
            view = a.snapshot(as_of=day, through='2026-04-30')
            self.assertCountEqual([('water@2026-01-31', 5000, 'overdue'),
                                   ('water@2026-02-28', 3800, 'overdue'),
                                   ('water@2026-03-31', 5000, 'open')],
                                  [(r['id'], r['remaining'], r['status']) for r in view['occurrences']])
        self.assertEqual(48800, a.balance(a.checking, '2026-04-30'))

    def test_moved_payday_before_end_cannot_be_silently_removed(self):
        a = self.a
        rule = dict(self.monthly(), ref='pay', direction='in')
        move = dict(type='schedule_exception', ref='pay', original_date='2026-03-31', date='2026-02-28')
        change = dict(type='schedule_change', ref='pay', effective_from='2026-03-01', amount=6000)
        rev = a.write('setup', a.snapshot()['revision'], [rule, move, change])['revision']
        end = dict(type='schedule_end', ref='pay', effective_from='2026-03-01')
        a.write('lose', rev, [end], status=422)
        rows = a.snapshot(as_of='2026-03-01', through='2026-03-01')['occurrences']
        self.assertCountEqual([('pay@2026-01-31', '2026-01-31', 5000),
                               ('pay@2026-02-28', '2026-02-28', 5000),
                               ('pay@2026-03-31', '2026-02-28', 6000)],
                              [(r['id'], r['date'], r['amount']) for r in rows])
        self.assertTrue(all(r['status'] == 'missed_income' for r in rows))

    def test_clipped_exception_and_prospective_terms(self):
        a = self.a
        before = a.snapshot()
        move = dict(type='schedule_exception', ref='water', original_date='2026-02-28', date='2026-03-02')
        change = dict(type='schedule_change', ref='water', effective_from='2026-03-01', amount=7000)
        rev = a.write('setup', before['revision'], [self.monthly(), move, change,
                      dict(change, effective_from='2026-02-01', amount=6000)])['revision']
        self.assertEqual(['water@2026-01-31'], [r['id'] for r in a.snapshot()['occurrences']])
        a.write('invalid', rev, [dict(move, original_date='2026-03-28')], status=422)
        a.write('edit', rev, [dict(type='schedule_exception', ref='water',
                                   original_date='2026-02-28', amount=5500)])
        for pin, amount in [(rev, 6000), (None, 5500)]:
            view = a.snapshot(pin, through='2026-04-30')
            self.assertEqual(before['journals'], view['journals'])
            self.assertCountEqual([('water@2026-01-31', '2026-01-31', 5000),
                                   ('water@2026-02-28', '2026-03-02', amount),
                                   ('water@2026-03-31', '2026-03-31', 7000),
                                   ('water@2026-04-30', '2026-04-30', 7000)],
                                  [(r['id'], r['date'], r['amount']) for r in view['occurrences']])

    def test_inclusive_day_90_and_other_cadences(self):
        a = self.a
        rule = self.monthly()
        a.write('setup', a.snapshot()['revision'], [
            dict(rule, ref='twice', cadence='twice_monthly', days=[15, 31]),
            dict(rule, ref='weekly', cadence='weekly'),
            dict(rule, ref='fortnight', cadence='fortnightly'),
            dict(rule, ref='custom', cadence='irregular', dates=['2026-01-31', '2026-03-31', '2026-04-01']),
            dict(rule, ref='once', cadence='once', anchor='2026-04-01')])
        rows = a.snapshot(as_of='2026-01-01', through='2026-03-31')['occurrences']
        expected = {'twice': ['01-31', '02-15', '02-28', '03-15', '03-31'],
                    'weekly': ['01-31', '02-07', '02-14', '02-21', '02-28', '03-07', '03-14', '03-21', '03-28'],
                    'fortnight': ['01-31', '02-14', '02-28', '03-14', '03-28'],
                    'custom': ['01-31', '03-31']}
        self.assertCountEqual([f'{ref}@2026-{d}' for ref, dates in expected.items() for d in dates],
                              [r['id'] for r in rows])
        later = a.snapshot(as_of='2028-02-29', through='2028-03-31')['occurrences']
        self.assertCountEqual(['2028-02-15', '2028-02-29', '2028-03-15', '2028-03-31'],
                              [r['date'] for r in later if r['ref'] == 'twice' and r['date'] >= '2028-02-01'])
        self.assertCountEqual(['2028-03-11', '2028-03-25'],
                              [r['date'] for r in later if r['ref'] == 'fortnight' and r['date'] >= '2028-03-01'])
