"""Static check of the native sample's policy vocabulary, NOT a PHP execution."""
import json
import sys
from pathlib import Path
import jsonschema

wire = Path(sys.argv[1])
schema = json.loads((wire / 'Snapshot-04.schema.json').read_text())
writes = json.loads(Path(__file__).with_name('financial_writes.json').read_text())['changes']
reference_kinds = {'account', 'bill', 'bill_payment', 'payable', 'debt', 'debt_payment',
                   'policy', 'action', 'self_claim', 'party', 'variable', 'source', 'household', 'external'}


def shape(value):
    if isinstance(value, dict):
        if len(value) == 1 and next(iter(value)) in reference_kinds:
            return 'native-reference'
        return {key: shape(child) for key, child in value.items()}
    if isinstance(value, list):
        return [shape(child) for child in value]
    return value


validator = jsonschema.Draft202012Validator(
    {'$defs': schema['$defs'], **schema['properties']['policies']['items']},
    format_checker=jsonschema.FormatChecker())
count = 0
for write in writes:
    assert set(write) == {'key', 'kind', 'reference', 'replaces', 'facts'}
    if write['kind'] == 'policy':
        validator.validate(dict(id=write['key'], evidence=['source'], kind=write['facts']['type'],
                                **shape(write['facts']['terms'])))
        count += 1
assert len({write['key'] for write in writes}) == len(writes)
print(f'{count} native policy sample shapes pass the pinned schema; no application behavior tested.')
