<?php
/** Verify progress and deadline budgets in etc/skel/install-media-stack.sh on the testing VM. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class MediaStackStartupWaitTest extends TestCase
{
    public function testBothWaitsKeepProgressFatalAndLegacyContracts(): void
    {
        $source = $this->pmssReadRepoFile('etc/skel/install-media-stack.sh');
        foreach (['key', 'http'] as $wait) {
            foreach (['growing' => '0:3', 'silent' => '1:2', 'ceiling' => '3:3',
                'omitted' => '0:3', 'fatal' => '2:0', 'legacy' => '1:2',
                'dead' => '2:0', 'ready' => '0:0', 'missing' => '1:2'] as $mode => $expected) {
                $home = $this->pmssMakeTempDir('pmss-startup-wait-');
                $shell = "#!/usr/bin/env bash\nset -euo pipefail\nHOME=".escapeshellarg($home)
                    ."\nMODE=".escapeshellarg($mode)."\nWAIT=".escapeshellarg($wait)."\n"
                    .$this->pmssExtractShellFunctions($source, ['servarr_seed_log_fatal',
                        'media_stack_wait_http_ok', 'servarr_api_key_curl_config_wait'])."\n";
                // SECONDS keeps counting wall-clock seconds after an assignment; as a plain variable the sleep stub alone drives it.
                $shell .= <<<'BASH'
unset SECONDS
SECONDS=0 TICKS=0
log_err() { :; }
printf history >"$HOME/log"
offset=7 log="$HOME/log" deadline=100
case "$MODE" in
fatal) printf 'Non-recoverable failure' >"$log"; offset=0; deadline=0 ;;
ceiling) deadline=3 ;;
legacy) log=''; deadline=0 ;;
omitted) deadline='' ;;
missing) log="$HOME/absent" ;;
esac
sleep() {
    TICKS=$((TICKS + 1)); SECONDS=$TICKS
    if [[ "$MODE" == ceiling || ( "$TICKS" == 1 && ( "$MODE" == growing || "$MODE" == omitted ) ) ]]; then
        printf x >>"$HOME/log"
    fi
}
probe() { [[ "$MODE" == ready || ( "$TICKS" -ge 3 && ( "$MODE" == growing || "$MODE" == omitted ) ) ]]; }
curl() { probe; }
servarr_api_key_curl_config_write() { probe; }
tmux() { [[ "$MODE" != dead ]]; }
rc=0
if [[ "$WAIT" == key ]]; then
    servarr_api_key_curl_config_wait config curl_config 2 seed "$log" "$offset" "$deadline" || rc=$?
else
    media_stack_wait_http_ok http://fixture.invalid 2 seed '' "$log" "$offset" "$deadline" || rc=$?
fi
printf '%s:%s' "$rc" "$TICKS"
BASH;
                $this->assertSame($expected, trim($this->pmssRunShellHarness($shell)), $wait.':'.$mode);
            }
        }
    }
}
