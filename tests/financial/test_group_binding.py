from harness import FinancialTest


SNAPSHOT = 'financial-snapshot?as_of=2026-01-31&through=2026-02-28'


class GroupBindingTest(FinancialTest):
    def assert_group(self, response, household):
        self.assertIs(type(response.get('user_group_id')), int)
        self.assertEqual(response['user_group_id'], household.group)

    def test_wrong_token_before_write_and_replay(self):
        a, b = self.a, self.b
        self.assertNotEqual(a.group, b.group)
        before = a.snapshot(), b.snapshot()
        revision = before[0]['revision']
        self.assertEqual(revision, before[1]['revision'])
        path = f'{SNAPSHOT}&user_group_id={a.group}&revision={revision}'
        batch = dict(request_id='same-id', expected_revision=revision, commands=[dict(type='wallet')],
                     user_group_id=a.group)
        b.api('GET', path, status=401)
        b.api('POST', 'commitments', batch, status=401)
        b.api('POST', f'commitments?user_group_id={a.group}', dict(batch, user_group_id=b.group), status=422)
        self.assertEqual(before, (a.snapshot(), b.snapshot()))

        # Both groups now have the same request ID, revision and commands.
        first = a.api('POST', 'commitments', batch)
        second = b.write('same-id', revision, batch['commands'])
        after = a.snapshot(), b.snapshot()
        b.api('POST', 'commitments', batch, status=401)
        self.assertEqual(first, a.api('POST', 'commitments', batch))
        self.assertEqual(second, b.api('POST', 'commitments', dict(batch, user_group_id=b.group)))
        self.assertEqual(after, (a.snapshot(), b.snapshot()))
        self.assertEqual(before[0], a.api('GET', path))
        for household, snapshot, receipt in zip((a, b), before, (first, second)):
            self.assert_group(snapshot, household)
            self.assert_group(receipt, household)

    def test_invalid_expectation_is_not_coerced_or_ignored(self):
        a = self.a
        before = a.snapshot()
        batch = dict(request_id='invalid', expected_revision=before['revision'], commands=[dict(type='wallet')])
        for value in ('', '0', '-1', f'{a.group}x', f'{a.group}.0', '9' * 30):
            with self.subTest(query=value):
                a.api('GET', f'{SNAPSHOT}&user_group_id={value}', status=422)
        for value in (None, True, 0, -1, [a.group], float(a.group), f'{a.group}x'):
            with self.subTest(body=value):
                a.api('POST', 'commitments', dict(batch, user_group_id=value), status=422)
        self.assertEqual(before, a.snapshot())
        receipt = a.api('POST', 'commitments', batch)
        after = a.snapshot()
        a.api('POST', 'commitments', dict(batch, user_group_id=f'{a.group}x'), status=422)
        self.assertEqual(after, a.snapshot())
        self.assert_group(receipt, a)
