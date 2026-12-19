<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';

class FstrimTimerTest extends TestCase
{
    public function testTimerStateMatrix(): void
    {
        // An isolated process supplies a logmsg spy before the runtime is loaded.
        $result = $this->pmssExecInlinePhp(
            'require_once '.var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';'.sprintf(<<<'PHP'
function logmsg(string $message): void { $GLOBALS['trimLogs'][] = $message; }
require_once %s;
putenv('PMSS_DRY_RUN=1');
PHP
            .FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['enabled', 'disabled', 'masked', '', 'not-found', null] as $state) {
    $GLOBALS['trimLogs'] = [];
    $GLOBALS['PMSS_PROFILE'] = [];
    pmssTestingStdoutCapture('pmssEnsureFstrimTimerForState', [$state, 'test']);
    $rows[$state === null ? 'null' : $state] = [
        'commands' => array_column($GLOBALS['PMSS_PROFILE'], 'command'),
        'descriptions' => array_column($GLOBALS['PMSS_PROFILE'], 'description'),
        'logs' => $GLOBALS['trimLogs'],
    ];
}
PHP), var_export(dirname(__DIR__, 2).'/update/services/systemd.php', true)), [], '2>&1');
        $this->assertSame(0, $result['rc']);
        $states = $this->pmssDecodeJsonArray($result['output'], $result['output']);

        $empty = ['commands' => [], 'descriptions' => [], 'logs' => []];
        $this->pmssAssertArraySubsetSame(['enabled' => $empty, 'null' => $empty, 'disabled' => [
            'commands' => [
                'systemctl enable --now fstrim.timer || true',
                'systemctl start --no-block fstrim.service || true',
            ],
            'descriptions' => [
                'Enabling weekly TRIM timer (test)',
                'Starting first TRIM run in the background (test)',
            ],
            'logs' => [],
        ], 'masked' => ['commands' => [], 'descriptions' => [], 'logs' => ['[INFO] fstrim.timer is masked by the operator; left as is']]], $states);
        $notShipped = ['commands' => [], 'descriptions' => [], 'logs' => ['[INFO] fstrim.timer is not shipped on this release; weekly TRIM skipped']];
        $this->pmssAssertArraySubsetSame(['' => $notShipped, 'not-found' => $notShipped], $states);
    }
}
