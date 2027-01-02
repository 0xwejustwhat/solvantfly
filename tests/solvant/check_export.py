"""Check actual producer output with the unchanged approved checker."""
import sys
from pathlib import Path
sys.path.insert(0, sys.argv[1])
from verify import load, v, check
path = Path(sys.argv[2])
doc = load(path)
v.validate(doc)
errors = check(doc)
assert not errors, errors
print(path.name, 'approved schema and consistency checks passed (not behavioral certification)')
