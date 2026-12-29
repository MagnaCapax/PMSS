<?php
/** Lock allocation and replacement outcomes with deterministic reservation and transaction boundaries. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once dirname(__DIR__, 2).'/portManager.php';

final class PortManagerCandidateTest extends FunctionObservationTestCase
{
    private function scenario(string $operation, ?int $preferred, array $state = []): array
    {
        $state += ['present' => true, 'current' => 24000, 'complete' => true, 'used' => [],
            'available' => true, 'write' => true, 'fallback' => 26000, 'lock' => true];
        $setup = 'require_once '.var_export($this->pmssRepoPath('scripts/lib/portManager.php'), true).';'
            .'$state = '.var_export($state, true).'; $events = []; $stderr = "";';
        // Intercept the external boundaries; the exported allocation and transaction bodies still run.
        $setup .= <<<'PHP'
function pmssPortManagerAssignmentContext($user, $service, &$status = null) {
    $GLOBALS['events'][] = 'context'; $status = 'ok';
    return ['dir' => '/fixture/ports', 'file' => '/fixture/ports/rclone-fixtur01', 'present' => $GLOBALS['state']['present']];
}
function pmssLockFileAcquire($path) {
    $GLOBALS['events'][] = 'lock';
    if (!$GLOBALS['state']['lock']) return false;
    if (isset($GLOBALS['state']['race'])
        && count(array_keys($GLOBALS['events'], 'lock', true)) === ($GLOBALS['state']['raceAt'] ?? 1)) {
        $GLOBALS['state'] = array_replace($GLOBALS['state'], $GLOBALS['state']['race']);
        unset($GLOBALS['state']['race']);
    }
    return 'fixture-lock';
}
function pmssLockHandleRelease($handle) { $GLOBALS['events'][] = 'unlock'; }
function pmssPortManagerReadAssignedPort($path) { $GLOBALS['events'][] = 'read'; return $GLOBALS['state']['current']; }
function pmssPortManagerUsedPorts($dir, $legacy, &$complete) {
    $GLOBALS['events'][] = 'scan';
    if (($GLOBALS['state']['fault'] ?? '') === 'scan') throw new \RuntimeException('scan fault');
    $complete = $GLOBALS['state']['complete']; return $GLOBALS['state']['used'];
}
function pmssPortManagerPortIsAvailable($port) { $GLOBALS['events'][] = ['probe', $port]; return $GLOBALS['state']['available']; }
function pmssPortManagerSelectAvailablePort($used) { $GLOBALS['events'][] = 'fallback'; return $GLOBALS['state']['fallback']; }
function pmssPortManagerWriteAssignedPort($dir, $file, $port) {
    $GLOBALS['events'][] = ['write', $port];
    if (($GLOBALS['state']['fault'] ?? '') === 'write') throw new \RuntimeException('write fault');
    if ($GLOBALS['state']['write']) $GLOBALS['state']['current'] = $port;
    return $GLOBALS['state']['write'];
}
function pmssPortManagerLog(...$args) { $GLOBALS['events'][] = $args; }
function fwrite($stream, $text) { $GLOBALS['stderr'] .= $text; return strlen($text); }
PHP;
        $source = $this->pmssObservationFunctionsFixture('PortManagerCandidateFixture', [
            'pmssPortManagerCandidateAssign', 'pmssPortManagerAssignServicePort', 'pmssPortManagerRequestServicePort',
            'pmssPortManagerAssignmentWithLock', 'pmssPortManagerCliFailure', 'pmssPortManagerFail',
        ], $setup, []);
        $source .= '$operation = '.var_export($operation, true).'; $preferred = '.var_export($preferred, true).';';
        return $this->pmssRunInlinePhpJson($source.<<<'PHP'
$status = null;
try {
if ($operation === 'assign') $port = pmssPortManagerAssignServicePort('fixtur01', 'rclone', $preferred, $status);
elseif ($operation === 'request') $port = pmssPortManagerRequestServicePort('fixtur01', 'rclone', $preferred);
else $port = pmssPortManagerCliFailure($operation, 'fixtur01', 'assign', 'rclone');
} catch (\Throwable $error) { $port = $error->getMessage(); }
echo json_encode([$port, $status, $state['current'], $events, $stderr]);
PHP);
    }

    /** A rejected fresh preference falls back once, then persists only the chosen candidate. */
    public function testFreshAssignmentsSharePreferredAndFallbackSelection(): void
    {
        foreach ([[25000, [], 25000], [null, [], 26000], [80, [], 26000],
            [25000, ['used' => [25000 => true]], 26000], [25000, ['available' => false], 26000]] as [$preferred, $state, $expected]) {
            $result = $this->scenario('assign', $preferred, $state + ['present' => false, 'current' => null]);
            $this->assertSame([$expected, 'assigned', $expected], array_slice($result, 0, 3));
            $this->assertSame([['write', $expected], 'unlock'], array_slice($result[3], -2));
        }
    }

    /** Replacement rejection must neither randomize nor rewrite the existing reservation. */
    public function testRejectedRequestsKeepTheCurrentReservationWithoutAFallbackOrWrite(): void
    {
        foreach ([[null, []], [80, []], [38001, []], [24000, []], [25000, ['used' => [25000 => true]]],
            [25000, ['available' => false]]] as [$preferred, $state]) {
            $result = $this->scenario('request', $preferred, $state);
            $this->assertSame([24000, null, 24000], array_slice($result, 0, 3));
            $this->assertFalse(in_array('fallback', $result[3], true));
            $this->assertSame([], array_values(array_filter($result[3], static function ($event): bool {
                return is_array($event) && $event[0] === 'write';
            })));
        }
    }

    /** The replacement transaction re-reads independently of the initial adoption. */
    public function testReplacementRechecksAndWritesInsideItsSecondTransaction(): void
    {
        $this->assertSame([25000, null, 25000, ['context', 'lock', 'context', 'read', 'unlock',
            'context', 'lock', 'context', 'read', 'scan', ['probe', 25000], ['write', 25000], 'unlock'], ''],
            $this->scenario('request', 25000));
        $result = $this->scenario('request', 25000, ['race' => ['current' => 25000]]);
        $this->assertSame([25000, null, 25000, ['context', 'lock', 'context', 'read', 'unlock'], ''], $result);
        $this->assertSame([25000, null, 25000, ['context', 'lock', 'context', 'read', 'unlock',
            'context', 'lock', 'context', 'read', 'unlock'], ''],
            $this->scenario('request', 25000, ['raceAt' => 2, 'race' => ['current' => 25000]]));
    }

    /** Failed evidence leaves the old value intact; an exhausted fresh allocation stays absent. */
    public function testFailedScansWritesLocksAndExhaustionKeepThePreviousValue(): void
    {
        foreach ([['complete' => false], ['write' => false]] as $failure) {
            $result = $this->scenario('request', 25000, $failure);
            $this->assertSame([null, null, 24000], array_slice($result, 0, 3));
            $this->assertSame('unlock', end($result[3]));
        }
        foreach ([['complete' => false, 'expected' => 'reservation_scan_failed'],
            ['fallback' => null, 'expected' => 'port_range_exhausted'], ['write' => false, 'expected' => 'write_failed'],
            ['lock' => false, 'expected' => 'lock_failed']] as $failure) {
            $this->assertSame([null, $failure['expected'], null], array_slice($this->scenario('assign', null,
                $failure + ['present' => false, 'current' => null]), 0, 3));
        }
    }

    /** Exceptions must leave the same number of released locks as acquired locks. */
    public function testCandidateFaultsReleaseTheirTransactionLocks(): void
    {
        foreach (['scan', 'write'] as $fault) {
            foreach (['assign' => 1, 'request' => 2] as $operation => $locks) {
                $result = $this->scenario($operation, 25000, ['fault' => $fault,
                    'present' => $operation === 'request', 'current' => $operation === 'request' ? 24000 : null]);
                $this->assertSame($fault.' fault', $result[0]);
                $this->assertSame($locks, count(array_keys($result[3], 'unlock', true)));
                $this->assertSame('unlock', end($result[3]));
            }
        }
    }

    /** Directory failures stay unaudited and unknown statuses retain the unsafe-path audit. */
    public function testCliFailuresRetainTheirMessagesAndAuditIdentity(): void
    {
        foreach (['port_dir_unavailable' => 'unable to initialize port directory', 'lock_failed' => 'unable to acquire port lock',
            'port_range_exhausted' => 'no free port available', 'write_failed' => 'failed to persist port assignment',
            'release_failed' => 'failed to release port', 'invalid_existing_assignment' => 'invalid stored port assignment',
            'reservation_scan_failed' => 'invalid stored port assignment'] as $status => $message) {
            $audit = $status === 'reservation_scan_failed' ? 'unsafe_assignment_path' : $status;
            $events = $status === 'port_dir_unavailable' ? [] : [['fixtur01', 'assign', 'rclone', null, 'ERR', $audit]];
            $this->assertSame([1, null, 24000, $events, 'Error: '.$message."\n"], $this->scenario($status, null));
        }
    }
}
