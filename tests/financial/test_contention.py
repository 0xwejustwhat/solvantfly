from harness import FinancialTest


class Contention(FinancialTest):
    def setUp(self):
        super().setUp()
        a = self.a
        invoice = dict(type='invoice', ref='power', source_id=a.liability, destination_id=a.expense,
                       budget_id=a.budget, date='2026-01-01', due='2026-01-10', amount=8200, description='Power')
        a.write('invoice', a.snapshot()['revision'], [invoice])
        self.payment = dict(type='payment', ref='manual', source_id=a.checking, destination_id=a.liability,
                            date='2026-01-03', amount=3000, description='Power payment',
                            allocations=[dict(target='power', amount=3000)])

    def assert_payment(self, view, command):
        a = self.a
        amount = command['amount']
        link, = view['allocations']
        self.assertEqual((command['ref'], 'power', amount, True),
                         (link['ref'], link['target'], link['amount'], link['reflected']))
        self.assertEqual([8200 - amount], [row['remaining'] for row in view['occurrences']])
        self.assertEqual([], view['review'])
        self.assertEqual((50000 - amount, amount - 8200, -8200),
                         (a.balance(a.checking), a.balance(a.liability), a.spent()))
        groups = a.api('GET', f'accounts/{a.checking}/transactions?start=2026-01-02&end=2026-01-31')['data']
        self.assertEqual([link['journal_id']], [int(split['transaction_journal_id']) for group in groups
                                               for split in group['attributes']['transactions']])

    def compete(self, before, commands):
        a = self.a
        rev = before['revision']
        results = self.race(*(lambda i=i: a.write(f'try{i}', rev, [commands[i]], (200, 201, 409), worker=i)
                              for i in range(2)), lambda: a.snapshot(worker=2))
        observed = results.pop()
        winner, = [i for i, result in enumerate(results) if 'revision' in result]
        loser = 1 - winner
        self.assertIn('expected_revision', results[loser]['errors'])
        after = a.snapshot()
        self.assertEqual(rev + 1, after['revision'])
        self.assertEqual(after['revision'], results[winner]['revision'])
        self.assertIn(observed, (before, after))
        self.assertEqual(before, a.snapshot(rev))
        a.write(f'try{loser}', rev, [commands[loser]], status=409)
        self.assertEqual(after, a.snapshot())
        self.assert_payment(after, commands[winner])
        return commands[loser]

    def test_competing_allocations(self):
        a = self.a
        commands = [dict(self.payment, ref=ref, amount=amount, allocations=[dict(target='power', amount=amount)])
                    for ref, amount in [('left', 5000), ('right', 6000)]]
        loser = self.compete(a.snapshot(), commands)
        # Refreshing the revision cannot authorize paying more than the remainder.
        after = a.snapshot()
        error = a.write('refreshed', after['revision'], [loser], status=422)
        self.assertIn('commands.0.amount', error['errors'])
        self.assertEqual(after, a.snapshot())

    def test_stale_corrections(self):
        a = self.a
        a.write('pay', a.snapshot()['revision'], [self.payment])
        commands = [dict(self.payment, type='correct_payment', amount=amount,
                         allocations=[dict(target='power', amount=amount)]) for amount in (4000, 4500)]
        self.compete(a.snapshot(), commands)

    def test_identical_retries(self):
        a = self.a
        rev = a.snapshot()['revision']
        first, retry = self.race(lambda: a.write('pay', rev, [self.payment]),
                                 lambda: a.write('pay', rev, [self.payment], worker=1))
        self.assertEqual(first, retry)
        after = a.snapshot()
        self.assertEqual(rev + 1, after['revision'])
        self.assert_payment(after, self.payment)

    def test_matched_import_against_read(self):
        a = self.a
        a.write('pay', a.snapshot()['revision'], [self.payment])
        before = a.snapshot()
        self.assertEqual([], before['evidence'])
        observation = dict(self.payment, type='observe', ref='bank', provider='bank', source='item',
                           version=1, status='posted', description='Debit')
        del observation['allocations']
        receipt, observed = self.race(lambda: a.write('import', before['revision'], [observation]),
                                      lambda: a.snapshot(worker=1))
        after = a.snapshot()
        self.assertEqual(before['revision'] + 1, receipt['revision'])
        self.assertEqual(receipt['revision'], after['revision'])
        self.assertIn(observed, (before, after))
        self.assertEqual(before, a.snapshot(before['revision']))
        evidence, = after['evidence']
        self.assertEqual(('bank', before['allocations'][0]['journal_id']), (evidence['ref'], evidence['journal_id']))
        for key in ('accounts', 'journals', 'allocations', 'occurrences'):
            self.assertEqual(before[key], after[key], key)
        self.assert_payment(after, self.payment)
