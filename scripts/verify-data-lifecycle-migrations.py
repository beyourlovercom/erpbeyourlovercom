#!/usr/bin/env python3
import json
import subprocess
import sys
from pathlib import Path

base = sys.argv[1]
registry = json.loads(Path('docs/data-lifecycle-migrations.json').read_text())
paths = subprocess.check_output(['git', 'diff', '--name-only', '--diff-filter=AMR', base, 'HEAD', '--', 'database/migrations'], text=True).splitlines()
errors = []
for path in paths:
    if not path.endswith('.php'):
        continue
    entry = registry.get(Path(path).name, {})
    if entry.get('classification') not in {'L1', 'L2', 'L3', 'L4', 'L5'} or any(
        not isinstance(entry.get(k), str) or not entry[k].strip()
        for k in ('growth_bound', 'retention', 'recovery')
    ):
        errors.append(path)
if errors:
    raise SystemExit('Missing lifecycle contract: ' + ', '.join(errors))
print('DATA_LIFECYCLE_MIGRATION_CONTRACT_PASS')
