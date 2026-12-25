#!/usr/bin/env bash
# Disposable PMSS VM only. Exercise the public vhost, signed-in editor and guest permalink.
set -euo pipefail
umask 077
trap 'echo "Smoke test failed on line $LINENO" >&2' ERR
[[ $(id -un) == fixtur01 && $HOME == /home/fixtur01 && ${1-} == --publish-test-post ]] || exit 2
# Fixture billing service 49382617. Only localhost with a trusted test certificate can receive credentials.
host=1995441b97134134.mcx.fi
base="https://$host/blog/"
dir=$(mktemp -d)
trap 'rm -rf "$dir"' EXIT
cd "$dir"
request() {
	local code=$1 path=$2 status
	shift 2
	status=$(curl -qsS --noproxy '*' --resolve "$host:443:127.0.0.1" --max-time 120 \
		-D headers -o body -w '%{http_code}' "$@" "$base$path")
	if [[ $status != "$code" ]] || grep -Fq 'public-fixtur01' headers body; then
		echo "Unexpected response to /blog/$path ($status)" >&2
		exit 1
	fi
}
guest_read() {
	request 200 "$slug/"
	grep -Fq "Content-$slug" body
	grep -Fq "$base$slug/" body
	echo "Guest read $base$slug/"
}

if [[ -n ${VERIFY_SLUG-} ]]; then
	slug=$VERIFY_SLUG
	[[ $slug =~ ^pmss-e2e-[a-f0-9]{16}$ ]]
	guest_read
	exit 0
fi
request 404 wp-admin/install.php
request 404 wp-config.php
request 200 ''
grep -Fq "${base}wp-" body
request 200 wp-includes/js/jquery/jquery.min.js
grep -Fq jQuery body
request 200 wp-admin/css/login.min.css
grep -Fiq 'Content-Type: text/css' headers
request 302 wp-admin/
grep -Fiq "Location: ${base}wp-login.php?" headers
request 200 wp-login.php -c cookies
# The login is never an argument or a public file. Pass the form password on stdin.
tr -d '\n' <"$HOME/.pmss-wordpress/admin" | request 302 wp-login.php -c cookies -b cookies --data-urlencode log=blogowner \
	--data-urlencode 'pwd@-' --data-urlencode "redirect_to=${base}wp-admin/" --data testcookie=1
grep -Fiq "Location: ${base}wp-admin/" headers
awk -F '\t' '$6 ~ /^wordpress_logged_in_/ && ($3=="/blog/" || $3=="/blog") && $4=="TRUE" {logged=1}
    $6 ~ /^wordpress_sec_/ && $3=="/blog/wp-admin" && $4=="TRUE" {admin=1}
    END {exit !(logged && admin)}' cookies
request 200 wp-admin/ -b cookies
grep -Fq 'id="wpadminbar"' body
request 200 'wp-admin/admin-ajax.php?action=rest-nonce' -b cookies
grep -Eq '^[a-zA-Z0-9]{10}$' body
printf 'X-WP-Nonce: %s\n' "$(cat body)" >nonce
slug="pmss-e2e-$(od -An -N8 -tx1 /dev/urandom | tr -d ' \n')"
request 201 wp-json/wp/v2/posts -b cookies -H @nonce -H 'Content-Type: application/json' \
	--data "{\"title\":\"$slug\",\"slug\":\"$slug\",\"status\":\"publish\",\"content\":\"Content-$slug\"}"
# Reason: Keep PHP variables literal until the JSON check runs.
# shellcheck disable=SC2016
php -r '$post = json_decode(file_get_contents("body"), true);
    exit($post["status"] === "publish" && $post["link"] === $argv[1] ? 0 : 1);' "$base$slug/"
guest_read
echo "VERIFY_SLUG=$slug"
