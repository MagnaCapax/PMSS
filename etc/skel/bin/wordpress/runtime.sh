#!/usr/bin/env bash
# Functions for the locked WordPress install worker.

blog_status() {
	: "${stage:?}"
	printf '%s\n' "$1" >"$stage/status" && mv -fT "$stage/status" status
}

blog_request() {
	: "${host:?}"
	curl -q --noproxy '*' --resolve "$host:443:127.0.0.1" -sS --max-time 15 "https://$host$1" "${@:2}"
}

blog_prepare() {
	local file
	: "${stage:?}"
	mkdir -p socket
	[[ ! -L socket ]]
	# Lost secrets must never silently select a different set of volumes.
	if [[ -e compose.yaml ]]; then [[ -f .env && -f admin ]]; fi
	if [[ ! -e .env && ! -L .env && ! -e admin && ! -L admin ]]; then
		printf 'BLOG_HOST=%s\n' "$host" >"$stage/env"
		# Reason: PHP owns the variable names in this single-quoted program.
		# shellcheck disable=SC2016
		php -r 'echo "COMPOSE_PROJECT_NAME=pmss-blog-".bin2hex(random_bytes(8))."\n";
            foreach (["DB_PASSWORD", "DB_ROOT"] as $key) echo $key."=".bin2hex(random_bytes(24))."\n";' >>"$stage/env"
		php -r 'echo bin2hex(random_bytes(24))."\n";' >"$stage/admin"
		mv -T "$stage/admin" admin
		mv -T "$stage/env" .env
	fi
	# Retain the exact working Compose project across skeleton refreshes and retries.
	for file in compose.yaml nginx.conf bootstrap.php; do
		if [[ ! -e $file && ! -L $file ]]; then
			cp "$HOME/bin/wordpress/$file" "$stage/$file"
			mv -T "$stage/$file" "$file"
		fi
		[[ -s $file && -f $file && ! -L $file ]]
	done
	# The container's www-data user must be able to read this non-secret program.
	chmod 644 bootstrap.php
	for file in .env admin; do
		[[ -f $file && ! -L $file && -O $file && $(stat -c %a "$file") == 600 ]]
	done
	grep -Fxq "BLOG_HOST=$host" .env
	grep -Eq '^COMPOSE_PROJECT_NAME=pmss-blog-[a-f0-9]{16}$' .env
}

# The service vhost adds /public-USER/. Do not rewrite response cookies with map-urlpath.
blog_route() {
	: "${base:?}"
	local user
	user=$(basename "$HOME")
	[[ $user =~ ^[a-zA-Z0-9_-]+$ && $HOME == "/home/$user" ]] || return 1
	cat <<EOF
\$HTTP["host"] == "$host" {
    \$HTTP["url"] =~ "^/public-$user/blog(/|$)" {
        \$HTTP["scheme"] == "http" {
            url.redirect = ( "^/public-$user/blog(.*)$" => "https://$host/blog\$1" )
        } else {
            proxy.server = ( "" => (( "socket" => "$base/socket/blog.sock" )) )
        }
    }
}
EOF
}

blog_reload() {
	lighttpd -tt -f "$HOME/.lighttpd.conf" && pkill -USR1 -u "$EUID" -x lighttpd
}

blog_publish() {
	: "${fragment:?}"
	local i code
	# A hard link creates the fragment only if absent. Never replace a customer's file.
	if [[ ! -e $fragment ]]; then
		ln -T "$stage/route" "$fragment"
	fi
	if blog_reload; then
		for ((i = 0; i < 30; i++)); do
			if code=$(blog_request /blog/wp-login.php -o "$stage/login" -w '%{http_code}') &&
				[[ $code == 200 ]] && grep -Fq "id=\"loginform\" action=\"https://$host/blog/wp-login.php\"" "$stage/login"; then
				return 0
			fi
			sleep 2
		done
	fi
	# Only undo this invocation's unmodified link. Leave pre-existing customer routes alone.
	if [[ "$stage/route" -ef $fragment ]] && blog_route | cmp -s - "$fragment"; then
		rm -- "$fragment"
		blog_reload
	fi
	return 1
}
