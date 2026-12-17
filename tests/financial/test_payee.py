import json
from pathlib import Path

from harness import APP, FinancialTest, Household, docker


class FreshHousehold(Household):
    def __init__(self):
        # Registration only: Household.__init__ would already create a merchant.
        output = docker('exec', '-i', APP, 'php', stdin=Path(__file__).with_name('user.php').read_text())
        self.group, self.token = json.loads(output.splitlines()[-1])

    def expenses(self):
        return [(int(row['id']), row['attributes']['name'])
                for row in self.api('GET', 'accounts?type=expense')['data']]


class PayeeTest(FinancialTest):
    def setUp(self):
        a = self.a = FreshHousehold()
        setup = a.write('setup', a.snapshot()['revision'], [dict(type='wallet')])
        self.wallet = setup['changes'][0]['data']['account_id']
        bill = dict(type='schedule', ref='water', name='Water', direction='out', amount=2000,
                    anchor='2026-01-31', account_id=self.wallet)
        a.write('bill', setup['revision'], [bill])
        self.before = a.snapshot()
        self.assertEqual([], a.expenses())
        self.payment = dict(type='payment', ref='first', source_id=self.wallet, new_payee='City Water',
                            date='2026-01-31', amount=1000, description='Water',
                            allocations=[dict(target='water@2026-01-31', amount=1000)])

    def test_create_only(self):
        a = self.a
        existing = a.account('City Water', 'expense')
        rev = a.snapshot()['revision']
        for name in ('City Water', ' city WATER ', 'Cash on hand', 'City  Water'):
            with self.subTest(name=name):
                a.write('duplicate', rev, [dict(self.payment, new_payee=name)], status=422)
        self.assertEqual([(existing, 'City Water')], a.expenses())

    def test_invalid_payments_and_group(self):
        a = self.a
        rev = self.before['revision']
        other = FreshHousehold()
        other.api('POST', 'commitments', dict(request_id='pay', user_group_id=a.group,
                  expected_revision=rev, commands=[self.payment]), status=401)
        self.assertEqual([], other.expenses())
        for fields in (dict(new_payee='  '), dict(new_payee=None), dict(new_payee=42),
                       dict(new_payee='\u200b'), dict(destination_id=None), dict(destination_id=self.wallet),
                       dict(posting='deposit'), dict(posting='transfer'), dict(allocations=[]),
                       dict(type='correct_payment')):
            with self.subTest(fields=fields):
                a.write('pay', rev, [dict(self.payment, **fields)], status=422)
        # Sequence increments survive rollback: prove creation preceded the invalid allocation.
        seq = 'SELECT last_value FROM accounts_id_seq'
        prior = int(self.sql(seq))
        bad = dict(self.payment, allocations=[dict(target='water@2026-01-31', amount=1001)])
        error = a.write('pay', rev, [bad], status=422)
        self.assertIn('commands.0.amount', error['errors'])
        self.assertGreater(int(self.sql(seq)), prior)
        self.assertEqual(self.before, a.snapshot())
        self.assertEqual([], a.expenses())
        self.assertEqual([], a.api('GET', 'transactions')['data'])
        a.write('pay', rev, [self.payment])

    def test_first_payment_replay_and_reuse(self):
        a = self.a
        rev = self.before['revision']
        receipt = a.write('pay', rev, [self.payment])
        self.assertEqual(receipt, a.write('pay', rev, [self.payment]))
        a.write('pay', rev, [dict(self.payment, new_payee='Other')], status=409)
        change, = receipt['changes']
        data = change['data']
        payee = data['movement']['destination_id']
        self.assertNotIn('new_payee', data['movement'])
        self.assertEqual([(payee, 'City Water')], a.expenses())
        after = a.snapshot(receipt['revision'])
        self.assertEqual(1000, after['occurrences'][0]['remaining'])
        self.assertEqual([data['journal_id']], [r['journal_id'] for r in after['allocations']])
        txn, = a.api('GET', 'transactions')['data']
        leg, = txn['attributes']['transactions']
        self.assertEqual((data['journal_id'], self.wallet, payee),
                         tuple(int(leg[k]) for k in ('transaction_journal_id', 'source_id', 'destination_id')))
        self.assertEqual(-1000, a.balance(self.wallet))
        second = dict(self.payment, ref='second', destination_id=payee)
        del second['new_payee']
        a.write('again', a.snapshot()['revision'], [second])
        self.assertEqual(0, a.snapshot()['occurrences'][0]['remaining'])
        self.assertEqual(-2000, a.balance(self.wallet))
        self.assertEqual([(payee, 'City Water')], a.expenses())
