#!/bin/sh
#
# $1 - users profile
# $2 - pid
# $3 - hash
# $4 - base_path
# $5 - is_multi_file
# $6 - custom_5 (force delete)

# The list is one path per line, so a line break in a field would add list
# lines. Refuse such a torrent and drop the lines collected for it so far.
nl='
'
cr=$(printf '\r')
case "$4$5$6" in
*"$nl"*|*"$cr"*)
	rm -f "$1/$2.tmp"
	exit 0
	;;
esac

# printf, not echo: echo may interpret backslash escapes in the path.
printf '%s\n%s\n%s\n' "$4" "$5" "$6" >> "$1"/"$2".tmp
mv -f "$1"/"$2".tmp "$1"/"$3".list > /dev/null 2>&1 &
