<?php
/** Verify Prowlarr installer wiring and fail-soft seeding with account-local HTTP stubs. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update.php';
require_once dirname(__DIR__, 2).'/update/users.php';
require_once __DIR__.'/../fixtures/MediaStackRunTrait.php';

class MediaStackProwlarrSeedTest extends TestCase
{
    use MediaStackRunTrait;

    /** @var string the installer text MediaStackRunTrait slices */
    private $script = '';

    /** After the applications are up and their sessions verified, the account's helper links Prowlarr; a dry run starts and seeds nothing. */
    public function testInstallerSeedsAfterStartupAndDeliversHelper(): void
    {
        $this->script = $this->pmssReadRepoFile('etc/skel/install-media-stack.sh');
        $block = $this->msSlice('log_step "Starting applications"', "\necho \"\"\nif [[ \$DRY_RUN -eq 0 ]]; then\n\tmedia_stack_credentials_summary_print");
        $stubs = 'media_stack_credentials_file_write() { echo step:credentials; }; media_stack_start_apps() { echo step:start; }; '
            .'media_stack_verify_sessions() { echo step:verify; }; media_stack_sessions_label() { echo sessions; }; ';
        $steps = static function (string $output): array {
            preg_match_all('/^step:.*$/m', $output, $matches);
            return $matches[0];
        };
        $homeWith = function (?string $helper): string {
            $home = $this->pmssMakeTempDir('pmss-prowlarr-install-home-');
            if ($helper !== null) $this->pmssWriteFile($home.'/bin/mediaStackProwlarr.sh', $helper);
            return $home;
        };

        $seeded = $this->msRun($stubs.$block, [], $homeWith('media_stack_prowlarr_seed() { echo step:seed; }'));
        $this->assertSame([0, ['step:credentials', 'step:start', 'step:verify', 'step:seed']], [$seeded['rc'], $steps($seeded['output'])], $seeded['output']);

        $failed = $this->msRun($stubs.$block, [], $homeWith('media_stack_prowlarr_seed() { return 1; }'));
        $this->assertSame(0, $failed['rc'], 'a failed seeding does not stop the installer');
        $this->assertStringContainsString('could not be seeded', $failed['output']);

        $missing = $this->msRun($stubs.$block, [], $homeWith(null));
        $this->assertSame([0, ['step:credentials', 'step:start', 'step:verify']], [$missing['rc'], $steps($missing['output'])], $missing['output']);
        $this->assertStringContainsString('helper missing', $missing['output']);

        $dry = $this->msRun('DRY_RUN=1; '.$stubs.$block, [], $homeWith('media_stack_prowlarr_seed() { echo step:seed; }'));
        $this->assertSame([0, []], [$dry['rc'], $steps($dry['output'])], 'a dry run starts and seeds nothing');
        $this->assertStringContainsString('[dry-run] would add missing Prowlarr', $dry['output']);
    }

    public function testSkeletonUpdateDeliversTheSeedHelperToTheAccount(): void
    {
        $root = $this->pmssMakeTempDir('pmss-prowlarr-skel-');
        $this->pmssWriteFile($root.'/skel/bin/mediaStackProwlarr.sh', $this->pmssReadRepoFile('etc/skel/bin/mediaStackProwlarr.sh'));
        $this->pmssWriteFile($root.'/skel/install-media-stack.sh', "#!/bin/bash\n");
        $this->pmssEnsureDir($root.'/home/fixtur01');
        $this->pmssTrackEnvOverrides(['PMSS_HOME_DIR' => $root.'/home', 'PMSS_SKEL_DIR' => $root.'/skel']);
        \pmssUserApplySkeletonFiles($this->pmssUserHomeContext($root.'/home', 'fixtur01'));
        $this->assertSame($this->pmssReadRepoFile('etc/skel/bin/mediaStackProwlarr.sh'), file_get_contents($root.'/home/fixtur01/bin/mediaStackProwlarr.sh'));
    }

    public function testBothLinksUsePrivateFilesAndLeaveNoWorkspaceOrLoggedKeys(): void
    {
        [$home, $output] = $this->seed();
        foreach (['Radarr', 'Sonarr'] as $app) {
            $this->assertTrue(file_exists($home.'/'.$app.'.json'));
            $this->assertStringContainsString("$app application added with full sync", $output);
        }
        $this->assertSame([], glob($home.'/tmp/*'));
        $this->assertStringNotContainsString(str_repeat('a', 32), $output.file_get_contents($home.'/argv'));
        $this->assertStringContainsString('rc:0', $output);
    }

    public function testUnavailableOrUnprotectedSiblingDoesNotPreventOtherLink(): void
    {
        foreach (['radarr-offline', 'radarr-missing', 'radarr-unprotected'] as $mode) {
            [$home, $output] = $this->seed($mode);
            $this->assertFalse(file_exists($home.'/Radarr.json'));
            $this->assertTrue(file_exists($home.'/Sonarr.json'));
            $this->assertStringContainsAllStrings(['Radarr link skipped', 'rc:0'], $output);
            $this->assertSame([], glob($home.'/tmp/*'));
        }
    }

    public function testExistingRenamedLinkIsPreservedAndMissingSiblingIsAdded(): void
    {
        [$home, $output] = $this->seed('existing');
        $this->assertFalse(file_exists($home.'/Radarr.json'));
        $this->assertTrue(file_exists($home.'/Sonarr.json'));
        $this->assertStringContainsString('Radarr application already exists; preserving settings', $output);
    }

    public function testBadListingsAndUnavailableProwlarrNeverPostLinks(): void
    {
        foreach (['prowlarr-offline', 'list-failed', 'list-malformed', 'schema-failed'] as $mode) {
            [$home, $output] = $this->seed($mode);
            $this->assertFalse(file_exists($home.'/Radarr.json'));
            $this->assertFalse(file_exists($home.'/Sonarr.json'));
            $this->assertStringContainsString('rc:0', $output);
            $this->assertSame([], glob($home.'/tmp/*'));
        }
    }

    public function testRejectedAndUncertainSavesWarnWithoutRetryOrAbort(): void
    {
        foreach (['400', '401', '500', '000'] as $code) {
            [$home, $output] = $this->seed('fresh', $code);
            $this->assertSame(2, substr_count($output, "link not confirmed (HTTP $code)"));
            $this->assertSame(2, substr_count(file_get_contents($home.'/argv'), '-X POST'));
            $this->assertStringContainsString('rc:0', $output);
            $this->assertSame([], glob($home.'/tmp/*'));
        }
    }

    private function seed(string $mode = 'fresh', string $code = '201'): array
    {
        $home = $this->pmssMakeTempDir('pmss-prowlarr-seed-').'/fixtur01';
        foreach (['radarr', 'sonarr', 'prowlarr'] as $app) {
            $this->pmssWriteRelativeFile($home, '.config/'.$app.'/config.xml', '<Config><ApiKey>'.str_repeat('a', 32)
                .'</ApiKey><UrlBase>/public-fixtur01/'.$app.'</UrlBase><AuthenticationMethod>Forms</AuthenticationMethod>'
                .'<AuthenticationRequired>Enabled</AuthenticationRequired></Config>');
        }
        $this->pmssEnsureDir($home.'/tmp');
        if ($mode === 'radarr-missing') unlink($home.'/.config/radarr/config.xml');
        if ($mode === 'radarr-unprotected') file_put_contents($home.'/.config/radarr/config.xml', '<Config/>');
        $schema = [];
        foreach (['Radarr', 'Sonarr'] as $app) {
            $schema[] = ['implementation' => $app, 'configContract' => $app.'Settings', 'fields' => [
                ['name' => 'baseUrl'], ['name' => 'prowlarrUrl'], ['name' => 'apiKey']]];
        }
        $this->pmssWriteRelativeFile($home, 'schema', json_encode($schema));
        $source = $this->pmssReadRepoFile('etc/skel/install-media-stack.sh');
        $harness = "#!/usr/bin/env bash\nset -euo pipefail\nexport HOME=".escapeshellarg($home)
            .' TMPDIR='.escapeshellarg($home.'/tmp').' FIXTURE_MODE='.escapeshellarg($mode)
            .' FIXTURE_CODE='.escapeshellarg($code)."\nPROWLARR_PORT=23003 RADARR_PORT=23001 SONARR_PORT=23002 MEDIA_STACK_APP_START_WAIT=1\n"
            .$this->pmssExtractShellFunctions($source, ['servarr_api_key_curl_config_write',
                'servarr_config_auth_configured', 'servarr_host_config_url'])."\n"
            .$this->pmssReadRepoFile('etc/skel/bin/mediaStackProwlarr.sh')."\n";
        $harness .= <<<'BASH'
log_warn() { echo "$*"; }
log_info() { echo "$*"; }
log_ok() { echo "$*"; }
media_stack_wait_http_ok() {
    [[ $(stat -c %a "$4") == 600 ]] && grep -q 'noproxy = "\*"' "$4" || return 1
    case "$FIXTURE_MODE:$1" in prowlarr-offline:*|radarr-offline:*/radarr/*) return 1 ;; esac
}
curl() {
    local url='' output='' config=''
    while [[ $# -gt 0 ]]; do
        case "$1" in
        -o) output="$2"; shift 2 ;;
        --config) config="$2"; shift 2 ;;
        --max-time) shift 2 ;;
        -fsS) shift ;;
        *) url="$1"; shift ;;
        esac
    done
    [[ $(stat -c %a "$config") == 600 ]] || return 1
    case "$url" in
    */schema) [[ "$FIXTURE_MODE" != schema-failed ]] || return 1; cp "$HOME/schema" "$output" ;;
    */applications)
        [[ "$FIXTURE_MODE" != list-failed ]] || return 1
        case "$FIXTURE_MODE" in
        existing) echo '[{"implementation":"Radarr","name":"Custom films","syncLevel":"disabled"}]' >"$output" ;;
        list-malformed) echo '{}' >"$output" ;;
        *) echo '[]' >"$output" ;;
        esac ;;
    *) return 1 ;;
    esac
}
media_stack_http_code() {
    printf '%s\n' "$*" >>"$HOME/argv"
    local payload="${@: -3:1}" app
    [[ $(stat -c %a "${payload#@}") == 600 ]] || { printf 000; return; }
    app=$(php -r 'echo json_decode(file_get_contents($argv[1]))->implementation;' "${payload#@}")
    cp "${payload#@}" "$HOME/$app.json"
    printf '%s' "$FIXTURE_CODE"
}
if media_stack_prowlarr_seed; then echo rc:0; else echo rc:1; fi
BASH;
        return [$home, $this->pmssRunShellHarness($harness)];
    }
}
