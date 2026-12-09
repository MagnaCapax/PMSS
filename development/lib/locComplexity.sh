#!/usr/bin/env bash
# Score and render advisory language complexity through one report pipeline.
# Sourced by development/loc.sh after locAccounting.sh defines exclusions.
# shellcheck disable=SC2154

# Keep the historical token heuristics, including matches in comments and strings.
loc_complexity_report() {
	local language="$1" extension title underline limit comments
	local -a patterns=() files=() rows=()
	case "$language" in
	Bash)
		extension=sh title='Advisory complexity (Bash only)' underline='-------------------------------' limit=8 comments='^\s*#'
		patterns=('(^|;|\s)if\b' '\belif\b' '(^|;|\s)for\b' '(^|;|\s)while\b' '(^|;|\s)until\b' '(^|;|\s)case\b' '&&|\|\|' '^[a-zA-Z_][a-zA-Z0-9_]*\s*\(\)\s*\{')
		;;
	PHP)
		extension=php title='Advisory complexity (PHP heuristic)' underline='-----------------------------------' limit=10 comments='^\s*(//|/\*|\*)'
		patterns=('\bif\b' '\belseif\b' '\bfor\b' '\bforeach\b' '\bwhile\b' '\bswitch\b' '\bcase\b' '&&|\|\|' '\bfunction\b')
		;;
	esac

	echo
	echo "$title"
	echo "$underline"
	local rel file total blank comment_lines code pattern count complex density total_complex=0
	for rel in "${TRACKED_FILES[@]}"; do
		if is_excluded_relative "$rel"; then continue; fi
		[[ "$rel" == *."$extension" && -f "$ROOT_DIR/$rel" ]] || continue
		files+=("$rel")
	done
	for rel in "${files[@]}"; do
		file="$ROOT_DIR/$rel"
		total=$(wc -l <"$file")
		blank=$(grep -c -E '^\s*$' "$file" || true)
		comment_lines=$(grep -c -E "$comments" "$file" || true)
		code=$((total - blank - comment_lines))
		complex=0
		# A no-match grep still contributes zero under the legacy pipefail policy.
		set +o pipefail
		for pattern in "${patterns[@]}"; do
			count=$(grep -o -E "$pattern" "$file" | wc -l | tr -d ' ' || true)
			complex=$((complex + count))
		done
		set -o pipefail
		total_complex=$((total_complex + complex))
		density=0
		if ((code > 0)); then density=$(((complex * 100 + code / 2) / code)); fi
		rows+=("$rel|code=$code|complex=$complex|density=$density")
	done

	echo "$language files analyzed: ${#files[@]}"
	echo "Aggregate complexity: $total_complex"
	# Preserve reverse tie ordering, fixed widths, and the empty-input display row.
	printf "%s\n" "${rows[@]}" |
		awk -F'[|]' '{
    code=$2; sub(/code=/, "", code);
    complex=$3; sub(/complex=/, "", complex);
    density=$4; sub(/density=/, "", density);
    printf "%05d %s %s %s %s\n", density, $1, $2, $3, $4;
  }' | sort -r 2>/dev/null | head -n "$limit" |
		awk '{printf "%-60s %s %s %s/100loc\n", $2, $3, $4, $5}' || true
}
