from harness import FinancialTest


class Native(FinancialTest):
    def test_households(self):
        self.assertNotEqual(self.a.group, self.b.group)
        for a, b in ((self.a, self.b), (self.b, self.a)):
            self.assertEqual(50000, a.balance(a.checking))
            self.assertEqual(0, a.balance(a.liability))
            a.api('GET', f'accounts/{b.checking}', status=(403, 404))
            a.api('GET', f'budgets/{b.budget}', status=(403, 404))

    def test_native_backdate(self):
        a = self.a
        group = a.withdraw(a.checking, '35.00')
        self.assertEqual(46500, a.balance(a.checking))
        self.assertEqual(50000, a.balance(a.checking, '2026-01-09'))
        self.assertEqual(-3500, a.spent())
        a.correct(group, '40.00')
        self.assertEqual(46000, a.balance(a.checking))
        self.assertEqual(-4000, a.spent())
        a.api('DELETE', f'transactions/{group[0]}', status=204)
        self.assertEqual(50000, a.balance(a.checking))
        self.assertEqual(0, a.spent())

    def test_native_workers(self):
        a = self.a
        first, second = self.race(lambda: a.withdraw(a.checking, '35.00'),
                                  lambda: a.withdraw(a.checking, '10.00', worker=1))
        self.assertNotEqual(first[1], second[1])
        self.assertEqual(45500, a.balance(a.checking))
        self.assertEqual(-4500, a.spent())
