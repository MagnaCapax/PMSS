<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/configureTorrentClients.php';

/** Memory-only lock lifetime coverage for etc/skel/www/configureTorrentClients.php. */
class QbittorrentSwitchLockCleanupSafetyTest extends TestCase
{
    public function testSwitchAndRollbackFaultsAlwaysAttemptUnlockThenClose(): void
    {
        $script = 'namespace QbittorrentSwitchCleanupFixture; require '.var_export(dirname(__DIR__, 2).'/testing/processFixture.php', true).';'.<<<'PHP'
use function PMSS\Testing\ProcessFixture\{caseStart, observe, operationCapture, pipeOpen, releaseThenObserve, resourcesClose};
function is_dir($path) { return true; }
function is_link($path) { return false; }
function readlink($path) { return false; }
function function_exists($name) { return true; }
function pmssConfigureTorrentClientLockOpen($dir, $client, $label) {
    observe('acquire');
    if ($GLOBALS['mode'] === 'busy') return [null, ['ok' => false, 'status' => 409]];
    return [$GLOBALS['handle'] = pipeOpen(0, 'lock'), null];
}
function pmssQbittorrentFrontendRefusalClear($home) { return observe('clear', $GLOBALS['mode'] !== 'refused'); }
function pmssConfigureFileRead($path, $limit) { return ''; }
function pmssConfigureTorrentClientMajorDowngrade($old, $new) { return $GLOBALS['mode'] === 'downgrade'; }
function pmssConfigureTorrentClientVersionLabel($version) { return $version; }
function pmssConfigureTorrentClientBackupRefusal($snapshot) { return ['ok' => false, 'status' => 503, 'message' => 'Fixture backup failed.']; }
function pmssConfigureFileWrite($path, $content) { return observe('write-'.pathinfo($path, PATHINFO_EXTENSION), true); }
function touch($path) { return observe('enable', true); }
function flock($handle, $operation) {
    if ($handle !== $GLOBALS['handle'] || $operation !== LOCK_UN) throw new \LogicException('Wrong lock');
    return observe('unlock', $GLOBALS['mode'] !== 'cleanup-false');
}
function fclose($handle) { return releaseThenObserve('close', $handle, $GLOBALS['mode'] !== 'cleanup-false'); }
PHP;
        $script .= \pmssTestingFunctionExport('pmssConfigureTorrentClientSwitchApply', 'QbittorrentSwitchCleanupFixture');
        $script .= <<<'PHP'
$success = ['acquire', 'clear', 'backup', 'stop', 'repoint', 'restore', 'start', 'write-lastRun',
    'write-lastgood', 'enable', 'write-notice', 'unlock', 'close'];
$recovery = ['acquire', 'clear', 'backup', 'stop', 'repoint', 'restore', 'start', 'stop-rollback',
    'repoint-rollback', 'restore-rollback', 'start-rollback', 'write-lastRun', 'write-notice', 'unlock', 'close'];
$cases = [['success', [], $success, 200], ['cleanup-false', [], $success, 200],
    ['recovery', [], $recovery, 503], ['busy', [], ['acquire'], 409],
    ['refused', [], ['acquire', 'clear', 'unlock', 'close'], 409],
    ['downgrade', [], ['acquire', 'clear', 'write-notice', 'unlock', 'close'], 409],
    ['backup-false', [], ['acquire', 'clear', 'backup', 'write-notice', 'unlock', 'close'], 503]];
foreach (['success' => $success, 'recovery' => $recovery] as $mode => $trace) {
    foreach ($trace as $index => $stage) {
        $expected = array_slice($trace, 0, $index + 1);
        if ($stage !== 'acquire' && $stage !== 'close') {
            if ($stage !== 'unlock') $expected[] = 'unlock';
            $expected[] = 'close';
        }
        $cases[] = [$mode, [$stage], $expected, null];
    }
    $cases[] = [$mode, ['backup', 'unlock', 'close'], ['acquire', 'clear', 'backup', 'unlock', 'close'], null];
}
$rows = [];
foreach ($cases as [$mode, $stages, $trace, $status]) foreach (['RuntimeException', 'Error'] as $kind) {
    caseStart($stages, $kind, ' fault');
    $GLOBALS['mode'] = $mode; $GLOBALS['handle'] = null;
    $counts = []; $ops = ['versions' => ['5.1.0' => []]];
    foreach (['backup', 'stop', 'repoint', 'restore', 'start'] as $name) {
        $ops[$name] = static function () use ($name, &$counts, $mode) {
            $count = $counts[$name] = ($counts[$name] ?? 0) + 1;
            if (!is_resource($GLOBALS['handle'])) throw new \LogicException('Premature lock close');
            $value = $name === 'backup' ? ['ok' => $mode !== 'backup-false']
                : !($mode === 'recovery' && $name === 'start' && $count === 1);
            return observe($name.($count > 1 ? '-rollback' : ''), $value);
        };
    }
    // Capture ownership before fixture teardown can hide a leaked stream.
    [$result, $caught, $live] = operationCapture(__NAMESPACE__.'\\pmssConfigureTorrentClientSwitchApply',
        ['/fixture/home', ['client' => 'qbittorrent', 'version' => '5.1.0'], $ops]);
    $expectedError = $stages === [] ? null : $GLOBALS['faults'][end($stages)];
    resourcesClose();
    $rows[] = [[$status, true, false, $trace], [$result['status'] ?? null, $caught === $expectedError, $live, $GLOBALS['events']]];
}
echo json_encode($rows);
PHP;
        $rows = $this->pmssRunInlinePhpJson($script);
        $this->assertSame(74, count($rows));
        foreach ($rows as $index => [$expected, $actual]) $this->assertSame($expected, $actual, 'case '.$index);
    }
}
