#!/usr/bin/env bash
# Account-only worker. Configure supplies the existing service name after explicit publication consent.
set -euo pipefail
umask 077
host=${2-}
[[ ${1-} == --publish && $host =~ ^[a-f0-9]{16}\.mcx\.fi$ && $EUID != 0 ]] || exit 2
base="$HOME/.pmss-wordpress"
[[ -d $base && ! -L $base && -O $base ]] || exit 1
cd "$base"
# The directory lock also covers concurrent requests from separate panel sessions.
exec 9<.
flock -n 9 || exit 1
# shellcheck source=etc/skel/bin/wordpress/runtime.sh
source "$HOME/bin/wordpress/runtime.sh"
reason=files
stage=$(mktemp -d .stage.XXXXXXXX)
trap 'blog_status "$reason"; rm -rf -- "$stage"' EXIT
blog_status installing
export PATH="$PATH:/usr/sbin:/sbin" DOCKER_HOST="unix:///run/user/$EUID/docker.sock"
unset DOCKER_CONTEXT COMPOSE_FILE COMPOSE_PROJECT_NAME DB_ROOT DB_PASSWORD BLOG_HOST
fragment="$HOME/.lighttpd/custom.d/wordpress.conf"
[[ -d $HOME/.lighttpd/custom.d && ! -L $HOME/.lighttpd/custom.d && ! -L $HOME/.lighttpd ]]
[[ ! -e $HOME/www/public/blog && ! -L $HOME/www/public/blog ]] || {
	reason=occupied
	exit 1
}
blog_route >"$stage/route"
if [[ -L $fragment ]] || { [[ -e $fragment ]] && ! cmp -s "$stage/route" "$fragment"; }; then
	reason=occupied
	exit 1
fi

# Check local nginx and its certificate without following redirects or sending secrets.
reason=https
# A custom proxy can occupy the path without a directory in www/public.
code=$(blog_request /blog/ -o /dev/null -w '%{http_code}')
if [[ ! -e $fragment && $code != 404 ]]; then
	reason=occupied
	exit 1
fi
reason=docker
[[ -S /run/user/$EUID/docker.sock ]]
docker compose version >/dev/null
reason=files
blog_prepare
reason=database
docker compose up -d wordpress
for ((i = 0; i < 60; i++)); do
	if docker compose exec -T db healthcheck.sh --connect --innodb_initialized &&
		docker compose exec -T wordpress test -s wp-config.php; then
		break
	fi
	sleep 2
done
((i < 60))

# The administrator must exist before nginx can reach PHP. A retry never resets credentials.
reason=bootstrap
[[ $(docker compose exec -T --user www-data wordpress php /opt/pmss-bootstrap.php <./admin) == blog-ready ]]
reason=route
docker compose up -d web
blog_publish
reason=ready
