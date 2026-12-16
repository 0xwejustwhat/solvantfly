from harness import FinancialTest


class Checkpoint(FinancialTest):
    def checking(self, snapshot):
        return next(row for row in snapshot['accounts'] if row['id'] == self.a.checking)

    def test_report_and_reconciliation(self):
        a = self.a
        before = a.snapshot()
        report = dict(type='report_balance', ref='statement', account_id=a.checking,
                      cutoff='2026-01-09', balance=49000, source='January statement')
        a.write('report', before['revision'], [report])
        observed = a.snapshot()
        account = self.checking(observed)
        self.assertEqual(49000, account['reported_balance'])
        self.assertIsNone(account['reconciliation_cutoff'])
        self.assertEqual(50000, account['balance'])
        self.assertEqual(1000, observed['review'][0]['difference'])
        accept = dict(report, type='reconcile_balance', ref='accepted')
        a.write('mismatch', observed['revision'], [accept], status=409)
        a.write('accept', observed['revision'], [dict(accept, balance=50000, source='Corrected statement')])
        accepted = a.snapshot()
        self.assertEqual(before['journals'], accepted['journals'])
        self.assertEqual(49000, self.checking(accepted)['reported_balance'])
        self.assertIsNone(self.checking(a.snapshot(as_of='2026-01-08'))['reported_balance'])
        later = a.withdraw(a.checking, '35.00')
        account = self.checking(a.snapshot())
        self.assertEqual('2026-01-09', account['reconciliation_cutoff'])
        self.assertEqual(50000, account['reconciled_balance'])
        self.assertEqual([later[1]], account['movement_ids'])
        self.assertEqual(46500, account['balance'])
        self.assertEqual(account['balance'], a.balance(a.checking))

    def test_backdated_change(self):
        a = self.a
        cmd = dict(type='reconcile_balance', ref='jan', account_id=a.checking,
                   cutoff='2026-01-10', balance=50000, source='Statement')
        rev = a.snapshot()['revision']
        for field in [dict(account_id=self.b.checking), dict(balance=True), dict(cutoff='2026-02-30'), dict(adjust=True)]:
            a.write('invalid', rev, [dict(cmd, **field)], status=422)
        pin = a.write('accept', rev, [cmd])['revision']
        group = a.withdraw(a.checking, '35.00')
        for delta in [-3500, -4000]:
            if delta == -4000:
                a.correct(group, '40.00')
            snap = a.snapshot()
            row = self.checking(snap)
            self.assertEqual([], row['movement_ids'])
            self.assertEqual(50000, row['reconciled_balance'])
            self.assertEqual(50000 + delta, row['opening'])
            self.assertEqual(row['opening'], row['balance'])
            self.assertEqual(row['balance'], a.balance(a.checking))
            self.assertEqual('reconciliation_changed', snap['review'][0]['reason'])
            self.assertEqual(delta, snap['review'][0]['difference'])
        self.assertEqual([], a.snapshot(pin)['review'])
        a.api('DELETE', f'transactions/{group[0]}', status=204)
        restored = a.snapshot()
        self.assertEqual([], restored['review'])
        self.assertEqual(50000, self.checking(restored)['balance'])
