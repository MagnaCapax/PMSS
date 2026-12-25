#!/usr/bin/env bash
# Stored app-to-app links of the PMSS media stack, sourced by install-media-stack.sh.
#
# Sonarr, Radarr and Prowlarr keep each link they hold about another app as JSON text in a "Settings"
# column (Prowlarr's applications, the indexers it syncs into Sonarr and Radarr, download clients);
# Autobrr keeps a URL in plain columns (client.host, feed.url, list.url, action.webhook_host). A link names the
# app by loopback host, port and base URL. When an app's base URL moves from /public-<user>/<app> to /user-<user>/apps/<app>, the
# links to it must follow, or the apps no longer reach each other.
#
# Only exact values are moved: a loopback URL (127.0.0.1 or localhost, the app's own port) that ends
# in the old base of a known app, or a "urlBase" equal to that old base in a row whose host is
# loopback and whose port is the app's own. Rows the account pointed at another host or another
# path stay as they are. The databases are edited only with their app stopped, after a copy of the
# database (<db>.pmss-links.bak, kept once) has been taken.
#
# This is bash around the sqlite3 command on purpose: that command is in the dpkg baseline of every supported
# Debian release, php-sqlite3 is not in the Debian 13 one, and the installer already reads its databases with it.

# Single-quote a value as a SQL string literal.
media_stack_links_sql_quote() {
	local value="${1//\'/\'\'}"
	printf "'%s'" "$value"
}

# Print "old<TAB>new" for every URL form of one app's link: both loopback hosts, ending at a quote or a slash.
media_stack_links_url_forms() {
	local app="$1" port="$2" host end
	for host in 127.0.0.1 localhost; do
		for end in '"' '/'; do
			printf '%s\t%s\n' "http://${host}:${port}${MEDIA_STACK_PUBLIC_BASE}/${app}${end}" "http://${host}:${port}${MEDIA_STACK_APP_BASE}/${app}${end}"
		done
	done
}

# Print "old<TAB>new" for the two JSON spellings of a urlBase value.
media_stack_links_urlbase_forms() {
	local app="$1" sep
	for sep in '": "' '":"'; do
		printf '%s\t%s\n' "\"urlBase${sep}${MEDIA_STACK_PUBLIC_BASE}/${app}\"" "\"urlBase${sep}${MEDIA_STACK_APP_BASE}/${app}\""
	done
}

# Print the SQL "WHERE" condition and "SET" expression pair for the URL forms of one app in column $2.
# Output: first line the condition, second line the replacing expression.
media_stack_links_url_sql() {
	local app="$1" col="$2" port="$3" old new cond="" expr="\"$2\""
	while IFS=$'\t' read -r old new; do
		cond="${cond:+$cond OR }instr(\"$col\", $(media_stack_links_sql_quote "$old")) > 0"
		expr="REPLACE($expr, $(media_stack_links_sql_quote "$old"), $(media_stack_links_sql_quote "$new"))"
	done < <(media_stack_links_url_forms "$app" "$port")
	printf '%s\n%s\n' "$cond" "$expr"
}

# Print the SQL condition and replacing expression for the urlBase form of one app in column $2:
# only a row whose host is loopback and whose port is the app's own port.
media_stack_links_urlbase_sql() {
	local app="$1" col="$2" port="$3" old new expr="\"$2\"" guard
	guard="CASE WHEN json_valid(\"$col\") THEN (json_extract(\"$col\", '\$.host') IN ('127.0.0.1', 'localhost')"
	guard+=" AND json_extract(\"$col\", '\$.port') = ${port}"
	guard+=" AND json_extract(\"$col\", '\$.urlBase') = $(media_stack_links_sql_quote "${MEDIA_STACK_PUBLIC_BASE}/${app}")) ELSE 0 END"
	while IFS=$'\t' read -r old new; do
		expr="REPLACE($expr, $(media_stack_links_sql_quote "$old"), $(media_stack_links_sql_quote "$new"))"
	done < <(media_stack_links_urlbase_forms "$app")
	printf '%s\n%s\n' "$guard" "$expr"
}

# Print "old<TAB>new" prefixes of one app's link for a plain-text column: both loopback hosts.
media_stack_links_text_sql() {
	local app="$1" col="$2" port="$3" host old new
	for host in 127.0.0.1 localhost; do
		old="http://${host}:${port}${MEDIA_STACK_PUBLIC_BASE}/${app}"
		new="http://${host}:${port}${MEDIA_STACK_APP_BASE}/${app}"
		# The value is the prefix itself, or the prefix followed by a slash and the rest of the path.
		printf '%s\n%s\n' "\"$col\" = $(media_stack_links_sql_quote "$old")" "$(media_stack_links_sql_quote "$new")"
		printf '%s\n%s\n' "substr(\"$col\", 1, $((${#old} + 1))) = $(media_stack_links_sql_quote "$old/")" \
			"$(media_stack_links_sql_quote "$new") || substr(\"$col\", $((${#old} + 1)))"
	done
}

# Print the SQL statements for one table column and every "app|port" pair left in "$@": UPDATEs when $4 is
# "update", row counts when it is "count". $3 is "json" for a column of JSON text or "text" for a plain URL.
media_stack_links_statements() {
	local table="$1" col="$2" kind="$3" mode="$4" pair app port cond expr
	shift 4
	for pair in "$@"; do
		app="${pair%%|*}"
		port="${pair##*|}"
		if [[ "$kind" == "text" ]]; then
			while IFS= read -r cond && IFS= read -r expr; do
				media_stack_links_statement_print "$table" "$col" "$cond" "$expr" "$mode"
			done < <(media_stack_links_text_sql "$app" "$col" "$port")
			continue
		fi
		{
			read -r cond
			read -r expr
		} < <(media_stack_links_url_sql "$app" "$col" "$port")
		media_stack_links_statement_print "$table" "$col" "$cond" "$expr" "$mode"
		{
			read -r cond
			read -r expr
		} < <(media_stack_links_urlbase_sql "$app" "$col" "$port")
		media_stack_links_statement_print "$table" "$col" "$cond" "$expr" "$mode"
	done
}

# One statement: "update" rewrites the rows the condition selects, "count" counts them.
media_stack_links_statement_print() {
	local table="$1" col="$2" cond="$3" expr="$4" mode="$5"
	if [[ "$mode" == "update" ]]; then
		printf 'UPDATE "%s" SET "%s" = %s WHERE %s;\n' "$table" "$col" "$expr" "$cond"
	else
		printf 'SELECT COUNT(*) FROM "%s" WHERE %s;\n' "$table" "$cond"
	fi
}

# Print "table|column|kind" for every column of database $1 (owned by app $2) that can hold a link.
media_stack_links_targets() {
	local db="$1" owner="$2"
	if [[ "$owner" == "autobrr" ]]; then
		# Autobrr keeps a URL in plain columns: a download client's host, a feed's url (a Prowlarr Torznab feed),
		# a list's url and a webhook action's host. Only the columns this Autobrr version has are listed.
		sqlite3 -readonly -batch "$db" "SELECT m.name || '|' || p.name || '|text' FROM sqlite_master m, pragma_table_info(m.name) p WHERE m.type = 'table' AND (m.name || '.' || p.name) IN ('client.host', 'feed.url', 'list.url', 'action.webhook_host')"
		return
	fi
	# The Servarr apps name the JSON column of every configurable item "Settings".
	sqlite3 -readonly -batch "$db" "SELECT m.name || '|Settings|json' FROM sqlite_master m, pragma_table_info(m.name) p WHERE m.type = 'table' AND p.name = 'Settings'"
}

# The SQL of one mode ("update" or "count") for every link column of database $1 (owner app $2); the rest are "app|port" pairs.
# Fails when the database cannot be read.
media_stack_links_sql() {
	local db="$1" owner="$2" mode="$3" targets table col kind
	shift 3
	targets=$(media_stack_links_targets "$db" "$owner") || return 1
	while IFS='|' read -r table col kind; do
		[[ -n "$table" ]] || continue
		media_stack_links_statements "$table" "$col" "$kind" "$mode" "$@"
	done <<<"$targets"
}

# Number of rows of database $1 (owner app $2) that still hold a link to move; the rest are "app|port" pairs.
media_stack_links_pending() {
	local db="$1" owner="$2" sql counts
	shift 2
	sql=$(media_stack_links_sql "$db" "$owner" count "$@") || return 1
	[[ -n "$sql" ]] || {
		echo 0
		return 0
	}
	counts=$(printf '%s\n' "$sql" | sqlite3 -readonly -batch "$db") || return 1
	printf '%s\n' "$counts" | awk '{ n += $1 } END { print n + 0 }'
}

# Rewrite the links in database $1 (owner app $2, stopped) after taking its one copy; the rest are "app|port" pairs.
media_stack_links_apply() {
	local db="$1" owner="$2" backup="$1.pmss-links.bak" partial sql
	shift 2
	sql=$(media_stack_links_sql "$db" "$owner" update "$@") || return 1
	[[ -n "$sql" ]] || return 0
	if [[ ! -e "$backup" ]]; then
		# The copy is private from its first byte and takes its final name only when complete: a copy cut short by a
		# full quota or a kill never counts as the one kept.
		partial="$backup.partial.$$"
		if ! (umask 077 && sqlite3 -batch "$db" ".backup '$partial'") || ! mv -f -- "$partial" "$backup"; then
			rm -f -- "$partial"
			return 1
		fi
	fi
	printf 'BEGIN IMMEDIATE;\n%s\nCOMMIT;\n' "$sql" | sqlite3 -bail -batch -cmd '.timeout 10000' "$db"
}

# Database file of an owner app, or nothing.
media_stack_links_db() {
	case "$1" in
	prowlarr | sonarr | radarr | autobrr) printf '%s\n' "$HOME/.config/$1/$1.db" ;;
	esac
}

# The app's own port, or nothing (and success) when it is not installed.
media_stack_links_app_port() {
	local app="$1" port=""
	case "$app" in
	sonarr | radarr | prowlarr) port=$(existing_port_from_xml_tag "$HOME/.config/$app/config.xml" Port) ;;
	sabnzbd) port=$(existing_port_from_ini "$HOME/.config/sabnzbd/sabnzbd.ini" port) ;;
	autobrr) port=$(existing_port_from_ini "$HOME/.config/autobrr/config.toml" port) ;;
	jellyfin) port=$(existing_port_from_xml_tag "$JELLYFIN_CONFIG_DIR/network.xml" InternalHttpPort) ;;
	esac
	if [[ "$port" =~ ^[0-9]{1,5}$ ]]; then
		printf '%s\n' "$port"
	fi
}

# Move the stored links to the apps named in "$@" (apps whose base URL is now under the account path).
# An app whose database holds such a link is stopped for the edit and started again; the rest stay as they are.
# Returns 1 when a database could not be read or edited; the caller leaves the account due for the next update.
media_stack_links_converge() {
	local pairs=() app port owner db pending running rc=0
	for app in "$@"; do
		port=$(media_stack_links_app_port "$app")
		if [[ -n "$port" ]]; then
			pairs+=("$app|$port")
		fi
	done
	[[ ${#pairs[@]} -gt 0 ]] || return 0
	for owner in prowlarr sonarr radarr autobrr; do
		db=$(media_stack_links_db "$owner")
		[[ -f "$db" && ! -L "$db" ]] || continue
		command -v sqlite3 >/dev/null 2>&1 || {
			log_warn "sqlite3 is missing: the stored app links of ${owner} were not moved"
			rc=1
			continue
		}
		pending=$(media_stack_links_pending "$db" "$owner" "${pairs[@]}") || {
			log_warn "Could not read the stored app links of ${owner}"
			rc=1
			continue
		}
		[[ "$pending" -gt 0 ]] || continue
		running=0
		if media_stack_session_owned "$owner"; then
			running=1
			media_stack_session_kill_owned "$owner"
		fi
		if media_stack_links_apply "$db" "$owner" "${pairs[@]}"; then
			log_ok "Moved the stored app links in ${owner} (copy: ${db}.pmss-links.bak)"
		else
			log_warn "Could not move the stored app links of ${owner}; its database is unchanged"
			rc=1
		fi
		if [[ "$running" -eq 1 ]]; then
			START_APP="$owner" media_stack_start_stopped || log_warn "Restart ${owner} to use its stored links"
		fi
	done
	return "$rc"
}
