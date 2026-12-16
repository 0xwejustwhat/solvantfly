from harness import FinancialTest


class Atomic(FinancialTest):
    def test_native_reads_leave_revision_unchanged(self):
        a = self.a
        start = a.snapshot()
        a.balance(a.checking)
        changed = self.sql(f'''SELECT n.source, n.since, k FROM sf_history_versions n
            LEFT JOIN sf_history_versions p ON p.row_id=n.row_id AND p.source=n.source AND p.until=n.since
            CROSS JOIN LATERAL jsonb_object_keys(n.image) k
            WHERE n.group_id={a.group} AND n.since>{start['revision']}
            AND (n.image->k) IS DISTINCT FROM (p.image->k)''')
        self.assertEqual('', changed)
        self.assertEqual(start, a.snapshot())

    def test_native_transaction_boundaries(self):
        a = self.a

        def revision():
            return int(self.sql(f'SELECT revision FROM sf_history_heads WHERE group_id={a.group}'))

        start = revision()
        pair = a.withdraw(a.checking, '35.00')
        posted = revision()
        a.correct(pair, '40.00')
        edited = revision()
        a.api('DELETE', f'transactions/{pair[0]}', status=204)
        with self.subTest(resource='transactions'):
            self.assertEqual((1, 1, 1), (posted-start, edited-posted, revision()-edited))
        self.assertEqual(50000, a.balance(a.checking))
        start = revision()
        account = a.account('Private', 'asset', account_role='defaultAsset',
                            opening_balance='100.00', opening_balance_date='2026-01-01')
        created = revision()
        a.api('PUT', f'accounts/{account}', {'name': 'Renamed', 'active': False})
        updated = revision()
        a.api('DELETE', f'accounts/{account}', status=204)
        self.assertEqual((1, 1, 1), (created-start, updated-created, revision()-updated))
