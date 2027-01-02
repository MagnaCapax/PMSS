#!/usr/bin/env bash
#
# PMSS: User-Local Media Stack Installer for Pulsed Media Seedboxes
#
# Installs Autobrr, Radarr, Sonarr, Prowlarr, Jellyfin, SABnzbd, Cloudplow in ~/.bin
# with tmux management, lighttpd proxy under /user-$USER/apps/<app> (browser)
# and /public-$USER/<app> (API clients),
# randomized ports, localhost binding for security in shared env.
#
# Based on 2022 script by u/Polawo; updated Nov 2025 for .NET 8, v4+ apps, Debian 11+ compat.
# Community credit: LET user helped to modernize this version.
#
# Copyright (C) 2010-2025 Magna Capax Finland Oy
#
# @author Pulsed Media Dev Team
#
# WARNING: PROVIDED AS-IS. NO GUARANTEES, NO MAINTENANCE, NO SUPPORT.
# USERS MUST CONFIGURE AND MAINTAIN APPS THEMSELVES (e.g., media paths, API keys).
# DO NOT EXPOSE TO INTERNET WITHOUT PROPER FIREWALL/HTTPS/VPN.
# MAY CONFLICT WITH GLOBAL /opt INSTALLS—USE AT OWN RISK.
# RANDOM PORTS USED FOR SHARED ENV; APPS BIND TO LOCALHOST ONLY.
# SECURITY MODEL
# Browser UIs are served under /user-<user>/apps/<app> behind the panel login.
# API clients use /public-<user>/<app>, which has NO
# proxy-level authentication. The installer configures app-level auth by
# default and writes generated credentials to ~/.media-stack-credentials.txt.
#
# #TODO: Integrate with /opt sonarr/radarr (e.g., symlink or detect)
# #TODO: Systemd service generation instead of tmux
# #TODO: Docker Compose mode option for isolation
# #TODO: Hover on status → show systemctl logs (if systemd)
# #TODO: Click status → attempt restart (if allowed)
#

# Self-update is OPT-IN via --self-update (default off). Every invocation path
# (SSH, web panel, wget|bash) then runs the copy it already has; update.php keeps
# that home copy current with the installed PMSS version. This makes the web panel
# and an interactive SSH run behave identically (GH #800) instead of SSH self-
# updating ahead of the installed platform. Precedent ADR-0007: do not gate
# installer behaviour on whether stdin is a TTY. Uninstall/start-stopped always use
# the local copy and never self-update.
PMSS_MEDIA_STACK_SELF_UPDATE=0
PMSS_MEDIA_STACK_SKIP_UPDATE=0
for pmss_media_stack_arg in "$@"; do
	case "$pmss_media_stack_arg" in
	--self-update) PMSS_MEDIA_STACK_SELF_UPDATE=1 ;;
	--skip-update | --uninstall | --start-stopped | --start-app=* | --stop-app=* | --secure-app=* | --move-app-paths) PMSS_MEDIA_STACK_SKIP_UPDATE=1 ;;
	esac
done
unset pmss_media_stack_arg
# --skip-update/--uninstall/--start-stopped/--secure-app always win, regardless of
# arg order, so the self-update re-exec below (which passes --skip-update alongside
# the original args — which may include --self-update) can never re-trigger and loop.
[[ $PMSS_MEDIA_STACK_SKIP_UPDATE -eq 1 ]] && PMSS_MEDIA_STACK_SELF_UPDATE=0

if [[ $PMSS_MEDIA_STACK_SELF_UPDATE -eq 1 ]]; then
	REMOTE_RAW_URL="https://raw.githubusercontent.com/MagnaCapax/PMSS/refs/heads/main/etc/skel/install-media-stack.sh"
	tmp=$(mktemp) || true
	if [[ -n "$tmp" ]]; then
		if command -v curl >/dev/null 2>&1; then
			curl -fsSL "$REMOTE_RAW_URL" -o "$tmp" || true
		elif command -v wget >/dev/null 2>&1; then
			wget -q "$REMOTE_RAW_URL" -O "$tmp" || true
		fi
		if [[ -s "$tmp" ]]; then
			# Verify downloaded script looks like a PMSS installer (not HTML error page, binary, etc.)
			if ! head -1 "$tmp" | grep -q '^#!/usr/bin/env bash$'; then
				echo "[WARN] Downloaded script has unexpected shebang — refusing to exec, using local copy" >&2
				rm -f "$tmp" 2>/dev/null || true
			elif ! grep -q '^# PMSS: .* Installer' "$tmp"; then
				echo "[WARN] Downloaded script missing PMSS marker — refusing to exec, using local copy" >&2
				rm -f "$tmp" 2>/dev/null || true
			else
				chmod +x "$tmp" 2>/dev/null || true
				exec "$tmp" --skip-update "$@"
			fi
		fi
		rm -f "$tmp" 2>/dev/null || true
	fi
fi

set -Eeuo pipefail # Exit on error, undefined vars, pipe failures

# ----------------------------------------------------------------------------
# CLI args, logging and helpers
# ----------------------------------------------------------------------------

# Defaults
DRY_RUN=0
STRICT_CHECKSUMS=0
CHECKSUMS_SKIPPED=()
VERIFY_ONLY=0
FORCE_INSTALL=0
UNINSTALL=0
START_STOPPED=0
START_APP=""
STOP_APP=""
APP_ACTION_REQUESTED=0
SECURE_APP=""
MEDIA_STACK_MIN_MEMORY_MIB=1000
MEDIA_STACK_REQUIRED_FILES=20000
MEDIA_STACK_MIN_MEMORY_BYTES=$((MEDIA_STACK_MIN_MEMORY_MIB * 1024 * 1024))
MEDIA_STACK_UNLIMITED_MEMORY_BYTES=$((1024 * 1024 * 1024 * 1024 * 1024))
# First starts on busy disks can take minutes; session-aware waits stop when the app exits.
MEDIA_STACK_APP_START_WAIT=600
MEDIA_STACK_APP_START_CEILING=3600
MEDIA_STACK_BASE_SESSIONS=(sonarr radarr prowlarr sabnzbd cloudplow autobrr)
MEDIA_STACK_STOP_SESSIONS=(sabnzbd radarr prowlarr sonarr cloudplow autobrr)
MEDIA_STACK_CREDENTIALS_FILE="$HOME/.media-stack-credentials.txt"
PMSS_MEDIA_STACK_SEED_PRIVATE=0
# Browser UIs live under the account's own panel path; /public-<user>/<app> keeps
# answering API clients and is mapped onto the same app.
MEDIA_STACK_APP_BASE="/user-$(id -un)/apps"
MEDIA_STACK_PUBLIC_BASE="/public-$(id -un)"
AUTOBRR_BASE_URL="${MEDIA_STACK_APP_BASE}/autobrr/"
MOVE_APP_PATHS=0

# Overrides (initialized empty)
OVR_SONARR_URL=""
OVR_SONARR_BRANCH=""
OVR_SONARR_VERSION=""
OVR_RADARR_URL=""
OVR_RADARR_BRANCH=""
OVR_RADARR_VERSION=""
OVR_PROWLARR_URL=""
OVR_PROWLARR_BRANCH=""
OVR_AUTOBRR_URL=""
OVR_SAB_URL=""
OVR_SAB_VERSION=""
OVR_JELLYFIN_URL=""
OVR_JELLYFIN_FFMPEG=""
JELLYFIN_INSTALL_ENABLED=1
JELLYFIN_SKIP_REASON=""
JELLYFIN_SQLITE_STAGE=""

print_usage() {
	cat <<USAGE
Usage: install-media-stack.sh [--self-update] [--skip-update] [--dry-run] [overrides]

Overrides:
  --sonarr-url=URL            Use exact URL for Sonarr tar.gz
  --sonarr-branch=BRANCH      Override branch (default: main)
  --sonarr-version=MAJOR      Override major (default: 4)

  --radarr-url=URL            Use exact URL for Radarr tar.gz
  --radarr-branch=BRANCH      Override branch (default: main)
  --radarr-version=TAG        Version tag (e.g., v5.10.4.9218) – x64 only
  --radarr-pin=TAG            Alias for --radarr-version

  --prowlarr-url=URL          Use exact URL for Prowlarr tar.gz
  --prowlarr-branch=BRANCH    Override branch (default: main)

  --autobrr-url=URL           Use exact URL for Autobrr tar.gz

  --sab-url=URL               Use exact URL for SABnzbd src archive
  --sab-version=TAG           Override SABnzbd tag (advisory)

  --jellyfin-url=URL          Use exact URL for Jellyfin server tar.gz
  --jellyfin-ffmpeg=PATH      Set Jellyfin EncoderAppPath in encoding.xml to PATH

Modes:
  --strict-checksums          Require a checksum for every downloaded archive
  --dry-run                   Verify endpoints and show actions; do not modify system
  --verify-only               Only verify URLs (alias: implies --dry-run) and exit
  --force                     Continue below the ${MEDIA_STACK_MIN_MEMORY_MIB} MiB memory guard
  --start-stopped             Start installed apps whose tmux sessions are absent
                              (env PMSS_MEDIA_STACK_START_APPS=a,b limits it to those apps)
  --start-app=APP             Start one installed app whose session is absent
  --stop-app=APP              Stop only the named app's tmux session
  --secure-app=APP            Apply PMSS default auth to one installed app
  --move-app-paths            Move installed app web UIs to /user-<you>/apps/<app>/
                              (no downloads; restarts the apps that run)
  --uninstall                 Stop media-stack sessions and remove PMSS-managed files
  --self-update               Fetch and re-exec the latest installer from GitHub
                              before running (default off; the local copy, kept
                              current by update.php, is used otherwise)
USAGE
}

for arg in "$@"; do
	case "$arg" in
	--help | -h)
		print_usage
		exit 0
		;;
	--dry-run) DRY_RUN=1 ;;
	--strict-checksums) STRICT_CHECKSUMS=1 ;;
	--force) FORCE_INSTALL=1 ;;
	--start-stopped) START_STOPPED=1 ;;
	--start-app=*)
		START_APP=${arg#*=}
		APP_ACTION_REQUESTED=1
		;;
	--stop-app=*)
		STOP_APP=${arg#*=}
		APP_ACTION_REQUESTED=1
		;;
	--secure-app=*) SECURE_APP=${arg#*=} ;;
	--move-app-paths) MOVE_APP_PATHS=1 ;;
	--uninstall) UNINSTALL=1 ;;
	--verify-only)
		VERIFY_ONLY=1
		DRY_RUN=1
		;;
	--sonarr-url=*) OVR_SONARR_URL=${arg#*=} ;;
	--sonarr-branch=*) OVR_SONARR_BRANCH=${arg#*=} ;;
	--sonarr-version=*) OVR_SONARR_VERSION=${arg#*=} ;;
	--radarr-url=*) OVR_RADARR_URL=${arg#*=} ;;
	--radarr-branch=*) OVR_RADARR_BRANCH=${arg#*=} ;;
	--radarr-version=*) OVR_RADARR_VERSION=${arg#*=} ;;
	--radarr-pin=*) OVR_RADARR_VERSION=${arg#*=} ;;
	--prowlarr-url=*) OVR_PROWLARR_URL=${arg#*=} ;;
	--prowlarr-branch=*) OVR_PROWLARR_BRANCH=${arg#*=} ;;
	--autobrr-url=*) OVR_AUTOBRR_URL=${arg#*=} ;;
	--sab-url=*) OVR_SAB_URL=${arg#*=} ;;
	--sab-version=*) OVR_SAB_VERSION=${arg#*=} ;;
	--jellyfin-url=*) OVR_JELLYFIN_URL=${arg#*=} ;;
	--jellyfin-ffmpeg=*) OVR_JELLYFIN_FFMPEG=${arg#*=} ;;
	--self-update) : ;; # handled above (opt-in self-update)
	--skip-update) : ;; # handled above
	*) ;;
	esac
done

# Reserved for future SABnzbd version pinning; keep the arg plumbed.
: "${OVR_SAB_VERSION}"

media_stack_home_path_is_safe() {
	[[ -n "${HOME:-}" && "$HOME" == /* && "$HOME" != "/" ]] && return 0
	return 1
}

if ! media_stack_home_path_is_safe; then
	printf '[ERR ] Refusing to run media stack installer with unsafe HOME: %s\n' "${HOME:-unset}" >&2
	exit 1
fi

# Logging
LOG_FILE="$HOME/.install-media-stack.log"
mkdir -p "$(dirname "$LOG_FILE")" >/dev/null 2>&1 || true
touch "$LOG_FILE" 2>/dev/null || true
chmod 600 "$LOG_FILE" 2>/dev/null || true
exec > >(tee -a "$LOG_FILE") 2>&1

# Colors if tty
if [[ -t 1 ]]; then
	C_RESET="\033[0m"
	C_INFO="\033[1;34m"
	C_OK="\033[1;32m"
	C_WARN="\033[1;33m"
	C_ERR="\033[1;31m"
	C_STEP="\033[1;36m"
else
	C_RESET=""
	C_INFO=""
	C_OK=""
	C_WARN=""
	C_ERR=""
	C_STEP=""
fi

# Diagnostics go to stderr, never stdout. Several helpers return DATA on stdout and
# are called inside $( ), so a diagnostic on stdout is captured into the caller's
# variable instead of reaching the user: pick_existing_or_reserved_port() logged a
# fatal "no reserved port" line that vanished into the assignment, leaving set -e to
# kill the script with no message, and its two warn paths prepended their own text to
# the port value they returned. The visible output and ~/.install-media-stack.log are
# unchanged, because the exec redirect above already merges stderr into the same tee.
# (Refs #857)
log_step() { echo -e "${C_STEP}==> $*${C_RESET}" >&2; }
log_info() { echo -e "${C_INFO}[INFO]${C_RESET} $*" >&2; }
log_ok() { echo -e "${C_OK}[ OK ]${C_RESET} $*" >&2; }
log_warn() { echo -e "${C_WARN}[WARN]${C_RESET} $*" >&2; }
log_err() { echo -e "${C_ERR}[ERR ]${C_RESET} $*" >&2; }

# quota -w -p always prints both grace columns, giving nine filesystem fields.
# Ignore unavailable or unlimited quota data rather than guessing an account limit.
media_stack_quota_files() {
	command -v quota >/dev/null 2>&1 || return 0
	quota -w -p -u 2>/dev/null | awk '
		$1 ~ /^\// && NF == 9 {
			used = $6; soft = $7; hard = $8
			sub(/\*$/, "", used)
			if (used ~ /^[0-9]+$/ && soft ~ /^[0-9]+$/ && hard ~ /^[0-9]+$/ &&
				length(used) <= 15 && length(soft) <= 15 && soft + 0 > 0) {
				print used, soft
				exit
			}
		}' || true
}

media_stack_inode_preflight_guard() {
	local used soft
	read -r used soft < <(media_stack_quota_files) || true
	[[ -n "${soft:-}" ]] || return 0
	if ((used > soft - MEDIA_STACK_REQUIRED_FILES)); then
		log_err "File-count quota is too small: media stack needs about ${MEDIA_STACK_REQUIRED_FILES} free files; ${used} are used and this account allows ${soft}."
		exit 1
	fi
}

# ERR also reaches functions; diagnose quota failures that happen after preflight.
media_stack_install_error() {
	local rc="$1" used soft
	trap - ERR
	# errtrace runs this trap inside command substitutions too; a failed $(...) there
	# (e.g. pgrep finding nothing) is not an install failure. The parent reports real ones.
	if ((BASH_SUBSHELL > 0)); then exit "$rc"; fi
	read -r used soft < <(media_stack_quota_files) || true
	if [[ -n "${soft:-}" ]] && ((used >= soft)); then
		log_err "File quota reached during media stack install; free account files and retry."
	else
		log_err "Media stack install stopped after a command failed (exit ${rc}); see the log above."
	fi
	exit "$rc"
}
trap 'media_stack_install_error "$?"' ERR

# Relaunch only absent sessions through the installer-managed aliases. This
# gives the panel one explicit recovery action without creating a restart loop.
media_stack_app_id_valid() {
	case "$1" in
	jellyfin | sonarr | radarr | prowlarr | sabnzbd | autobrr | cloudplow) return 0 ;;
	esac
	return 1
}

media_stack_app_installed() {
	case "$1" in
	jellyfin) [[ -f "$HOME/.bin/jellyfin/jellyfin.dll" ]] ;;
	sonarr | radarr | prowlarr) [[ -f "$HOME/.bin/${1^}/${1^}.dll" ]] ;;
	sabnzbd) [[ -f "$HOME/.bin/sabnzbd/sabnzbd/SABnzbd.py" ]] ;;
	autobrr) [[ -f "$HOME/.bin/autobrr/autobrr" ]] ;;
	cloudplow) [[ -f "$HOME/.bin/cloudplow/cloudplow/cloudplow.py" ]] ;;
	*) return 1 ;;
	esac
}

# A session name alone belongs to the account, not to this installer. Legacy
# app sessions stay usable, but only their one-pane app command may be managed.
media_stack_session_owned() {
	local session="$1" app="${1%-auth-seed}" expected binary command
	case "$app" in
	jellyfin)
		expected='/.bin/jellyfin'
		binary='jellyfin.dll'
		;;
	sonarr)
		expected='/.bin/Sonarr'
		binary='Sonarr.dll'
		;;
	radarr)
		expected='/.bin/Radarr'
		binary='Radarr.dll'
		;;
	prowlarr)
		expected='/.bin/Prowlarr'
		binary='Prowlarr.dll'
		;;
	sabnzbd)
		expected='/.bin/sabnzbd'
		binary='SABnzbd.py'
		;;
	autobrr)
		expected='/.bin/autobrr'
		binary='autobrr'
		;;
	cloudplow)
		expected='/.bin/cloudplow'
		binary='cloudplow.py'
		;;
	*) return 1 ;;
	esac
	command=$(tmux list-panes -s -t "=$session" -F '#{pane_start_command}' 2>/dev/null) || return 1
	[[ -n "$command" && "$command" != *$'\n'* && "$command" == *"$expected"* && "$command" == *"$binary"* ]] || return 1
	return 0
}

media_stack_session_kill_owned() {
	media_stack_session_owned "$1" || return 0
	tmux kill-session -t "=$1" 2>/dev/null || true
}

# Cloudplow writes its default config and exits on the first run. Prepare it
# before either the installer or recovery path creates a lasting session.
media_stack_cloudplow_config_ensure() {
	local config_dir="$HOME/.config/cloudplow" config_file="$HOME/.config/cloudplow/config.json"
	local config_tmp
	[[ -f "$config_file" ]] && return 0
	if [[ ! -f "$HOME/.bin/cloudplow/cloudplow/cloudplow.py" ]]; then
		log_warn "Cloudplow config is missing and Cloudplow is not installed"
		return 1
	fi
	mkdir -p "$config_dir" || {
		log_warn "Could not create Cloudplow config directory: $config_dir"
		return 1
	}
	# Generate privately: an interrupted bootstrap must not leave active upstream defaults.
	config_tmp=$(mktemp -d "$config_dir/.config.XXXXXX") || return 1
	timeout 30 "$HOME/.bin/cloudplow/bin/python3" "$HOME/.bin/cloudplow/cloudplow/cloudplow.py" run \
		--config="$config_tmp/config.json" --loglevel=DEBUG --cachefile="$config_dir/cache.db" \
		--logfile="$config_dir/cloudplow.log" >/dev/null 2>&1 || true
	# shellcheck disable=SC2016 # Reason: the single-quoted text is PHP source; the shell must not expand it.
	if ! php -r '
    $config = json_decode(@file_get_contents($argv[1]));
    if (!is_object($config->core ?? null) || !is_object($config->remotes->google ?? null)) { exit(1); }
    $config->core->rclone_binary_path = "rclone";
    $config->core->rclone_config_path = $argv[2]."/.config/rclone/rclone.conf";
    $config->remotes->google->upload_folder = $argv[2]."/data";
    foreach (["upload_remote", "hidden_remote", "sync_remote"] as $key) {
        $config->remotes->google->$key = "";
    }
    // Empty objects schedule no uploads, hidden-file cleanup or sync work.
    foreach (["uploader", "hidden", "syncer"] as $key) { $config->$key = (object) []; }
    $json = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false) { exit(1); }
    echo $json, "\n";
' "$config_tmp/config.json" "$HOME" >"$config_tmp/pmss.json" ||
		! chmod 600 "$config_tmp/pmss.json" || ! ln -T "$config_tmp/pmss.json" "$config_file"; then
		rm -f "$config_tmp/config.json" "$config_tmp/pmss.json"
		rmdir "$config_tmp"
		log_warn "Could not prepare Cloudplow defaults; skipping its session"
		return 1
	fi
	rm -f "$config_tmp/config.json" "$config_tmp/pmss.json"
	rmdir "$config_tmp"
	log_warn "Cloudplow is idle: run rclone config, then add a destination and uploader to $config_file (see docs/install-media-stack.md)."
}

media_stack_start_stopped() {
	local alias_file="$HOME/.bashrc.custom"
	local app app_rc failed=0

	if ! command -v tmux >/dev/null 2>&1; then
		log_err "tmux is required to start media-stack applications"
		return 1
	fi
	if [[ ! -f "$alias_file" || -L "$alias_file" || ! -r "$alias_file" ]]; then
		log_err "Media-stack aliases are missing or unsafe: $alias_file"
		return 1
	fi
	if [[ -n "$START_APP" ]] && ! grep -q "^alias ${START_APP}=" "$alias_file"; then
		log_err "App is not installed: $START_APP"
		return 1
	fi
	if [[ -n "$START_APP" ]] && ! media_stack_app_installed "$START_APP"; then
		log_err "App binary is missing: $START_APP"
		return 1
	fi

	for app in jellyfin "${MEDIA_STACK_BASE_SESSIONS[@]}"; do
		[[ -n "$START_APP" && "$app" != "$START_APP" ]] && continue
		[[ -z "$START_APP" && (-e "$HOME/.${app}Disable" || -L "$HOME/.${app}Disable") ]] && continue
		# The host's once-per-boot relaunch names the apps to bring back; a set but empty list names none.
		[[ -z "$START_APP" && -n "${PMSS_MEDIA_STACK_START_APPS+x}" && ",${PMSS_MEDIA_STACK_START_APPS}," != *",${app},"* ]] && continue
		if media_stack_session_owned "$app"; then
			continue
		fi
		if tmux has-session -t "=$app" 2>/dev/null; then
			log_warn "Session $app is not a PMSS app; leaving it untouched"
			failed=1
			continue
		fi
		if [[ "$app" == "cloudplow" ]] && grep -q '^alias cloudplow=' "$alias_file" && ! media_stack_cloudplow_config_ensure; then
			failed=1
			continue
		fi
		if /bin/bash --noprofile --norc -O expand_aliases -c '
			source "$1"
			alias "$2" >/dev/null 2>&1 || exit 3
			eval "$2"
		' pmss-media-stack "$alias_file" "$app"; then
			log_ok "Started $app"
		else
			app_rc=$?
			[[ $app_rc -eq 3 ]] && continue
			log_warn "Failed to start $app"
			failed=1
		fi
	done

	return "$failed"
}

if [[ $APP_ACTION_REQUESTED -eq 1 ]]; then
	if [[ -n "$START_APP" && -n "$STOP_APP" ]] || ! media_stack_app_id_valid "${START_APP:-$STOP_APP}"; then
		log_err 'Invalid media-stack app action'
		exit 2
	fi
	if [[ -n "$STOP_APP" ]]; then
		media_stack_session_kill_owned "$STOP_APP"
		exit 0
	fi
	media_stack_start_stopped
	exit $?
fi

if [[ $START_STOPPED -eq 1 ]]; then
	media_stack_start_stopped
	exit $?
fi

# Checksums file for download integrity verification
CHECKSUMS_FILE="$HOME/.install-checksums.sha256"
CHECKSUMS_RAW_URL="https://raw.githubusercontent.com/MagnaCapax/PMSS/refs/heads/main/etc/skel/.install-checksums.sha256"

# Fetch latest checksums file from repo (best-effort, non-blocking)
fetch_checksums_file() {
	local tmp_ck
	tmp_ck=$(mktemp) || return 1
	if command -v curl >/dev/null 2>&1; then
		curl -fsSL "$CHECKSUMS_RAW_URL" -o "$tmp_ck" 2>/dev/null || true
	elif command -v wget >/dev/null 2>&1; then
		wget -q "$CHECKSUMS_RAW_URL" -O "$tmp_ck" 2>/dev/null || true
	fi
	if [[ -s "$tmp_ck" ]] && head -1 "$tmp_ck" | grep -q '^# PMSS'; then
		mv "$tmp_ck" "$CHECKSUMS_FILE" 2>/dev/null || true
		chmod 600 "$CHECKSUMS_FILE" 2>/dev/null || true
	else
		rm -f "$tmp_ck" 2>/dev/null || true
	fi
}

# Report unpinned downloads last, including when a later installation step fails.
checksum_summary() {
	# Both EXIT handlers reach here, including failures before the config prompt.
	if [[ -n "${JELLYFIN_SQLITE_STAGE:-}" ]]; then
		rm -f -- "$JELLYFIN_SQLITE_STAGE/sqlite.nupkg" "$JELLYFIN_SQLITE_STAGE/libe_sqlite3.so" || true
		rmdir -- "$JELLYFIN_SQLITE_STAGE" 2>/dev/null || true
	fi
	[[ ${#CHECKSUMS_SKIPPED[@]} -gt 0 ]] || return 0
	log_warn "Downloads without checksum verification (${#CHECKSUMS_SKIPPED[@]}):"
	printf '  %s\n' "${CHECKSUMS_SKIPPED[@]}" >&2
}
trap checksum_summary EXIT

# Verify SHA256 against the pin file; mandatory upstream SHA512 can cover a missing pin.
# - artifact_id not found: collect for summary, or reject in strict mode
# - artifact_id found but hash mismatches: error, return 1 (corruption/compromise)
verify_checksum() {
	local file="$1" artifact_id="$2" sha512="${3:-}" expected_hash=""
	if [[ ! -f "$file" ]]; then
		[[ ${DRY_RUN:-0} -eq 1 ]] && return 0
		log_err "Downloaded archive is missing: ${artifact_id}"
		return 1
	fi
	if [[ -f "$CHECKSUMS_FILE" ]]; then
		expected_hash=$(grep -F "  ${artifact_id}" "$CHECKSUMS_FILE" 2>/dev/null | grep -v '^#' | awk '{print $1}' | head -1) || true
	fi
	if [[ -z "$expected_hash" ]]; then
		[[ -n "$sha512" ]] && return 0 # Checked by fetch_verified_archive before extraction.
		if [[ ${STRICT_CHECKSUMS:-0} -eq 1 ]]; then
			log_err "No checksum available for '${artifact_id}' (strict mode)"
			return 1
		fi
		CHECKSUMS_SKIPPED+=("$artifact_id")
		return 0
	fi
	local actual_hash
	actual_hash=$(sha256sum "$file" | cut -d' ' -f1)
	if [[ "$actual_hash" != "$expected_hash" ]]; then
		log_err "CHECKSUM MISMATCH for ${artifact_id}"
		log_err "  Expected: $expected_hash"
		log_err "  Got:      $actual_hash"
		log_err "  This could indicate a corrupted download or supply chain compromise."
		log_err "  Re-run the installer to retry. If this persists, report to support."
		return 1
	fi
	log_ok "Checksum verified: ${artifact_id}"
	return 0
}

# Escape XML special characters in user-supplied values before writing to config.
# Note: in bash ${//pattern/replacement}, & in replacement = matched text; use \& for literal &.
xml_escape() {
	local s="$1"
	s="${s//&/\&amp;}"
	s="${s//</\&lt;}"
	s="${s//>/\&gt;}"
	s="${s//\"/\&quot;}"
	s="${s//\'/\&apos;}"
	printf '%s' "$s"
}

sed_replacement_escape() {
	local s="${1//\\/\\\\}"
	s="${s//&/\\&}"
	printf '%s' "${s//|/\\|}"
}

check_url() {
	local url="$1"
	if command -v curl >/dev/null 2>&1; then
		# Prefer HEAD to avoid downloading large artifacts, but some APIs reject HEAD
		# (observed with Radarr endpoints). Fall back to a tiny GET.
		curl -fsIL --max-time 10 "$url" >/dev/null 2>&1 && return 0
		curl -fsSL --max-time 10 -r 0-0 -o /dev/null "$url" >/dev/null 2>&1
	elif command -v wget >/dev/null 2>&1; then
		wget -q --spider --timeout=10 "$url" >/dev/null 2>&1 && return 0
		wget -q -O /dev/null --timeout=10 --tries=1 --max-redirect=5 "$url" >/dev/null 2>&1
	else
		return 1
	fi
}

fetch_text() {
	local url="$1" label="${2:-$1}" response="" transport="" status="" rc=0

	# Keep client diagnostics on stderr and the HTTP trailer out of metadata stdout.
	if command -v curl >/dev/null 2>&1; then
		transport="curl"
		response=$(curl -fsSL --max-time 20 "$url" -w $'\n%{http_code}') || rc=$?
		status=", HTTP ${response##*$'\n'}"
		response="${response%$'\n'*}"
	elif command -v wget >/dev/null 2>&1; then
		transport="wget"
		response=$(wget -nv -O - --timeout=20 --tries=1 "$url") || rc=$?
	else
		log_err "${label} metadata lookup failed (neither curl nor wget is available)"
		return 1
	fi
	# A failed transfer can contain a partial body; never pass it to a parser.
	if ((rc != 0)); then
		log_err "${label} metadata lookup failed (${transport} exit ${rc}${status})"
		return "$rc"
	fi
	printf '%s' "$response"
}

fetch() {
	# An optional third argument captures response headers from the same transfer.
	local url="$1"
	local out="$2"
	local headers="${3:-}"
	log_info "Fetching: $url"
	if [[ $DRY_RUN -eq 1 ]]; then
		if check_url "$url"; then
			log_ok "URL reachable (dry-run)"
			return 0
		else
			log_warn "URL not reachable (dry-run)"
			return 1
		fi
	fi
	if [[ -n "$headers" ]]; then
		if command -v wget >/dev/null 2>&1; then
			wget -q --server-response "$url" -O "$out" 2>"$headers"
		else
			curl -fsSL -D "$headers" "$url" -o "$out"
		fi
		return $?
	fi
	if command -v wget >/dev/null 2>&1; then
		if [[ "$out" == "-" ]]; then wget -qO - "$url"; else wget -q "$url" -O "$out"; fi
	else
		if [[ "$out" == "-" ]]; then curl -fsSL "$url"; else curl -fsSL "$url" -o "$out"; fi
	fi
}

fetch_verified_archive() {
	local url="$1" archive="$2" label="$3" checksum_id="${4:-}"
	local sha512="${5:-}" headers="" resolved_id=""
	[[ -n "$checksum_id" ]] || checksum_id=$(basename "${url%%\?*}")
	# Generic API paths need the served filename, never the local archive name.
	if [[ $DRY_RUN -eq 0 && ! "$checksum_id" =~ \.(tar\.gz|tgz|tar\.xz|zip)$ ]]; then
		headers=$(mktemp) || exit 1
	fi

	if ! fetch "$url" "$archive" "$headers"; then
		[[ -z "$headers" ]] || rm -f -- "$headers"
		log_err "Failed to download ${label}"
		exit 1
	fi
	if [[ -n "$headers" ]]; then
		resolved_id=$(awk '
			{ sub(/\r$/, "") }
			$1 ~ /^HTTP\// { filename = "" }
			tolower($1) == "location:" {
				location = $2; sub(/\?.*$/, "", location); sub(/^.*\//, "", location)
			}
			tolower($1) == "content-disposition:" {
				line = $0
				if (match(tolower(line), /filename="?[^";[:space:]]+/)) {
					filename = substr(line, RSTART, RLENGTH); sub(/^[^=]*="?/, "", filename)
				}
			}
			END { print filename != "" ? filename : location }
		' "$headers")
		rm -f -- "$headers"
		# Header values are untrusted identifiers, never paths or shell input.
		[[ "$resolved_id" =~ ^[a-zA-Z0-9._+-]+\.(tar\.gz|tgz|tar\.xz|zip)$ ]] && checksum_id="$resolved_id"
	fi
	if ! verify_checksum "$archive" "$checksum_id" "$sha512"; then
		log_err "${label} download failed integrity check — aborting"
		exit 1
	fi
	# Upstream release metadata supplies a mandatory second check for the runtime.
	if [[ $DRY_RUN -eq 0 && -n "$sha512" ]]; then
		if ! printf '%s  %s\n' "$sha512" "$archive" | sha512sum --check --status; then
			log_err "${label} download failed SHA512 integrity check — aborting"
			exit 1
		fi
	fi
}

aspnetcore_resolve_download_url() {
	local artifact
	# Parse structured metadata with the PHP already used for app configuration.
	# shellcheck disable=SC2016
	if ! artifact=$(fetch_text "https://builds.dotnet.microsoft.com/dotnet/release-metadata/8.0/releases.json" "ASP.NET runtime" | php -r '
		$data = json_decode(stream_get_contents(STDIN), true);
		$arch = $argv[1];
		$version = $data["latest-release"] ?? null;
		if (!is_array($data) || !is_string($version) || !preg_match("/^8\\.0\\.[0-9]+$/D", $version)
			|| !in_array($arch, ["x64", "arm64", "arm"], true) || !is_array($data["releases"] ?? null)) { exit(1); }
		foreach ($data["releases"] as $release) {
			if (!is_array($release) || ($release["release-version"] ?? null) !== $version) { continue; }
			$runtime = $release["aspnetcore-runtime"] ?? null;
			if (!is_array($runtime) || ($runtime["version"] ?? null) !== $version
				|| !is_array($runtime["files"] ?? null)) { exit(1); }
			foreach ($runtime["files"] as $file) {
				if (!is_array($file) || ($file["name"] ?? null) !== "aspnetcore-runtime-linux-".$arch.".tar.gz"
					|| ($file["rid"] ?? null) !== "linux-".$arch) { continue; }
				$url = "https://builds.dotnet.microsoft.com/dotnet/aspnetcore/Runtime/".$version
					."/aspnetcore-runtime-".$version."-linux-".$arch.".tar.gz";
				$hash = $file["hash"] ?? null;
				// Keep metadata from selecting another origin, release, or artifact.
				if (($file["url"] ?? null) !== $url || !is_string($hash)
					|| !preg_match("/^[a-fA-F0-9]{128}$/D", $hash)) { exit(1); }
				echo $url, "\t", strtolower($hash), "\n";
				exit(0);
			}
		}
		exit(1);
	' -- "$DOTNET_ARCH"); then
		log_err "Could not resolve ASP.NET runtime URL and SHA512 from Microsoft release metadata"
		return 1
	fi
	IFS=$'\t' read -r ASPDOTNET_URL ASPDOTNET_SHA512 <<<"$artifact"
}

autobrr_resolve_download_url() {
	local release_json="" asset_marker="linux_${AUTOBRR_ARCH}.tar.gz"

	if [[ -n "$OVR_AUTOBRR_URL" ]]; then
		AUTOBRR_URL="$OVR_AUTOBRR_URL"
		AUTOBRR_VERSION="override"
		return 0
	fi

	if ! release_json=$(fetch_text "https://api.github.com/repos/autobrr/autobrr/releases/latest" "Autobrr"); then
		log_err "Could not resolve Autobrr release metadata from GitHub"
		return 1
	fi

	AUTOBRR_VERSION=$(printf '%s\n' "$release_json" | grep -E '"tag_name"' | cut -d '"' -f 4 | head -n 1 || true)
	AUTOBRR_URL=$(printf '%s\n' "$release_json" |
		grep -F '"browser_download_url": "https://github.com/autobrr/autobrr/releases/download/' |
		grep -F "_${asset_marker}" |
		sed -E 's/.*"browser_download_url": "([^"]+)".*/\1/' | head -n 1 || true)
	if [[ -z "$AUTOBRR_URL" ]]; then
		log_err "Could not resolve Autobrr ${asset_marker} from the latest GitHub release"
		return 1
	fi
}

autobrr_configure() {
	local config_file="$1" port="$2" session_secret="${3:-}"

	if [[ ! -f "$config_file" ]]; then
		cat >"$config_file" <<EOF
host = "127.0.0.1"
port = ${port}
baseUrl = "${AUTOBRR_BASE_URL}"
baseUrlModeLegacy = false
databaseType = "sqlite"
EOF
		if [[ -n "$session_secret" ]]; then
			printf 'sessionSecret = "%s"\n' "$session_secret" >>"$config_file"
		fi
		return
	fi

	if grep -qE '^[[:space:]]*port[[:space:]]*=' "$config_file"; then
		sed -i -E "s|^[[:space:]]*port[[:space:]]*=.*$|port = ${port}|" "$config_file"
	else
		printf '\nport = %s\n' "$port" >>"$config_file"
	fi
	if ! grep -qE '^[[:space:]]*baseUrl[[:space:]]*=' "$config_file"; then
		printf 'baseUrl = "%s"\n' "$AUTOBRR_BASE_URL" >>"$config_file"
	fi
	# Earlier installs used the public path as the base URL; only that value is moved.
	sed -i -E "s|^([[:space:]]*baseUrl[[:space:]]*=[[:space:]]*)\"${MEDIA_STACK_PUBLIC_BASE}/autobrr/\"|\1\"${AUTOBRR_BASE_URL}\"|" "$config_file"
	if ! grep -qE '^[[:space:]]*baseUrlModeLegacy[[:space:]]*=' "$config_file"; then
		printf 'baseUrlModeLegacy = false\n' >>"$config_file"
	fi
	if ! grep -qE '^[[:space:]]*databaseType[[:space:]]*=' "$config_file"; then
		printf 'databaseType = "sqlite"\n' >>"$config_file"
	fi
	if [[ -n "$session_secret" ]] && ! grep -qE '^[[:space:]]*sessionSecret[[:space:]]*=' "$config_file"; then
		printf 'sessionSecret = "%s"\n' "$session_secret" >>"$config_file"
	fi
}

extract_tgz() {
	# extract_tgz <archive> [target_dir] [strip_components]
	local a="$1" t="${2:-.}" s="${3:-}"
	local tar_args=(-xzf "$a" -C "$t")
	if [[ $DRY_RUN -eq 1 ]]; then
		log_info "[dry-run] would extract $a to $t${s:+ (strip $s)}"
		return
	fi
	[[ -n "$s" ]] && tar_args+=(--strip-components="$s")
	tar "${tar_args[@]}" >/dev/null
	rm -f "$a" >/dev/null 2>&1
	echo "Installation files downloaded and extracted"
}

python_venv_install_requirements() {
	local venv_dir="$1" requirements="$2"

	# shellcheck disable=SC1091
	source "${venv_dir}/bin/activate"
	python3 -m pip install -U pip >/dev/null 2>&1
	python3 -m pip install -r "$requirements" >/dev/null 2>&1
	deactivate
}

jellyfin_ffmpeg_binary_version() { [[ -x "$1" ]] && "$1" -version 2>/dev/null | awk 'NR == 1 {print $3; exit}'; }

jellyfin_ffmpeg_version_usable() {
	local version="$1"
	[[ "$version" =~ ^[0-9] ]] || return 1
	dpkg --compare-versions "$version" ge "$JELLYFIN_MIN_FFMPEG_VERSION"
}

jellyfin_ffmpeg_configure_fallback() {
	local home_ffmpeg="$HOME/.bin/ffmpeg"
	local system_ffmpeg=""
	local version=""

	if [[ -n "$OVR_JELLYFIN_FFMPEG" ]]; then
		log_info "Using explicit Jellyfin FFmpeg path: $OVR_JELLYFIN_FFMPEG"
		return 0
	fi

	if [[ -x "$home_ffmpeg" ]]; then
		version=$(jellyfin_ffmpeg_binary_version "$home_ffmpeg" || true)
		if jellyfin_ffmpeg_version_usable "$version"; then
			OVR_JELLYFIN_FFMPEG="$home_ffmpeg"
			log_info "Using existing user FFmpeg ${version} at $home_ffmpeg"
			return 0
		fi
		log_warn "Existing $home_ffmpeg is below Jellyfin FFmpeg ${JELLYFIN_MIN_FFMPEG_VERSION} requirement (${version:-unknown})"
	fi

	if command -v ffmpeg >/dev/null 2>&1; then
		system_ffmpeg=$(command -v ffmpeg)
		version=$(jellyfin_ffmpeg_binary_version "$system_ffmpeg" || true)
		if jellyfin_ffmpeg_version_usable "$version"; then
			log_info "System FFmpeg ${version} satisfies Jellyfin startup requirement"
			return 0
		fi
		log_warn "System FFmpeg is below Jellyfin FFmpeg ${JELLYFIN_MIN_FFMPEG_VERSION} requirement (${version:-unknown})"
	else
		log_warn "System ffmpeg not found; Jellyfin requires FFmpeg ${JELLYFIN_MIN_FFMPEG_VERSION}+"
	fi

	JELLYFIN_INSTALL_ENABLED=0
	JELLYFIN_SKIP_REASON="FFmpeg ${JELLYFIN_MIN_FFMPEG_VERSION}+ is required; install user-local FFmpeg and rerun with --jellyfin-ffmpeg=$home_ffmpeg"
	log_err "Skipping Jellyfin: FFmpeg ${JELLYFIN_MIN_FFMPEG_VERSION}+ is required for Jellyfin startup."
	log_err "Install a user-local static FFmpeg at $home_ffmpeg, then rerun:"
	log_err "  bash install-media-stack.sh --jellyfin-ffmpeg=$home_ffmpeg"
	log_warn "Continuing with Radarr, Sonarr, Prowlarr, SABnzbd, and Cloudplow."
}

# Stage upstream's fixed SQLite before any prompt, session stop or managed-path reset.
jellyfin_sqlite_preflight() {
	[[ "$JELLYFIN_INSTALL_ENABLED" -eq 1 && "$ARCH" == amd64 ]] || return 0
	grep -qw sse4_1 /proc/cpuinfo 2>/dev/null && return 0
	local url="https://api.nuget.org/v3-flatcontainer/sqlitepclraw.lib.e_sqlite3/2.1.14/sqlitepclraw.lib.e_sqlite3.2.1.14.nupkg"
	local package_hash="b7e9e18df72c812df2c4769b6ab685de0447f8080f39c5a28ab11145d79a36f0"
	local library_hash="4dc77b4c5c49be108470ada98911a5db7af9be23e923fdc2d00e2b93f55d70ac"
	if [[ $DRY_RUN -eq 1 ]]; then
		log_info "[dry-run] would stage pinned SQLitePCLRaw 2.1.14 for Jellyfin on CPU without SSE4.1"
		return 0
	fi
	if ! command -v unzip >/dev/null 2>&1 || ! command -v sha256sum >/dev/null 2>&1; then
		JELLYFIN_INSTALL_ENABLED=0
		JELLYFIN_SKIP_REASON="CPU lacks SSE4.1; unzip and sha256sum are required for the SQLite compatibility library; install the missing tools and rerun"
		return 0
	fi
	# Keep staging private and on the home filesystem so publication is a rename.
	JELLYFIN_SQLITE_STAGE=$(mktemp -d "$HOME/.jellyfin-sqlite.XXXXXX") || exit 1
	if ! fetch "$url" "$JELLYFIN_SQLITE_STAGE/sqlite.nupkg"; then
		JELLYFIN_INSTALL_ENABLED=0
		JELLYFIN_SKIP_REASON="CPU lacks SSE4.1; SQLite compatibility download failed; rerun to retry"
		return 0
	fi
	# These pins are mandatory, independent of the optional account checksum file.
	if ! printf '%s  %s\n' "$package_hash" "$JELLYFIN_SQLITE_STAGE/sqlite.nupkg" | sha256sum --check --status; then
		log_err "Jellyfin SQLite package CHECKSUM MISMATCH — aborting before changing Jellyfin"
		exit 1
	fi
	if ! unzip -p "$JELLYFIN_SQLITE_STAGE/sqlite.nupkg" runtimes/linux-x64/native/libe_sqlite3.so >"$JELLYFIN_SQLITE_STAGE/libe_sqlite3.so"; then
		JELLYFIN_INSTALL_ENABLED=0
		JELLYFIN_SKIP_REASON="CPU lacks SSE4.1; SQLite compatibility extraction failed; rerun to retry"
		return 0
	fi
	if ! printf '%s  %s\n' "$library_hash" "$JELLYFIN_SQLITE_STAGE/libe_sqlite3.so" | sha256sum --check --status; then
		log_err "Jellyfin SQLite library CHECKSUM MISMATCH — aborting before changing Jellyfin"
		exit 1
	fi
	log_ok "Staged verified SQLitePCLRaw 2.1.14 for Jellyfin (CPU lacks SSE4.1)"
}

# Replace only the extracted Jellyfin library, before any first start.
jellyfin_sqlite_apply() {
	[[ $DRY_RUN -eq 0 && -n "$JELLYFIN_SQLITE_STAGE" ]] || return 0
	mv -fT -- "$JELLYFIN_SQLITE_STAGE/libe_sqlite3.so" "$HOME/.bin/jellyfin/libe_sqlite3.so" || exit 1
	log_ok "Replaced Jellyfin SQLite with verified SQLitePCLRaw 2.1.14 (CPU lacks SSE4.1)"
}

managed_install_path_reset() {
	local path="$1"

	if ! media_stack_home_path_is_safe ||
		[[ "$path" != "$HOME/.bin/"* || "$path" == "$HOME/.bin" || "$path" == "$HOME/.bin/" ]] ||
		[[ "$path" == *"/../"* || "$path" == *"/.." || "$path" == *"../"* ]]; then
		log_err "Refusing to refresh unsafe managed install path: $path"
		return 1
	fi
	if [[ $DRY_RUN -eq 1 ]]; then
		log_info "[dry-run] would refresh managed install path $path"
		return 0
	fi
	if [[ -L "$path" || -e "$path" ]]; then
		rm -rf "$path"
	fi
}

jellyfin_config_dir_reset() {
	local path="$HOME/.config/jellyfin"

	if ! media_stack_home_path_is_safe || [[ "$path" != "$HOME/.config/jellyfin" ]]; then
		log_err "Refusing to remove unsafe Jellyfin config path: $path"
		return 1
	fi

	rm -rf "$path"
}

servarr_config_xml_converge() {
	local app="$1" datadir="$2" port="$3" default_port="$4"
	local invalid_config

	if [[ $DRY_RUN -eq 0 ]]; then
		touch "$datadir"/update_required
	fi
	echo "${app^^} Installed"
	echo "Configuring ${app^^}"
	if [[ $DRY_RUN -eq 0 ]]; then
		if [[ ! -f "$datadir/config.xml" || ! -s "$datadir/config.xml" ]] || ! grep -qs '</Config>' "$datadir/config.xml"; then
			if [[ -s "$datadir/config.xml" ]]; then
				invalid_config="$datadir/config.xml.invalid-$(date +%Y%m%d%H%M%S)"
				if [[ -e "$invalid_config" ]]; then
					log_err "Refusing to replace preserved invalid config.xml at $invalid_config"
					return 1
				fi
				mv "$datadir/config.xml" "$invalid_config"
				log_warn "Preserved invalid ${app} config.xml at $invalid_config"
			fi
			cat <<EOF >"$datadir/config.xml"
<Config>
  <UrlBase></UrlBase>
  <Port>${default_port}</Port>
  <BindAddress>127.0.0.1</BindAddress>
</Config>
EOF
		fi
		sed -i -E "s|<Port>[^<]*</Port>|<Port>${port}</Port>|g" "$datadir/config.xml"
		sed -i -E "s|<UrlBase>[^<]*</UrlBase>|<UrlBase>${MEDIA_STACK_APP_BASE}/${app}</UrlBase>|g" "$datadir/config.xml"
		sed -i -E "s|<BindAddress>[^<]*</BindAddress>|<BindAddress>127.0.0.1</BindAddress>|g" "$datadir/config.xml"
		servarr_config_xml_tag_converge "$datadir/config.xml" AuthenticationRequired Enabled
		servarr_config_xml_tag_converge "$datadir/config.xml" UpdateMechanism Script
		servarr_config_xml_tag_converge "$datadir/config.xml" UpdateAutomatically False
	else
		log_info "[dry-run] would configure ${app^^} (port=${port}, url_base=${MEDIA_STACK_APP_BASE}/${app})"
	fi
	echo "${app^^} configured"
	echo ""
}

# Script with no UpdateScriptPath blocks the built-in updater; External is reset on startup.
servarr_config_xml_tag_converge() {
	local file="$1" tag="$2" value="$3"

	if grep -q "<${tag}>" "$file"; then
		sed -i -E "s|<${tag}>[^<]*</${tag}>|<${tag}>${value}</${tag}>|g" "$file"
	else
		sed -i -E "s|</Config>|  <${tag}>${value}</${tag}>\n</Config>|" "$file"
	fi
}

servarr_resolve_download_url() {
	local app="$1"
	local glibc_ver=""

	case "$app" in
	radarr)
		if [[ -n "$OVR_RADARR_URL" ]]; then
			SERVARR_DOWNLOAD_URL="$OVR_RADARR_URL"
		elif [[ -n "$OVR_RADARR_VERSION" && "$SERVARR_ARCH" == "x64" ]]; then
			SERVARR_DOWNLOAD_URL="https://github.com/Radarr/Radarr/releases/download/${OVR_RADARR_VERSION}/Radarr.master.${OVR_RADARR_VERSION#v}.linux-core-x64.tar.gz"
		else
			glibc_ver=$(getconf GNU_LIBC_VERSION 2>/dev/null | awk '{print $2}')
			if dpkg --compare-versions "${glibc_ver:-0}" ge 2.33; then
				SERVARR_DOWNLOAD_URL="${RADARR_UPDATE_BASE}/${RADARR_BRANCH}/updatefile?os=linux&runtime=netcore&arch=${SERVARR_ARCH}"
			elif [[ "$SERVARR_ARCH" == "x64" ]]; then
				SERVARR_DOWNLOAD_URL="https://github.com/Radarr/Radarr/releases/download/v5.10.4.9218/Radarr.master.5.10.4.9218.linux-core-x64.tar.gz"
				log_warn "Detected GLIBC ${glibc_ver:-unknown} < 2.33 → pinning Radarr to v5.10.4.9218 (linux-core-x64)."
			else
				SERVARR_DOWNLOAD_URL="${RADARR_UPDATE_BASE}/${RADARR_BRANCH}/updatefile?os=linux&runtime=netcore&arch=${SERVARR_ARCH}"
			fi
		fi
		;;
	prowlarr)
		if [[ -n "$OVR_PROWLARR_URL" ]]; then
			SERVARR_DOWNLOAD_URL="$OVR_PROWLARR_URL"
		else
			SERVARR_DOWNLOAD_URL="${PROWLARR_UPDATE_BASE}/${PROWLARR_BRANCH}/updatefile?os=linux&runtime=netcore&arch=${SERVARR_ARCH}"
		fi
		;;
	sonarr)
		if [[ -n "$OVR_SONARR_URL" ]]; then
			SERVARR_DOWNLOAD_URL="$OVR_SONARR_URL"
		else
			SERVARR_DOWNLOAD_URL="${SONARR_DL_BASE}/${SONARR_BRANCH}/latest?version=${SONARR_MAJOR}&os=linux&arch=${SERVARR_ARCH}"
		fi
		;;
	*)
		log_err "Unknown Servarr app: $app"
		return 1
		;;
	esac
}

servarr_install_from_url() {
	local app="$1" install_name="$2" data_dir="$3" port="$4" default_port="$5" download_url="$6"
	local install_dir="$HOME/.bin"
	local archive="${install_name}.tar.gz"

	# A dry run makes and enters no directory; the plan lines "[dry-run] would create ~/.config/{...}" and "~/.bin" name them.
	[[ $DRY_RUN -eq 1 ]] || mkdir -p "$data_dir"
	managed_install_path_reset "$install_dir/$install_name"
	media_stack_app_processes_kill "$app"
	log_info "${install_name} URL: $download_url"

	echo "Downloading...${app^^}"
	[[ $DRY_RUN -eq 1 ]] || cd "$install_dir"
	fetch_verified_archive "$download_url" "$archive" "$install_name"
	extract_tgz "$archive"
	servarr_config_xml_converge "$app" "$data_dir" "$port" "$default_port"
}

sabnzbd_misc_value_set() {
	local file="$1" key="$2" value
	value=$(sed_replacement_escape "$3")
	if grep -q "^${key} = " "$file"; then
		sed -i -E "s|^(${key} = ).*|\1${value}|" "$file"
		return
	fi
	sed -i "/^\[misc\]/a ${key} = ${value}" "$file"
}

lighttpd_custom_has_legacy_media_stack_rules() {
	local custom_file="$1"
	local app

	[[ -f "$custom_file" ]] || return 1
	grep -Fq '# Keep ARR base paths canonical so missing-slash requests' "$custom_file" || return 1
	for app in sabnzbd radarr prowlarr sonarr jellyfin; do
		grep -Fq '"^/'"$app"'(\$|/)"' "$custom_file" || return 1
	done
}

lighttpd_custom_strip_managed_media_stack_routes() {
	local custom_fragment="$1" uninstall_routes="${2:-0}"
	local temp_fragment="" strip_status=0
	[[ -f "$custom_fragment" && ! -L "$custom_fragment" ]] || return 0
	if [[ ${DRY_RUN:-0} -eq 1 ]]; then
		log_info "[dry-run] would strip media stack routes from $custom_fragment"
		return 0
	fi

	temp_fragment=$(mktemp "${custom_fragment}.pmss.XXXXXX") || return 1

	# Only uninstall broadens matching to index.php app paths; migration stays narrow.
	if awk -v uninstall_routes="$uninstall_routes" '
    BEGIN {
      quotes = "[\"" sprintf("%c", 39) "]"
      prefix = "(user-[^\"" sprintf("%c", 39) "/]+/(apps/)?|public-[^\"" sprintf("%c", 39) "/]+/)?"
      apps = "(sabnzbd|radarr|prowlarr|sonarr|jellyfin|autobrr)"
      condition = "^[[:space:]]*\\$http\\[[[:space:]]*" quotes "url" quotes "[[:space:]]*\\][[:space:]]*(=~|==)[[:space:]]*" quotes
    }
    function line_is_managed_route_start(line) {
      if (!uninstall_routes) {
        return line ~ /^[[:space:]]*\$HTTP\["url"\] =~ "\^\/(sabnzbd|radarr|prowlarr|sonarr|jellyfin)[(]\\[$][|]\/[)]"/
      }
      return tolower(line) ~ condition "(\\^/" prefix apps "([(]|/|[$])|/" prefix apps "(/|" quotes "))"
    }

    # Braces inside strings and comments must not end a customer config block.
    function config_code(line, i, c, code) {
      for (i = 1; i <= length(line); i++) {
        c = substr(line, i, 1)
        if (quoted != "") {
          if (escaped) escaped = 0
          else if (c == "\\") escaped = 1
          else if (c == quoted) quoted = ""
        } else if (c == "#") break
        else if (c == "\"" || c == sprintf("%c", 39)) quoted = c
        else code = code c
      }
      return code
    }

    {
      was_quoted = quoted
      code = config_code($0)
      if (just_removed && code ~ /^[[:space:]]*else/) {
        unsafe = 1
        exit 1
      }
      if (code ~ /[^[:space:]]/) just_removed = 0
      if (!skip_block && !was_quoted && line_is_managed_route_start($0)) {
        if (code !~ /\{/) { unsafe = 1; exit 1 }
        # Other alternatives might expose unrelated paths in the same conditional.
        route_header = $0
        gsub(/\(\\?[$][|]\/\)|\(\/[|]\\?[$]\)/, "", route_header)
        if (route_header ~ /[|]/) { unsafe = 1; exit 1 }
        skip_block = 1
        start_depth = depth
        removed = 1
      }
      for (i = 1; i <= length(code); i++) {
        c = substr(code, i, 1)
        if (c == "{") depth++
        if (c == "}") {
          depth--
          # Refuse attached else branches or adjacent directives, never erase them.
          if (depth < 0 || (skip_block && depth == start_depth && substr(code, i + 1) ~ /[^[:space:]]/)) {
            unsafe = 1
            exit 1
          }
        }
      }
      if (skip_block) {
        if (depth == start_depth) {
          skip_block = 0
          just_removed = 1
        }
        next
      }
      print
    }
    END {
      if (unsafe || skip_block || depth != 0 || quoted != "") exit 1
      if (!removed) exit 3
    }
  ' "$custom_fragment" >"$temp_fragment"; then
		strip_status=0
	else
		strip_status=$?
	fi
	if [[ $strip_status -ne 0 ]]; then
		rm -f "$temp_fragment"
		[[ $strip_status -eq 3 ]] && return 0
		log_warn "Failed to sanitize overlapping PMSS lighttpd routes in $custom_fragment; original preserved"
		return 1
	fi

	if cmp -s "$custom_fragment" "$temp_fragment"; then
		rm -f "$temp_fragment"
		return 0
	fi

	# Uninstall edits customer fragments, whose existing permissions must survive.
	if [[ $uninstall_routes -eq 1 ]] && ! chmod --reference="$custom_fragment" "$temp_fragment"; then
		rm -f "$temp_fragment"
		log_warn "Failed to preserve lighttpd fragment permissions in $custom_fragment; original preserved"
		return 1
	fi
	if mv "$temp_fragment" "$custom_fragment"; then
		if [[ $uninstall_routes -eq 0 ]]; then
			chmod 640 "$custom_fragment" 2>/dev/null || true
		fi
		log_info "Removed PMSS-managed media stack proxy routes from $custom_fragment"
		return 0
	fi

	rm -f "$temp_fragment"
	log_warn "Failed to update sanitized PMSS lighttpd routes in $custom_fragment"
	return 1
}

prepare_lighttpd_media_stack_paths() {
	local lighttpd_dir="$HOME/.lighttpd"
	local custom_file="$lighttpd_dir/custom"
	local custom_dir="$lighttpd_dir/custom.d"
	local managed_fragment="$custom_dir/media-stack.conf"
	local migrated_fragment="$custom_dir/custom-migrated.conf"
	local backup_stamp=""

	mkdir -p "$lighttpd_dir" "$custom_dir"

	if [[ -s "$custom_file" && ! -f "$managed_fragment" ]]; then
		backup_stamp=$(date +%Y%m%d)
		if ! cp "$custom_file" "$lighttpd_dir/backup.custom.${backup_stamp}" 2>/dev/null; then
			log_warn "Failed to backup existing lighttpd custom config"
		fi

		if lighttpd_custom_has_legacy_media_stack_rules "$custom_file"; then
			: >"$custom_file"
			log_info "Migrated legacy PMSS lighttpd rules to ~/.lighttpd/custom.d/media-stack.conf"
		elif [[ ! -e "$migrated_fragment" ]]; then
			mv "$custom_file" "$migrated_fragment"
			: >"$custom_file"
			lighttpd_custom_strip_managed_media_stack_routes "$migrated_fragment" || true
			chmod 640 "$migrated_fragment" 2>/dev/null || true
			log_info "Preserved ~/.lighttpd/custom at ~/.lighttpd/custom.d/custom-migrated.conf"
		else
			log_warn "Leaving ~/.lighttpd/custom unchanged; ~/.lighttpd/custom.d/custom-migrated.conf already exists"
		fi
	elif [[ ! -e "$custom_file" ]]; then
		: >"$custom_file"
	fi
}

# Browser path: behind the panel login, which stays out of the app. Jellyfin keeps its own
# Authorization scheme and login, so lighttpd does not ask for the panel login there; nginx asks
# for the account's login before it serves a page, and a cached panel Basic header is removed
# before the proxy so it never reaches Jellyfin (the shape of the other route with its own login).
lighttpd_media_stack_app_block_write() {
	local app="$1" port="$2" auth_line='  setenv.set-request-header = ( "Authorization" => "" )'

	if [[ "$app" == "jellyfin" ]]; then
		auth_line=$'  auth.require = ()\n  $REQUEST_HEADER["Authorization"] =~ "^Basic " {\n    setenv.set-request-header = ( "Authorization" => "" )\n  }'
	fi
	cat <<-EOF
		\$HTTP["url"] =~ "^${MEDIA_STACK_APP_BASE}/${app}(\$|/)" {
		${auth_line}
			  proxy.server = ( "" => ( (
			    "host" => "127.0.0.1",
			    "port" => ${port}
			  ) ) ),
			  proxy.forwarded = (
			    "for" => 1,
			    "host" => 1,
			    "by" => 1
			  ),
			  proxy.header = (
			    "upgrade" => "enable"
			  )
			}
	EOF
}

# API path: /public-<user>/<app> and /~<user>/<app> arrive here as /<app>.
lighttpd_media_stack_proxy_block_write() {
	local app="$1" port="$2"
	local map_target="${3-${MEDIA_STACK_APP_BASE}/${app}}"

	cat <<-EOF
		\$HTTP["url"] =~ "^/${app}(\$|/)" {
			  proxy.server = ( "" => ( (
			    "host" => "127.0.0.1",
			    "port" => ${port}
			  ) ) ),
			  proxy.forwarded = (
			    "for" => 1,
			    "host" => 1,
			    "by" => 1
			  ),
			  proxy.header = (
			    "upgrade" => "enable",
			    "map-urlpath" => (
			      "/${app}" => "${map_target}"
			    )
			  )
			}
	EOF
}

lighttpd_media_stack_config_write() {
	local target="$1"
	local temp_target="${target}.pmss.$$"
	local proxies=("sabnzbd|$SABNZBD_PORT" "radarr|$RADARR_PORT" "prowlarr|$PROWLARR_PORT" "sonarr|$SONARR_PORT" "autobrr|$AUTOBRR_PORT")

	# Match watchdog install markers so a skipped reinstall keeps Jellyfin reachable.
	if media_stack_app_installed jellyfin || [[ -d "$HOME/.config/jellyfin" ]]; then
		proxies+=("jellyfin|$JELLYFIN_PORT")
	fi
	{
		cat <<EOF
# PMSS-managed media stack proxy fragment.
# Browser UIs: ${MEDIA_STACK_APP_BASE}/<app>/ (each app's base URL). API clients:
# ${MEDIA_STACK_PUBLIC_BASE}/<app>/, mapped onto the same base URL.
# Keep ARR base paths canonical so missing-slash requests
# redirect to proxy-managed app roots.
# App-specific Location rewriting belongs here via map-urlpath. map-urlpath
# also reverse-maps the Set-Cookie Path to the short /<app> form; nginx
# proxy_cookie_path restores the external prefix, which only nginx knows.
url.redirect += (
  "^/autobrr$" => "${MEDIA_STACK_PUBLIC_BASE}/autobrr/",
  "^/radarr$" => "${MEDIA_STACK_PUBLIC_BASE}/radarr/",
  "^/sonarr$" => "${MEDIA_STACK_PUBLIC_BASE}/sonarr/",
  "^/prowlarr$" => "${MEDIA_STACK_PUBLIC_BASE}/prowlarr/",
  "^${MEDIA_STACK_APP_BASE}/autobrr$" => "${MEDIA_STACK_APP_BASE}/autobrr/",
  "^${MEDIA_STACK_APP_BASE}/radarr$" => "${MEDIA_STACK_APP_BASE}/radarr/",
  "^${MEDIA_STACK_APP_BASE}/sonarr$" => "${MEDIA_STACK_APP_BASE}/sonarr/",
  "^${MEDIA_STACK_APP_BASE}/prowlarr$" => "${MEDIA_STACK_APP_BASE}/prowlarr/"
)
EOF
		for proxy in "${proxies[@]}"; do
			IFS='|' read -r app port <<<"$proxy"
			echo ""
			lighttpd_media_stack_proxy_block_write "$app" "$port"
			echo ""
			lighttpd_media_stack_app_block_write "$app" "$port"
		done
	} >"$temp_target" || {
		rm -f "$temp_target"
		return 1
	}

	if ! mv "$temp_target" "$target"; then
		rm -f "$temp_target"
		return 1
	fi
}

# Routes written with a literal dollar do not match an app address without its trailing slash. Only PMSS's own
# fragment is edited, by the account itself, and lighttpd restarts after a change. Non-zero only when a needed
# change could not be written, so the update does not record the account as done.
media_stack_route_anchor_repair() {
	local target="$HOME/.lighttpd/custom.d/media-stack.conf"
	[[ ${DRY_RUN:-0} -eq 0 && -f "$target" && ! -L "$target" ]] || return 0
	# shellcheck disable=SC2016 # Reason: grep and sed read the single-quoted \$ and \( as literals; the shell must not expand them.
	grep -qE '^\$HTTP\["url"\] =~ .*\(\\\$\|/\)" \{$' "$target" || return 0
	# shellcheck disable=SC2016 # Reason: as above.
	sed -i -E '/^\$HTTP\["url"\] =~ / s#\(\\\$\|/\)" \{$#($|/)" {#' "$target" || {
		log_err "Could not repair the routes in ~/.lighttpd/custom.d/media-stack.conf"
		return 1
	}
	media_stack_lighttpd_restart
}

# On failed reruns, repair only existing routes from saved app configs, never reservations.
lighttpd_media_stack_ports_reconcile() {
	local target="$HOME/.lighttpd/custom.d/media-stack.conf" temp_target app port
	[[ $DRY_RUN -eq 0 && -f "$target" && ! -L "$target" ]] || return 0
	temp_target=$(mktemp "$HOME/.lighttpd/.media-stack-ports.XXXXXX") || return 1
	if ! cp -p -- "$target" "$temp_target"; then
		rm -f "$temp_target"
		return 1
	fi
	for app in sabnzbd radarr prowlarr sonarr autobrr jellyfin; do
		case "$app" in
		sabnzbd) port=$(existing_port_from_ini "$HOME/.config/sabnzbd/sabnzbd.ini" port) ;;
		radarr | prowlarr | sonarr) port=$(existing_port_from_xml_tag "$HOME/.config/$app/config.xml" Port) ;;
		autobrr) port=$(existing_port_from_ini "$HOME/.config/autobrr/config.toml" port) ;;
		jellyfin)
			port=$(existing_port_from_xml_tag "$JELLYFIN_CONFIG_DIR/network.xml" InternalHttpPort)
			port="${port:-$(existing_port_from_xml_tag "$JELLYFIN_CONFIG_DIR/network.xml" PublicHttpPort)}"
			;;
		esac
		# Unconfigured or malformed apps cannot supply a replacement proxy port.
		media_stack_port_is_valid "$port" || continue
		# shellcheck disable=SC2016 # Reason: the single-quoted sed script keeps \$ and \( literal for sed; the shell must not expand them.
		if ! sed -i -E '/^\$HTTP\["url"\] =~ "\^(\/user-[^\/]+\/apps)?\/'"$app"'\(/,/^[[:space:]]*}/ s/("port"[[:space:]]*=>[[:space:]]*)[0-9]+/\1'"$port"'/' "$temp_target"; then
			rm -f "$temp_target"
			return 1
		fi
	done
	if cmp -s "$target" "$temp_target"; then
		rm -f "$temp_target"
	elif ! mv -- "$temp_target" "$target"; then
		rm -f "$temp_target"
		return 1
	fi
}

media_stack_install_exit() {
	local rc="$1"
	trap - ERR
	if [[ $rc -ne 0 ]] && ! lighttpd_media_stack_ports_reconcile; then
		log_warn "Failed to reconcile media-stack proxy ports; rerun the installer to repair routes."
	fi
	checksum_summary
	exit "$rc"
}

# Helper to append to .bashrc.custom only if marker not present
append_to_bashrc_custom_if_missing() {
	local content="$1"
	local marker="$2"
	local target="$HOME/.bashrc.custom"

	if [[ $DRY_RUN -eq 1 ]]; then
		log_info "[dry-run] would check and append to ~/.bashrc.custom (marker: $marker)"
		return 0
	fi

	if [[ ! -f "$target" ]]; then
		: >"$target" || {
			log_err "Failed to create $target"
			return 1
		}
	fi

	if ! grep -q "$marker" "$target" 2>/dev/null; then
		echo "$content" >>"$target"
	else
		log_warn "Entry with marker '$marker' already exists in .bashrc.custom, skipping"
	fi
}

media_stack_memory_value_is_finite() {
	local value="$1"

	[[ "$value" =~ ^[0-9]+$ ]] || return 1
	if ((value > 0 && value < MEDIA_STACK_UNLIMITED_MEMORY_BYTES)); then
		return 0
	fi
	return 1
}

media_stack_cgroup_limit_file_read() {
	local path="$1" value=""

	[[ -r "$path" ]] || return 0
	read -r value <"$path" || true
	if media_stack_memory_value_is_finite "$value"; then
		printf '%s\n' "$value"
	fi
}

media_stack_cgroup_limits_from_path() {
	local base="$1" rel="$2" file dir

	rel="/${rel#/}"
	while :; do
		dir="${base%/}${rel}"
		for file in "${@:3}"; do
			media_stack_cgroup_limit_file_read "$dir/$file"
		done
		[[ "$rel" == "/" ]] && break
		rel=$(dirname "$rel")
		[[ "$rel" == "." ]] && rel="/"
	done
}

media_stack_detected_memory_limit_bytes() {
	local cgroup_file="${PMSS_MEDIA_STACK_CGROUP_FILE:-/proc/self/cgroup}"
	local cgroup_root="${PMSS_MEDIA_STACK_CGROUP_ROOT:-/sys/fs/cgroup}"
	local hierarchy controllers rel candidate uid min_limit=""

	[[ -r "$cgroup_file" ]] || return 0
	while IFS=: read -r hierarchy controllers rel; do
		: "$hierarchy"
		[[ -n "$rel" ]] || continue
		if [[ "$controllers" == "" ]]; then
			while read -r candidate; do
				[[ -n "$candidate" ]] || continue
				if [[ -z "$min_limit" || "$candidate" -lt "$min_limit" ]]; then
					min_limit="$candidate"
				fi
			done < <(media_stack_cgroup_limits_from_path "$cgroup_root" "$rel" memory.high memory.max)
		elif [[ ",$controllers," == *",memory,"* ]]; then
			while read -r candidate; do
				[[ -n "$candidate" ]] || continue
				if [[ -z "$min_limit" || "$candidate" -lt "$min_limit" ]]; then
					min_limit="$candidate"
				fi
			done < <(media_stack_cgroup_limits_from_path "$cgroup_root/memory" "$rel" memory.soft_limit_in_bytes memory.limit_in_bytes)
		fi
	done <"$cgroup_file"

	# PMSS sets the account's ceiling on user-<uid>.slice. The walk above finds it only when this
	# process sits under that slice; an installer started from elsewhere (a service-started shell, a
	# panel launch) walks past it and would skip the guard. Read the slice by uid as well; the smallest
	# finite value still wins, so a process already inside the slice is not affected (GH #1004).
	uid=$(id -u 2>/dev/null || true)
	if [[ "$uid" =~ ^[0-9]+$ ]]; then
		while read -r candidate; do
			[[ -n "$candidate" ]] || continue
			if [[ -z "$min_limit" || "$candidate" -lt "$min_limit" ]]; then
				min_limit="$candidate"
			fi
		done < <(
			media_stack_cgroup_limits_from_path "$cgroup_root/memory" "/user.slice/user-${uid}.slice" memory.soft_limit_in_bytes memory.limit_in_bytes
			media_stack_cgroup_limits_from_path "$cgroup_root" "/user.slice/user-${uid}.slice" memory.high memory.max
		)
	fi

	if [[ -n "$min_limit" ]]; then
		printf '%s\n' "$min_limit"
	fi
	return 0
}

media_stack_memory_limit_mib_label() {
	local bytes="$1"
	printf '%s' $(((bytes + 1048575) / 1048576))
}

media_stack_memory_preflight_guard() {
	local limit_bytes="" limit_mib=""

	limit_bytes=$(media_stack_detected_memory_limit_bytes || true)
	if [[ -z "$limit_bytes" ]]; then
		log_warn "Could not detect account memory limit; continuing without memory pre-flight enforcement."
		return 0
	fi

	limit_mib=$(media_stack_memory_limit_mib_label "$limit_bytes")
	if ((limit_bytes >= MEDIA_STACK_MIN_MEMORY_BYTES)); then
		log_info "Detected account memory limit: ${limit_mib} MiB"
		return 0
	fi

	log_warn "Detected account memory limit: ${limit_mib} MiB"
	log_warn "This media stack needs roughly ${MEDIA_STACK_MIN_MEMORY_MIB} MiB or more to run without throttling the account."
	log_warn "On low-memory shared plans it can stall rtorrent and the web panel."

	if [[ $DRY_RUN -eq 1 ]]; then
		log_warn "Dry-run mode: reporting memory warning without blocking."
		return 0
	fi
	if [[ $FORCE_INSTALL -eq 1 ]]; then
		log_warn "--force supplied; continuing despite the memory warning."
		return 0
	fi
	# No interactive prompt: behaviour must not depend on whether stdin is a TTY
	# (GH #800 "defaults should match"; ADR-0007). Low memory without an explicit
	# --force aborts identically on every path (SSH, web panel, wget|bash); --force
	# is the single, deliberate escape hatch the panel already documents.
	log_err "Aborting. Re-run with --force only if you accept the memory throttling risk."
	exit 1
}

media_stack_managed_paths() {
	printf '%s\n' "$HOME/.bin/cloudplow" "$HOME/.bin/sabnzbd" "$HOME/.bin/Radarr" "$HOME/.bin/Prowlarr" "$HOME/.bin/Sonarr" "$HOME/.bin/dotnet" "$HOME/.bin/jellyfin" \
		"$HOME/.bin/autobrr" "$HOME/.config/cloudplow" "$HOME/.config/sabnzbd" "$HOME/.config/radarr" "$HOME/.config/prowlarr" "$HOME/.config/sonarr" "$HOME/.config/jellyfin" "$HOME/.config/autobrr" "$HOME/.lighttpd/custom.d/media-stack.conf" \
		"$HOME/.install-media-stack.log" "$HOME/.media-stack-status.json"
}

media_stack_managed_path_allowed() {
	local candidate="$1" managed_path

	while IFS= read -r managed_path; do
		[[ "$candidate" == "$managed_path" ]] && return 0
	done < <(media_stack_managed_paths)
	return 1
}

media_stack_managed_path_remove() {
	local path="$1" home_real="" parent_real=""

	if ! media_stack_home_path_is_safe || ! media_stack_managed_path_allowed "$path"; then
		log_err "Refusing to remove unmanaged media stack path: $path"
		return 1
	fi
	if command -v realpath >/dev/null 2>&1; then
		home_real=$(realpath -m "$HOME")
		parent_real=$(realpath -m "$(dirname "$path")")
		if [[ "$parent_real" != "$home_real" && "$parent_real" != "$home_real/"* ]]; then
			log_err "Refusing to remove media stack path with unsafe parent: $path"
			return 1
		fi
	fi
	if [[ $DRY_RUN -eq 1 ]]; then
		log_info "[dry-run] would remove $path"
		return 0
	fi
	rm -rf -- "$path"
}

bashrc_custom_media_stack_blocks_strip() {
	local target="$HOME/.bashrc.custom" backup="" temp=""
	# Uninstall strips all blocks; full installs select only blocks they regenerate.
	local blocks="${1:-dotnet jellyfin media}"

	[[ -f "$target" ]] || {
		log_info "No ~/.bashrc.custom found; alias cleanup not needed."
		return 0
	}
	if [[ $DRY_RUN -eq 1 ]]; then
		log_info "[dry-run] would backup and strip PMSS media stack blocks from ~/.bashrc.custom"
		return 0
	fi

	# Rapid reruns must not overwrite the backup containing customer edits.
	backup=$(mktemp "$target.pmss-media-stack.$(date +%Y%m%d%H%M%S).XXXXXX.bak") || {
		log_err "Failed to create ~/.bashrc.custom backup"
		return 1
	}
	temp="$target.pmss.$$"
	if ! cp "$target" "$backup"; then
		rm -f "$backup"
		log_err "Failed to backup ~/.bashrc.custom"
		return 1
	fi

	if ! awk -v blocks=" $blocks " '
    function flush_pending(i) {
      for (i = 1; i <= pending_count; i++) print pending[i]
      pending_count = 0
    }
    function terminal(mode, line) {
      return (mode == "dotnet" && line == "export PATH") ||
        (mode == "jellyfin" && line ~ /^alias jellyfin=/) ||
        (mode == "media" && line ~ /^alias sabnzbd=/)
    }
    {
      if (skip != "") {
        pending[++pending_count] = $0
        if (terminal(skip, $0)) {
          skip = ""
          pending_count = 0
        }
        next
      }
      if (index(blocks, " dotnet ") && $0 == "# Added by PMSS media stack installer (.NET 8)") {
        skip = "dotnet"
        pending_count = 1
        pending[1] = $0
        next
      }
      if (index(blocks, " jellyfin ") && $0 == "# PMSS Jellyfin alias (updated Nov 2025)") {
        skip = "jellyfin"
        pending_count = 1
        pending[1] = $0
        next
      }
      if (index(blocks, " media ") && $0 == "# PMSS Media stack aliases (updated Nov 2025)") {
        skip = "media"
        pending_count = 1
        pending[1] = $0
        next
      }
      print
    }
    END {
      flush_pending()
    }
  ' "$target" >"$temp"; then
		rm -f "$temp"
		log_err "Failed to strip PMSS media stack blocks from ~/.bashrc.custom"
		return 1
	fi

	mv "$temp" "$target"
	chmod 0640 "$target" 2>/dev/null || true
	log_info "Backed up ~/.bashrc.custom to $(basename "$backup")"
}

media_stack_app_processes_kill() {
	local app="$1" username="${2:-$USERNAME}" uid pids pid

	if [[ $DRY_RUN -eq 1 ]]; then
		log_info "[dry-run] would stop $app processes"
		return 0
	fi
	command -v php >/dev/null 2>&1 || return 0
	uid=$(id -u "$username" 2>/dev/null) || return 0
	# Stop only this account's copy of the app the installer manages (ADR 0379): an executable
	# inside the app's ~/.bin directory, or dotnet/python3 running the app's managed entry file,
	# resolved against the process's own working directory. A command line that only names the
	# app (an editor, a log tail, a separate copy, the tmux server, this installer) is no proof.
	# shellcheck disable=SC2016 # Reason: the single-quoted text is PHP source; the shell must not expand it.
	pids=$(php -r '
    $apps = ["jellyfin" => ["jellyfin", "jellyfin.dll", "dotnet"], "radarr" => ["Radarr", "Radarr.dll", "dotnet"],
        "sonarr" => ["Sonarr", "Sonarr.dll", "dotnet"], "prowlarr" => ["Prowlarr", "Prowlarr.dll", "dotnet"],
        "sabnzbd" => ["sabnzbd", "sabnzbd/SABnzbd.py", "python3"], "cloudplow" => ["cloudplow", "cloudplow/cloudplow.py", "python3"],
        "autobrr" => ["autobrr", "", ""]];
    if (!isset($apps[$argv[1]])) { fwrite(STDERR, "unknown media-stack app: ".$argv[1]."\n"); exit(1); }
    list($dir, $entry, $interpreter) = $apps[$argv[1]];
    $dir = (realpath($argv[2]) ?: $argv[2])."/.bin/".$dir;
    $ns = @readlink("/proc/self/ns/mnt");
    foreach (glob("/proc/[0-9]*", GLOB_ONLYDIR) ?: [] as $proc) {
        if (@fileowner($proc) !== (int) $argv[3] || @readlink($proc."/ns/mnt") !== $ns || basename($proc) == getmypid()) { continue; }
        $exe = preg_replace("/ \\(deleted\\)$/", "", (string) @readlink($proc."/exe"));
        $match = $exe !== "" && strpos($exe, $dir."/") === 0;
        if (!$match && $entry !== "" && preg_match("/^".$interpreter."(\\.[0-9]+)?$/", basename($exe))) {
            $arg = explode("\0", (string) @file_get_contents($proc."/cmdline"))[1] ?? "";
            $cwd = preg_replace("/ \\(deleted\\)$/", "", (string) @readlink($proc."/cwd"));
            $path = substr($arg, 0, 1) === "/" ? $arg : $cwd."/".$arg;
            $match = $arg !== "" && (realpath($path) ?: $path) === $dir."/".$entry;
        }
        if ($match) { echo basename($proc), "\n"; }
    }' "$app" "$HOME" "$uid") || {
		log_err "Could not select $app processes to stop"
		return 1
	}
	for pid in $pids; do
		kill -9 "$pid" 2>/dev/null || true
	done
	return 0
}

# Servarr apps started without --data keep their data in ~/.config/<App>, capitalized.
# This installer always passes a lowercase --data path, so it never created these
# folders and does not remove them (an exact-name match is no proof of ownership).
# Name them so "uninstall complete" is not read as "all app data is gone" (GH #1010).
media_stack_uninstall_default_data_notice() {
	local app dir quoted

	for app in Radarr Sonarr Prowlarr; do
		dir="$HOME/.config/$app"
		[[ -d "$dir" && ! -L "$dir" ]] || continue
		printf -v quoted '%q' "$dir"
		log_warn "Not removed: $dir (the app's own default data folder, not created by this installer)."
		log_warn "Review it; stop any copy of $app that still uses it, then remove it yourself if you no longer need it: rm -rf -- $quoted"
	done
}

media_stack_uninstall() {
	local app username managed_path custom_fragment

	username=$(whoami)
	log_step "Uninstalling PMSS media stack"
	if [[ $DRY_RUN -eq 0 ]]; then
		for app in jellyfin sabnzbd radarr prowlarr sonarr cloudplow autobrr; do
			if command -v tmux >/dev/null 2>&1; then
				media_stack_session_kill_owned "$app"
			fi
			media_stack_app_processes_kill "$app" "$username"
		done
	else
		log_info "[dry-run] would stop media stack tmux sessions and app processes"
	fi

	while IFS= read -r managed_path; do
		media_stack_managed_path_remove "$managed_path"
	done < <(media_stack_managed_paths)
	# Migration and customer fragments can retain routes after media-stack.conf is gone.
	for custom_fragment in "$HOME/.lighttpd/custom.d/"*.conf; do
		lighttpd_custom_strip_managed_media_stack_routes "$custom_fragment" 1 || return 1
	done
	bashrc_custom_media_stack_blocks_strip
	media_stack_uninstall_default_data_notice
	log_ok "PMSS media stack uninstall complete."
}

# Central configuration (keep multi-use constants here)
SONARR_BRANCH="${OVR_SONARR_BRANCH:-main}"
RADARR_BRANCH="${OVR_RADARR_BRANCH:-master}"
PROWLARR_BRANCH="${OVR_PROWLARR_BRANCH:-master}"
SONARR_DL_BASE="https://services.sonarr.tv/v1/download"
SONARR_MAJOR="${OVR_SONARR_VERSION:-4}"
RADARR_UPDATE_BASE="https://radarr.servarr.com/v1/update"
PROWLARR_UPDATE_BASE="https://prowlarr.servarr.com/v1/update"
# Cloudplow: pinned to the commit before upstream 2026-06-11. That change runs rclone's
# remote control with --rc-no-auth when Plex support is on, which on a shared server
# would let other accounts reach an unauthenticated rclone control port. Do not bump
# this pin without keeping rclone rc authentication.
CLOUDPLOW_COMMIT="4a4e9cf7579ce4ba91761c12ad1bc88ae2707f8c"
DOTNET_ROOT_PATH="$HOME/.bin/dotnet"
JELLYFIN_CONFIG_DIR="$HOME/.config/jellyfin/config"
JELLYFIN_DATA_DIR="$HOME/.config/jellyfin/data"
JELLYFIN_LOG_DIR="$HOME/.config/jellyfin/log"
JELLYFIN_CONFIG_RESET=0
JELLYFIN_MIN_FFMPEG_VERSION="4.4"
# Determine public IP from default route (no external HTTP request needed)
PUBLIC_IP=$(ip -4 route get 8.8.8.8 2>/dev/null | grep -oP 'src \K\S+' || echo "unavailable")

if [[ $UNINSTALL -eq 1 ]]; then
	media_stack_uninstall
	exit 0
fi

if [[ -z "$SECURE_APP" && $MOVE_APP_PATHS -eq 0 ]]; then
	# Check required dependencies early
	log_step "Checking dependencies..."
	MISSING_CMDS=()

	for cmd in ss tmux git python3 tar dpkg getconf php sha512sum; do
		if ! command -v "$cmd" >/dev/null 2>&1; then
			MISSING_CMDS+=("$cmd")
		fi
	done

	if [[ ${#MISSING_CMDS[@]} -gt 0 ]]; then
		log_err "Missing required commands: ${MISSING_CMDS[*]}"
		log_err "Please install missing dependencies and retry."
		exit 1
	fi

	# Check for curl or wget (at least one needed)
	if ! command -v curl >/dev/null 2>&1 && ! command -v wget >/dev/null 2>&1; then
		log_err "Neither 'curl' nor 'wget' found. At least one is required."
		exit 1
	fi

	log_ok "All required dependencies found"
	media_stack_memory_preflight_guard
	media_stack_inode_preflight_guard

	# Fetch latest checksums for download verification
	[[ $DRY_RUN -eq 0 ]] && fetch_checksums_file

	# CPU feature detection for compatibility warnings
	if ! grep -q ' avx ' /proc/cpuinfo 2>/dev/null; then
		log_warn "CPU lacks AVX instructions — some native libraries may not work"
		log_warn "Jellyfin image processing (SkiaSharp) may crash on very old CPUs"
		log_warn "If any app crashes with 'Illegal instruction', your CPU is too old for that component"
		echo ""
	fi

	# Detect Architecture
	ARCH=$(dpkg --print-architecture)
	case "$ARCH" in
	"amd64") IFS='|' read -r JF_ARCH DOTNET_ARCH SERVARR_ARCH AUTOBRR_ARCH <<<"amd64|x64|x64|x86_64" ;;
	"arm64") IFS='|' read -r JF_ARCH DOTNET_ARCH SERVARR_ARCH AUTOBRR_ARCH <<<"arm64|arm64|arm64|arm64" ;;
	"armhf") IFS='|' read -r JF_ARCH DOTNET_ARCH SERVARR_ARCH AUTOBRR_ARCH <<<"armhf|arm|arm|arm" ;;
	*)
		log_err "Architecture '$ARCH' not supported."
		exit 1
		;;
	esac

	jellyfin_ffmpeg_configure_fallback
	jellyfin_sqlite_preflight

	# Preserve unrelated ~/.bin contents on reruns; only managed media-stack paths are refreshed.
	if [ -d "$HOME/.bin" ] && [ "$(ls -A "$HOME/.bin" 2>/dev/null)" ]; then
		log_info "Keeping existing ~/.bin contents outside PMSS-managed app paths."
		log_info "Managed media-stack binaries will be refreshed in place."
	fi

	# Safety check for existing Jellyfin config/data (can cause DB migration hang on rerun).
	if [[ "$JELLYFIN_INSTALL_ENABLED" -eq 1 ]] && [ -d "$HOME/.config/jellyfin" ] && [ "$(ls -A "$HOME/.config/jellyfin" 2>/dev/null)" ]; then
		if [[ $DRY_RUN -eq 1 ]]; then
			log_warn "$HOME/.config/jellyfin exists and would be removed (dry-run); Jellyfin users, metadata, and watch state would be lost."
		else
			printf "WARNING: %s exists and will be removed. Jellyfin users, metadata, and watch state will be lost. Continue? (y/N): " "$HOME/.config/jellyfin"
			read -r confirm
			if [[ $confirm == [yY] ]]; then
				JELLYFIN_CONFIG_RESET=1
			else
				# Keep shared runtime repair reachable without resetting Jellyfin state.
				JELLYFIN_INSTALL_ENABLED=0
				JELLYFIN_SKIP_REASON="existing Jellyfin config was retained; rerun and accept the reset to reinstall"
				log_warn "Leaving existing Jellyfin config untouched; skipping Jellyfin for this run."
			fi
		fi
	elif [[ "$JELLYFIN_INSTALL_ENABLED" -eq 1 ]] && [ -d "$HOME/.config/jellyfin" ]; then
		[[ $DRY_RUN -eq 1 ]] || JELLYFIN_CONFIG_RESET=1
	elif [[ "$JELLYFIN_INSTALL_ENABLED" -eq 0 ]] && [ -d "$HOME/.config/jellyfin" ]; then
		log_warn "Leaving existing Jellyfin config untouched because this run will skip Jellyfin."
	fi

	if [[ $DRY_RUN -eq 0 ]]; then
		config_dirs=("$HOME"/.config/{radarr,sonarr,prowlarr,sabnzbd,cloudplow,autobrr})
		[[ "$JELLYFIN_INSTALL_ENABLED" -eq 1 ]] && config_dirs+=("$HOME/.config/jellyfin")
		mkdir -p "${config_dirs[@]}"
		chmod 700 "${config_dirs[@]}"
		mkdir -p "$HOME/.bin"
	else
		config_dir_label="radarr,sonarr,prowlarr,sabnzbd,cloudplow,autobrr"
		[[ "$JELLYFIN_INSTALL_ENABLED" -eq 1 ]] && config_dir_label="radarr,sonarr,prowlarr,jellyfin,sabnzbd,cloudplow,autobrr"
		log_info "[dry-run] would create ~/.config/{${config_dir_label}}"
		log_info "[dry-run] would create ~/.bin"
	fi

	log_step "Resolving latest versions..."

	# SABnzbd (GitHub API)
	if [[ -n "$OVR_SAB_URL" ]]; then
		SABNZBD_URL="$OVR_SAB_URL"
		SABNZBD_VERSION="override"
	else
		if ! SABNZBD_RELEASE_JSON=$(fetch_text "https://api.github.com/repos/sabnzbd/sabnzbd/releases/latest" "SABnzbd"); then
			log_err "Could not resolve SABnzbd release metadata from GitHub"
			exit 1
		fi
		SABNZBD_VERSION=$(printf '%s\n' "$SABNZBD_RELEASE_JSON" | grep -E 'tag_name' | cut -d '"' -f 4 || true)
		SABNZBD_URL=$(printf '%s\n' "$SABNZBD_RELEASE_JSON" | grep -E 'browser_download_url' | grep -- '-src' | cut -d '"' -f 4 || true)
		if [[ -z "$SABNZBD_URL" ]]; then
			log_err "Could not resolve SABnzbd -src asset from the latest GitHub release"
			exit 1
		fi
	fi

	# Autobrr (GitHub API, latest release asset for the detected architecture)
	autobrr_resolve_download_url

	# Jellyfin (Repo Scraping)
	# Fetches from repo.jellyfin.org structure: files/server/linux/latest-stable/<arch>/
	JF_REPO_BASE="https://repo.jellyfin.org/files/server/linux/latest-stable/${JF_ARCH}/"
	# Find filename like jellyfin_12.1-amd64.tar.gz (Jellyfin ships 2- or 3-segment versions)
	if [[ "$JELLYFIN_INSTALL_ENABLED" -eq 0 ]]; then
		JELLYFIN_URL=""
		JF_FILENAME="skipped"
	elif [[ -n "$OVR_JELLYFIN_URL" ]]; then
		JELLYFIN_URL="$OVR_JELLYFIN_URL"
		JF_FILENAME="override"
	else
		if ! JF_REPO_INDEX=$(fetch_text "$JF_REPO_BASE" "Jellyfin"); then
			JF_REPO_INDEX=""
		fi
		JF_FILENAME=$(printf '%s\n' "$JF_REPO_INDEX" | grep -oE "jellyfin_[0-9]+(\\.[0-9]+){1,2}-${JF_ARCH}\\.tar\\.gz" | head -n 1 || true)
		if [[ -z "$JF_FILENAME" ]]; then
			log_err "Could not resolve latest Jellyfin tarball from $JF_REPO_BASE"
			exit 1
		fi
		JELLYFIN_URL="${JF_REPO_BASE}${JF_FILENAME}"
	fi

	# Resolve the current .NET 8 patch and its published hash without aka.ms aliases.
	aspnetcore_resolve_download_url

	log_info "SABnzbd: ${SABNZBD_VERSION:-unknown}"
	log_info "Autobrr: ${AUTOBRR_VERSION:-unknown}"
	log_info "Jellyfin: ${JF_FILENAME}"
	log_info "ASP.NET: .NET 8 LTS (${DOTNET_ARCH})"

	# If verify-only, check URLs and exit
	if [[ $VERIFY_ONLY -eq 1 ]]; then
		log_step "Verifying URLs..."
		all_ok=true
		for url in "${SABNZBD_URL:-}" "${AUTOBRR_URL:-}" "${JELLYFIN_URL:-}" "${ASPDOTNET_URL:-}"; do
			[[ -n "$url" ]] || continue
			if check_url "$url"; then
				log_ok "URL reachable: $url"
				continue
			fi
			log_err "URL not reachable: $url"
			all_ok=false
		done
		if [[ "$all_ok" == true ]]; then
			log_ok "All URLs verified successfully"
			exit 0
		else
			log_err "Some URLs failed verification"
			exit 1
		fi
	fi
fi

# Preserve existing ports on reruns so proxy configs stay stable.
existing_port_from_ini() {
	local file="$1" key="$2"
	[[ -f "$file" ]] || return 0
	awk -F'=' -v k="$key" '
			$1 ~ "^[[:space:]]*" k "[[:space:]]*$" {
				gsub(/[[:space:]]/, "", $2);
				print $2;
				exit
			}
			' "$file"
}

existing_value_from_ini() {
	local file="$1" key="$2"
	[[ -f "$file" ]] || return 0
	awk -F'=' -v k="$key" '
			$1 ~ "^[[:space:]]*" k "[[:space:]]*$" {
				value = $0;
				sub(/^[^=]*=/, "", value);
				gsub(/^[[:space:]]+|[[:space:]]+$/, "", value);
				print value;
				exit
			}
		' "$file"
}

existing_port_from_xml_tag() {
	local file="$1" tag="$2"
	[[ -f "$file" ]] || return 0
	sed -n -E "s|.*<${tag}>([0-9]+)</${tag}>.*|\\1|p" "$file" | head -n 1
}

media_stack_port_is_valid() {
	[[ "$1" =~ ^[0-9]{1,5}$ ]] && ((10#$1 >= 1 && 10#$1 <= 65535))
}

media_stack_reserved_port_read() {
	local app="$1" marker port
	marker="$HOME/.media-stack-port-${app}"
	[[ -f "$marker" && ! -L "$marker" ]] || return 1
	IFS= read -r port <"$marker"
	media_stack_port_is_valid "$port" || return 1
	printf '%s' "$port"
}

pick_existing_or_reserved_port() {
	local existing="$1" app="$2" reserved=""
	if reserved=$(media_stack_reserved_port_read "$app"); then
		printf '%s' "$reserved"
		return
	fi
	if [[ -n "$existing" ]]; then
		if media_stack_port_is_valid "$existing"; then
			log_warn "No PMSS reservation for ${app}; preserving its existing port"
			printf '%s' "$existing"
			return
		fi
		log_warn "Ignoring invalid existing port '${existing}'"
	fi
	log_err "No PMSS-reserved port is available for ${app}; run a full PMSS update first"
	exit 1
}

media_stack_password_generate() {
	# shellcheck disable=SC2016
	php -r '$alphabet = "ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789-_"; $maxIndex = strlen($alphabet) - 1; for ($position = 0; $position < 24; $position++) { echo $alphabet[random_int(0, $maxIndex)]; } echo PHP_EOL;'
}

media_stack_app_key() {
	printf '%s' "$1" | tr '[:lower:]-' '[:upper:]_'
}

media_stack_credentials_value() {
	local key="$1"
	[[ -f "$MEDIA_STACK_CREDENTIALS_FILE" ]] || return 0
	awk -F' = ' -v k="$key" '$1 == k { print $2; exit }' "$MEDIA_STACK_CREDENTIALS_FILE"
}

media_stack_credentials_password_for_app() {
	local app_key existing
	app_key=$(media_stack_app_key "$1")
	existing=$(media_stack_credentials_value "${app_key}_PASSWORD")
	if [[ -n "$existing" && "$existing" != \[* ]]; then
		printf '%s' "$existing"
		return
	fi
	media_stack_password_generate
}

media_stack_require_auth_seed_tools() {
	if ! command -v php >/dev/null 2>&1; then
		log_err "PHP is required to generate media-stack passwords safely"
		return 1
	fi
	if ! command -v curl >/dev/null 2>&1; then
		log_err "curl is required to seed media-stack app authentication safely"
		return 1
	fi
}

# Wait until $url answers 2xx (curl -f fails on >=400, so 000/503/401 keep waiting —
# the ready predicate must stay 2xx-only: the follow-up config read/PUT require a
# migrated instance). Optional $session is a tmux session name: if given and the
# session has exited, the app process died (e.g. OOM) so we fail fast instead of
# polling the whole budget. Optional $curl_config supplies owner-only request
# headers without exposing credentials in process arguments. Returns: 0 ready,
# 1 no progress, 2 process exited or reported a fatal startup error, 3 ceiling reached.
# Optional $seed_log and $seed_log_offset watch only this seed run's appended bytes;
# log growth resets the check count, bounded by an optional seventh-argument deadline.
servarr_seed_log_fatal() {
	local seed_log="$1" seed_log_offset="$2"
	if [[ -f "$seed_log" ]] && grep -q 'Non-recoverable failure' < <(tail -c +"$((seed_log_offset + 1))" "$seed_log"); then
		log_err "App reported a fatal startup error; see $seed_log"
		return 0
	fi
	return 1
}

media_stack_wait_http_ok() {
	local url="$1" attempts="${2:-45}" session="${3:-}" curl_config="${4:-}" seed_log="${5:-}" seed_log_offset="${6:-0}" attempt
	local deadline="${7:-}" last_size="$seed_log_offset" size
	local -a curl_options=()
	[[ -n "$curl_config" ]] && curl_options=(--config "$curl_config")

	for ((attempt = 1; attempt <= attempts; attempt++)); do
		if [[ -n "$seed_log" ]] && servarr_seed_log_fatal "$seed_log" "$seed_log_offset"; then
			return 2
		fi
		if [[ -n "$seed_log" ]]; then
			[[ -n "$deadline" && $SECONDS -ge $deadline ]] && return 3
			size=$(stat -c %s "$seed_log" 2>/dev/null) || size=$last_size
			if ((size > last_size)); then
				attempt=0
				last_size=$size
			fi
		fi
		if curl -fsS --max-time 2 "${curl_options[@]}" "$url" >/dev/null 2>&1; then
			return 0
		fi
		if [[ -n "$session" ]] && ! tmux has-session -t "$session" 2>/dev/null; then
			return 2
		fi
		sleep 1
	done
	return 1
}

# curl -w already prints 000 when no response arrives; a fallback after || would print a second one.
media_stack_http_code() {
	local url="$1" code=""
	shift
	code=$(curl -sS --max-time 10 -o /dev/null -w "%{http_code}" "$@" "$url" 2>/dev/null) || true
	printf '%s' "${code:-000}"
}

media_stack_json_escape() {
	JSON_VALUE="$1" php -r 'echo json_encode(getenv("JSON_VALUE"), JSON_UNESCAPED_SLASHES);'
}

media_stack_credentials_file_write() {
	local tmp_file
	tmp_file=$(mktemp "${MEDIA_STACK_CREDENTIALS_FILE}.pmss.XXXXXX")
	chmod 600 "$tmp_file"

	{
		printf '# PMSS media stack credentials\n'
		printf '# This file is owner-readable only; app auth is separate from the public proxy.\n'
		printf 'SABNZBD_URL = https://%s%s/sabnzbd/\n' "$HOSTNAME" "$MEDIA_STACK_APP_BASE"
		printf 'SABNZBD_USERNAME = %s\n' "$SABNZBD_AUTH_USERNAME"
		printf 'SABNZBD_PASSWORD = %s\n' "$SABNZBD_PASSWORD"
		printf 'RADARR_URL = https://%s%s/radarr/\n' "$HOSTNAME" "$MEDIA_STACK_APP_BASE"
		printf 'RADARR_USERNAME = %s\n' "$MEDIA_STACK_AUTH_USERNAME"
		printf 'RADARR_PASSWORD = %s\n' "$RADARR_PASSWORD"
		printf 'SONARR_URL = https://%s%s/sonarr/\n' "$HOSTNAME" "$MEDIA_STACK_APP_BASE"
		printf 'SONARR_USERNAME = %s\n' "$MEDIA_STACK_AUTH_USERNAME"
		printf 'SONARR_PASSWORD = %s\n' "$SONARR_PASSWORD"
		printf 'PROWLARR_URL = https://%s%s/prowlarr/\n' "$HOSTNAME" "$MEDIA_STACK_APP_BASE"
		printf 'PROWLARR_USERNAME = %s\n' "$MEDIA_STACK_AUTH_USERNAME"
		printf 'PROWLARR_PASSWORD = %s\n' "$PROWLARR_PASSWORD"
		printf 'AUTOBRR_URL = https://%s%s/autobrr/\n' "$HOSTNAME" "$MEDIA_STACK_APP_BASE"
		printf 'AUTOBRR_USERNAME = %s\n' "$MEDIA_STACK_AUTH_USERNAME"
		printf 'AUTOBRR_PASSWORD = %s\n' "$AUTOBRR_PASSWORD"
		if [[ "$JELLYFIN_INSTALL_ENABLED" -eq 1 ]]; then
			printf 'JELLYFIN_URL = https://%s%s/jellyfin/web/\n' "$HOSTNAME" "$MEDIA_STACK_APP_BASE"
			printf 'JELLYFIN_USERNAME = %s\n' "$MEDIA_STACK_AUTH_USERNAME"
			printf 'JELLYFIN_PASSWORD = %s\n' "$JELLYFIN_PASSWORD"
		elif [[ -f "$MEDIA_STACK_CREDENTIALS_FILE" && ! -L "$MEDIA_STACK_CREDENTIALS_FILE" ]]; then
			# A run that skips Jellyfin must retain a previously saved login.
			awk '/^JELLYFIN_/' "$MEDIA_STACK_CREDENTIALS_FILE"
		fi
	} >"$tmp_file"
	chmod 600 "$tmp_file"
	mv "$tmp_file" "$MEDIA_STACK_CREDENTIALS_FILE"
	chmod 600 "$MEDIA_STACK_CREDENTIALS_FILE"
}

media_stack_credentials_summary_print() {
	echo "Media stack credentials: $MEDIA_STACK_CREDENTIALS_FILE"
	grep -v '^#' "$MEDIA_STACK_CREDENTIALS_FILE"
}

# Protected means what the panel shows as Protected (userMediaStackPanel.php): a login method AND
# AuthenticationRequired=Enabled. DisabledForLocalAddresses lets every account on the host in over
# loopback, so it is not protected and --secure-app must secure it.
servarr_config_auth_configured() {
	local config_file="$1" method required
	method=$(sed -n -E 's|.*<AuthenticationMethod>([^<]*)</AuthenticationMethod>.*|\1|p' "$config_file" | head -n 1 | tr '[:upper:]' '[:lower:]')
	required=$(sed -n -E 's|.*<AuthenticationRequired>([^<]*)</AuthenticationRequired>.*|\1|p' "$config_file" | head -n 1 | tr '[:upper:]' '[:lower:]')
	if [[ "$method" == "forms" || "$method" == "basic" || "$method" == "external" ]] && [[ "$required" == "enabled" ]]; then
		return 0
	fi
	return 1
}

servarr_api_key_curl_config_write() {
	local config_file="$1" curl_config="$2" api_key
	api_key=$(sed -n -E 's|.*<ApiKey>([^<]*)</ApiKey>.*|\1|p' "$config_file" 2>/dev/null | head -n 1)
	[[ "$api_key" =~ ^[[:xdigit:]]{32}$ ]] || return 1

	# Radarr, Sonarr and Prowlarr generate 32-character hexadecimal API keys.
	# Keep the key in an owner-only curl config so it never appears in argv/logs.
	(umask 077 && printf 'header = "X-Api-Key: %s"\n' "$api_key" >"$curl_config") || return 1
	chmod 600 "$curl_config"
}

servarr_api_key_curl_config_wait() {
	local config_file="$1" curl_config="$2" attempts="${3:-180}" session="${4:-}" seed_log="${5:-}" seed_log_offset="${6:-0}" attempt
	local deadline="${7:-}" last_size="$seed_log_offset" size

	for ((attempt = 1; attempt <= attempts; attempt++)); do
		if [[ -n "$seed_log" ]] && servarr_seed_log_fatal "$seed_log" "$seed_log_offset"; then
			return 2
		fi
		if [[ -n "$seed_log" ]]; then
			[[ -n "$deadline" && $SECONDS -ge $deadline ]] && return 3
			size=$(stat -c %s "$seed_log" 2>/dev/null) || size=$last_size
			if ((size > last_size)); then
				attempt=0
				last_size=$size
			fi
		fi
		if servarr_api_key_curl_config_write "$config_file" "$curl_config"; then
			return 0
		fi
		if [[ -n "$session" ]] && ! tmux has-session -t "$session" 2>/dev/null; then
			return 2
		fi
		sleep 1
	done
	return 1
}

servarr_credentials_mark_existing_unknown() {
	local app="$1" install_name="$2"

	case "$app" in
	radarr)
		RADARR_PASSWORD="[existing Radarr password preserved; not known to installer]"
		;;
	sonarr)
		SONARR_PASSWORD="[existing Sonarr password preserved; not known to installer]"
		;;
	prowlarr)
		PROWLARR_PASSWORD="[existing Prowlarr password preserved; not known to installer]"
		;;
	esac
	log_warn "${install_name} app-level auth already configured; password not changed"
}

servarr_auth_payload_write() {
	local source_json="$1" target_json="$2" password="$3"
	# shellcheck disable=SC2016
	MEDIA_STACK_AUTH_USERNAME="$MEDIA_STACK_AUTH_USERNAME" MEDIA_STACK_AUTH_PASSWORD="$password" php -r '$input = stream_get_contents(STDIN); $data = json_decode($input, true); if (!is_array($data)) { fwrite(STDERR, "Invalid Servarr host-config JSON\n"); exit(1); } $data["id"] = isset($data["id"]) ? $data["id"] : 1; $data["authenticationMethod"] = "forms"; $data["authenticationRequired"] = "enabled"; $data["username"] = getenv("MEDIA_STACK_AUTH_USERNAME"); $data["password"] = getenv("MEDIA_STACK_AUTH_PASSWORD"); $data["passwordConfirmation"] = getenv("MEDIA_STACK_AUTH_PASSWORD"); if (isset($data["updateMechanism"]) && $data["updateMechanism"] === "script" && (!isset($data["updateScriptPath"]) || $data["updateScriptPath"] === "")) { $data["updateMechanism"] = "builtIn"; } echo json_encode($data, JSON_UNESCAPED_SLASHES);' <"$source_json" >"$target_json"
}

# The configure step writes UrlBase before seeding, so it is live on the seed start:
# unprefixed API paths answer an empty 307, which curl -f accepts. Build the host-config
# URL under the UrlBase so the JSON fetch and the PUT reach the API.
servarr_host_config_url() {
	local config_file="$1" seed_port="$2" api_version="$3" url_base
	url_base=$(sed -n -E 's|.*<UrlBase>([^<]*)</UrlBase>.*|\1|p' "$config_file" 2>/dev/null | head -n 1 || true)
	printf 'http://127.0.0.1:%s%s/api/%s/config/host' "$seed_port" "${url_base%/}" "$api_version"
}

# Send shell state on stdin so passwords never become unshare/bash arguments.
# A separate tmux server is essential: the account's existing server is outside
# this namespace and would otherwise start the seed on the shared loopback.
media_stack_auth_seed_private() {
	local variable
	if ! command -v unshare >/dev/null 2>&1 || ! command -v ip >/dev/null 2>&1; then
		log_err "Private login setup requires unshare and ip; no app was started."
		return 1
	fi
	if ! {
		printf 'set -Eeuo pipefail\n'
		declare -f
		for variable in "${!MEDIA_STACK_@}" "${!JELLYFIN_@}" "${!AUTOBRR_@}" "${!C_@}" DOTNET_ROOT_PATH OVR_JELLYFIN_FFMPEG HOME HOSTNAME USERNAME; do
			declare -p "$variable" 2>/dev/null || true
		done
		cat <<'SEED'
PMSS_MEDIA_STACK_SEED_PRIVATE=1
ip link set lo up || { log_err "Private loopback setup failed; no app was started."; exit 1; }
seed_tmux_dir=$(mktemp -d)
tmux() { command tmux -S "$seed_tmux_dir/socket" "$@"; }
trap 'tmux kill-server >/dev/null 2>&1 || true; rm -f -- "$seed_tmux_dir/socket"; rmdir -- "$seed_tmux_dir"' EXIT
SEED
		printf 'if '
		printf '%q ' "$@"
		printf '; then exit 0; else exit 1; fi\n'
	} | unshare --user --map-root-user --net bash -s; then
		log_err "Private login setup failed; user/network namespaces must be available. No shared-loopback fallback; app not started for normal use."
		return 1
	fi
}

# Stop a seed process before removing the owner-only request files it used.
media_stack_auth_seed_cleanup() {
	local session="$1"
	shift
	media_stack_session_kill_owned "$session"
	rm -f "$@"
}

# Servarr also restores the configured port after its seed process stops.
servarr_auth_seed_cleanup() {
	local session="$1" response_json="$2" payload_json="$3" curl_config="$4" config_file="$5" desired_port="$6"
	media_stack_auth_seed_cleanup "$session" "$response_json" "$payload_json" "$curl_config"
	servarr_config_xml_tag_converge "$config_file" Port "$desired_port"
}

servarr_auth_seed() {
	local app="$1" install_name="$2" dll="$3" desired_port="$4" api_version="$5" password="$6" extra_args="${7:-}"
	local datadir="$HOME/.config/${app}"
	local config_file="$datadir/config.xml"
	local seed_port session base_url response_json payload_json curl_config put_code unauth_code run_args existing_password key_wait_rc seed_wait_rc seed_log seed_log_offset
	local radarr_defaults=0

	if servarr_config_auth_configured "$config_file"; then
		existing_password=$(media_stack_credentials_value "$(media_stack_app_key "$app")_PASSWORD")
		if [[ -n "$existing_password" && "$existing_password" != \[* ]]; then
			log_info "${install_name} app-level auth already configured; preserving existing credentials file entry"
		else
			servarr_credentials_mark_existing_unknown "$app" "$install_name"
		fi
		return 0
	fi
	if [[ "${PMSS_MEDIA_STACK_SEED_PRIVATE:-0}" != 1 ]]; then
		media_stack_auth_seed_private servarr_auth_seed "$@"
		return $?
	fi

	# Only an absent database authorizes defaults; existing or failed installs keep customer choices.
	if [[ "$app" == radarr && ! -e "$datadir/radarr.db" && ! -L "$datadir/radarr.db" ]]; then
		radarr_defaults=1
	fi
	seed_port="$desired_port"
	session="${app}-auth-seed"
	base_url=$(servarr_host_config_url "$config_file" "$seed_port" "$api_version")
	response_json=$(mktemp)
	payload_json=$(mktemp)
	curl_config=$(mktemp)
	chmod 600 "$curl_config"

	servarr_config_xml_tag_converge "$config_file" Port "$seed_port"
	servarr_config_xml_tag_converge "$config_file" AuthenticationRequired Enabled
	run_args="${dll}${extra_args:+ $extra_args} --data=\"$datadir\""
	seed_log="$datadir/${app}-auth-seed.log"
	seed_log_offset=0
	if [[ -f "$seed_log" ]]; then
		seed_log_offset=$(stat -c %s "$seed_log")
	fi
	media_stack_session_kill_owned "$session"
	tmux new-session -d -s "$session" \
		"export DOTNET_ROOT=\"$DOTNET_ROOT_PATH\"; cd \"$HOME/.bin/${install_name}\" && \"$DOTNET_ROOT_PATH/dotnet\" ${run_args} 2>&1 | tee -a \"$datadir/${app}-auth-seed.log\"" || {
		log_err "Failed to start ${install_name} for local auth seeding"
		rm -f "$response_json" "$payload_json" "$curl_config"
		servarr_config_xml_tag_converge "$config_file" Port "$desired_port"
		return 1
	}

	# Both waits share one ceiling so API-key creation cannot double the budget.
	local deadline=$((SECONDS + MEDIA_STACK_APP_START_CEILING))
	log_info "Waiting for ${install_name} API key; a first start can take long. Do not start a second run."
	servarr_api_key_curl_config_wait "$config_file" "$curl_config" "$MEDIA_STACK_APP_START_WAIT" "$session" "$seed_log" "$seed_log_offset" "$deadline"
	key_wait_rc=$?
	if [[ $key_wait_rc -ne 0 ]]; then
		if [[ $key_wait_rc -eq 2 ]]; then
			log_err "${install_name} auth-seed process exited before writing its API key; see $datadir/${app}-auth-seed.log"
		elif [[ $key_wait_rc -eq 3 ]]; then
			log_err "${install_name} first-start ceiling of ${MEDIA_STACK_APP_START_CEILING} s was reached; run the installer again without --uninstall; the app's data directory is kept between runs"
		else
			log_err "${install_name} API key unavailable with no new log output for ${MEDIA_STACK_APP_START_WAIT} checks; see $seed_log; run the installer again without --uninstall; the app's data directory is kept between runs"
		fi
		servarr_auth_seed_cleanup "$session" "$response_json" "$payload_json" "$curl_config" "$config_file" "$desired_port"
		return 1
	fi

	# Keep the abort fail-closed (never start an unauthenticated app).
	log_info "Waiting for ${install_name} local auth API; a first start can take long. Do not start a second run."
	media_stack_wait_http_ok "$base_url" "$MEDIA_STACK_APP_START_WAIT" "$session" "$curl_config" "$seed_log" "$seed_log_offset" "$deadline"
	seed_wait_rc=$?
	if [[ $seed_wait_rc -ne 0 ]]; then
		if [[ $seed_wait_rc -eq 2 ]]; then
			log_err "${install_name} auth-seed process exited before its API came up; see $datadir/${app}-auth-seed.log"
		elif [[ $seed_wait_rc -eq 3 ]]; then
			log_err "${install_name} first-start ceiling of ${MEDIA_STACK_APP_START_CEILING} s was reached; run the installer again without --uninstall; the app's data directory is kept between runs"
		else
			log_err "${install_name} local auth API unavailable with no new log output for ${MEDIA_STACK_APP_START_WAIT} checks; see $seed_log; run the installer again without --uninstall; the app's data directory is kept between runs"
		fi
		servarr_auth_seed_cleanup "$session" "$response_json" "$payload_json" "$curl_config" "$config_file" "$desired_port"
		return 1
	fi

	if ! curl -fsS --max-time 90 --config "$curl_config" "$base_url" -o "$response_json"; then
		log_err "Failed to read ${install_name} local auth configuration"
		servarr_auth_seed_cleanup "$session" "$response_json" "$payload_json" "$curl_config" "$config_file" "$desired_port"
		return 1
	fi
	if ! servarr_auth_payload_write "$response_json" "$payload_json" "$password"; then
		log_err "Failed to build ${install_name} auth payload"
		servarr_auth_seed_cleanup "$session" "$response_json" "$payload_json" "$curl_config" "$config_file" "$desired_port"
		return 1
	fi

	# Record the password before the PUT. A PUT that times out here can still be applied by the
	# app, and the next run then finds the app protected and skips the seed; an entry written only
	# after success would leave that login unknown. If the PUT is never applied, the next run
	# reads this entry and applies the same password.
	if ! media_stack_credentials_app_write "$app" "$MEDIA_STACK_AUTH_USERNAME" "$password"; then
		log_err "Failed to record ${install_name} credentials; not changing its login"
		servarr_auth_seed_cleanup "$session" "$response_json" "$payload_json" "$curl_config" "$config_file" "$desired_port"
		return 1
	fi
	put_code=$(media_stack_http_code "${base_url}/1" --config "$curl_config" -X PUT -H 'Content-Type: application/json' --data-binary "@${payload_json}" --max-time 90)
	if [[ "$put_code" == "000" ]]; then
		log_err "${install_name} did not answer the local auth change in time; its login is saved in $MEDIA_STACK_CREDENTIALS_FILE, run the installer again to finish"
		servarr_auth_seed_cleanup "$session" "$response_json" "$payload_json" "$curl_config" "$config_file" "$desired_port"
		return 1
	fi
	if [[ "$put_code" != "200" && "$put_code" != "202" ]]; then
		log_err "${install_name} rejected local auth configuration (HTTP ${put_code})"
		servarr_auth_seed_cleanup "$session" "$response_json" "$payload_json" "$curl_config" "$config_file" "$desired_port"
		return 1
	fi

	sleep 1
	unauth_code=$(media_stack_http_code "$base_url")
	if [[ "$unauth_code" != "401" && "$unauth_code" != "403" ]]; then
		log_err "${install_name} auth verification failed; unauthenticated API returned HTTP ${unauth_code}"
		servarr_auth_seed_cleanup "$session" "$response_json" "$payload_json" "$curl_config" "$config_file" "$desired_port"
		return 1
	fi

	if [[ "$radarr_defaults" -eq 1 ]]; then
		if [[ -r "$HOME/bin/mediaStackRadarr.sh" ]]; then
			# shellcheck source=etc/skel/bin/mediaStackRadarr.sh
			source "$HOME/bin/mediaStackRadarr.sh"
			media_stack_radarr_defaults_seed "$base_url" "$curl_config" || log_warn "Radarr movie root not confirmed; add ~/data/Movies in Settings > Media Management"
		else
			log_warn "Radarr defaults helper missing; update PMSS or add ~/data/Movies manually"
		fi
	fi
	servarr_auth_seed_cleanup "$session" "$response_json" "$payload_json" "$curl_config" "$config_file" "$desired_port"
	servarr_config_xml_tag_converge "$config_file" AuthenticationMethod Forms
	servarr_config_xml_tag_converge "$config_file" AuthenticationRequired Enabled
	servarr_config_xml_tag_converge "$config_file" UpdateMechanism Script
	log_ok "${install_name} app-level auth configured"
}

# The read-only query cannot initialize or modify a previous database.
autobrr_user_count() {
	sqlite3 -readonly "$1" 'SELECT COUNT(*) FROM users;' 2>/dev/null
}

autobrr_auth_seed() {
	local datadir="$1" password="$2" seed_port="$3" session="autobrr-auth-seed"
	local db_file="$datadir/autobrr.db" had_db=0 user_count existing_password tables migration_count

	[[ -s "$db_file" ]] && had_db=1
	if [[ "$had_db" -eq 1 ]]; then
		if ! user_count=$(autobrr_user_count "$db_file"); then
			user_count=unknown
			# Only a readable, uninitialized schema can resume an interrupted first start.
			if tables=$(sqlite3 -readonly "$db_file" "SELECT name FROM sqlite_master WHERE type='table';" 2>/dev/null) &&
				! grep -qx users <<<"$tables"; then
				migration_count=0
				if grep -qx schema_migrations <<<"$tables"; then
					migration_count=$(sqlite3 -readonly "$db_file" 'SELECT COUNT(*) FROM schema_migrations;' 2>/dev/null) || migration_count=unknown
				fi
				if [[ "$migration_count" == 0 ]]; then
					log_info "Autobrr first start was interrupted before schema initialization; resuming privately"
					had_db=0
					user_count=0
				fi
			fi
		fi
		if [[ "$user_count" == 1 ]]; then
			log_warn "Autobrr user already exists or could not be changed; preserving existing Autobrr credentials"
			existing_password=$(media_stack_credentials_value AUTOBRR_PASSWORD)
			AUTOBRR_PASSWORD="${existing_password:-[existing Autobrr password preserved; not known to installer]}"
			return 0
		fi
		if [[ "$user_count" != 0 ]]; then
			log_err "Autobrr user count is not exactly one or cannot be read; stop and reinstall. No users or config were deleted."
			return 1
		fi
	fi
	if [[ "${PMSS_MEDIA_STACK_SEED_PRIVATE:-0}" != 1 ]]; then
		if ! command -v sqlite3 >/dev/null 2>&1; then
			log_err "sqlite3 is required to verify Autobrr users; app not started."
			return 1
		fi
		media_stack_auth_seed_private autobrr_auth_seed "$@"
		return $?
	fi
	if [[ "$had_db" -eq 0 ]]; then
		media_stack_session_kill_owned "$session"
		tmux new-session -d -s "$session" \
			"AUTOBRR__HOST=127.0.0.1 AUTOBRR__PORT=\"$seed_port\" AUTOBRR__BASE_URL=$AUTOBRR_BASE_URL AUTOBRR__BASE_URL_MODE_LEGACY=false \"$HOME/.bin/autobrr/autobrr\" --config=\"$datadir\" 2>&1 | tee -a \"$datadir/autobrr-auth-seed.log\"" || {
			log_err "Failed to start Autobrr for local database migration"
			return 1
		}
		log_info "Waiting for Autobrr database migration; a first start can take long. Do not start a second run."
		if ! media_stack_wait_http_ok "http://127.0.0.1:${seed_port}${AUTOBRR_BASE_URL}" "$MEDIA_STACK_APP_START_WAIT" "$session"; then
			log_err "Autobrr did not start for local auth seeding (see $datadir/autobrr-auth-seed.log)"
			media_stack_session_kill_owned "$session"
			return 1
		fi
		media_stack_session_kill_owned "$session"
	fi

	# Save before create-user: a failed client can still have committed the login.
	if ! media_stack_credentials_app_write autobrr "$MEDIA_STACK_AUTH_USERNAME" "$password"; then
		log_err "Failed to record Autobrr credentials; not creating its login"
		media_stack_session_kill_owned "$session"
		return 1
	fi
	if printf '%s\n' "$password" | "$HOME/.bin/autobrr/autobrrctl" --config "$datadir" create-user "$MEDIA_STACK_AUTH_USERNAME" >/dev/null 2>&1; then
		user_count=$(autobrr_user_count "$db_file") || user_count=unknown
		if [[ "$user_count" != 1 ]]; then
			log_err "Autobrr user count is not exactly one; stop and reinstall. No users or config were deleted."
			return 1
		fi
		log_ok "Autobrr app-level auth configured"
		return 0
	fi

	log_err "Autobrr admin user could not be created"
	return 1
}

jellyfin_auth_payload_write() {
	local target_json="$1" password="$2"
	{
		printf '{"Name":'
		media_stack_json_escape "$MEDIA_STACK_AUTH_USERNAME"
		printf ',"Password":'
		media_stack_json_escape "$password"
		printf '}'
	} >"$target_json"
}

# Jellyfin 12+ applies the preconfigured BaseUrl on its first start: unprefixed paths then
# answer 302 (which curl -f treats as ready) while the prefixed API answers 503 until startup
# finishes. 10.11 keeps answering unprefixed. Print whichever base answers 200.
jellyfin_startup_base_url() {
	local base_url="$1" config_dir="$2" budget="${3:-120}" prefix="" xml start
	for xml in "$config_dir/network.xml" "$config_dir/system.xml"; do
		prefix=$(sed -n -E 's|.*<BaseUrl>([^<]*)</BaseUrl>.*|\1|p' "$xml" 2>/dev/null | head -n 1)
		[[ -n "$prefix" ]] && break
	done
	prefix="${prefix%/}"
	start=$SECONDS
	while ((SECONDS < start + budget)); do
		if [[ -n "$prefix" && "$(media_stack_http_code "${base_url}${prefix}/Startup/Configuration")" == "200" ]]; then
			printf '%s' "${base_url}${prefix}"
			return 0
		fi
		if [[ "$(media_stack_http_code "${base_url}/Startup/Configuration")" == "200" ]]; then
			printf '%s' "$base_url"
			return 0
		fi
		sleep 1
	done
	return 1
}

jellyfin_auth_seed() {
	local password="$1" seed_port="$2" session base_url payload_json auth_json curl_config code existing_password
	local seed_pending="$JELLYFIN_CONFIG_DIR/.pmss-auth-seed-pending"
	if [[ -e "$seed_pending" || -L "$seed_pending" ]]; then
		log_err "Jellyfin login setup is incomplete; stop and reinstall. Existing users and config are retained."
		return 1
	fi
	if grep -qi '<IsStartupWizardCompleted>true</IsStartupWizardCompleted>' "$JELLYFIN_CONFIG_DIR/system.xml" 2>/dev/null; then
		log_info "Jellyfin app-level auth already configured; preserving existing credentials"
		existing_password=$(media_stack_credentials_value JELLYFIN_PASSWORD)
		JELLYFIN_PASSWORD="${existing_password:-[existing Jellyfin password preserved; not known to installer]}"
		return 0
	fi
	if [[ "${PMSS_MEDIA_STACK_SEED_PRIVATE:-0}" != 1 ]]; then
		media_stack_auth_seed_private jellyfin_auth_seed "$@"
		return $?
	fi
	session="jellyfin-auth-seed"
	base_url="http://127.0.0.1:${seed_port}"
	payload_json=$(mktemp)
	auth_json=$(mktemp)
	curl_config=$(mktemp)
	chmod 600 "$payload_json" "$auth_json" "$curl_config"

	media_stack_session_kill_owned "$session"
	tmux new-session -d -s "$session" \
		"export DOTNET_ROOT=\"$DOTNET_ROOT_PATH\"; export JELLYFIN_CONFIG_DIR=\"$JELLYFIN_CONFIG_DIR\"; export JELLYFIN_DATA_DIR=\"$JELLYFIN_DATA_DIR\"; export JELLYFIN_LOG_DIR=\"$JELLYFIN_LOG_DIR\"; export TMPDIR=\"$JELLYFIN_DATA_DIR/tmp\"; export ASPNETCORE_URLS=\"http://127.0.0.1:${seed_port}\"; mkdir -p \"$JELLYFIN_DATA_DIR/tmp\" && cd \"$HOME/.bin/jellyfin\" && nice -n 19 \"$DOTNET_ROOT_PATH/dotnet\" jellyfin.dll 2>&1 | tee -a \"$JELLYFIN_LOG_DIR/jellyfin-auth-seed.log\"" 2>/dev/null || true

	log_info "Waiting up to ${MEDIA_STACK_APP_START_WAIT}s for Jellyfin first start and startup API"
	if ! media_stack_wait_http_ok "${base_url}/Startup/Configuration" "$MEDIA_STACK_APP_START_WAIT" "$session"; then
		log_err "Jellyfin did not expose the startup API for admin seeding (see $JELLYFIN_LOG_DIR/jellyfin-auth-seed.log)"
		if media_stack_log_has "$JELLYFIN_LOG_DIR/jellyfin-auth-seed.log" "FfmpegException\|Failed.*ffmpeg"; then
			log_err "Jellyfin failed FFmpeg validation — pass --jellyfin-ffmpeg=$HOME/.bin/ffmpeg after installing FFmpeg ${JELLYFIN_MIN_FFMPEG_VERSION}+"
		fi
		if media_stack_log_has "$JELLYFIN_LOG_DIR/jellyfin-auth-seed.log" "illegal instruction\|SIGILL\|signal 4"; then
			log_err "Jellyfin crashed with Illegal Instruction — CPU lacks required instruction sets"
		fi
		media_stack_auth_seed_cleanup "$session" "$payload_json" "$auth_json" "$curl_config"
		return 1
	fi
	if ! base_url=$(jellyfin_startup_base_url "$base_url" "$JELLYFIN_CONFIG_DIR" "$MEDIA_STACK_APP_START_WAIT"); then
		log_err "Jellyfin startup API never answered HTTP 200, with or without BaseUrl (see $JELLYFIN_LOG_DIR/jellyfin-auth-seed.log)"
		media_stack_auth_seed_cleanup "$session" "$payload_json" "$auth_json" "$curl_config"
		return 1
	fi

	if ! curl -fsS --max-time 90 "${base_url}/Startup/User" >/dev/null; then
		log_err "Jellyfin startup user initialization failed"
		media_stack_auth_seed_cleanup "$session" "$payload_json" "$auth_json" "$curl_config"
		return 1
	fi
	jellyfin_auth_payload_write "$payload_json" "$password"
	# Persist first, including when a timed-out POST is applied by the server.
	if ! media_stack_credentials_app_write jellyfin "$MEDIA_STACK_AUTH_USERNAME" "$password"; then
		log_err "Failed to record Jellyfin credentials; not changing its login"
		media_stack_auth_seed_cleanup "$session" "$payload_json" "$auth_json" "$curl_config"
		return 1
	fi
	code=$(media_stack_http_code "${base_url}/Startup/User" -X POST -H 'Content-Type: application/json' --data-binary "@${payload_json}" --max-time 90)
	if [[ "$code" != "204" ]]; then
		log_err "Jellyfin rejected startup admin creation (HTTP ${code})"
		media_stack_auth_seed_cleanup "$session" "$payload_json" "$auth_json" "$curl_config"
		return 1
	fi
	# Keep failed verification from becoming an 'already configured' skip on rerun.
	if ! (umask 077 && set -o noclobber && printf 'Login verification pending\n' >"$seed_pending"); then
		log_err "Could not record Jellyfin login verification state; app not started."
		media_stack_auth_seed_cleanup "$session" "$payload_json" "$auth_json" "$curl_config"
		return 1
	fi
	code=$(media_stack_http_code "${base_url}/Startup/Complete" -X POST --max-time 90)
	if [[ "$code" != "204" ]]; then
		log_err "Jellyfin rejected startup completion (HTTP ${code})"
		media_stack_auth_seed_cleanup "$session" "$payload_json" "$auth_json" "$curl_config"
		return 1
	fi

	{
		printf '{"Username":'
		media_stack_json_escape "$MEDIA_STACK_AUTH_USERNAME"
		printf ',"Pw":'
		media_stack_json_escape "$password"
		printf '}'
	} >"$auth_json"
	# Capture the token response directly; the status-only helper discards response bodies.
	if ! code=$(curl -sS --max-time 90 "${base_url}/Users/AuthenticateByName" -X POST -H 'Content-Type: application/json' -H 'Authorization: MediaBrowser Client="PMSS", Device="media-stack-installer", DeviceId="pmss-media-stack", Version="1"' --data-binary "@${auth_json}" -o "$payload_json" -w '%{http_code}' 2>/dev/null) || [[ "$code" != "200" ]]; then
		log_err "Jellyfin admin login verification failed (HTTP ${code:-000})"
		media_stack_auth_seed_cleanup "$session" "$payload_json" "$auth_json" "$curl_config"
		return 1
	fi
	# Use MediaBrowser auth even when legacy headers are disabled; keep the token out of argv.
	# shellcheck disable=SC2016
	if ! php -r '$data = json_decode(file_get_contents($argv[1]), true); $token = $data["AccessToken"] ?? null; if (!is_string($token) || !preg_match("/^[a-zA-Z0-9]+$/", $token)) { exit(1); } echo "header = ".json_encode("Authorization: MediaBrowser Client=\"PMSS\", Device=\"media-stack-installer\", DeviceId=\"pmss-media-stack\", Version=\"1\", Token=\"".$token."\"")."\n";' "$payload_json" >"$curl_config" ||
		! code=$(curl -fsS --max-time 90 --config "$curl_config" "${base_url}/Users" -o "$payload_json" -w '%{http_code}') || [[ "$code" != "200" ]] ||
		! MEDIA_STACK_AUTH_USERNAME="$MEDIA_STACK_AUTH_USERNAME" php -r '$users = json_decode(file_get_contents($argv[1]), true); exit(is_array($users) && count($users) === 1 && ($users[0]["Name"] ?? null) === getenv("MEDIA_STACK_AUTH_USERNAME") ? 0 : 1);' "$payload_json"; then
		log_err "Jellyfin must have exactly one expected user (HTTP ${code:-000}); stop and reinstall. No users or config were deleted."
		media_stack_auth_seed_cleanup "$session" "$payload_json" "$auth_json" "$curl_config"
		return 1
	fi

	media_stack_session_kill_owned "$session"
	rm -f -- "$seed_pending"
	rm -f "$payload_json" "$auth_json" "$curl_config" "$JELLYFIN_LOG_DIR/jellyfin-auth-seed.log" 2>/dev/null || true
	log_ok "Jellyfin admin account configured"
}

jellyfin_xml_tag_set() {
	local file="$1" root="$2" tag="$3" value=""
	value=$(sed_replacement_escape "$(xml_escape "$4")")
	if grep -qE "<${tag}[[:space:]]*/>" "$file"; then
		sed -i -E "s|<${tag}[[:space:]]*/>|<${tag}>${value}</${tag}>|g" "$file"
		return
	fi
	grep -q "<${tag}>" "$file" &&
		sed -i -E "s|<${tag}>[^<]*</${tag}>|<${tag}>${value}</${tag}>|g" "$file" && return
	sed -i -E "s|</${root}>|  <${tag}>${value}</${tag}>\n</${root}>|" "$file"
}

jellyfin_encoding_ffmpeg_set() {
	[[ -n "$OVR_JELLYFIN_FFMPEG" ]] || return 0
	local file="$JELLYFIN_CONFIG_DIR/encoding.xml"
	if [[ ! -f "$file" ]]; then
		printf '%s\n%s\n' '<EncodingOptions>' '</EncodingOptions>' >"$file"
	fi
	# Jellyfin reads the encoder path from encoding.xml during its first start.
	jellyfin_xml_tag_set "$file" EncodingOptions EncoderAppPath "$OVR_JELLYFIN_FFMPEG"
}

media_stack_sessions() {
	[[ "$JELLYFIN_INSTALL_ENABLED" -eq 1 ]] && printf '%s\n' jellyfin
	printf '%s\n' "$@"
}

media_stack_sessions_label() {
	media_stack_sessions "${MEDIA_STACK_BASE_SESSIONS[@]}" | awk 'NR > 1 { printf ", " } { printf "%s", $0 }'
}

media_stack_app_log_path() {
	case "$1" in
	jellyfin) printf '%s' "$JELLYFIN_LOG_DIR/jellyfin.log" ;;
	sonarr | radarr | prowlarr | sabnzbd | autobrr) printf '%s' "$HOME/.config/${1}/${1}.log" ;;
	esac
}

media_stack_log_has() {
	[[ -f "$1" ]] || return 1
	grep -qi "$2" "$1" 2>/dev/null
}

media_stack_start_tmux_app() {
	local app="$1" required_file="$2" session_command="$3" missing_message="$4"
	[[ -f "$required_file" ]] || {
		log_err "$missing_message"
		return 0
	}
	tmux new-session -d -s "$app" "$session_command" || log_warn "Failed to create ${app} tmux session"
}

media_stack_start_servarr_app() {
	local app="$1" install_name="$2" dll="$3" extra_args="$4"
	local run_args="${dll}${extra_args:+ $extra_args} --data=\"$HOME/.config/${app}\""
	media_stack_start_tmux_app "$app" "$HOME/.bin/${install_name}/${dll}" \
		"export DOTNET_ROOT=\"$DOTNET_ROOT_PATH\"; cd \"$HOME/.bin/${install_name}\" && \"$DOTNET_ROOT_PATH/dotnet\" ${run_args} 2>&1 | tee -a \"$HOME/.config/${app}/${app}.log\"" \
		"${install_name} DLL not found at $HOME/.bin/${install_name}/${dll}"
}

media_stack_start_apps() {
	# Point service commands to the dotnet binary, not the runtime directory.
	if [[ ! -f "$DOTNET_ROOT_PATH/dotnet" ]]; then
		log_err "dotnet binary not found at $DOTNET_ROOT_PATH/dotnet"
		exit 1
	fi

	mkdir -p "$HOME/.config/sonarr" "$HOME/.config/radarr" "$HOME/.config/prowlarr" "$HOME/.config/sabnzbd" "$HOME/.config/autobrr"
	if [[ "$JELLYFIN_INSTALL_ENABLED" -eq 1 ]]; then
		mkdir -p "$JELLYFIN_DATA_DIR/log"
		media_stack_start_tmux_app "jellyfin" "$HOME/.bin/jellyfin/jellyfin.dll" \
			"export DOTNET_ROOT=\"$DOTNET_ROOT_PATH\"; export JELLYFIN_CONFIG_DIR=\"$JELLYFIN_CONFIG_DIR\"; export JELLYFIN_DATA_DIR=\"$JELLYFIN_DATA_DIR\"; export JELLYFIN_LOG_DIR=\"$JELLYFIN_LOG_DIR\"; export TMPDIR=\"$JELLYFIN_DATA_DIR/tmp\"; export ASPNETCORE_URLS=\"http://127.0.0.1:${JELLYFIN_PORT}\"; mkdir -p \"$JELLYFIN_DATA_DIR/tmp\" && cd \"$HOME/.bin/jellyfin\" && ionice -c 2 -n 4 nice -n 19 \"$DOTNET_ROOT_PATH/dotnet\" jellyfin.dll 2>&1 | tee -a \"$JELLYFIN_LOG_DIR/jellyfin.log\"" \
			"Jellyfin DLL not found at $HOME/.bin/jellyfin/jellyfin.dll"
	else
		log_warn "Skipping Jellyfin start; ${JELLYFIN_SKIP_REASON:-not selected for this run}"
	fi

	media_stack_start_servarr_app "sonarr" "Sonarr" "Sonarr.dll" ""
	media_stack_start_servarr_app "radarr" "Radarr" "Radarr.dll" "--nobrowser"
	media_stack_start_servarr_app "prowlarr" "Prowlarr" "Prowlarr.dll" "--nobrowser"
	media_stack_start_tmux_app "sabnzbd" "$HOME/.bin/sabnzbd/sabnzbd/SABnzbd.py" \
		". $HOME/.bin/sabnzbd/bin/activate && cd \"$HOME/.bin/sabnzbd/sabnzbd\" && nice -n 19 python3 SABnzbd.py -b 0 -f $HOME/.config/sabnzbd/sabnzbd.ini 2>&1 | tee -a \"$HOME/.config/sabnzbd/sabnzbd.log\"" \
		"SABnzbd not found at $HOME/.bin/sabnzbd/sabnzbd/SABnzbd.py"
	if media_stack_cloudplow_config_ensure; then
		media_stack_start_tmux_app "cloudplow" "$HOME/.bin/cloudplow/cloudplow/cloudplow.py" \
			". $HOME/.bin/cloudplow/bin/activate && python3 $HOME/.bin/cloudplow/cloudplow/cloudplow.py run --config=$HOME/.config/cloudplow/config.json --loglevel=DEBUG --cachefile=$HOME/.config/cloudplow/cache.db --logfile=$HOME/.config/cloudplow/cloudplow.log" \
			"Cloudplow not found at $HOME/.bin/cloudplow/cloudplow/cloudplow.py"
	fi
	media_stack_start_tmux_app "autobrr" "$HOME/.bin/autobrr/autobrr" \
		"AUTOBRR__HOST=127.0.0.1 AUTOBRR__PORT=\"$AUTOBRR_PORT\" AUTOBRR__BASE_URL=$AUTOBRR_BASE_URL AUTOBRR__BASE_URL_MODE_LEGACY=false \"$HOME/.bin/autobrr/autobrr\" --config=\"$HOME/.config/autobrr\" 2>&1 | tee -a \"$HOME/.config/autobrr/autobrr.log\"" \
		"Autobrr not found at $HOME/.bin/autobrr/autobrr"
}

media_stack_verify_sessions() {
	local app app_log

	sleep 3
	log_step "Verifying started applications..."
	while IFS= read -r app; do
		if media_stack_session_owned "$app"; then
			log_ok "$app session is running"
			continue
		fi

		log_warn "$app session exited immediately"
		app_log=$(media_stack_app_log_path "$app")
		if [[ -n "$app_log" ]] && media_stack_log_has "$app_log" "illegal instruction\|SIGILL\|signal 4"; then
			log_err "$app crashed: Illegal Instruction — CPU lacks required instruction sets (SSE4.2/AVX)"
		fi
		log_info "To diagnose: tmux new-session -s ${app}-debug 'cd ~/.bin/${app}* && ...'"
	done < <(media_stack_sessions "${MEDIA_STACK_BASE_SESSIONS[@]}")
}

media_stack_secure_app_id_valid() {
	case "$1" in
	jellyfin | radarr | sonarr | prowlarr | sabnzbd | autobrr) return 0 ;;
	esac
	return 1
}

media_stack_credentials_key_set() {
	local key="$1" value="$2" tmp_file

	if [[ ! "$key" =~ ^[A-Z0-9_]+$ ]]; then
		log_err "Refusing unsafe credentials key: $key"
		return 1
	fi
	if [[ -e "$MEDIA_STACK_CREDENTIALS_FILE" && (! -f "$MEDIA_STACK_CREDENTIALS_FILE" || -L "$MEDIA_STACK_CREDENTIALS_FILE") ]]; then
		log_err "Refusing unsafe media-stack credentials file: $MEDIA_STACK_CREDENTIALS_FILE"
		return 1
	fi

	tmp_file=$(mktemp "${MEDIA_STACK_CREDENTIALS_FILE}.pmss.XXXXXX") || return 1
	# Explicit checks are required: --secure-app runs with errexit suppressed.
	if ! {
		if [[ -f "$MEDIA_STACK_CREDENTIALS_FILE" ]]; then
			awk -F' = ' -v k="$key" -v v="$value" '
			BEGIN { found = 0 }
			$1 == k { print k " = " v; found = 1; next }
			{ print }
			END { if (found == 0) print k " = " v }
			' "$MEDIA_STACK_CREDENTIALS_FILE" >"$tmp_file"
		else
			{
				printf '# PMSS media stack credentials\n' &&
					printf '# This file is owner-readable only; app auth is separate from the public proxy.\n' &&
					printf '%s = %s\n' "$key" "$value"
			} >"$tmp_file"
		fi
	} || ! chmod 600 "$tmp_file" || ! mv "$tmp_file" "$MEDIA_STACK_CREDENTIALS_FILE"; then
		rm -f "$tmp_file"
		return 1
	fi
}

media_stack_credentials_app_write() {
	local app="$1" username="$2" password="$3" app_key url_path

	app_key=$(media_stack_app_key "$app")
	case "$app" in
	jellyfin) url_path="jellyfin/web/" ;;
	radarr | sonarr | prowlarr | sabnzbd | autobrr) url_path="${app}/" ;;
	*)
		log_err "Unknown media-stack app for credentials write: $app"
		return 1
		;;
	esac

	media_stack_credentials_key_set "${app_key}_URL" "https://${HOSTNAME}${MEDIA_STACK_APP_BASE}/${url_path}" &&
		media_stack_credentials_key_set "${app_key}_USERNAME" "$username" &&
		media_stack_credentials_key_set "${app_key}_PASSWORD" "$password"
}

media_stack_secure_marker_print() {
	printf 'pmss-media-stack-secured:%s\n' "$1"
}

media_stack_stop_app_for_auth() {
	media_stack_session_kill_owned "$1"
	media_stack_app_processes_kill "$1"
}

media_stack_secure_sabnzbd() {
	local app="sabnzbd" datadir="$HOME/.config/sabnzbd"
	local config_file="$datadir/sabnzbd.ini"
	local existing_username existing_password

	if [[ ! -f "$config_file" || ! -f "$HOME/.bin/sabnzbd/sabnzbd/SABnzbd.py" ]]; then
		log_err "SABnzbd install is incomplete; use SSH for repair"
		return 1
	fi

	existing_username=$(existing_value_from_ini "$config_file" "username")
	existing_password=$(existing_value_from_ini "$config_file" "password")
	if [[ -n "$existing_username" && -n "$existing_password" ]]; then
		log_info "SABnzbd is already protected"
		media_stack_secure_marker_print "$app"
		return 0
	fi

	SABNZBD_AUTH_USERNAME="${existing_username:-$MEDIA_STACK_AUTH_USERNAME}"
	SABNZBD_PASSWORD="${existing_password:-$(media_stack_credentials_password_for_app "$app")}"
	media_stack_credentials_app_write "$app" "$SABNZBD_AUTH_USERNAME" "$SABNZBD_PASSWORD" || return 1
	sabnzbd_misc_value_set "$config_file" username "$SABNZBD_AUTH_USERNAME"
	sabnzbd_misc_value_set "$config_file" password "$SABNZBD_PASSWORD"
	sabnzbd_misc_value_set "$config_file" inet_exposure "4"
	if [[ "$(existing_value_from_ini "$config_file" "username")" != "$SABNZBD_AUTH_USERNAME" ||
	"$(existing_value_from_ini "$config_file" "password")" != "$SABNZBD_PASSWORD" ||
	"$(existing_value_from_ini "$config_file" "inet_exposure")" != "4" ]]; then
		log_err "SABnzbd auth configuration verification failed"
		return 1
	fi

	media_stack_stop_app_for_auth "$app"
	media_stack_start_tmux_app "$app" "$HOME/.bin/sabnzbd/sabnzbd/SABnzbd.py" \
		". $HOME/.bin/sabnzbd/bin/activate && cd \"$HOME/.bin/sabnzbd/sabnzbd\" && nice -n 19 python3 SABnzbd.py -b 0 -f $config_file 2>&1 | tee -a \"$datadir/sabnzbd.log\"" \
		"SABnzbd not found at $HOME/.bin/sabnzbd/sabnzbd/SABnzbd.py"
	media_stack_secure_marker_print "$app"
}

media_stack_secure_servarr() {
	local app="$1" install_name="$2" dll="$3" api_version="$4" extra_args="${5:-}"
	local datadir="$HOME/.config/${app}"
	local config_file="$datadir/config.xml" port password

	if [[ ! -x "$DOTNET_ROOT_PATH/dotnet" || ! -f "$HOME/.bin/${install_name}/${dll}" || ! -f "$config_file" ]]; then
		log_err "${install_name} install is incomplete; use SSH for repair"
		return 1
	fi
	if servarr_config_auth_configured "$config_file"; then
		log_info "${install_name} is already protected"
		media_stack_secure_marker_print "$app"
		return 0
	fi

	port=$(pick_existing_or_reserved_port "$(existing_port_from_xml_tag "$config_file" "Port")" "$app")
	password=$(media_stack_credentials_password_for_app "$app")
	media_stack_stop_app_for_auth "$app"
	if ! servarr_auth_seed "$app" "$install_name" "$dll" "$port" "$api_version" "$password" "$extra_args"; then
		log_err "${install_name} auth seeding failed"
		return 1
	fi
	media_stack_start_servarr_app "$app" "$install_name" "$dll" "$extra_args"
	media_stack_secure_marker_print "$app"
}

media_stack_secure_autobrr() {
	local app="autobrr" datadir="$HOME/.config/autobrr" port

	if [[ ! -d "$datadir" || ! -x "$HOME/.bin/autobrr/autobrr" || ! -x "$HOME/.bin/autobrr/autobrrctl" ]]; then
		log_err "Autobrr install is incomplete; use SSH for repair"
		return 1
	fi

	port=$(pick_existing_or_reserved_port "$(existing_port_from_ini "$datadir/config.toml" "port")" "$app")
	AUTOBRR_PASSWORD=$(media_stack_credentials_password_for_app "$app")
	AUTOBRR_SESSION_SECRET=$(media_stack_credentials_password_for_app autobrr_session)
	autobrr_configure "$datadir/config.toml" "$port" "$AUTOBRR_SESSION_SECRET"
	media_stack_stop_app_for_auth "$app"
	if ! autobrr_auth_seed "$datadir" "$AUTOBRR_PASSWORD" "$port"; then
		log_err "Autobrr auth seeding failed"
		return 1
	fi
	media_stack_start_tmux_app "$app" "$HOME/.bin/autobrr/autobrr" \
		"AUTOBRR__HOST=127.0.0.1 AUTOBRR__PORT=\"$port\" AUTOBRR__BASE_URL=$AUTOBRR_BASE_URL AUTOBRR__BASE_URL_MODE_LEGACY=false \"$HOME/.bin/autobrr/autobrr\" --config=\"$datadir\" 2>&1 | tee -a \"$datadir/autobrr.log\"" \
		"Autobrr not found at $HOME/.bin/autobrr/autobrr"
	media_stack_secure_marker_print "$app"
}

media_stack_secure_jellyfin() {
	local app="jellyfin" syscfg="$JELLYFIN_CONFIG_DIR/system.xml"
	local jellyfin_port

	if [[ ! -x "$DOTNET_ROOT_PATH/dotnet" || ! -f "$HOME/.bin/jellyfin/jellyfin.dll" || ! -f "$JELLYFIN_CONFIG_DIR/network.xml" ]]; then
		log_err "Jellyfin install is incomplete; use SSH for repair"
		return 1
	fi
	if grep -qi '<IsStartupWizardCompleted>true</IsStartupWizardCompleted>' "$syscfg" 2>/dev/null; then
		log_info "Jellyfin is already protected"
		media_stack_secure_marker_print "$app"
		return 0
	fi

	jellyfin_port="$(existing_port_from_xml_tag "$JELLYFIN_CONFIG_DIR/network.xml" "InternalHttpPort")"
	jellyfin_port="${jellyfin_port:-$(existing_port_from_xml_tag "$JELLYFIN_CONFIG_DIR/network.xml" "PublicHttpPort")}"
	jellyfin_port="$(pick_existing_or_reserved_port "$jellyfin_port" "$app")"
	JELLYFIN_PASSWORD=$(media_stack_credentials_password_for_app "$app")
	mkdir -p "$JELLYFIN_DATA_DIR" "$JELLYFIN_LOG_DIR" "$JELLYFIN_CONFIG_DIR"
	if [[ ! -f "$syscfg" ]]; then
		printf '%s\n%s\n' '<ServerConfiguration>' '</ServerConfiguration>' >"$syscfg"
	fi
	jellyfin_xml_tag_set "$syscfg" ServerConfiguration BaseUrl "${MEDIA_STACK_APP_BASE}/${app}"
	jellyfin_encoding_ffmpeg_set

	media_stack_stop_app_for_auth "$app"
	if ! jellyfin_auth_seed "$JELLYFIN_PASSWORD" "$jellyfin_port"; then
		log_err "Jellyfin auth seeding failed"
		return 1
	fi
	media_stack_start_tmux_app "$app" "$HOME/.bin/jellyfin/jellyfin.dll" \
		"export DOTNET_ROOT=\"$DOTNET_ROOT_PATH\"; export JELLYFIN_CONFIG_DIR=\"$JELLYFIN_CONFIG_DIR\"; export JELLYFIN_DATA_DIR=\"$JELLYFIN_DATA_DIR\"; export JELLYFIN_LOG_DIR=\"$JELLYFIN_LOG_DIR\"; export TMPDIR=\"$JELLYFIN_DATA_DIR/tmp\"; export ASPNETCORE_URLS=\"http://127.0.0.1:${jellyfin_port}\"; mkdir -p \"$JELLYFIN_DATA_DIR/tmp\" && cd \"$HOME/.bin/jellyfin\" && ionice -c 2 -n 4 nice -n 19 \"$DOTNET_ROOT_PATH/dotnet\" jellyfin.dll 2>&1 | tee -a \"$JELLYFIN_LOG_DIR/jellyfin.log\"" \
		"Jellyfin DLL not found at $HOME/.bin/jellyfin/jellyfin.dll"
	media_stack_secure_marker_print "$app"
}

media_stack_secure_app() {
	local app="$1"

	if ! media_stack_secure_app_id_valid "$app"; then
		log_err "Unknown media-stack app: $app"
		return 1
	fi
	USERNAME=$(whoami)
	HOSTNAME=$(hostname)
	MEDIA_STACK_AUTH_USERNAME="$USERNAME"

	if ! command -v php >/dev/null 2>&1; then
		log_err "PHP is required to generate media-stack passwords safely"
		return 1
	fi
	if [[ "$app" != "sabnzbd" ]] && ! command -v curl >/dev/null 2>&1; then
		log_err "curl is required to seed media-stack app authentication safely"
		return 1
	fi
	if ! command -v tmux >/dev/null 2>&1; then
		log_err "tmux is required to restart the secured media-stack app"
		return 1
	fi

	case "$app" in
	jellyfin) media_stack_secure_jellyfin ;;
	radarr) media_stack_secure_servarr "$app" "Radarr" "Radarr.dll" "v3" "--nobrowser" ;;
	sonarr) media_stack_secure_servarr "$app" "Sonarr" "Sonarr.dll" "v3" ;;
	prowlarr) media_stack_secure_servarr "$app" "Prowlarr" "Prowlarr.dll" "v1" "--nobrowser" ;;
	sabnzbd) media_stack_secure_sabnzbd ;;
	autobrr) media_stack_secure_autobrr ;;
	esac
}

# Restart the account's lighttpd so it reads the media-stack routes.
media_stack_lighttpd_restart() {
	pkill -9 -u "$USERNAME" lighttpd >/dev/null 2>&1 || true
	pkill -9 -u "$USERNAME" php-cgi >/dev/null 2>&1 || true
	if command -v lighttpd >/dev/null 2>&1 && [[ -f "$HOME/.lighttpd.conf" ]]; then
		if ! lighttpd -f "$HOME/.lighttpd.conf" >/dev/null 2>&1; then
			log_warn "Direct lighttpd restart failed; watchdog may retry."
		fi
	else
		echo "It may take 1-2 minutes to restart lighttpd"
	fi
}

# Replace one literal string in an account file, keeping the file's inode and mode.
media_stack_literal_replace() {
	local file="$1" old="$2" new="$3" tmp
	[[ -f "$file" && ! -L "$file" ]] && grep -qF -- "$old" "$file" || return 1
	tmp=$(mktemp "${file}.pmss.XXXXXX") || return 1
	if awk -v old="$old" -v new="$new" '{
		out = ""
		while ((i = index($0, old)) > 0) { out = out substr($0, 1, i - 1) new; $0 = substr($0, i + length(old)) }
		print out $0
	}' "$file" >"$tmp" && cat "$tmp" >"$file"; then
		rm -f "$tmp"
		return 0
	fi
	rm -f "$tmp"
	return 1
}

# Earlier installs started Autobrr with the public path as its base URL.
media_stack_autobrr_alias_converge() {
	# shellcheck disable=SC2016
	media_stack_literal_replace "$HOME/.bashrc.custom" 'AUTOBRR__BASE_URL=/public-$(id -un)/autobrr/' \
		'AUTOBRR__BASE_URL=/user-$(id -un)/apps/autobrr/' || true
}

# Move the Jellyfin base URL PMSS wrote earlier; fails when neither file holds it.
media_stack_jellyfin_base_move() {
	local config rc=1
	for config in "$JELLYFIN_CONFIG_DIR/network.xml" "$JELLYFIN_CONFIG_DIR/system.xml"; do
		media_stack_literal_replace "$config" "<BaseUrl>${MEDIA_STACK_PUBLIC_BASE}/jellyfin</BaseUrl>" \
			"<BaseUrl>${MEDIA_STACK_APP_BASE}/jellyfin</BaseUrl>" && rc=0
	done
	return "$rc"
}

# The apps whose base URL is now under the account path, one per line.
media_stack_apps_on_account_path() {
	local app config
	for app in sonarr radarr prowlarr; do
		grep -qsF "<UrlBase>${MEDIA_STACK_APP_BASE}/${app}</UrlBase>" "$HOME/.config/${app}/config.xml" && echo "$app"
	done
	config="$HOME/.config/sabnzbd/sabnzbd.ini"
	if [[ -f "$config" && ! -L "$config" && "$(existing_value_from_ini "$config" url_base)" == "${MEDIA_STACK_APP_BASE}/sabnzbd" ]]; then
		echo sabnzbd
	fi
	grep -qsF "<BaseUrl>${MEDIA_STACK_APP_BASE}/jellyfin</BaseUrl>" "$JELLYFIN_CONFIG_DIR/network.xml" "$JELLYFIN_CONFIG_DIR/system.xml" && echo jellyfin
	grep -qsF "\"${AUTOBRR_BASE_URL}\"" "$HOME/.config/autobrr/config.toml" && echo autobrr
	return 0
}

# Move the links the apps store about each other (~/bin/mediaStackLinks.sh) for the apps named in "$@".
# Returns 1 when the helper is missing or a database could not be edited; the next update tries again.
media_stack_links_move() {
	if [[ ! -r "$HOME/bin/mediaStackLinks.sh" ]]; then
		log_warn "Stored app links helper missing; update PMSS so the apps keep reaching each other"
		return 1
	fi
	# shellcheck source=etc/skel/bin/mediaStackLinks.sh
	source "$HOME/bin/mediaStackLinks.sh"
	media_stack_links_converge "$@"
}

# Move base URLs PMSS wrote earlier from /public-<user>/<app> to /user-<user>/apps/<app>
# Values the account set itself are left alone. Running apps whose base URL
# changed are restarted, then the routes are rewritten and lighttpd reloads them.
media_stack_move_app_paths() {
	local app moved=() config on_account_path=() restart=() links_rc=0
	USERNAME=$(whoami)
	HOSTNAME=$(hostname)
	if [[ ! -f "$HOME/.lighttpd/custom.d/media-stack.conf" || -L "$HOME/.lighttpd/custom.d/media-stack.conf" ]]; then
		log_info "No PMSS media-stack routes in ~/.lighttpd/custom.d; nothing to move"
		return 0
	fi
	# Routes already written for the account path: nothing to move, nothing to restart.
	if grep -qF "\"^${MEDIA_STACK_APP_BASE}/" "$HOME/.lighttpd/custom.d/media-stack.conf"; then
		log_info "Media-stack app pages already use ${MEDIA_STACK_APP_BASE}/<app>/; nothing to move"
		media_stack_route_anchor_repair || links_rc=1
		# The links the apps store about each other may still name the old paths (an earlier move that could not edit them).
		mapfile -t on_account_path < <(media_stack_apps_on_account_path)
		media_stack_links_move "${on_account_path[@]}" || links_rc=1
		return "$links_rc"
	fi
	for app in sonarr radarr prowlarr; do
		media_stack_literal_replace "$HOME/.config/${app}/config.xml" "<UrlBase>${MEDIA_STACK_PUBLIC_BASE}/${app}</UrlBase>" \
			"<UrlBase>${MEDIA_STACK_APP_BASE}/${app}</UrlBase>" && moved+=("$app")
	done
	config="$HOME/.config/sabnzbd/sabnzbd.ini"
	if [[ -f "$config" && ! -L "$config" && "$(existing_value_from_ini "$config" url_base)" == "${MEDIA_STACK_PUBLIC_BASE}/sabnzbd" ]]; then
		sabnzbd_misc_value_set "$config" url_base "${MEDIA_STACK_APP_BASE}/sabnzbd" && moved+=(sabnzbd)
	fi
	media_stack_jellyfin_base_move && moved+=(jellyfin)
	media_stack_literal_replace "$HOME/.config/autobrr/config.toml" "\"${MEDIA_STACK_PUBLIC_BASE}/autobrr/\"" \
		"\"${AUTOBRR_BASE_URL}\"" && moved+=(autobrr)
	media_stack_autobrr_alias_converge
	# A move that failed after changing base URLs left them on the account path: a retry finds
	# nothing to replace, so restart every app that now uses the account path, not only this run's.
	mapfile -t on_account_path < <(media_stack_apps_on_account_path)
	moved+=("${on_account_path[@]}")

	SABNZBD_PORT="$(pick_existing_or_reserved_port "$(existing_port_from_ini "$HOME/.config/sabnzbd/sabnzbd.ini" "port")" sabnzbd)"
	RADARR_PORT="$(pick_existing_or_reserved_port "$(existing_port_from_xml_tag "$HOME/.config/radarr/config.xml" "Port")" radarr)"
	PROWLARR_PORT="$(pick_existing_or_reserved_port "$(existing_port_from_xml_tag "$HOME/.config/prowlarr/config.xml" "Port")" prowlarr)"
	SONARR_PORT="$(pick_existing_or_reserved_port "$(existing_port_from_xml_tag "$HOME/.config/sonarr/config.xml" "Port")" sonarr)"
	AUTOBRR_PORT="$(pick_existing_or_reserved_port "$(existing_port_from_ini "$HOME/.config/autobrr/config.toml" "port")" autobrr)"
	if media_stack_app_installed jellyfin || [[ -d "$HOME/.config/jellyfin" ]]; then
		JELLYFIN_PORT=$(existing_port_from_xml_tag "$JELLYFIN_CONFIG_DIR/network.xml" InternalHttpPort)
		JELLYFIN_PORT="${JELLYFIN_PORT:-$(existing_port_from_xml_tag "$JELLYFIN_CONFIG_DIR/network.xml" "PublicHttpPort")}"
		JELLYFIN_PORT="$(pick_existing_or_reserved_port "$JELLYFIN_PORT" jellyfin)"
	fi
	lighttpd_media_stack_config_write "$HOME/.lighttpd/custom.d/media-stack.conf" || {
		log_err "Could not rewrite ~/.lighttpd/custom.d/media-stack.conf"
		return 1
	}
	chmod 640 "$HOME/.lighttpd/custom.d/media-stack.conf" 2>/dev/null || true

	# Stop the running apps whose base URL moved, move the links the apps store about each other while they
	# are stopped (an app whose database needs the edit but did not move is stopped and started by the helper),
	# then start them again.
	restart=()
	for app in $(printf '%s\n' "${moved[@]}" | sort -u); do
		media_stack_session_owned "$app" || continue
		media_stack_session_kill_owned "$app"
		restart+=("$app")
	done
	media_stack_links_move "${on_account_path[@]}" || links_rc=1
	for app in "${restart[@]}"; do
		START_APP="$app" media_stack_start_stopped || log_warn "Restart $app to use its new address"
	done
	media_stack_lighttpd_restart
	log_ok "App web pages are now under https://${HOSTNAME}${MEDIA_STACK_APP_BASE}/<app>/"
	return "$links_rc"
}

if [[ -n "$SECURE_APP" ]]; then
	secure_rc=0
	media_stack_secure_app "$SECURE_APP" || secure_rc=$?
	exit "$secure_rc"
fi

if [[ $MOVE_APP_PATHS -eq 1 ]]; then
	# stdin may be this script itself (update.php feeds it to bash -s): nothing the move starts may read it.
	media_stack_move_app_paths </dev/null
	exit $?
fi

SABNZBD_PORT=$(pick_existing_or_reserved_port "$(existing_port_from_ini "$HOME/.config/sabnzbd/sabnzbd.ini" "port")" sabnzbd)
RADARR_PORT=$(pick_existing_or_reserved_port "$(existing_port_from_xml_tag "$HOME/.config/radarr/config.xml" "Port")" radarr)
PROWLARR_PORT=$(pick_existing_or_reserved_port "$(existing_port_from_xml_tag "$HOME/.config/prowlarr/config.xml" "Port")" prowlarr)
SONARR_PORT=$(pick_existing_or_reserved_port "$(existing_port_from_xml_tag "$HOME/.config/sonarr/config.xml" "Port")" sonarr)
AUTOBRR_PORT=$(pick_existing_or_reserved_port "$(existing_port_from_ini "$HOME/.config/autobrr/config.toml" "port")" autobrr)
JELLYFIN_PORT="$(existing_port_from_xml_tag "$JELLYFIN_CONFIG_DIR/network.xml" "InternalHttpPort")"
JELLYFIN_PORT="${JELLYFIN_PORT:-$(existing_port_from_xml_tag "$JELLYFIN_CONFIG_DIR/network.xml" "PublicHttpPort")}"
JELLYFIN_PORT="$(pick_existing_or_reserved_port "$JELLYFIN_PORT" jellyfin)"
USERNAME=$(whoami)
HOSTNAME=$(hostname)
MEDIA_STACK_AUTH_USERNAME="$USERNAME"
# EXIT also covers explicit download failures and prompt EOF, preserving their status.
trap 'media_stack_install_exit "$?"' EXIT
media_stack_require_auth_seed_tools
SABNZBD_AUTH_USERNAME=$(existing_value_from_ini "$HOME/.config/sabnzbd/sabnzbd.ini" "username")
SABNZBD_AUTH_USERNAME="${SABNZBD_AUTH_USERNAME:-$MEDIA_STACK_AUTH_USERNAME}"
SABNZBD_PASSWORD=$(existing_value_from_ini "$HOME/.config/sabnzbd/sabnzbd.ini" "password")
SABNZBD_PASSWORD="${SABNZBD_PASSWORD:-$(media_stack_credentials_password_for_app sabnzbd)}"
RADARR_PASSWORD=$(media_stack_credentials_password_for_app radarr)
SONARR_PASSWORD=$(media_stack_credentials_password_for_app sonarr)
PROWLARR_PASSWORD=$(media_stack_credentials_password_for_app prowlarr)
AUTOBRR_PASSWORD=$(media_stack_credentials_password_for_app autobrr)
AUTOBRR_SESSION_SECRET=$(media_stack_credentials_password_for_app autobrr_session)
JELLYFIN_PASSWORD=$(media_stack_credentials_password_for_app jellyfin)

# Guardrail: Check for python3-venv
if ! python3 -m venv --help >/dev/null 2>&1; then
	log_err "Error: 'python3-venv' is missing."
	log_err "This script requires Python 3 virtual environment support."
	log_err "Please ask support to install 'python3-venv' or 'python3-full'."
	exit 1
fi

# Kill existing tmux sessions per app first
log_step "Stopping existing sessions..."
if [[ $DRY_RUN -eq 0 ]]; then
	while IFS= read -r app; do
		media_stack_session_kill_owned "$app"
	done < <(media_stack_sessions "${MEDIA_STACK_STOP_SESSIONS[@]}")
	# Every app is about to get its base URL under the account path: the links the apps store about each
	# other follow while the apps are stopped (a failure is retried by the next update's path move).
	media_stack_links_move sonarr radarr prowlarr sabnzbd autobrr jellyfin || log_warn "Stored app links were not moved; the next PMSS update retries"
fi

# Install Cloudplow (unchanged, repo active)
app="cloudplow"
log_step "Installing ${app^^}..."
installdir="$HOME/.bin/cloudplow"
datadir="$HOME/.config/cloudplow"
[[ $DRY_RUN -eq 1 ]] || mkdir -p "$datadir"
if [[ $DRY_RUN -eq 0 ]]; then
	managed_install_path_reset "$installdir"
	python3 -m venv "$installdir"
	cd "$installdir"
	git clone https://github.com/l3uddz/cloudplow.git >/dev/null
	cd "${installdir}/cloudplow" && git checkout "$CLOUDPLOW_COMMIT" >/dev/null 2>&1
	cd "$installdir"
	python_venv_install_requirements "$installdir" "${installdir}/cloudplow/requirements.txt"
	echo "${app^^} Installed"
else
	log_info "[dry-run] would install Cloudplow via git clone and venv"
fi
echo ""

# Install SABnzbd (minor updates)
app="sabnzbd"
log_step "Installing ${app^^}..."
installdir="$HOME/.bin/sabnzbd"
datadir="$HOME/.config/sabnzbd"
[[ $DRY_RUN -eq 1 ]] || mkdir -p "$datadir"
media_stack_app_processes_kill "${app}"
if [[ $DRY_RUN -eq 0 ]]; then
	managed_install_path_reset "$installdir"
	python3 -m venv "$installdir"
	cd "$installdir"
	echo "Downloading...${app^^} (${SABNZBD_VERSION})"
	if [[ -z "${SABNZBD_URL:-}" ]]; then
		log_err "SABnzbd URL not resolved"
		exit 1
	fi
	fetch_verified_archive "$SABNZBD_URL" "${app}.tar.gz" "SABnzbd"
	mkdir -p "${app}"
	extract_tgz "${app}.tar.gz" "${app}" 1
	python_venv_install_requirements "$installdir" "${installdir}/${app}/requirements.txt"
	echo "${app^^} Installed"
else
	log_info "[dry-run] would create SABnzbd venv and install requirements"
fi
echo "Configuring ${app^^}"
if [[ $DRY_RUN -eq 0 ]]; then
	if [ ! -f "$datadir/${app}.ini" ]; then
		# Seed customer defaults only once; reruns retain folders, language and categories.
		mkdir -p "$HOME/data/usenet/complete" "$HOME/data/usenet/incomplete"
		cat <<EOF >"$datadir/${app}.ini"
[misc]
complete_dir = "${HOME}/data/usenet/complete"
download_dir = "${HOME}/data/usenet/incomplete"
language = en
port = 8080
host = 127.0.0.1
url_base = /sabnzbd
host_whitelist = ${HOSTNAME}
inet_exposure = 4
EOF
		log_info "SABnzbd first run: English and local host settings are prefilled; add your own Usenet news server in the wizard."
	fi
	sabnzbd_misc_value_set "$datadir/${app}.ini" url_base "${MEDIA_STACK_APP_BASE}/${app}"
	sabnzbd_misc_value_set "$datadir/${app}.ini" port "$SABNZBD_PORT"
	sabnzbd_misc_value_set "$datadir/${app}.ini" host "127.0.0.1"
	sabnzbd_misc_value_set "$datadir/${app}.ini" host_whitelist "$HOSTNAME"
	sabnzbd_misc_value_set "$datadir/${app}.ini" username "$SABNZBD_AUTH_USERNAME"
	sabnzbd_misc_value_set "$datadir/${app}.ini" password "$SABNZBD_PASSWORD"
	# The public lighttpd proxy forwards real client IPs; keep the proxied WebUI/wizard reachable.
	sabnzbd_misc_value_set "$datadir/${app}.ini" inet_exposure "4"
	if [[ "$(existing_value_from_ini "$datadir/${app}.ini" "username")" != "$SABNZBD_AUTH_USERNAME" ||
	"$(existing_value_from_ini "$datadir/${app}.ini" "password")" != "$SABNZBD_PASSWORD" ||
	"$(existing_value_from_ini "$datadir/${app}.ini" "inet_exposure")" != "4" ]]; then
		log_err "SABnzbd auth configuration verification failed"
		exit 1
	fi
else
	log_info "[dry-run] would configure ${app^^} (port=${SABNZBD_PORT}, url_base=${MEDIA_STACK_APP_BASE}/${app})"
fi
echo "${app^^} configured"
echo ""

for servarr_spec in \
	"radarr|Radarr|$HOME/.config/radarr|$RADARR_PORT|7878|echo" \
	"prowlarr|Prowlarr|$HOME/.config/prowlarr|$PROWLARR_PORT|9696|log_step" \
	"sonarr|Sonarr|$HOME/.config/sonarr|$SONARR_PORT|8989|log_step"; do
	IFS='|' read -r app install_name datadir port default_port step_logger <<<"$servarr_spec"
	"$step_logger" "Installing ${app^^}..."
	servarr_resolve_download_url "$app"
	servarr_install_from_url "$app" "$install_name" "$datadir" "$port" "$default_port" "$SERVARR_DOWNLOAD_URL"
done

# Install Autobrr as a user-local single binary and keep its proxy settings in
# the user config while runtime environment variables enforce loopback binding.
app="autobrr"
log_step "Installing ${app^^}..."
installdir="$HOME/.bin/autobrr"
datadir="$HOME/.config/autobrr"
[[ $DRY_RUN -eq 1 ]] || mkdir -p "$datadir"
media_stack_app_processes_kill "$app"
if [[ $DRY_RUN -eq 0 ]]; then
	managed_install_path_reset "$installdir"
	mkdir -p "$installdir"
	cd "$installdir"
	echo "Downloading...${app^^} (${AUTOBRR_VERSION:-unknown})"
	if [[ -z "${AUTOBRR_URL:-}" ]]; then
		log_err "Autobrr URL not resolved"
		exit 1
	fi
	fetch_verified_archive "$AUTOBRR_URL" "autobrr.tar.gz" "Autobrr"
	extract_tgz "autobrr.tar.gz" "$installdir"
	autobrr_configure "$datadir/config.toml" "$AUTOBRR_PORT" "$AUTOBRR_SESSION_SECRET"
	chmod 700 "$installdir/autobrr" "$installdir/autobrrctl" 2>/dev/null || true
	if ! autobrr_auth_seed "$datadir" "$AUTOBRR_PASSWORD" "$AUTOBRR_PORT"; then
		log_err "Autobrr auth seeding failed; not starting media stack"
		exit 1
	fi
	echo "${app^^} Installed"
else
	log_info "[dry-run] would install Autobrr ${AUTOBRR_VERSION:-unknown} and configure loopback port ${AUTOBRR_PORT}"
fi
echo ""

# Install ASP.NET Core (.NET 8)
app="aspnetcore"
log_step "Installing ${app^^}..."
echo "Downloading...${app^^}"
installdir="$HOME/.bin/dotnet"
managed_install_path_reset "$installdir"
if [[ $DRY_RUN -eq 0 ]]; then
	mkdir -p "$installdir"
	cd "$installdir"
else
	log_info "[dry-run] would create $installdir"
fi
fetch_verified_archive "$ASPDOTNET_URL" "aspnetcore.tar.gz" "ASP.NET runtime" "" "$ASPDOTNET_SHA512"
if [[ $DRY_RUN -eq 0 && ! -f "aspnetcore.tar.gz" ]]; then
	log_err "Failed to find downloaded ASP.NET archive"
	exit 1
fi
extract_tgz "aspnetcore.tar.gz" "$installdir"
if [[ $DRY_RUN -eq 0 ]]; then
	echo "${app^^} Installed"
fi
# shellcheck disable=SC2016
append_to_bashrc_custom_if_missing '# Added by PMSS media stack installer (.NET 8)
export DOTNET_ROOT=$HOME/.bin/dotnet
case ":$PATH:" in
  *":$DOTNET_ROOT:"*) ;;
  *) PATH="$PATH:$DOTNET_ROOT" ;;
esac
case ":$PATH:" in
  *":$HOME/.bin:"*) ;;
  *) PATH="$PATH:$HOME/.bin" ;;
esac
export PATH' 'PMSS media stack installer'
[[ $DRY_RUN -eq 1 ]] || chmod 0640 "$HOME/.bashrc.custom" 2>/dev/null || true
echo ""

log_step "Configuring Servarr authentication..."
if [[ $DRY_RUN -eq 0 ]]; then
	servarr_auth_seed "radarr" "Radarr" "Radarr.dll" "$RADARR_PORT" "v3" "$RADARR_PASSWORD" "--nobrowser" || {
		log_err "Radarr auth seeding failed; not starting media stack"
		exit 1
	}
	servarr_auth_seed "prowlarr" "Prowlarr" "Prowlarr.dll" "$PROWLARR_PORT" "v1" "$PROWLARR_PASSWORD" "--nobrowser" || {
		log_err "Prowlarr auth seeding failed; not starting media stack"
		exit 1
	}
	servarr_auth_seed "sonarr" "Sonarr" "Sonarr.dll" "$SONARR_PORT" "v3" "$SONARR_PASSWORD" || {
		log_err "Sonarr auth seeding failed; not starting media stack"
		exit 1
	}
else
	log_info "[dry-run] would seed Radarr/Sonarr/Prowlarr Forms auth on temporary loopback ports"
fi
echo ""

if [[ "$JELLYFIN_INSTALL_ENABLED" -eq 1 ]]; then
	# Install Jellyfin (URL, extract, no chmod)
	app="jellyfin"
	log_step "Installing ${app^^}..."
	installdir="$HOME/.bin"
	datadir="$JELLYFIN_DATA_DIR"
	configdir="$JELLYFIN_CONFIG_DIR"
	logdir="$JELLYFIN_LOG_DIR"
	managed_install_path_reset "$installdir/${app}"
	[[ $DRY_RUN -eq 1 ]] || cd "$installdir"
	echo "Downloading...${app^^}"
	fetch_verified_archive "$JELLYFIN_URL" "${app}.tar.gz" "Jellyfin" "${JF_FILENAME:-override}"
	if [[ $DRY_RUN -eq 0 ]]; then
		mkdir -p "${app}"
	else
		log_info "[dry-run] would create $installdir/${app}"
	fi
	extract_tgz "${app}.tar.gz" "${app}" 1
	jellyfin_sqlite_apply
	# Preserve the working config until the new build is ready to configure.
	if [[ "$JELLYFIN_CONFIG_RESET" -eq 1 ]]; then
		jellyfin_config_dir_reset
	fi
	if [[ $DRY_RUN -eq 0 ]]; then
		mkdir -p "$datadir" "$logdir" "$configdir"
	else
		log_info "[dry-run] would create $datadir, $logdir and $configdir"
	fi
	[[ $DRY_RUN -eq 1 ]] || chmod 700 "$HOME/.config/jellyfin"
	[[ $DRY_RUN -eq 1 ]] || echo "${app^^} Installed"

	# Configure Jellyfin BEFORE first start (security: prevents 0.0.0.0 binding)
	echo "Configuring ${app^^}"
	if [[ $DRY_RUN -eq 0 ]]; then
		if [ ! -f "$configdir/network.xml" ]; then
			cat <<EOF >"$configdir/network.xml"
<?xml version="1.0" encoding="utf-8"?>
<NetworkConfiguration xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <EnableUPnP>false</EnableUPnP>
  <PublicHttpPort>$JELLYFIN_PORT</PublicHttpPort>
  <UPnPCreateHttpPortMap>false</UPnPCreateHttpPortMap>
  <UDPPortRange />
  <EnableIPV6>false</EnableIPV6>
  <EnableIPV4>true</EnableIPV4>
  <EnableSSDPTracing>false</EnableSSDPTracing>
  <SSDPTracingFilter />
  <UDPSendCount>2</UDPSendCount>
  <UDPSendDelay>100</UDPSendDelay>
  <IgnoreVirtualInterfaces>true</IgnoreVirtualInterfaces>
  <VirtualInterfaceNames>vEthernet*</VirtualInterfaceNames>
  <GatewayMonitorPeriod>60</GatewayMonitorPeriod>
  <TrustAllIP6Interfaces>false</TrustAllIP6Interfaces>
  <HDHomerunPortRange />
  <PublishedServerUriBySubnet />
  <AutoDiscoveryTracing>false</AutoDiscoveryTracing>
  <AutoDiscovery>false</AutoDiscovery>
  <PublicHttpsPort>8920</PublicHttpsPort>
  <InternalHttpPort>$JELLYFIN_PORT</InternalHttpPort>
  <HttpsPortNumber>8920</HttpsPortNumber>
  <EnableHttps>false</EnableHttps>
  <CertificatePath />
  <CertificatePassword />
  <EnableRemoteAccess>false</EnableRemoteAccess>
  <BaseUrl />
  <LocalNetworkSubnets />
  <LocalNetworkAddresses>
    <string>127.0.0.1</string>
  </LocalNetworkAddresses>
  <RequireHttps>false</RequireHttps>
  <RemoteIPFilter />
  <IsRemoteIPFilterBlacklist>false</IsRemoteIPFilterBlacklist>
  <KnownProxies />
</NetworkConfiguration>
EOF
		fi
		sed -i -E "s|(<PublicHttpPort>)[^<]*(</PublicHttpPort>)|\1$JELLYFIN_PORT\2|g" "$configdir/network.xml"
		sed -i -E "s|(<InternalHttpPort>)[^<]*(</InternalHttpPort>)|\1$JELLYFIN_PORT\2|g" "$configdir/network.xml"
		sed -i -E "s|(<EnableRemoteAccess>)[^<]*(</EnableRemoteAccess>)|\1false\2|g" "$configdir/network.xml"
		sed -i -E "s|<BaseUrl />|<BaseUrl></BaseUrl>|g" "$configdir/network.xml"
		sed -i -E "s|(<BaseUrl>)[^<]*(</BaseUrl>)|\1${MEDIA_STACK_APP_BASE}/${app}\2|g" "$configdir/network.xml"
		syscfg="$configdir/system.xml"
		if [ ! -f "$syscfg" ]; then
			cat >"$syscfg" <<SYSXML
<?xml version="1.0" encoding="utf-8"?>
<ServerConfiguration xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
SYSXML
			echo "</ServerConfiguration>" >>"$syscfg"
		fi
		jellyfin_xml_tag_set "$syscfg" ServerConfiguration BaseUrl "${MEDIA_STACK_APP_BASE}/${app}"
		jellyfin_encoding_ffmpeg_set
	else
		log_info "[dry-run] would configure ${app^^} (port=${JELLYFIN_PORT}, url_base=${MEDIA_STACK_APP_BASE}/${app})"
		if [[ -n "$OVR_JELLYFIN_FFMPEG" ]]; then
			log_info "[dry-run] would set Jellyfin EncoderAppPath to '$OVR_JELLYFIN_FFMPEG' in $configdir/encoding.xml"
		fi
	fi
	echo "${app^^} configured"

	if [[ $DRY_RUN -eq 0 ]] && [[ -f "$HOME/.bin/jellyfin/jellyfin.dll" ]]; then
		log_info "Creating Jellyfin admin account locally..."
		if ! jellyfin_auth_seed "$JELLYFIN_PASSWORD" "$JELLYFIN_PORT"; then
			log_err "Jellyfin auth seeding failed; not starting media stack"
			exit 1
		fi
	fi
else
	log_warn "Skipping Jellyfin install; $JELLYFIN_SKIP_REASON"
fi
echo ""

# Aliases (Sonarr fix, PATH added above)
# Refresh only the managed blocks this run re-appends, keeping skipped Jellyfin intact.
media_stack_alias_blocks="media"
if [[ "$JELLYFIN_INSTALL_ENABLED" -eq 1 ]]; then
	media_stack_alias_blocks+=" jellyfin"
fi
bashrc_custom_media_stack_blocks_strip "$media_stack_alias_blocks"
# shellcheck disable=SC2016
if [[ "$JELLYFIN_INSTALL_ENABLED" -eq 1 ]]; then
	jellyfin_alias_legacy='alias jellyfin='\''tmux new-session -d -s "jellyfin" "export DOTNET_ROOT=\"$HOME/.bin/dotnet\"; export JELLYFIN_CONFIG_DIR=\"$HOME/.config/jellyfin/config\"; export JELLYFIN_DATA_DIR=\"$HOME/.config/jellyfin/data\"; export JELLYFIN_LOG_DIR=\"$HOME/.config/jellyfin/log\"; ionice -c 2 -n 4 nice -n 19 \"$HOME/.bin/dotnet/dotnet\" \"$HOME/.bin/jellyfin/jellyfin.dll\""'\'''
	# Capture the same validated port as installation, even before network.xml exists.
	jellyfin_alias_bind='; export ASPNETCORE_URLS=\"http://127.0.0.1:'"$JELLYFIN_PORT"'\"'
	jellyfin_alias_previous="${jellyfin_alias_legacy/; ionice/${jellyfin_alias_bind}; ionice}"
	# .NET uses TMPDIR for trickplay and child processes; keep scratch inside the account quota.
	jellyfin_alias_tmp='; export TMPDIR=\"$HOME/.config/jellyfin/data/tmp\"; mkdir -p \"$HOME/.config/jellyfin/data/tmp\" && ionice'
	jellyfin_alias="${jellyfin_alias_previous/; ionice/"$jellyfin_alias_tmp"}"
	# Also upgrade exact shipped aliases outside marked blocks; unmarked custom aliases stay intact.
	if [[ $DRY_RUN -eq 0 && -f "$HOME/.bashrc.custom" && ! -L "$HOME/.bashrc.custom" ]]; then
		while IFS=: read -r line_number _; do
			sed -i "${line_number}c\\${jellyfin_alias//\\/\\\\}" "$HOME/.bashrc.custom"
		done < <(grep -nFx -e "$jellyfin_alias_legacy" -e "${jellyfin_alias_legacy/ionice -c 2 -n 4/ionice -c 3}" -e "$jellyfin_alias_previous" "$HOME/.bashrc.custom" || true)
	fi
	append_to_bashrc_custom_if_missing "# PMSS Jellyfin alias (updated Nov 2025)
${jellyfin_alias}
" 'alias jellyfin='
fi

# shellcheck disable=SC2016
append_to_bashrc_custom_if_missing '# PMSS Media stack aliases (updated Nov 2025)
alias autobrr='\''tmux new-session -d -s "autobrr" "AUTOBRR__HOST=127.0.0.1 AUTOBRR__BASE_URL=/user-$(id -un)/apps/autobrr/ AUTOBRR__BASE_URL_MODE_LEGACY=false \"$HOME/.bin/autobrr/autobrr\" --config=\"$HOME/.config/autobrr\" 2>&1 | tee -a \"$HOME/.config/autobrr/autobrr.log\""'\''
alias sonarr='\''tmux new-session -d -s "sonarr" "export DOTNET_ROOT=\"$HOME/.bin/dotnet\"; \"$HOME/.bin/dotnet/dotnet\" \"$HOME/.bin/Sonarr/Sonarr.dll\" --data=\"$HOME/.config/sonarr\""'\''
alias radarr='\''tmux new-session -d -s "radarr" "export DOTNET_ROOT=\"$HOME/.bin/dotnet\"; \"$HOME/.bin/dotnet/dotnet\" \"$HOME/.bin/Radarr/Radarr.dll\" --nobrowser --data=\"$HOME/.config/radarr\""'\''
alias prowlarr='\''tmux new-session -d -s "prowlarr" "export DOTNET_ROOT=\"$HOME/.bin/dotnet\"; \"$HOME/.bin/dotnet/dotnet\" \"$HOME/.bin/Prowlarr/Prowlarr.dll\" --nobrowser --data=\"$HOME/.config/prowlarr\""'\''

alias cloudplow='\''tmux new-session -d -s "cloudplow" ". $HOME/.bin/cloudplow/bin/activate && python3 $HOME/.bin/cloudplow/cloudplow/cloudplow.py run --config=$HOME/.config/cloudplow/config.json --loglevel=DEBUG --cachefile=$HOME/.config/cloudplow/cache.db --logfile=$HOME/.config/cloudplow/cloudplow.log"'\''
alias sabnzbd='\''tmux new-session -d -s "sabnzbd" ". $HOME/.bin/sabnzbd/bin/activate && nice -n 19 python3 $HOME/.bin/sabnzbd/sabnzbd/SABnzbd.py -b 0 -f $HOME/.config/sabnzbd/sabnzbd.ini"'\''' 'PMSS Media stack aliases'

# Lighttpd config (use $HOSTNAME)
if [[ $DRY_RUN -eq 0 ]]; then
	prepare_lighttpd_media_stack_paths
	media_stack_autobrr_alias_converge
	# A skipped Jellyfin keeps its routes, so its base URL moves with them.
	if [[ "$JELLYFIN_INSTALL_ENABLED" -eq 0 ]] && media_stack_jellyfin_base_move && media_stack_session_owned jellyfin; then
		media_stack_session_kill_owned jellyfin
		START_APP=jellyfin media_stack_start_stopped || log_warn "Restart jellyfin to use its new address"
	fi
	lighttpd_media_stack_config_write "$HOME/.lighttpd/custom.d/media-stack.conf"
	chmod 640 "$HOME/.lighttpd/custom.d/media-stack.conf" 2>/dev/null || true
else
	log_info "[dry-run] would create lighttpd config at ~/.lighttpd/custom.d/media-stack.conf"
fi
set +u
# shellcheck disable=SC1091
source "$HOME/.bashrc" || true
set -u

echo ""
log_step "Starting applications"
if [[ $DRY_RUN -eq 0 ]]; then
	media_stack_credentials_file_write
	media_stack_start_apps
	media_stack_verify_sessions
	if [[ -r "$HOME/bin/mediaStackProwlarr.sh" ]]; then
		# shellcheck source=etc/skel/bin/mediaStackProwlarr.sh
		source "$HOME/bin/mediaStackProwlarr.sh"
		media_stack_prowlarr_seed || log_warn "Prowlarr application links could not be seeded; configure Settings > Apps manually"
	else
		log_warn "Prowlarr application links helper missing; update PMSS or configure Settings > Apps manually"
	fi
else
	log_info "[dry-run] would start tmux sessions: $(media_stack_sessions_label)"
	log_info "[dry-run] would add missing Prowlarr Radarr/Sonarr applications with full sync"
fi

echo ""
if [[ $DRY_RUN -eq 0 ]]; then
	media_stack_credentials_summary_print
	echo ""
fi
echo "Connect to running application use command 'tmux attach -t <app-name>'"
echo "e.g to attach to radarr 'tmux attach -t radarr'"
echo "Exit tmux session by pressing 'CTRL+b' then 'd'"
echo ""
echo "To start application manually use appname as command"
echo "e.g for SONARR use 'sonarr'"
echo ""
for app in radarr sonarr prowlarr sabnzbd autobrr; do
	echo "${app^^}-URL = https://${HOSTNAME}${MEDIA_STACK_APP_BASE}/${app}/"
done
echo "API-URL (for other apps and clients) = https://${HOSTNAME}${MEDIA_STACK_PUBLIC_BASE}/<app>/"
if [[ "$JELLYFIN_INSTALL_ENABLED" -eq 1 ]]; then
	echo "JELLYFIN-URL = https://${HOSTNAME}${MEDIA_STACK_APP_BASE}/jellyfin/web/"
	echo "JELLYFIN-LOCAL-URL = http://127.0.0.1:${JELLYFIN_PORT}"
	echo "JELLYFIN-MEDIA-PATH = $HOME/data"
	echo "JELLYFIN-LIBRARY-GUIDANCE = Jellyfin cannot list /home on PMSS; type the full path above into the folder field instead of selecting /home."
else
	echo "JELLYFIN-SKIPPED = $JELLYFIN_SKIP_REASON"
fi
echo "PUBLIC-IP (do not expose ports): ${PUBLIC_IP}"

echo ""
summary_jellyfin_port=""
summary_jellyfin_config=""
[[ "$JELLYFIN_INSTALL_ENABLED" -eq 1 ]] && summary_jellyfin_port=", Jellyfin=${JELLYFIN_PORT}" && summary_jellyfin_config=" | Jellyfin=$HOME/.config/jellyfin"
echo "Port summary: SABnzbd=${SABNZBD_PORT}, Radarr=${RADARR_PORT}, Sonarr=${SONARR_PORT}, Prowlarr=${PROWLARR_PORT}, Autobrr=${AUTOBRR_PORT}${summary_jellyfin_port}"
echo "Config dirs: SABnzbd=$HOME/.config/sabnzbd | Radarr=$HOME/.config/radarr | Sonarr=$HOME/.config/sonarr | Prowlarr=$HOME/.config/prowlarr | Autobrr=$HOME/.config/autobrr${summary_jellyfin_config} | Cloudplow=$HOME/.config/cloudplow"
echo "Tmux sessions running: $(media_stack_sessions_label)"

echo ""
echo "To kill all applications use 'tmux kill-server'"

echo ""
log_step "Restarting lighttpd"
if [[ $DRY_RUN -eq 0 ]]; then
	media_stack_lighttpd_restart
else
	log_info "[dry-run] would restart lighttpd/php-cgi"
fi

echo ""
echo "================== SECURITY WARNING =================="
if [[ "$JELLYFIN_INSTALL_ENABLED" -eq 1 ]]; then
	echo "Jellyfin admin auth was configured before the public proxy was restarted."
else
	echo "Jellyfin was skipped: $JELLYFIN_SKIP_REASON"
fi
echo "Open the apps in a browser at ${MEDIA_STACK_APP_BASE}/<app>/ (your panel login, then the app login)."
echo "API clients keep using ${MEDIA_STACK_PUBLIC_BASE}/<app>/, which has no proxy-level login."
echo "Use the app-level credentials in $MEDIA_STACK_CREDENTIALS_FILE."
echo "======================================================="
echo ""
echo "=== IMPORTANT WARNINGS ==="
echo "This script installs EXTRA FEATURES AS-IS. NO GUARANTEES OR SUPPORT FROM PULSED MEDIA."
echo "You MUST configure apps (e.g., add media libraries, indexers) and maintain updates."
echo "Add your own indexers in Prowlarr; compatible categories sync to its linked Radarr/Sonarr apps."
echo "All services bind to localhost. Other accounts on this server can reach localhost too, so keep every app's own login enabled."
echo "For security: Use VPN/HTTPS only; do not forward ports publicly. Monitor for conflicts with /opt installs."
echo "Report issues to support, but expect no hand-holding—DIY maintenance required."
echo "Enjoy responsibly!"
