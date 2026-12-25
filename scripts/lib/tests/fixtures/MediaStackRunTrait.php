<?php
namespace PMSS\Tests;

/**
 * Runs parts of etc/skel/install-media-stack.sh in a temporary home with stand-in commands, so tests check what the
 * installer does (files written, commands started, exit status) and not how its text reads. Needs $this->script.
 */
trait MediaStackRunTrait
{
    /** The installer text between two markers, to run as one step of the full run. */
    private function msSlice(string $from, string $to): string
    {
        $start = strpos($this->script, $from);
        $this->assertTrue($start !== false, 'installer step start not found: '.$from);
        $end = strpos($this->script, $to, $start);
        $this->assertTrue($end !== false, 'installer step end not found: '.$to);
        return substr($this->script, $start, $end - $start);
    }

    /** @return array{rc:int,output:string,home:string} the harness result; the script gets a temp HOME and quiet logging stand-ins */
    private function msRun(string $body, array $functions = [], string $home = ''): array
    {
        $home = $home !== '' ? $home : $this->pmssMakeTempDir('pmss-media-run-home-');
        $harness = $this->pmssMakeTempDir('pmss-media-run-').'/run.sh';
        $this->pmssWriteExecutableFile($harness, implode("\n", [
            '#!/usr/bin/env bash', 'set -euo pipefail',
            'HOME='.escapeshellarg($home).'; USERNAME=fixtur01; HOSTNAME=host.example.invalid; DRY_RUN=0; MEDIA_STACK_APP_BASE=/user-fixtur01/apps; MEDIA_STACK_PUBLIC_BASE=/public-fixtur01',
            'log_step() { :; }; log_info() { echo "INFO:$*"; }; log_ok() { echo "OK:$*"; }; log_warn() { echo "WARN:$*"; }; log_err() { echo "ERR:$*"; }',
            'nice() { shift 2; "$@"; }; ionice() { shift 4; "$@"; }',
            $functions === [] ? '' : $this->pmssExtractShellFunctions($this->script, $functions),
            $body, '',
        ]));
        $result = $this->pmssExecShellCommand(escapeshellarg($harness));
        return ['rc' => $result['rc'], 'output' => $result['output'], 'home' => $home];
    }

    /** The output lines that start with $prefix and a space or an equals sign, in order. */
    private function msLines(string $output, string $prefix): array
    {
        preg_match_all('/^'.preg_quote($prefix, '/').'[ =].*$/m', $output, $matches);
        return $matches[0];
    }

    /** A release-style archive holding $files (name => content), under one top directory unless $topDir is false. */
    private function msTarball(array $files, bool $topDir = true): string
    {
        $dir = $this->pmssMakeTempDir('pmss-media-run-archive-');
        $this->pmssWriteFiles($dir.'/src/top', $files);
        $archive = $dir.'/app.tar.gz';
        $result = $this->pmssExecShellCommand('tar -czf '.escapeshellarg($archive).' -C '.escapeshellarg($dir.'/src'.($topDir ? '' : '/top')).($topDir ? ' top' : ' .'));
        $this->assertSame(0, $result['rc'], $result['output']);
        return $archive;
    }

    /**
     * The Jellyfin install step (download, optional config reset, configure) with the download stood in by $archive
     * ('' = the download fails). $existing creates a Jellyfin config the customer already has. $overrides is shell text that
     * replaces installer functions (a stand-in for the SQLite swap, say) after the real ones are loaded.
     */
    private function msJellyfinStep(string $archive, bool $existing, int $reset, string $ffmpeg = '', string $overrides = ''): array
    {
        $home = $this->pmssMakeTempDir('pmss-media-run-home-');
        $this->pmssEnsureDir($home.'/.bin');
        if ($existing) {
            $this->pmssWriteFile($home.'/.config/jellyfin/config/network.xml', "<NetworkConfiguration><PublicHttpPort>8096</PublicHttpPort><InternalHttpPort>8096</InternalHttpPort><EnableRemoteAccess>true</EnableRemoteAccess></NetworkConfiguration>\n");
            $this->pmssWriteFile($home.'/.config/jellyfin/state.fixture', 'customer data');
        }
        $step = $this->msSlice("\t# Install Jellyfin (URL, extract, no chmod)", "\nelse\n\tlog_warn \"Skipping Jellyfin install;");
        $result = $this->msRun(implode("\n", [
            'JELLYFIN_CONFIG_DIR="$HOME/.config/jellyfin/config"; JELLYFIN_DATA_DIR="$HOME/.config/jellyfin/data"; JELLYFIN_LOG_DIR="$HOME/.config/jellyfin/log"',
            'JELLYFIN_PORT=22100; JELLYFIN_PASSWORD=fixture-login; JELLYFIN_CONFIG_RESET='.$reset.'; JELLYFIN_SQLITE_STAGE=; JELLYFIN_URL=https://example.invalid/jf.tar.gz; JF_FILENAME=jf.tar.gz',
            'OVR_JELLYFIN_FFMPEG='.escapeshellarg($ffmpeg),
            'fetch_verified_archive() { local src='.escapeshellarg($archive).'; [[ -n "$src" ]] || return 1; cp "$src" "$2"; }',
            'jellyfin_auth_seed() { grep -q "<EncoderAppPath>" "$JELLYFIN_CONFIG_DIR/encoding.xml" 2>/dev/null && echo encoder-set-before-seed; echo seeded; }',
            $overrides,
            $step,
        ]), ['media_stack_home_path_is_safe', 'managed_install_path_reset', 'extract_tgz', 'jellyfin_sqlite_apply',
            'jellyfin_config_dir_reset', 'xml_escape', 'sed_replacement_escape', 'jellyfin_xml_tag_set', 'jellyfin_encoding_ffmpeg_set'], $home);
        return $result;
    }

    /**
     * Every place the installer starts Jellyfin and Autobrr (first-start seed, start-all, secure-app), each run with tmux
     * stood in by a shell that runs the command. The app binaries print what they were given, so the output shows the
     * address, temp dir and environment each launch passed. $blockedTmp turns Jellyfin's temp dir path into a file.
     */
    private function msLaunchRun(bool $blockedTmp): array
    {
        $home = $this->pmssMakeTempDir('pmss-media-run-home-');
        $this->pmssWriteExecutableFile($home.'/stub/nice', "#!/usr/bin/env bash\nshift 2\nexec \"\$@\"\n");
        $this->pmssWriteExecutableFile($home.'/stub/ionice', "#!/usr/bin/env bash\nshift 4\nexec \"\$@\"\n");
        $this->pmssWriteExecutableFile($home.'/.bin/dotnet/dotnet', "#!/usr/bin/env bash\n[[ -d \"\${TMPDIR:-}\" ]] || { echo 'launch: TMPDIR missing'; exit 1; }\n"
            ."printf 'dotnet urls=%s tmp=%s\\n' \"\${ASPNETCORE_URLS:-}\" \"\$TMPDIR\"\n");
        $this->pmssWriteExecutableFile($home.'/.bin/autobrr/autobrr', "#!/usr/bin/env bash\nprintf 'autobrr host=%s port=%s base=%s legacy=%s args=%s\\n' \"\${AUTOBRR__HOST:-}\" "
            ."\"\${AUTOBRR__PORT:-}\" \"\${AUTOBRR__BASE_URL:-}\" \"\${AUTOBRR__BASE_URL_MODE_LEGACY:-}\" \"\$*\"\n");
        $this->pmssWriteExecutableFile($home.'/.bin/autobrr/autobrrctl', "#!/usr/bin/env bash\nexit 0\n");
        $this->pmssWriteFiles($home, ['.bin/jellyfin/jellyfin.dll' => 'dll', '.config/autobrr/config.toml' => "port = 23003\n",
            '.config/jellyfin/config/network.xml' => "<NetworkConfiguration>\n  <InternalHttpPort>22103</InternalHttpPort>\n</NetworkConfiguration>\n"]);
        $this->pmssEnsureDir($home.'/.config/jellyfin/log');
        if ($blockedTmp) {
            $this->pmssWriteFile($home.'/.config/jellyfin/data/tmp', 'blocked');
        }
        $run = $this->msRun(implode("\n", [
            'export PATH="$HOME/stub:$PATH"',
            'DOTNET_ROOT_PATH="$HOME/.bin/dotnet"; JELLYFIN_CONFIG_DIR="$HOME/.config/jellyfin/config"; JELLYFIN_DATA_DIR="$HOME/.config/jellyfin/data"; JELLYFIN_LOG_DIR="$HOME/.config/jellyfin/log"',
            'JELLYFIN_INSTALL_ENABLED=1; JELLYFIN_MIN_FFMPEG_VERSION=4.4; AUTOBRR_BASE_URL=/user-fixtur01/apps/autobrr/',
            'MEDIA_STACK_APP_START_WAIT=1; PMSS_MEDIA_STACK_SEED_PRIVATE=1; MEDIA_STACK_AUTH_USERNAME=fixtur01; OVR_JELLYFIN_FFMPEG=',
            'tmux() { /bin/bash -c "${@: -1}"; }',
            'media_stack_session_kill_owned() { :; }; media_stack_auth_seed_cleanup() { :; }; media_stack_wait_http_ok() { return 1; }; media_stack_log_has() { return 1; }',
            'media_stack_cloudplow_config_ensure() { return 1; }; media_stack_start_servarr_app() { :; }; media_stack_stop_app_for_auth() { :; }',
            'media_stack_credentials_password_for_app() { printf pw; }; pick_existing_or_reserved_port() { printf "%s" "$1"; }',
            'jellyfin_auth_seed secret 22101 || true',
            'autobrr_auth_seed "$HOME/.config/autobrr" secret 23001 || true',
            'JELLYFIN_PORT=22102; AUTOBRR_PORT=23002; media_stack_start_apps',
            'jellyfin_auth_seed() { grep -q "<EncoderAppPath>/opt/ffmpeg/ffmpeg</EncoderAppPath>" "$JELLYFIN_CONFIG_DIR/encoding.xml" && echo encoder-set-before-seed; return 0; }',
            'autobrr_auth_seed() { return 0; }; autobrr_configure() { :; }; OVR_JELLYFIN_FFMPEG=/opt/ffmpeg/ffmpeg',
            'media_stack_secure_jellyfin; media_stack_secure_autobrr',
        ]), ['media_stack_start_tmux_app', 'media_stack_start_apps', 'jellyfin_auth_seed', 'autobrr_auth_seed', 'media_stack_secure_jellyfin',
            'media_stack_secure_autobrr', 'media_stack_secure_marker_print', 'existing_port_from_xml_tag', 'existing_port_from_ini', 'xml_escape',
            'sed_replacement_escape', 'jellyfin_xml_tag_set', 'jellyfin_encoding_ffmpeg_set'], $home);
        return $run;
    }

    /**
     * Run installer functions with PATH holding only stand-ins for the listed download tools ('curl', 'wget'), which record their
     * command lines in $CALLS and answer from the exported $env values. `calls` prints the record.
     */
    private function msTools(array $tools, array $env, string $body, array $functions = []): array
    {
        $bin = $this->pmssMakeTempDir('pmss-media-tools-');
        $curl = "#!/bin/bash\necho \"curl \$*\" >> \"\$CALLS\"\ncase \"\$*\" in\n"
            ."  *-fsIL*) [[ \"\${HEAD_OK:-0}\" == 1 ]] || exit 22 ;;\n"
            ."  *\" -w \"*) printf '%s' \"\${BODY:-}\"; if [[ \"\${CURL_RC:-0}\" == 0 ]]; then printf '\\n200'; else printf '\\n000'; fi; exit \"\${CURL_RC:-0}\" ;;\n"
            ."  *) [[ \"\${GET_OK:-0}\" == 1 ]] || exit 22 ;;\nesac\nexit 0\n";
        $wget = "#!/bin/bash\necho \"wget \$*\" >> \"\$CALLS\"\ncase \"\$*\" in\n"
            ."  *--spider*) [[ \"\${SPIDER_OK:-0}\" == 1 ]] || exit 8 ;;\n"
            ."  *\"-nv -O -\"*) printf '%s' \"\${BODY:-}\"; exit \"\${WGET_RC:-0}\" ;;\n"
            ."  *) [[ \"\${WGET_GET_OK:-0}\" == 1 ]] || exit 8 ;;\nesac\nexit 0\n";
        foreach (array_intersect(['curl', 'wget'], $tools) as $tool) {
            $this->pmssWriteExecutableFile($bin.'/'.$tool, $tool === 'curl' ? $curl : $wget);
        }
        $exports = 'export CALLS='.escapeshellarg($bin.'.calls');
        foreach ($env as $name => $value) {
            $exports .= ' '.$name.'='.escapeshellarg((string) $value);
        }
        return $this->msRun(implode("\n", ['PATH='.escapeshellarg($bin), $exports,
            'calls() { [[ -f "$CALLS" ]] || return 0; local line; while IFS= read -r line; do printf "%s\n" "$line"; done <"$CALLS"; }', $body]), $functions);
    }

    /** The URL lines the installer prints at its end, with Jellyfin installed (1) or skipped (0); the run result. */
    private function msSummaryRun(int $jellyfin): array
    {
        $summary = $this->msSlice("for app in radarr sonarr prowlarr sabnzbd autobrr; do\n\techo \"\${app^^}-URL", 'echo "PUBLIC-IP');
        $run = $this->msRun('JELLYFIN_INSTALL_ENABLED='.$jellyfin.'; JELLYFIN_PORT=22100; JELLYFIN_SKIP_REASON="no ffmpeg"; PUBLIC_IP=203.0.113.9'."\n".$summary);
        $this->assertSame(0, $run['rc'], $run['output']);
        return $run;
    }
}
