<?php
/** Verify CPU-gated SQLite staging and publication in etc/skel/install-media-stack.sh. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class MediaStackJellyfinSqliteTest extends TestCase
{
    public function testVerifiedLibraryReplacesOnlyJellyfinAndStagingIsCleaned(): void
    {
        foreach (['apply', 'apply-link'] as $mode) {
            [$home, $output] = $this->preflight($mode);
            $this->assertStringContainsAllStrings(['enabled:1', 'rc:0', 'Replaced Jellyfin SQLite'], $output);
            $this->assertSame('library fixture', file_get_contents($home.'/.bin/jellyfin/libe_sqlite3.so'));
            $this->assertStringContainsString('runtimes/linux-x64/native/libe_sqlite3.so', file_get_contents($home.'/trace'));
        }
    }

    public function testSuccessfulPreflightAndDeclinedResetLeaveExistingFilesAlone(): void
    {
        foreach (['success', 'decline', 'eof'] as $mode) {
            [$home, $output] = $this->preflight($mode);
            $this->assertStringContainsAllStrings(['Staged verified', $mode === 'eof' ? 'rc:3' : 'rc:0'], $output);
            $this->assertSame('old library', file_get_contents($home.'/.bin/jellyfin/libe_sqlite3.so'));
        }
    }

    public function testRenameFailureIsFatalBeforeAnySuccessMessage(): void
    {
        [$home, $output] = $this->preflight('rename-failure');
        $this->assertStringContainsString('rc:1', $output);
        $this->assertStringNotContainsString('Replaced Jellyfin SQLite', $output);
        $this->assertSame('old library', file_get_contents($home.'/.bin/jellyfin/libe_sqlite3.so'));
    }

    public function testOtherArchitecturesSse41AndDisabledJellyfinNeverDownload(): void
    {
        foreach (['arm64', 'armhf', 'sse4', 'disabled', 'dry-run'] as $mode) {
            [$home, $output] = $this->preflight($mode);
            $this->assertSame('', file_get_contents($home.'/trace'));
            $this->assertStringContainsString('rc:0', $output);
            $this->assertSame('old library', file_get_contents($home.'/.bin/jellyfin/libe_sqlite3.so'));
        }
    }

    public function testMissingToolsAndTransferOrExtractionFailureSkipOnlyJellyfin(): void
    {
        foreach (['missing-unzip', 'missing-sha256sum', 'download', 'extract'] as $mode) {
            [$home, $output] = $this->preflight($mode);
            $this->assertStringContainsAllStrings(['enabled:0', 'CPU lacks SSE4.1', 'rc:0'], $output);
            $this->assertSame('old library', file_get_contents($home.'/.bin/jellyfin/libe_sqlite3.so'));
        }
    }

    public function testBothHashMismatchesAreFatalAndPreserveExistingInstallation(): void
    {
        foreach (['package', 'library'] as $mode) {
            [$home, $output] = $this->preflight($mode);
            $this->assertStringContainsAllStrings([$mode.' CHECKSUM MISMATCH', 'rc:1'], $output);
            $this->assertStringNotContainsString('enabled:', $output);
            $this->assertSame('old library', file_get_contents($home.'/.bin/jellyfin/libe_sqlite3.so'));
            if ($mode === 'package') $this->assertStringNotContainsString('unzip', file_get_contents($home.'/trace'));
        }
    }

    public function testPreflightPrecedesPromptAndSwapPrecedesConfigResetAndAuth(): void
    {
        $source = $this->pmssReadRepoFile('etc/skel/install-media-stack.sh');
        $this->assertOrderedStrings(["\n\tjellyfin_sqlite_preflight\n", '# Safety check for existing Jellyfin config/data',
            'Stopping existing sessions...', 'fetch_verified_archive "$JELLYFIN_URL"',
            "extract_tgz \"\${app}.tar.gz\" \"\${app}\" 1\n\tjellyfin_sqlite_apply\n",
            "\n\t\tjellyfin_config_dir_reset\n", 'Creating Jellyfin admin account locally...'], $source);
        $this->assertStringContainsAllStrings([
            'b7e9e18df72c812df2c4769b6ab685de0447f8080f39c5a28ab11145d79a36f0',
            '4dc77b4c5c49be108470ada98911a5db7af9be23e923fdc2d00e2b93f55d70ac',
            'https://api.nuget.org/v3-flatcontainer/sqlitepclraw.lib.e_sqlite3/2.1.14/sqlitepclraw.lib.e_sqlite3.2.1.14.nupkg',
            'Skipping Jellyfin start; ${JELLYFIN_SKIP_REASON:-not selected for this run}',
            'Skipping Jellyfin install; $JELLYFIN_SKIP_REASON', 'JELLYFIN-SKIPPED = $JELLYFIN_SKIP_REASON',
            'Jellyfin was skipped: $JELLYFIN_SKIP_REASON',
        ], $source);
    }

    /** Exercise real hashing and renames with fixture bytes; CPU, transfer and unzip are local shims. */
    private function preflight(string $mode): array
    {
        $home = $this->pmssMakeTempDir('pmss-jellyfin-sqlite-').'/fixtur01';
        $this->pmssWriteRelativeFile($home, '.config/jellyfin/state', 'existing database');
        $this->pmssWriteRelativeFile($home, '.bin/jellyfin/libe_sqlite3.so', 'old library');
        $this->pmssWriteRelativeFile($home, '.bin/other-app/state', 'unrelated bytes');
        $this->pmssWriteRelativeFile($home, 'trace', '');
        $source = $this->pmssReadRepoFile('etc/skel/install-media-stack.sh');
        $functions = $this->pmssExtractShellFunctions($source,
            ['jellyfin_sqlite_preflight', 'jellyfin_sqlite_apply', 'checksum_summary']);
        // Substitute only the artifact pins so tiny fixtures exercise the real SHA256 guards.
        $functions = preg_replace('/(local package_hash=")[a-f0-9]{64}/', '${1}'.hash('sha256', 'package fixture'), $functions);
        $functions = preg_replace('/(local library_hash=")[a-f0-9]{64}/', '${1}'.hash('sha256', 'library fixture'), $functions);
        $shell = "#!/usr/bin/env bash\nset -euo pipefail\nexport HOME=".escapeshellarg($home)
            ."\nMODE=".escapeshellarg($mode)."\n".$functions."\n";
        $shell .= <<<'BASH'
(
ARCH=amd64 DRY_RUN=0 JELLYFIN_INSTALL_ENABLED=1 JELLYFIN_SQLITE_STAGE='' JELLYFIN_SKIP_REASON=''
CHECKSUMS_SKIPPED=()
trap checksum_summary EXIT
case "$MODE" in arm64|armhf) ARCH="$MODE" ;; disabled) JELLYFIN_INSTALL_ENABLED=0 ;; dry-run) DRY_RUN=1 ;; esac
grep() { [[ "$*" == '-qw sse4_1 /proc/cpuinfo' ]] || exit 91; [[ "$MODE" == sse4 ]]; }
command() { [[ "$*" != "-v ${MODE#missing-}" ]] || return 1; builtin command "$@"; }
fetch() {
    echo fetch >>"$HOME/trace"
    if [[ "$MODE" == package ]]; then printf corrupt; else printf 'package fixture'; fi >"$2"
    [[ "$MODE" != download ]]
}
unzip() {
    echo "unzip $*" >>"$HOME/trace"
    [[ "$MODE" != extract ]] || return 1
    if [[ "$MODE" == library ]]; then printf corrupt; else printf 'library fixture'; fi
}
log_info() { echo "$*"; }
log_ok() { echo "$*"; }
log_err() { echo "$*" >&2; }
log_warn() { echo "$*" >&2; }
jellyfin_sqlite_preflight
printf 'enabled:%s reason:%s\n' "$JELLYFIN_INSTALL_ENABLED" "$JELLYFIN_SKIP_REASON"
if [[ "$MODE" == apply-link ]]; then
    rm "$HOME/.bin/jellyfin/libe_sqlite3.so"
    ln -s "$HOME/.bin/other-app/state" "$HOME/.bin/jellyfin/libe_sqlite3.so"
fi
if [[ "$MODE" == rename-failure ]]; then mv() { return 1; }; fi
if [[ "$MODE" == apply || "$MODE" == apply-link || "$MODE" == rename-failure ]]; then jellyfin_sqlite_apply; fi
if [[ "$MODE" == dry-run || "$MODE" == sse4 ]]; then jellyfin_sqlite_apply; fi
if [[ "$MODE" == decline ]]; then JELLYFIN_INSTALL_ENABLED=0; fi
if [[ "$MODE" == eof ]]; then exit 3; fi
) && echo rc:0 || echo "rc:$?"
BASH;
        $output = $this->pmssRunShellHarness($shell);
        $this->assertSame([], glob($home.'/.jellyfin-sqlite.*'));
        $this->assertSame('existing database', file_get_contents($home.'/.config/jellyfin/state'));
        $this->assertSame('unrelated bytes', file_get_contents($home.'/.bin/other-app/state'));
        return [$home, $output];
    }
}
