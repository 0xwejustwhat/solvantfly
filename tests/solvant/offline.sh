#!/usr/bin/env bash
set -euo pipefail
repo=$(cd -- "$(dirname -- "$0")/../.." && pwd)
cd "$repo"
wire=${SOLVANT_WIRE_DIRECTORY:-/root/pair05/wire}
artifacts=$(mktemp -d /tmp/fly-solvant-check.XXXXXXXX)
image=fireflyiii/core:version-6.7.20
# inspect only; never pull. Each run creates a new disposable container.
docker image inspect "$image" >/dev/null
for source in app/Solvant/*.php app/Ledger.php app/PaymentLinks.php app/Observations.php app/NativeSchedules.php config/solvant.php database/migrations/2027_01_01_000001_create_solvant_history.php; do
  docker run --rm --network none --mount "type=bind,src=$repo,dst=/work,readonly" --entrypoint php "$image" -l "/work/$source"
done
docker run --rm --network none --mount "type=bind,src=$repo,dst=/work,readonly" --mount "type=bind,src=$wire,dst=/wire,readonly" --mount "type=bind,src=$artifacts,dst=/artifacts" --entrypoint php "$image" /work/tests/solvant/contract.php /wire /artifacts/unit-export.json
python -B "$repo/tests/solvant/check_export.py" "$wire" "$artifacts/unit-export.json"
printf 'Unit artifacts: %s\n' "$artifacts"
