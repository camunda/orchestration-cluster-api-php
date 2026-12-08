#!/usr/bin/env bash
# Vendor the Camunda contract golden traces (issue #208) from a pinned commit of
# camunda/orchestration-cluster-api-ada. Never edit the JSON by hand.
#
#   scripts/sync-contract-traces.sh            # re-fetch the commit in PINNED_COMMIT
#   scripts/sync-contract-traces.sh <sha>      # pin a new commit and fetch it
#
# Needs an authenticated `gh`.
set -euo pipefail

dir="$(cd "$(dirname "$0")/.." && pwd)/tests/Fixtures/contract"
repo="camunda/orchestration-cluster-api-ada"
sha="${1:-$(cat "$dir/PINNED_COMMIT")}"
if [[ ! "$sha" =~ ^[0-9a-f]{40}$ ]]; then
  echo "error: pin a full 40-character commit sha (got '$sha')" >&2
  exit 2
fi

names="$(gh api "repos/$repo/contents/spec/traces?ref=$sha" --jq '.[] | select(.name | endswith(".json")) | .name')"
rm -f "$dir"/*.json
for name in $names; do
  gh api "repos/$repo/contents/spec/traces/$name?ref=$sha" -H 'Accept: application/vnd.github.raw' > "$dir/$name"
done
echo "$sha" > "$dir/PINNED_COMMIT"
echo "Vendored $(echo "$names" | wc -w | tr -d ' ') trace files from $repo@$sha"
