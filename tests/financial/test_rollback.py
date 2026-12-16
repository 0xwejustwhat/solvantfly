from harness import FinancialTest


class Rollback(FinancialTest):
    def test_failure_after_posting(self):
        a = self.a
        batch = [
            dict(type='schedule', ref='bill', direction='out', account_id=a.checking,
                 name='Power', anchor='2026-01-01', cadence='once', amount=9000),
            dict(type='invoice', ref='inv', occurrence_id='bill@2026-01-01',
                 source_id=a.liability, destination_id=a.expense, budget_id=a.budget,
                 date='2026-01-01', due='2026-01-10', amount=8200, description='Power'),
            dict(type='payment', ref='pay', source_id=a.checking, destination_id=a.liability,
                 date='2026-01-02', amount=3000, description='Payment',
                 allocations=[dict(target='inv', amount=3000)]),
        ]
        before = a.snapshot()
        rev = before['revision']
        journals = f'SELECT count(*) FROM transaction_journals WHERE user_group_id={a.group}'
        count = int(self.sql(journals))
        native = a.api('GET', 'transactions')['data']
        # nextval survives rollback. Never count a preflight failure as a rollback.
        self.sql(f'''
            CREATE SEQUENCE witnessed;
            CREATE FUNCTION reject_receipt() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.user_group_id = {a.group} AND NEW.request_id = 'fault'
                   AND ({journals}) = {count} + 2 THEN
                    PERFORM nextval('witnessed');
                    RAISE EXCEPTION 'injected receipt failure';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER fault BEFORE INSERT ON sf_receipts
                FOR EACH ROW EXECUTE FUNCTION reject_receipt();
        ''')
        try:
            a.write('fault', rev, batch, status=500)
            self.assertEqual('t', self.sql('SELECT is_called FROM witnessed'))
        finally:
            self.sql('DROP TRIGGER fault ON sf_receipts; DROP FUNCTION reject_receipt(); DROP SEQUENCE witnessed')
        self.assertEqual(str(count), self.sql(journals))
        self.assertEqual('0', self.sql(f'SELECT count(*) FROM sf_receipts WHERE user_group_id={a.group}'))
        self.assertEqual(native, a.api('GET', 'transactions')['data'])
        self.assertEqual((50000, 0, 0), (a.balance(a.checking), a.balance(a.liability), a.spent()))
        self.assertEqual(before, a.snapshot())
        receipt = a.write('fault', rev, batch)
        self.assertEqual(receipt, a.write('fault', rev, batch, worker=1))
        self.assertEqual((47000, -5200, -8200), (a.balance(a.checking), a.balance(a.liability), a.spent()))
        after = a.snapshot()
        self.assertEqual(before['revisions'] + [receipt['revision']], after['revisions'])
        self.assertEqual([5200], [r['remaining'] for r in after['occurrences'] if r['id'] == 'inv'])
        self.assertEqual(before, a.snapshot(rev))
