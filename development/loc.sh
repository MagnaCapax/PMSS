#!/usr/bin/env bash
set -euo pipefail

# Report maintained LOC and advisory complexity through separate report owners.
ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
source "$ROOT_DIR/development/lib/locAccounting.sh"
source "$ROOT_DIR/development/lib/locComplexity.sh"

declare -a TRACKED_FILES=()
mapfile -d '' TRACKED_FILES < <(git -C "$ROOT_DIR" ls-files -z)

loc_accounting_report
loc_complexity_report Bash
loc_complexity_report PHP

echo
echo "Note: Complexity sections are advisory only. Review top hotspots periodically and add TODOs for simplification/refactor when time permits."
