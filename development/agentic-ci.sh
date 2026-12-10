#!/usr/bin/env bash
# CI repair launcher: names ONE completed CI run, has development/lib/ci-run-fetch.php fetch the run's failed jobs and
# their logs, and hands the assistant a run summary plus the failing steps of every failed job. The logic is in the helpers.
# shellcheck disable=SC2154
set -euo pipefail
set -o errtrace

# shellcheck disable=SC1091
source "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/lib/codex-common.sh"
codex_agentic_bootstrap_self "PMSS_CI_CODEX_DEBUG" "codex-ci" 1

echo "[codex-ci] start: assembling CI context and invoking Codex" >&1

usage() {
	cat <<EOF
Usage:
  development/agentic-ci.sh [options]

Purpose:
  Fetch the failed jobs of one completed CI run and feed their failing steps to the assistant prompt.

Options:
  --run-id N     Repair this completed run (default: the newest completed push run of this branch)
  --job NAME     Only include the failed job named NAME
  --prompt TEXT  Override the default CI prompt text
  --agent NAME   Assistant profile (default: ${default_agent})
  --exec CMD     Override assistant command line
  --dry-run      Skip the GitHub API; only assemble prompt scaffolding
  --autocommit   Enable autocommit rules in the prompt (operator-approved)
  -h, --help     Show this help

Requirements:
  - GitHub CLI (gh) authenticated for this repository.

Environment:
  PMSS_AGENTIC_DEFAULT_AGENT  Default agent when --agent is omitted
  PMSS_CI_CODEX_DEBUG=1       Enable bash -x tracing

Exit status: 0 done (also when the run succeeded and there is nothing to fix), 1 a fetch failed (named on stderr), 2 usage.

Examples:
  development/agentic-ci.sh
  development/agentic-ci.sh --run-id 48532363883
  development/agentic-ci.sh --job smoke
  development/agentic-ci.sh --agent=codex --dry-run
EOF
}

OUTDIR="$(codex_make_temp_workspace pmss-ci-codex)"
SUMMARY="$OUTDIR/ci-summary.txt"
FAILED_STEPS="$OUTDIR/failed-steps.log"

job_name=""
run_id=""
agent=""
custom_prompt=""
exec_cmd=""
dry_run=0
autocommit=0
declare -a remaining_args=()

codex_parse_launcher_common_args agent exec_cmd dry_run autocommit remaining_args 0 "" job prompt run-id -- "$@"
set -- "${remaining_args[@]}"
while [[ $# -gt 0 ]]; do
	if codex_parse_value_option_map "$1" "${2:-}" job_name --job custom_prompt --prompt run_id --run-id; then
		shift "$CODEX_PARSE_SHIFT" || true
		continue
	fi
	case "$1" in
	--run-id=*)
		run_id="${1#--run-id=}"
		[[ -n "$run_id" ]] || codex_cli_error_exit codex-ci "--run-id requires a value"
		shift
		;;
	*)
		codex_cli_help_or_error_exit "$1" codex-ci usage "unknown option: $1"
		;;
	esac
done
[[ -z "$run_id" || "$run_id" =~ ^[0-9]+$ ]] || codex_cli_error_exit codex-ci "--run-id must be a run number, got: $run_id"

codex_prepare_agent_exec_command "$ASSIST_DIR" "$default_agent" agent exec_cmd || exit $?

echo "[codex-ci] workspace: $OUTDIR" >&1

if [[ "$dry_run" == "1" ]]; then
	echo "[codex-ci] dry-run: skipping the GitHub API and the log fetch" >&1
	{
		echo "[codex-ci] dry-run: this run only assembles the prompt scaffolding"
		echo
		echo "Selected agent: $agent"
		echo "Selected exec: $exec_cmd"
		[[ -n "$job_name" ]] && echo "Requested job: $job_name"
	} >"$SUMMARY"

	codex_run_prompt "$HERE" "$HERE/prompts/ci.txt" "$OUTDIR" "$ROOT" "$agent" "$exec_cmd" 1 "$autocommit" "$custom_prompt" 1 --context "$SUMMARY"
	exit 0
fi

# One fetch: the run (the given one, else the newest completed push run), its failed jobs and each failed job's log.
fetch_args=(--out "$OUTDIR")
[[ -z "$run_id" ]] || fetch_args+=(--run-id "$run_id")
[[ -z "$job_name" ]] || fetch_args+=(--job "$job_name")
fetch_rc=0
php "$HERE/lib/ci-run-fetch.php" "${fetch_args[@]}" || fetch_rc=$?
if [[ "$fetch_rc" == "3" ]]; then
	echo "[codex-ci] CI is green. Nothing to fix. Skipping." >&1
	exit 0
fi
[[ "$fetch_rc" == "0" ]] || exit "$fetch_rc"

# The assistant gets the failing steps, never the whole logs (they stay on disk, named in the summary).
php "$HERE/lib/ci-failed-steps.php" "$FAILED_STEPS" "$OUTDIR"/job-*.log
if [[ ! -s "$FAILED_STEPS" ]]; then
	echo "[codex-ci] ERROR: no failed step found in the failed job logs ($OUTDIR/job-*.log); nothing to hand the assistant" >&2
	exit 1
fi
echo "[codex-ci] failed-steps excerpt: $(wc -c <"$FAILED_STEPS") bytes" >&1

codex_run_prompt "$HERE" "$HERE/prompts/ci.txt" "$OUTDIR" "$ROOT" "$agent" "$exec_cmd" "$dry_run" "$autocommit" "$custom_prompt" 1 --context "$SUMMARY" --context "$FAILED_STEPS"
