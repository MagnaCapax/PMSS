#!/usr/bin/env bash
# Account for tracked maintained files in the ordered LOC report categories.
# Sourced by development/loc.sh with ROOT_DIR and TRACKED_FILES established.
# shellcheck disable=SC2154

# Preserve prefix matching, including names extending an excluded tree's prefix.
is_excluded_relative() {
	case "$1" in
	etc/skel/www* | var/www* | scripts/lib/devristo*) return 0 ;;
	*) return 1 ;;
	esac
}

# Category precedence keeps library tests outside runtime script totals.
select_category() {
	case "$1" in
	scripts/lib/tests/* | tests/*) echo tests ;;
	scripts/*.php) echo scripts_php ;;
	scripts/*.sh) echo scripts_bash ;;
	scripts/*) echo scripts_other ;;
	docs/adr/*) echo docs_adr ;;
	docs/*) echo docs_other ;;
	.github/*) echo automation ;;
	etc/*) echo config_etc ;;
	*/*) echo root_config ;;
	*.sh) echo top_level_bash ;;
	*.md) echo root_docs ;;
	*) echo root_config ;;
	esac
}

# One ordered catalog owns both bucket identity and its printed label.
loc_accounting_report() {
	local -a categories=(
		'scripts_php:Scripts PHP' 'scripts_bash:Scripts Bash' 'scripts_other:Scripts other'
		'tests:Tests' 'top_level_bash:Top-level Bash' 'root_docs:Root docs'
		'docs_adr:Docs ADR' 'docs_other:Docs other' 'automation:Automation'
		'config_etc:Config etc' 'root_config:Root config'
	)
	local -A category_lines=()
	local -a accounted_files=()
	local spec key relative file lines category total_lines=0 tracked_total=0
	for spec in "${categories[@]}"; do
		category_lines["${spec%%:*}"]=0
	done
	for relative in "${TRACKED_FILES[@]}"; do
		if is_excluded_relative "$relative"; then continue; fi
		file="$ROOT_DIR/$relative"
		[[ -f "$file" ]] || continue
		lines=$(wc -l <"$file")
		category=$(select_category "$relative")
		category_lines["$category"]=$((category_lines["$category"] + lines))
		total_lines=$((total_lines + lines))
		accounted_files+=("$file")
	done
	if ((${#accounted_files[@]})); then
		tracked_total=$(wc -l "${accounted_files[@]}" | tail -n1 | awk '{print $1}')
	fi

	echo "PMSS lines of code (excluding third-party trees)"
	echo "-------------------------------------------"
	for spec in "${categories[@]}"; do
		key=${spec%%:*}
		printf "%-20s %7d\n" "${spec#*:}:" "${category_lines[$key]}"
	done
	echo "-------------------------------------------"
	printf "%-20s %7d\n" "Accounted total:" "$total_lines"
	printf "%-20s %7d\n" "Tracked total:" "$tracked_total"
	if ((total_lines != tracked_total)); then
		printf "%-20s %7d\n" "Variance:" "$((total_lines - tracked_total))"
	fi
}
