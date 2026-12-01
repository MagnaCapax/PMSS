<?php
/**
 * Certbot renewal log parsing tests.
 */

namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/certbotRenewal.php';

class CertbotRenewalLogTest extends TestCase
{
    public function testParsesSuccessSummary(): void
    {
        $log = implode("\n", [
            '2026-01-28 10:00:00,000:INFO:certbot.main:Starting renew',
            '2026-01-28 10:00:05,000:INFO:certbot.main:Congratulations, all renewals succeeded. The following certs have been renewed:',
            '2026-01-28 10:00:05,100:INFO:certbot.main:  /etc/letsencrypt/live/example/fullchain.pem (success)',
        ]);

        $summary = \pmssCertbotRenewalSummaryFromLog($log);
        $this->assertEquals('ok', $summary['status']);
        $this->assertTrue(is_int($summary['event_ts']) && $summary['event_ts'] > 0, 'Expected event_ts to be an int timestamp');
        $this->assertStringContainsString('all renewals succeeded', strtolower($summary['event']));
        $this->assertEquals('', $summary['error_excerpt']);
    }

    public function testParsesNoopSummary(): void
    {
        $log = implode("\n", [
            '2026-01-28 12:00:00,000:INFO:certbot.main:Starting renew',
            '2026-01-28 12:00:01,000:INFO:certbot.main:No renewals were attempted.',
        ]);

        $summary = \pmssCertbotRenewalSummaryFromLog($log);
        $this->assertEquals('noop', $summary['status']);
        $this->assertTrue(is_int($summary['event_ts']) && $summary['event_ts'] > 0, 'Expected event_ts to be an int timestamp');
    }

    public function testParsesFailureSummaryAndCapturesExcerpt(): void
    {
        $log = implode("\n", [
            '2026-01-28 14:00:00,000:INFO:certbot.main:Starting renew',
            '2026-01-28 14:00:01,000:ERROR:certbot.renewal:All renewals failed. The following certs could not be renewed:',
            '  /etc/letsencrypt/live/example/fullchain.pem (failure)',
            '    some error detail line',
            '2026-01-28 14:00:02,000:INFO:certbot.main:Next run',
        ]);

        $summary = \pmssCertbotRenewalSummaryFromLog($log, 10);
        $this->assertEquals('fail', $summary['status']);
        $this->assertTrue(is_int($summary['event_ts']) && $summary['event_ts'] > 0, 'Expected event_ts to be an int timestamp');
        $this->assertStringContainsString('all renewals failed', strtolower($summary['event']));
        $this->assertStringContainsAndOmitsStrings(['/etc/letsencrypt/live/example/fullchain.pem', 'some error detail line'],
            ['Next run' => 'Excerpt should stop before the next timestamped entry'], $summary['error_excerpt']);
    }

    public function testLastMarkerWinsWhenMultipleRunsExist(): void
    {
        $log = implode("\n", [
            '2026-01-27 10:00:00,000:INFO:certbot.main:No renewals were attempted.',
            '2026-01-28 10:00:00,000:ERROR:certbot.renewal:All renewals failed. The following certs could not be renewed:',
        ]);

        $summary = \pmssCertbotRenewalSummaryFromLog($log);
        $this->assertEquals('fail', $summary['status']);
        $this->assertSame('ok', \pmssCertbotRenewalSummaryFromLog($log."\nAll renewals succeeded.\ntrailing noise")['status']);
        $this->assertSame('noop', \pmssCertbotRenewalSummaryFromLog($log."\nNo renewals were attempted.\n")['status']);
        $this->assertSame('fail', \pmssCertbotRenewalSummaryFromLog("Failed to renew certificate example\n")['status']);
        $this->assertSame('ok', \pmssCertbotRenewalSummaryFromLog("All renewals succeeded; some renewals have failed\n")['status']);
        $this->assertSame(['status' => 'fail', 'event_ts' => null, 'event' => 'All renewals failed.', 'error_excerpt' => '  All renewals failed.'],
            \pmssCertbotRenewalSummaryFromLog($log."\n  All renewals failed.  \n\n2026-01-29 00:00:00 next entry\n", 0));
    }

    public function testFileSummaryKeepsWholeAndTailReadResults(): void
    {
        $log = "All renewals failed.\nold detail\nNo renewals were attempted.\n";
        $path = $this->pmssWriteRelativeFile($this->pmssMakeTempDir('pmss-renewal-log-'), 'renewal.log', $log);
        foreach ([strlen($log) + 1, strlen($log), strlen($log) - 1, 30, 1] as $maxBytes) {
            $expected = \pmssCertbotRenewalSummaryFromLog(substr($log, -$maxBytes));
            $this->assertSame($expected, \pmssCertbotRenewalSummaryFromFile($path, $maxBytes));
        }
    }

    public function testUnknownWhenNoMarkersExist(): void
    {
        $log = implode("\n", [
            '2026-01-28 10:00:00,000:INFO:certbot.main:Starting something',
            '2026-01-28 10:00:01,000:INFO:certbot.main:Doing work',
        ]);

        $summary = \pmssCertbotRenewalSummaryFromLog($log);
        $this->assertEquals('unknown', $summary['status']);
        $this->assertTrue($summary['event_ts'] === null);
    }

    public function testWholeFileReadsStayBoundedWhenSizeFailsOrBecomesStale(): void
    {
        // Real fixture reads with only metadata and the read boundary intercepted.
        $script = 'namespace CertbotBoundedReadFixture; require_once '.var_export(dirname(__DIR__, 2).'/testing/filesystem.php', true).';'.<<<'PHP'
use function pmssTestingOperationCapture;
function filesize($path) {
    $GLOBALS['stats']++;
    return $GLOBALS['mode'] === 'stat-false' ? false : 1;
}
function file_get_contents($path, $includePath = false, $context = null, $offset = 0, $length = null) {
    $GLOBALS['reads'][] = [$includePath, $context, $offset, $length];
    if ($GLOBALS['mode'] === 'read-false') return false;
    if (strpos($GLOBALS['mode'], 'read-') === 0) throw $GLOBALS['failure'];
    if ($GLOBALS['mode'] === 'growth') {
        \file_put_contents($path, "All renewals failed.\n", FILE_APPEND);
    }
    return $length === null ? \file_get_contents($path) : \file_get_contents($path, false, null, $offset, $length);
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/certbotRenewal.php', 'CertbotBoundedReadFixture');
        $script .= <<<'PHP'
[$path, $GLOBALS['mode'], $budget] = json_decode(getenv('PMSS_TEST_CERTBOT_BOUND'), true);
$GLOBALS['stats'] = 0;
$GLOBALS['reads'] = [];
$GLOBALS['failure'] = $GLOBALS['mode'] === 'read-error'
    ? new \Error('read failed') : new \RuntimeException('read failed');
[$summary, $error] = pmssTestingOperationCapture(__NAMESPACE__.'\\pmssCertbotRenewalSummaryFromFile', [$path, $budget]);
$sameException = $error === $GLOBALS['failure'];
echo json_encode([$summary, $sameException, $GLOBALS['stats'], $GLOBALS['reads']]);
PHP;
        $path = $this->pmssMakeTempFile('pmss-certbot-bound-');
        $log = "No renewals were attempted.\n";
        foreach (['normal', 'growth', 'stat-false', 'read-false', 'read-exception', 'read-error'] as $mode) {
            $this->pmssWriteFile($path, $log.($mode === 'growth' ? '' : "All renewals failed.\n"));
            $throws = in_array($mode, ['read-exception', 'read-error'], true);
            $expected = $throws ? null : \pmssCertbotRenewalSummaryFromLog($mode === 'read-false' ? '' : $log);
            $this->assertSame([$expected, $throws, 1, [[false, null, 0, strlen($log)]]],
                $this->pmssRunInlinePhpJson($script, [
                    'PMSS_TEST_CERTBOT_BOUND' => json_encode([$path, $mode, strlen($log)]),
                ]));
        }
        // Invalid budgets must reach neither file-size nor data reads.
        foreach ([0, -1, PHP_INT_MIN] as $budget) {
            $this->assertSame([\pmssCertbotRenewalSummaryFromLog(''), false, 0, []],
                $this->pmssRunInlinePhpJson($script, [
                    'PMSS_TEST_CERTBOT_BOUND' => json_encode([$path, 'stat-false', $budget]),
                ]));
        }
    }

    public function testTailReadFailuresCloseStreamAndPreserveExceptions(): void
    {
        // Intercept only the failing boundaries; open, seek and close real temp files.
        $script = 'namespace CertbotTailFixture; require_once '.var_export(dirname(__DIR__, 2).'/testing/filesystem.php', true).';'.<<<'PHP'
use function pmssTestingOperationCapture;
function fseek($handle, $offset) {
    $GLOBALS['handle'] = $handle;
    if ($GLOBALS['mode'] === 'seek-false') return -1;
    if (strpos($GLOBALS['mode'], 'seek-') === 0) throw $GLOBALS['failure'];
    return \fseek($handle, $offset);
}
function stream_get_contents($handle, $length = -1) {
    $GLOBALS['length'] = $length;
    if ($GLOBALS['mode'] === 'read-false') return false;
    if (strpos($GLOBALS['mode'], 'read-') === 0) throw $GLOBALS['failure'];
    if ($GLOBALS['mode'] === 'growth') {
        \file_put_contents($GLOBALS['path'], "All renewals failed.\n", FILE_APPEND);
    }
    return \stream_get_contents($handle, $length);
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/certbotRenewal.php', 'CertbotTailFixture');
        $script .= <<<'PHP'
[$GLOBALS['path'], $GLOBALS['mode']] = json_decode(getenv('PMSS_TEST_CERTBOT_TAIL'), true);
$GLOBALS['failure'] = strpos($GLOBALS['mode'], 'error') !== false
    ? new \Error('injected failure') : new \RuntimeException('injected failure');
[$summary, $error] = pmssTestingOperationCapture(__NAMESPACE__.'\\pmssCertbotRenewalSummaryFromFile', [$GLOBALS['path'], 30]);
$sameException = $error === $GLOBALS['failure'];
echo json_encode([$summary, $sameException, !is_resource($GLOBALS['handle']), $GLOBALS['length'] ?? null]);
PHP;
        $path = $this->pmssMakeTempFile('pmss-certbot-tail-');
        $log = str_repeat("old log line\n", 10)."No renewals were attempted.\n";
        foreach (['normal', 'growth', 'seek-false', 'seek-exception', 'seek-error',
            'read-false', 'read-exception', 'read-error'] as $mode) {
            $this->pmssWriteFile($path, $log);
            $throws = strpos($mode, 'exception') !== false || strpos($mode, 'error') !== false;
            $expected = $throws ? null : \pmssCertbotRenewalSummaryFromLog(
                $mode === 'seek-false' || $mode === 'read-false' ? '' : substr($log, -30)
            );
            $this->assertSame([$expected, $throws, true, strpos($mode, 'seek-') === 0 ? null : 30],
                $this->pmssRunInlinePhpJson($script, ['PMSS_TEST_CERTBOT_TAIL' => json_encode([$path, $mode])]));
        }
    }
}
