#!/usr/bin/env bash
# Red/green tests for rate-taint-sarif.sh. The SARIF shape mirrors Psalm's SarifReport: taint rules
# carry `properties.tags: ["security"]`, everything else `["maintainability"]`.
set -uo pipefail

cd "$(dirname "$0")/.." || exit 1

dir="$(mktemp -d)"
trap 'rm -rf "$dir"' EXIT
failures=0

check() { # check <description> <jq expression that must be true for the rated file>
  local description="$1" expr="$2"
  if jq -e "$expr" "$dir/rated.sarif" >/dev/null 2>&1; then
    echo "ok   - ${description}"
  else
    echo "FAIL - ${description}" >&2
    failures=$((failures + 1))
  fi
}

jq -n '{version: "2.1.0", runs: [{tool: {driver: {name: "Psalm", rules: [
  {id: "246", name: "TaintedShell", properties: {tags: ["security"]}},
  {id: "021", name: "PossiblyNullReference", properties: {tags: ["maintainability"]}},
  {id: "247", name: "TaintedSql", properties: {tags: ["security"], "security-severity": "9.5"}},
  {id: "099", name: "NoTags"}
]}}, results: []}]}' >"$dir/rated.sarif"

if bash scripts/rate-taint-sarif.sh "$dir/rated.sarif"; then
  check 'a security-tagged taint rule is rated high' '.runs[0].tool.driver.rules[] | select(.id == "246") | .properties["security-severity"] == "8.0"'
  check 'a maintainability rule stays unrated' '.runs[0].tool.driver.rules[] | select(.id == "021") | .properties["security-severity"] == null'
  check 'an existing severity is kept' '.runs[0].tool.driver.rules[] | select(.id == "247") | .properties["security-severity"] == "9.5"'
  check 'a rule without tags stays unrated' '.runs[0].tool.driver.rules[] | select(.id == "099") | .properties == null'
else
  echo "FAIL - rating a valid report failed" >&2
  failures=$((failures + 1))
fi

rejects() { # rejects <description> <report content>
  printf '%s' "$2" >"$dir/bad.sarif"
  if bash scripts/rate-taint-sarif.sh "$dir/bad.sarif" >/dev/null 2>&1; then
    echo "FAIL - ${1} must fail" >&2
    failures=$((failures + 1))
  else
    echo "ok   - ${1} fails"
  fi
}
rejects 'an invalid report' 'not json'
rejects 'an empty report' ''
rejects 'a whitespace-only report' $'  \n'
if bash scripts/rate-taint-sarif.sh "$dir/missing.sarif" >/dev/null 2>&1; then
  echo "FAIL - a missing report must fail" >&2
  failures=$((failures + 1))
else
  echo "ok   - a missing report fails"
fi

if [ "$failures" -gt 0 ]; then
  echo "rate-taint-sarif tests: ${failures} failure(s)" >&2
  exit 1
fi
echo "rate-taint-sarif tests passed"
