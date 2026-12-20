<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once __DIR__.'/../fixtures/TerminateUserFlowTrait.php';

/** Lock removal decisions and audit bytes without touching account paths or services. */
class TerminationCleanupCharacterizationTest extends LibraryFixtureTestCase
{
    use TerminateUserFlowTrait;

    public function testRacedLingerCleanupPreservesLiveAccountsAndCompletionGuards(): void
    {
        $call = ['user1234', 'remove_stale_linger', '/var/lib/systemd/linger/user1234', false];
        $dryCall = $call;
        $dryCall[3] = true;
        $expected = [
            [true, false, [$call], '## Done. User termination verified.'],
            [false, true, [$call], '## Incomplete: linger_still_present'],
            [true, true, [$dryCall], '## Done. User termination flow completed (dry run).'],
            [false, true, [], '## Incomplete: account_still_present'],
            [true, false, [$call], '## Done. User termination verified.'],
        ];
        foreach (range(1, 5) as $unused) $expected[] = ['Refusing unsafe linger cleanup', []];
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('TerminationLingerFixture', 'scripts/lib/user/termination/completion.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/user/terminationCleanup.php'), true).';'.<<<'PHP'
function pmssUserAccountLookup($username) { return $GLOBALS['live'] ? ['uid' => 1000] : null; }
function pmssPathExistsOrLink($path) { return $path === '/var/lib/systemd/linger/user1234' && $GLOBALS['linger']; }
function pmssTerminateUserUnlinkPath($username, $phase, $path, $dryRun) {
    $GLOBALS['calls'][] = [$username, $phase, $path, $dryRun];
    if (!$dryRun && $GLOBALS['removeOk']) $GLOBALS['linger'] = false;
    return $GLOBALS['removeOk'];
}
PHP)
            .<<<'PHP'
$paths = ['home' => '/absent-home', 'user_backup' => '/absent-backup', 'user_backup_superseded' => '/absent-superseded'];
$purge = [];
foreach (array_keys($paths) as $label) {
    $purge['remove_'.$label.'_initial'] = $purge['clear_immutable_'.$label] = $purge['remove_'.$label.'_leftovers'] = 0;
}
PHP
            ."\n".FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([[false, false, true, true], [false, false, true, false], [false, true, true, true],
    [true, false, true, true], [false, false, false, true]] as [$live, $dry, $linger, $removeOk]) {
    $calls = [];
    $cleared = pmssTerminateUserClearLinger('user1234', $dry);
    $rows[] = [$cleared, $linger, $calls, pmssTerminateUserCompletion('user1234', $paths, $purge, $dry)['line']];
}
$live = false;
foreach (['', '../user1234', "user1234\0other", 'user1234/other', 'user1234;other'] as $invalid) {
    $calls = [];
    try { pmssTerminateUserClearLinger($invalid, false); $rows[] = 'accepted'; }
    catch (\InvalidArgumentException $error) { $rows[] = [$error->getMessage(), $calls]; }
}
PHP)));

        // The cleanup runs once, after the final removal steps and not in the initial account-only phase, including on a resumed run.
        foreach (['normal', 'resume'] as $scenario) {
            $flow = $this->pmssRunTerminateFlow(['--confirm', 'fixtur01'], $scenario);
            $this->assertSame(0, $flow['rc'], $flow['out']);
            $this->assertSame(1, count(array_filter($flow['events'], static function (array $event): bool { return $event[0] === 'linger'; })), $scenario);
            $this->assertTrue($this->pmssTerminateFlowPosition($flow, 'linger') > $this->pmssTerminateFlowPosition($flow, 'userdel_groupdel_final'), $scenario);
        }
    }

    public function testPortValidationRetainsExistingValuesAndWarningPayloads(): void
    {
        $events = [];
        foreach ([['unknown', '50'], ['scgi', '0'], ['scgi', '65536'], ['scgi', '1e3'], ['scgi', str_repeat('9', 100)]] as [$type, $raw]) {
            $events[] = ['terminate', 'cleanup_ports_config_invalid', 'user1234', 'WARN',
                'Invalid rTorrent '.($type === 'unknown' ? 'port type' : 'port').' in config; skipping port reservation cleanup',
                ['type' => $type, 'raw_port' => $raw]];
        }
        $this->assertSame([['scgi' => 4000, 'dht' => 65535, 'listen' => 1], $events], $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('TerminationPortsFixture', 'scripts/lib/user/termination/ports.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/user/terminationCleanup.php'), true).';'
            .'function pmssUserLifecycleContextLogStatusMessage(...$args) { $GLOBALS["events"][] = $args; }')
            .<<<'PHP'
$ports = ['scgi' => 4000]; $GLOBALS['events'] = [];
foreach ([['unknown', '50'], ['scgi', '0'], ['scgi', '65536'], ['scgi', '1e3'], ['scgi', str_repeat('9', 100)], ['dht', '65535'], ['listen', '1']] as [$type, $raw]) {
    pmssTerminateUserRtorrentPortRecord('user1234', $ports, $type, $raw);
}
echo json_encode([$ports, $GLOBALS['events']]);
PHP));
    }

    public function testRemovalDecisionAndAuditMatrix(): void
    {
        $event = static function (bool $ok, string $status, string $message, string $path): array {
            return [$ok, [['terminate', 'phase', 'user1234', $status, $message, ['path' => $path]]]];
        };
        $expected = [];
        foreach (['file', 'directory'] as $kind) {
            foreach ([true, false] as $dry) {
                $expected[] = $event(false, 'ERR', 'Refusing unsafe '.$kind.' path', "bad\0path");
                $expected[] = [true, []];
                $message = $kind === 'file' ? 'Removed file' : 'Removed empty directory';
                foreach (['scan-failed', 'nonempty', 'failed', 'present'] as $path) {
                    $expected[] = $kind === 'directory' && $path === 'scan-failed'
                        ? $event(false, 'ERR', 'Failed to read directory', $path)
                        : ($kind === 'directory' && $path === 'nonempty' ? [true, []]
                            : $event($dry || $path !== 'failed', $dry ? 'SKIP' : ($path === 'failed' ? 'ERR' : 'OK'),
                                $dry ? 'Dry run; '.$kind.' not removed' : ($path === 'failed' ? 'Failed to remove '.($kind === 'file' ? 'file' : 'empty directory') : $message), $path));
                }
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('TerminationCleanupFixture', 'scripts/lib/user/terminationCleanup.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/user/terminationCleanup.php'), true).';'.<<<'PHP'
$events = [];
function pmssUserLifecycleContextLogStatusMessage(...$args) { $GLOBALS['events'][] = $args; }
function pmssPathExistsOrLink($path) { return $path !== 'missing'; }
function is_dir($path) { return $path !== 'missing'; }
function pmssDirectoryEntriesRead($path) { return $path === 'scan-failed' ? false : ($path === 'nonempty' ? ['keep'] : []); }
function unlink($path) { return $path !== 'failed'; }
function rmdir($path) { return $path !== 'failed'; }
PHP
            , ['termination/filesystem.php'])
            .FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['pmssTerminateUserUnlinkPath', 'pmssTerminateUserRemoveEmptyDir'] as $operation) {
    $call = __NAMESPACE__.'\\'.$operation;
    foreach ([true, false] as $dry) {
        foreach (["bad\0path", 'missing', 'scan-failed', 'nonempty', 'failed', 'present'] as $path) {
            $GLOBALS['events'] = [];
            $rows[] = [$call('user1234', 'phase', $path, $dry), $GLOBALS['events']];
        }
    }
}
PHP)));
    }

    public function testIopsBudgetStateIsRemovedOnlyOnceTheNameIsUnassigned(): void
    {
        // A later account with the same name must not start with the old budget, marker or held cap (#1307 UC12).
        $root = $this->pmssMakeTempDir('pmss-iops-budget-term-', 0700);
        $paths = static function (bool $dry) use ($root): array {
            return array_map(static function (string $bucket) use ($root, $dry): array {
                return ['remove_iops_budget_state', $root.'/'.$bucket.'/user1234', $dry];
            }, ['iopsLimits', 'iopsLimitEnforced', 'iopsBudgetCap']);
        };
        $this->assertSame([[false, []], [true, $paths(false)], [true, $paths(true)], 'Refusing unsafe IOPS budget cleanup'],
            $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('TerminationBudgetFixture', 'scripts/lib/user/termination/completion.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/user/terminationCleanup.php'), true).';'
            .'function pmssUserAccountLookup($username) { return $GLOBALS[\'live\'] ? [\'uid\' => 1000] : null; }'
            .'function pmssTerminateUserUnlinkPath($u, $phase, $path, $dry) { $GLOBALS[\'calls\'][] = [$phase, $path, $dry]; return true; }')
            .FunctionObservationTestCase::pmssObservationRowsSource('foreach ([[true, false], [false, false], [false, true]] as [$live, $dry]) { $calls = [];'
            .' $rows[] = [pmssTerminateUserClearIopsBudgetState(\'user1234\', $dry, '.var_export($root, true).'), $calls]; }'
            .' try { pmssTerminateUserClearIopsBudgetState(\'../user1234\', false); } catch (\InvalidArgumentException $e) { $rows[] = $e->getMessage(); }')));
        // The termination flow clears it once the final removal steps have run, and in a dry run only reports it.
        foreach ([['--confirm', 'fixtur01'], ['--dry-run', '--confirm', 'fixtur01']] as $arguments) {
            $flow = $this->pmssRunTerminateFlow($arguments);
            $this->assertSame(0, $flow['rc'], $flow['out']);
            $this->assertSame(['iops_state', $arguments[0] === '--dry-run'], $flow['events'][$this->pmssTerminateFlowPosition($flow, 'iops_state')]);
            $this->assertTrue($this->pmssTerminateFlowPosition($flow, 'iops_state') > $this->pmssTerminateFlowPosition($flow, 'userdel_groupdel_final'));
        }
    }
}
