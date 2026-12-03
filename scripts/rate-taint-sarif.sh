#!/usr/bin/env bash
# Gives Psalm's taint findings a security severity before the SARIF is uploaded to code scanning.
#
# Psalm's SarifReport tags taint rules (issue types starting with "Tainted") as `security` but never
# sets `security-severity`. Code scanning then shows the alerts without a severity, and the release
# security gate (camunda/sdk-infra's sdk-security-gate.yml) treats unrated alerts as quality findings
# that never block. Every taint finding is a source-to-sink injection path, so rate them all high
# (8.0). Rules that are not tagged `security`, or that already carry a severity, are left alone.
#
# Usage: rate-taint-sarif.sh <sarif file>   (rewritten in place; fails on a missing or invalid file)
set -euo pipefail

file="${1:?usage: rate-taint-sarif.sh <sarif file>}"
tmp="$(mktemp)"
trap 'rm -f "$tmp"' EXIT

# -e: an empty report produces no output, which must fail rather than replace the file.
jq -e '
  .runs |= map(
    (.tool.driver.rules // []) as $rules
    | .tool.driver.rules = ($rules | map(
        if ((.properties.tags // []) | index("security")) and (.properties["security-severity"] == null)
        then .properties["security-severity"] = "8.0"
        else .
        end))
  )' "$file" >"$tmp"
mv "$tmp" "$file"
trap - EXIT
