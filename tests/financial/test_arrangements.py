from harness import FinancialTest


class Arrangements(FinancialTest):
    target = 'rent@2026-01-01'
    schedule = dict(type='schedule', ref='rent', direction='out', anchor='2026-01-01', amount=60000)
    confirm = dict(type='confirm_arrangement', ref='plan')

    def plan(self, amount, status='confirmed'):
        return dict(type='arrangement', ref='plan', occurrence=self.target, status=status, covered=amount,
                    installments=[dict(date='2026-02-01', amount=amount)])

    def pay(self, amount, **extra):
        return dict(type='payment', ref='paid', source_id=self.a.checking, destination_id=self.a.expense,
                    amount=amount, date='2026-01-03', description='Rent',
                    allocations=[dict(target=self.target, amount=amount, **extra)])

    def invoice(self):
        return dict(type='invoice', ref='bill', occurrence_id=self.target, source_id=self.a.liability,
                    destination_id=self.a.expense, date='2026-01-01', due='2026-01-10',
                    amount=60000, description='Rent')

    def reject(self, *commands):
        before = self.a.snapshot()
        self.a.write('reject', before['revision'], list(commands), status=422)
        self.assertEqual(before, self.a.snapshot())

    def test_paid_then_arranged(self):
        a = self.a
        rev = a.write('start', a.snapshot()['revision'], [self.schedule, self.pay(15000)])['revision']
        self.reject(self.plan(45001))
        a.write('partial', rev, [self.plan(40000)])
        view = a.snapshot()
        self.assertEqual({self.target: (5000, 5000), 'plan-part-0@2026-02-01': (40000, 40000)},
                         {r['id']: (r['remaining'], r['arithmetic_amount']) for r in view['occurrences']})
        self.reject(dict(self.pay(20001), type='correct_payment'))
        self.assertEqual(35000, a.balance(a.checking))

    def test_arranged_then_paid(self):
        a = self.a
        rev = a.write('start', a.snapshot()['revision'], [self.schedule, self.plan(40000)])['revision']
        self.reject(self.pay(20001))
        self.reject(self.pay(60000, full=True))
        self.reject(self.invoice())
        a.write('residual', rev, [self.pay(20000)])
        self.assertEqual({self.target: 0, 'plan-part-0@2026-02-01': 40000},
                         {r['id']: r['remaining'] for r in a.snapshot()['occurrences']})

    def test_invoice_or_full_payment_supersedes_proposal(self):
        a = self.a
        a.write('start', a.snapshot()['revision'], [self.schedule, self.plan(40000, 'proposed')])
        self.reject(self.invoice(), self.confirm)
        self.reject(self.pay(1000, full=True), self.confirm)
        self.reject(self.pay(1000), self.confirm)
        edit = dict(type='schedule_exception', ref='rent', original_date='2026-01-01', amount=65000)
        self.reject(edit, self.confirm)
        a.write('accept', a.snapshot()['revision'], [self.confirm])
        self.reject(dict(edit, amount=30000))
        self.reject(dict(edit, ref='plan-part-0', original_date='2026-02-01'))
