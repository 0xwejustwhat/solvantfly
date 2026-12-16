from harness import FinancialTest


def position(snapshot, account):
    return {row['id']: row for row in snapshot['accounts']}[account]


class History(FinancialTest):
    def test_snapshot(self):
        a = self.a
        initial = a.snapshot()
        self.assertEqual(('USD', 2, 'UTC'), (initial['currency'], initial['scale'], initial['timezone']))
        self.assertEqual(50000, position(initial, a.checking)['balance'])
        self.assertEqual(0, position(initial, a.liability)['balance'])
        self.assertNotIn(self.b.checking, [row['id'] for row in initial['accounts']])
        self.assertEqual(initial, a.snapshot(worker=1))
        a.snapshot(2147483647, status=404)
        a.snapshot(through='2026-01-30', status=422)
        a.api('GET', f'financial-snapshot?as_of=2026-01-31&through=2026-02-28&user_group_id={self.b.group}',
              status=(401, 403, 404, 422))
        self.assertEqual(initial, a.snapshot())

    def test_backdate_and_unread_revisions(self):
        a = self.a
        bank = a.account('Separate', 'asset', account_role='defaultAsset',
                         opening_balance='100.00', opening_balance_date='2026-01-01')
        before = a.snapshot()
        self.assertEqual(10000, position(before, bank)['balance'])
        group, journal = a.withdraw(bank, '35.00')
        current = a.snapshot()
        self.assertEqual(6500, a.balance(bank))
        self.assertEqual(6500, position(current, bank)['balance'])
        self.assertIn(journal, position(current, bank)['movement_ids'])
        earlier = a.snapshot(as_of='2026-01-09')
        self.assertEqual(10000, position(earlier, bank)['balance'])
        self.assertEqual([journal], [row['id'] for row in earlier['future_movements']])
        a.write('stale', before['revision'], [{'type': 'wallet'}], status=409)
        self.assertEqual(current, a.snapshot())
        a.correct((group, journal), '40.00')
        a.api('DELETE', f'transactions/{group}', status=204)
        after = a.snapshot()
        self.assertEqual(10000, a.balance(bank))
        self.assertEqual(10000, position(after, bank)['balance'])
        self.assertNotIn(journal, position(after, bank)['movement_ids'])
        self.assertEqual(before, a.snapshot(before['revision']))
        self.assertEqual(current, a.snapshot(current['revision']))
        unseen = after['revisions'][len(current['revisions']):-1]
        self.assertEqual(1, len(unseen), 'one material revision per native correction')
        intermediate = a.snapshot(unseen[0])
        self.assertEqual(6000, position(intermediate, bank)['balance'])
        self.assertIn(journal, position(intermediate, bank)['movement_ids'])

    def test_native_race(self):
        a = self.a
        start = a.snapshot()
        one, two, view = self.race(lambda: a.withdraw(a.checking, '35.00'),
                                   lambda: a.withdraw(a.checking, '10.00', worker=1),
                                   lambda: a.snapshot(worker=2))
        final = a.snapshot()
        revisions = final['revisions'][len(start['revisions']):]
        self.assertEqual(2, len(revisions))
        mid = a.snapshot(revisions[0])
        self.assertIn(view, [start, mid, final])
        opening = set(position(start, a.checking)['movement_ids'])
        for snapshot, choices in [(mid, [(46500, {one[1]}), (49000, {two[1]})]),
                                  (final, [(45500, {one[1], two[1]})])]:
            row = position(snapshot, a.checking)
            self.assertIn((row['balance'], set(row['movement_ids']) - opening), choices)
        self.assertEqual(45500, a.balance(a.checking))
        self.assertEqual(-4500, a.spent())

    def test_concurrent_replay(self):
        a = self.a
        start = a.snapshot()
        change = [{'type': 'wallet'}]
        first, retry, view = self.race(lambda: a.write('setup', start['revision'], change),
                                       lambda: a.write('setup', start['revision'], change, worker=1),
                                       lambda: a.snapshot(worker=2))
        self.assertEqual(first, retry)
        final = a.snapshot()
        self.assertIn(view, [start, final])
        self.assertEqual(start['revisions'] + [first['revision']], final['revisions'])
        self.assertEqual([0], [r['balance'] for r in final['accounts'] if r['name'] == 'Cash on hand'])
        a.write('setup', final['revision'], change, status=409)
        a.write('again', final['revision'], change)
        self.assertEqual(final, a.snapshot())
