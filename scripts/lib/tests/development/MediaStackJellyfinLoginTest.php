<?php
/** Verify saved Jellyfin logins and request budgets in etc/skel/install-media-stack.sh. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class MediaStackJellyfinLoginTest extends TestCase
{
    public function testLoginIsSavedBeforeApplyingAndCompletionTimeoutKeepsPendingMarker(): void
    {
        $source = $this->pmssReadRepoFile('etc/skel/install-media-stack.sh');
        foreach (['success', 'save-failed', 'complete-timeout'] as $mode) {
            $home = $this->pmssMakeTempDir('pmss-jellyfin-login-');
            $this->pmssEnsureDir($home.'/tmp');
            $this->pmssWriteRelativeFile($home, 'config/system.xml', '<ServerConfiguration/>');
            $this->pmssWriteRelativeFile($home, 'trace', '');
            $shell = "#!/usr/bin/env bash\nset -euo pipefail\nexport HOME=".escapeshellarg($home)
                ."\nexport TMPDIR=\"\$HOME/tmp\"\nMODE=".escapeshellarg($mode)."\n"
                .$this->pmssExtractShellFunctions($source, ['media_stack_http_code', 'media_stack_json_escape',
                    'media_stack_auth_seed_cleanup', 'jellyfin_auth_payload_write', 'jellyfin_auth_seed'])."\n";
            $shell .= <<<'BASH'
PMSS_MEDIA_STACK_SEED_PRIVATE=1 MEDIA_STACK_AUTH_USERNAME=fixtur01 MEDIA_STACK_APP_START_WAIT=600
DOTNET_ROOT_PATH=/fixture/dotnet JELLYFIN_CONFIG_DIR="$HOME/config" JELLYFIN_LOG_DIR="$HOME" JELLYFIN_DATA_DIR="$HOME/data"
log_info() { :; }; log_ok() { :; }; log_err() { :; }
media_stack_session_kill_owned() { :; }; tmux() { :; }
media_stack_wait_http_ok() { :; }; jellyfin_startup_base_url() { echo "$1"; }
media_stack_credentials_app_write() {
    [[ "$MODE" != save-failed && "$*" == 'jellyfin fixtur01 fixture-secret' ]] || return 1
    echo saved >>"$HOME/trace"
}
curl() {
    local url='' target='' timeout='' method=GET
    while (($#)); do
        case "$1" in
        --max-time) timeout="$2"; shift 2 ;;
        -o) target="$2"; shift 2 ;;
        -X) method="$2"; shift 2 ;;
        -H|--config|--data-binary|-w) shift 2 ;;
        http:*) url="${1##*/}"; shift ;;
        *) shift ;;
        esac
    done
    echo "$method:$url:$timeout" >>"$HOME/trace"
    [[ "$timeout" == 90 ]] || return 1
    case "$url" in
    Complete) [[ "$MODE" != complete-timeout ]] || { printf 000; return 28; }; printf 204 ;;
    AuthenticateByName) printf '{"AccessToken":"fixturetoken"}' >"$target"; printf 200 ;;
    Users) printf '[{"Name":"fixtur01"}]' >"$target"; printf 200 ;;
    *) printf 204 ;;
    esac
}
if jellyfin_auth_seed fixture-secret 23000; then echo rc:0; else echo rc:1; fi
BASH;
            $this->assertSame($mode === 'success' ? 'rc:0' : 'rc:1', trim($this->pmssRunShellHarness($shell)));
            $trace = file_get_contents($home.'/trace');
            if ($mode === 'save-failed') $this->assertSame("GET:User:90\n", $trace);
            else $this->assertOrderedStrings(['GET:User:90', 'saved', 'POST:User:90', 'POST:Complete:90'], $trace);
            if ($mode === 'success') $this->assertStringContainsAllStrings(['POST:AuthenticateByName:90', 'GET:Users:90'], $trace);
            $marker = $home.'/config/.pmss-auth-seed-pending';
            $this->assertSame($mode === 'complete-timeout', file_exists($marker));
            if (file_exists($marker)) $this->assertSame(0600, fileperms($marker) & 0777);
            $this->assertSame([], glob($home.'/tmp/*'));
        }
    }

    public function testSkippingJellyfinRetainsOnlyRegularFileEntriesAndAllowsMissingEntries(): void
    {
        $source = $this->pmssReadRepoFile('etc/skel/install-media-stack.sh');
        $entries = "JELLYFIN_URL = https://fixture.invalid/jellyfin/\nJELLYFIN_USERNAME = fixtur01\nJELLYFIN_PASSWORD = fixture-secret\n";
        foreach (['existing', 'no-file', 'no-lines', 'symlink'] as $mode) {
            $home = $this->pmssMakeTempDir('pmss-jellyfin-preserve-');
            if ($mode === 'existing') $this->pmssWriteRelativeFile($home, 'credentials', $entries);
            if ($mode === 'no-lines') $this->pmssWriteRelativeFile($home, 'credentials', "# fixture\n");
            if ($mode === 'symlink') {
                $this->pmssWriteRelativeFile($home, 'original', $entries);
                symlink($home.'/original', $home.'/credentials');
            }
            $shell = "#!/usr/bin/env bash\nset -euo pipefail\nHOME=".escapeshellarg($home)."\n"
                .$this->pmssExtractShellFunction($source, 'media_stack_credentials_file_write')."\n"
                .'MEDIA_STACK_CREDENTIALS_FILE="$HOME/credentials" HOSTNAME=fixture.invalid USERNAME=fixtur01 MEDIA_STACK_APP_BASE=/user-fixtur01/apps JELLYFIN_INSTALL_ENABLED=0' ."\n"
                .'SABNZBD_AUTH_USERNAME=fixtur01 MEDIA_STACK_AUTH_USERNAME=fixtur01 SABNZBD_PASSWORD=fixture-secret RADARR_PASSWORD=fixture-secret' ."\n"
                .'SONARR_PASSWORD=fixture-secret PROWLARR_PASSWORD=fixture-secret AUTOBRR_PASSWORD=fixture-secret' ."\n"
                ."media_stack_credentials_file_write\necho written\n";
            $this->assertSame('written', trim($this->pmssRunShellHarness($shell)));
            $contents = file_get_contents($home.'/credentials');
            if ($mode === 'existing') $this->assertStringContainsString($entries, $contents);
            else $this->assertStringNotContainsString('JELLYFIN_', $contents);
            if ($mode === 'symlink') $this->assertSame($entries, file_get_contents($home.'/original'));
            $this->assertSame(0600, fileperms($home.'/credentials') & 0777);
        }
    }
}
