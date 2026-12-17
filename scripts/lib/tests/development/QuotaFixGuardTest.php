<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update/services/quota.php';

class QuotaFixGuardTest extends TestCase
{
    public function testQuotaCommandRunCapturesExitCodeAndOutput(): void
    {
        $result = \pmssQuotaCommandRun('quotaoff -av', self::pmssMakeCallbacks(['command' => ['rc' => 5, 'stdout' => "stdout\n", 'stderr' => "stderr\n"]])['command']);

        $this->assertFalse($result['ok']);
        $this->pmssAssertArraySubsetSame(['rc' => 5, 'output' => "stdout\nstderr\n"], $result);
    }

    public function testQuotaCommandRunRejectsEmptyCommands(): void
    {
        $result = \pmssQuotaCommandRun('   ', self::pmssMakeCallbacks(['command' => ['rc' => 0, 'stdout' => 'unexpected', 'stderr' => '']])['command']);

        $this->assertFalse($result['ok']);
        $this->pmssAssertArraySubsetSame(['rc' => 1, 'output' => ''], $result);
    }

    public function testQuotaCommandRunRejectsNulBeforeRunner(): void
    {
        foreach (["\0quotaoff -av", "quotaoff\0 -av", "quotaoff -av\0"] as $command) {
            $called = [];
            $result = \pmssQuotaCommandRun($command,
                self::pmssMakeCallbacks(['command' => ['rc' => 0, 'stdout' => 'unexpected', 'stderr' => '']], $called)['command']);

            $this->assertSame([], $called);
            $this->assertSame(['ok' => false, 'rc' => 1, 'output' => ''], $result);
        }
    }

    public function testQuotaFixQueryExitCodeDoesNotWarnButCriticalFailureStillDoes(): void
    {
        $logs = [];
        $exitCode = 0;

        [[$queryResult, $criticalResult], $output] = $this->pmssCaptureStdout(function () use (&$exitCode, &$logs): array {
            $queryResult = \pmssQuotaFixRunCommand(
                '[quotaFix] Verifying quota enforcement state:',
                'quotaon -ap',
                false,
                $exitCode,
                true,
                self::pmssMakeCallbacks(['command' => ['rc' => 2, 'stdout' => "quota state\n", 'stderr' => '']])['command'],
                $this->pmssMakeArrayLogger($logs)
            );
            $criticalResult = \pmssQuotaFixRunCommand(
                '[quotaFix] Re-enabling quotas',
                'quotaon -av',
                true,
                $exitCode,
                false,
                self::pmssMakeCallbacks(['command' => ['rc' => 5, 'stdout' => '', 'stderr' => "quotaon failed\n"]])['command'],
                $this->pmssMakeArrayLogger($logs)
            );
            return [$queryResult, $criticalResult];
        });

        $this->assertSame(2, $queryResult['rc']);
        $this->assertSame(5, $criticalResult['rc']);
        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString("quota state\nquotaon failed\n", $output);

        $this->pmssAssertMessagesContain($logs, '[quotaFix] WARNING: command failed (rc=5): quotaon -av');
        $this->assertFalse($this->pmssMessagesContain($logs, '[quotaFix] WARNING: command failed (rc=2): quotaon -ap'));
    }

    public function testHomeQuotaEnforcementWarnsOnlyOnDeclaredShortfall(): void
    {
        $cases = [
            ['usrjquota=aquota.user,grpjquota=aquota.group', 2, []],
            ['usrjquota=aquota.user,grpjquota=aquota.group', 0, ['[quotaFix] WARNING: /home declares 2 quota type(s) in fstab but 0 are on']],
            ['usrquota,grpquota', 1, ['[quotaFix] WARNING: /home declares 2 quota type(s) in fstab but 1 are on']],
            ['usrquota,usrjquota=aquota.user', 1, []],
            ['defaults', 0, []],
        ];
        foreach ($cases as [$options, $enabled, $expected]) {
            ['fstab' => $fstab] = $this->pmssMountFixtureCreate('pmss-quota-verify-', "UUID=abc /srv ext4 usrquota 0 0\nUUID=def /home ext4 {$options} 0 0\n");
            $commands = [];
            $logs = [];
            \pmssQuotaHomeEnforcementWarn(
                static function (string $command) use ($enabled, &$commands): array {
                    $commands[] = $command;
                    return ['rc' => $enabled, 'stdout' => '', 'stderr' => ''];
                },
                $this->pmssMakeArrayLogger($logs),
                $fstab
            );
            $this->assertSame($expected, $logs);
            $this->assertSame($options === 'defaults' ? [] : ['quotaon -p /home'], $commands);
        }
    }

    public function testHomeQuotaRecalculationNeededUnlessLastRunCompletedAndEveryTypeIsOn(): void
    {
        $cases = [
            ['usrjquota=aquota.user,grpjquota=aquota.group,jqfmt=vfsv1', 2, true, false],
            ['usrjquota=aquota.user,grpjquota=aquota.group,jqfmt=vfsv1', 2, false, true],
            ['usrjquota=aquota.user,grpjquota=aquota.group,jqfmt=vfsv1', 1, true, true],
            ['usrjquota=aquota.user,grpjquota=aquota.group,jqfmt=vfsv1', 0, true, true],
            ['usrquota', 1, true, false],
            ['defaults', 0, true, true],
        ];
        foreach ($cases as [$options, $enabled, $stamped, $expected]) {
            ['dir' => $dir, 'fstab' => $fstab] = $this->pmssMountFixtureCreate('pmss-quota-recalc-', "UUID=abc /srv ext4 usrquota 0 0\nUUID=def /home ext4 {$options} 0 0\n");
            $stamp = $dir.'/quota-recalculation.complete';
            if ($stamped) {
                $this->pmssWriteFile($stamp, "2026-10-22T00:00:00+00:00\n");
            }
            $commands = [];
            $logs = [];
            $needed = \pmssQuotaHomeRecalculationNeeded(
                static function (string $command) use ($enabled, &$commands): array {
                    $commands[] = $command;
                    return ['rc' => $enabled, 'stdout' => '', 'stderr' => ''];
                },
                $this->pmssMakeArrayLogger($logs),
                $fstab,
                $stamp
            );
            $label = $options.' with '.$enabled.' on, stamp '.($stamped ? 'present' : 'missing');
            $this->assertSame($expected, $needed, $label);
            $this->assertSame(!$stamped || $options === 'defaults' ? [] : ['quotaon -p /home'], $commands, $label);
            $this->assertSame([], $logs, $label);
        }

        ['dir' => $dir] = $this->pmssMountFixtureCreate('pmss-quota-recalc-', '');
        $this->pmssWriteFile($dir.'/stamp', "x\n");
        $logs = [];
        $this->assertTrue(\pmssQuotaHomeRecalculationNeeded(self::pmssMakeCallbacks(['command' => ['rc' => 2, 'stdout' => '', 'stderr' => '']])['command'], $this->pmssMakeArrayLogger($logs), $dir.'/missing/fstab', $dir.'/stamp'));
        $this->assertSame(1, count($logs));
    }

    /** Phase two decides whether usage needs recounting before the quota mount step remounts, and recounts only after it when it does. */
    public function testUpdateDecidesRecalculationBeforeRemountAndQuotaFixStampsOnlyAfterVerify(): void
    {
        // The statements of update-step2.php that decide, remount and recalculate, run with a recorder for each step.
        $source = $this->pmssReadRepoFile('scripts/util/update-step2.php');
        $this->assertSame(1, preg_match("~\n(\\\$pmssQuotaRecalculationNeeded = .*?\n)pmssRunProfiledCallableBatch\(\[\n    \['Installing pinned kernel'~s", $source, $match));
        $script = <<<'PHP'
namespace Step2QuotaFixture;
define('PMSS_UPDATE_STEP_CLASS_MUST_SUCCEED', 'must'); define('PMSS_UPDATE_STEP_CLASS_SOFT_FAIL', 'soft');
$GLOBALS['events'] = [];
function pmssQuotaHomeRecalculationNeeded() { $GLOBALS['events'][] = 'decide'; return getenv('FIXTURE_NEEDED') === '1'; }
function pmssRunProfiledCallableBatch(array $steps) { foreach ($steps as $step) $GLOBALS['events'][] = $step[0]; }
function runStep($label, $command) { $GLOBALS['events'][] = $label.': '.$command; }
function logmsg($message) { $GLOBALS['events'][] = 'log: '.substr($message, 0, 5); }
PHP;
        $script .= 'eval('.var_export('namespace Step2QuotaFixture;'.$match[1], true).'); echo json_encode($GLOBALS["events"]);';
        $run = function (string $needed) use ($script): array {
            return array_values(array_filter($this->pmssRunInlinePhpJson($script, ['FIXTURE_NEEDED' => $needed]), static function (string $event): bool {
                return in_array($event, ['decide', 'Configuring quota mounts'], true) || strpos($event, 'Recalculating') === 0 || strpos($event, 'log: [SKIP') === 0;
            }));
        };
        $this->assertSame(['decide', 'Configuring quota mounts', 'Recalculating quota integrity: php /scripts/util/quotaFix.php'], $run('1'));
        $this->assertSame(['decide', 'Configuring quota mounts', 'log: [SKIP'], $run('0'));
    }

    /**
     * Run scripts/util/quotaFix.php with the quota commands, the check-command policy and the stamp path replaced by recorders.
     *
     * @return array{rc:int,events:array,log:array,stamp:bool}
     */
    private function quotaFixScriptRun(array $failing, array $counts): array
    {
        $path = $this->pmssRepoPath('scripts/util/quotaFix.php');
        $source = str_replace('__DIR__', var_export(dirname($path), true), (string) file_get_contents($path));
        $stamp = $this->pmssMakeTempDir('pmss-quotafix-').'/quota-recalculation.complete';
        $this->pmssWriteFile($stamp, "stale\n");
        $script = <<<'PHP'
namespace QuotaFixFixture;
function requireRoot() {}
function usleep($microseconds) {}
function logMessage($message) { $GLOBALS['log'][] = $message; }
function pmssQuotaRecalculationStampPath() { return $GLOBALS['stamp']; }
function pmssQuotaFixRestoreArm() { return function () { $GLOBALS['events'][] = 'disarm'; }; }
function pmssRemoveStaleQuotaCheckFiles($home) { $GLOBALS['events'][] = 'clean:'.$home; }
function pmssQuotaFixCheckCommands($quotaOffOk) { return $quotaOffOk ? ['quotacheck -avugmn'] : []; }
function pmssQuotaHomeEnforcementWarn() { return $GLOBALS['counts']; }
function pmssQuotaFixRunCommand($label, $command, $critical, &$exitCode, $query = false) {
    $GLOBALS['events'][] = $command.(file_exists($GLOBALS['stamp']) ? ' [stamp present]' : '');
    $rc = $GLOBALS['failing'][$command] ?? 0;
    if ($rc !== 0 && $critical) $exitCode = 1;
    return ['ok' => $rc === 0, 'rc' => $rc, 'output' => ''];
}
PHP;
        $script .= '$GLOBALS["events"] = $GLOBALS["log"] = []; $GLOBALS["stamp"] = '.var_export($stamp, true).'; $GLOBALS["failing"] = '.var_export($failing, true)
            .'; $GLOBALS["counts"] = '.var_export($counts, true).';'
            .'register_shutdown_function(function () { echo "\n".json_encode([$GLOBALS["events"], $GLOBALS["log"], file_exists($GLOBALS["stamp"])]); });'
            .'eval('.var_export('namespace QuotaFixFixture;'.substr($source, strpos($source, '<?php') + 5), true).');';
        $result = $this->pmssExecInlinePhp($script);
        $lines = $result['lines'];
        [$events, $log, $stampExists] = $this->pmssDecodeJsonArray((string) end($lines), $result['output']);
        return ['rc' => $result['rc'], 'events' => $events, 'log' => $log, 'stamp' => $stampExists];
    }

    public function testQuotaFixStampsOnlyAfterEnforcementIsVerified(): void
    {
        $full = ['declared' => 2, 'enabled' => 2];
        // A clean run: stale stamp gone before quotaoff, checks and quotaon in order, verified, then stamped.
        $run = $this->quotaFixScriptRun([], $full);
        $this->assertSame(0, $run['rc'], implode("\n", $run['log']));
        $this->assertSame(['repquota -as', 'quotaoff -av', 'clean:/home', 'quotacheck -avugmn', 'quotaon -av', 'disarm', 'quotaon -ap', 'repquota -as [stamp present]'], $run['events'], 'The stamp is written after the verification and before the final report');
        $this->assertTrue($run['stamp'], 'A verified run leaves the completion stamp');
        // Quotas that fail to come back, or come back for fewer types than /home declares, leave no stamp.
        $run = $this->quotaFixScriptRun(['quotaon -av' => 5], $full);
        $this->assertSame([1, false], [$run['rc'], $run['stamp']]);
        $run = $this->quotaFixScriptRun([], ['declared' => 2, 'enabled' => 1]);
        $this->assertFalse($run['stamp'], 'Fewer enabled than declared quota types is not verified');
    }

    public function testQuotaFixSkipsQuotacheckWhenQuotaoffFails(): void
    {
        $run = $this->quotaFixScriptRun(['quotaoff -av' => 1], ['declared' => 2, 'enabled' => 2]);
        $this->assertSame(1, $run['rc']);
        $this->assertSame(['repquota -as', 'quotaoff -av', 'quotaon -av', 'disarm', 'quotaon -ap', 'repquota -as'], $run['events'], 'No cleanup or quotacheck runs, quotaon still does');
        $this->assertTrue(in_array('[quotaFix] WARNING: skipping quotacheck because quotaoff failed', $run['log'], true));
        $this->assertFalse($run['stamp']);
    }

    /** Run pmssQuotaFixCheckCommands against a fixture fstab, quota files and a stubbed quotaon -p. */
    private function quotaFixCheckCommandsRun(bool $quotaOffOk, string $options, array $state, array $files = []): array
    {
        ['dir' => $dir, 'fstab' => $fstab] = $this->pmssMountFixtureCreate('pmss-quota-check-', "UUID=abc /srv ext4 usrquota 0 0\nUUID=def /home ext4 {$options} 0 0\n");
        $this->pmssWriteFiles($dir, $files);
        $commands = [];
        $logs = [];
        $checks = \pmssQuotaFixCheckCommands($quotaOffOk, static function (string $command) use ($state, &$commands): array {
            $commands[] = $command;
            return $state;
        }, $this->pmssMakeArrayLogger($logs), $fstab, $dir);

        return ['checks' => $checks, 'commands' => $commands, 'logs' => $logs];
    }

    public function testQuotaFixCheckCommandsKeepTheNormalRecountAfterQuotaoffSucceeds(): void
    {
        $zero = ['aquota.user' => str_repeat("\0", 64), 'aquota.group' => str_repeat("\0", 64)];
        foreach (['usrjquota=aquota.user,grpjquota=aquota.group,jqfmt=vfsv1', 'defaults'] as $options) {
            $run = $this->quotaFixCheckCommandsRun(true, $options, ['rc' => 2, 'stdout' => '', 'stderr' => ''], $zero);
            $this->pmssAssertArraySubsetSame(['checks' => ['quotacheck -avugmn'], 'commands' => [], 'logs' => []], $run, $options.': ');
        }
    }

    public function testQuotaFixCheckCommandsRecoverHomeWhenQuotaoffFailsAndEveryDeclaredTypeIsOff(): void
    {
        $journaled = 'usrjquota=aquota.user,grpjquota=aquota.group,jqfmt=vfsv1';
        $off = ['rc' => 0, 'stdout' => "group quota on /home (/dev/md1) is off\nuser quota on /home (/dev/md1) is off\nproject quota on /home (/dev/md1) is off\n", 'stderr' => ''];
        $valid = ['user' => pack('VV', 0xd9c01f11, 1).str_repeat("\0", 56), 'group' => pack('VV', 0xd9c01927, 1).str_repeat("\0", 56)];
        $cases = [
            'both zero-filled' => [['aquota.user' => str_repeat("\0", 64), 'aquota.group' => str_repeat("\0", 64)], ['quotacheck -vumncb /home', 'quotacheck -vgmncb /home']],
            'both empty' => [['aquota.user' => '', 'aquota.group' => ''], ['quotacheck -vumncb /home', 'quotacheck -vgmncb /home']],
            'user zeroed, group readable' => [['aquota.user' => str_repeat("\0", 64), 'aquota.group' => $valid['group']], ['quotacheck -vumncb /home', 'quotacheck -vgmn /home']],
            'both readable' => [['aquota.user' => $valid['user'], 'aquota.group' => $valid['group']], ['quotacheck -vumn /home', 'quotacheck -vgmn /home']],
            'magics swapped' => [['aquota.user' => $valid['group'], 'aquota.group' => $valid['user']], ['quotacheck -vumncb /home', 'quotacheck -vgmncb /home']],
            'unknown version' => [['aquota.user' => pack('VV', 0xd9c01f11, 2), 'aquota.group' => pack('VV', 0xd9c01927, 0)], ['quotacheck -vumncb /home', 'quotacheck -vgmn /home']],
            'files missing' => [[], ['quotacheck -vumn /home', 'quotacheck -vgmn /home']],
        ];
        foreach ($cases as $label => [$files, $expected]) {
            $run = $this->quotaFixCheckCommandsRun(false, $journaled, $off, $files);
            $this->pmssAssertArraySubsetSame(['checks' => $expected, 'commands' => ['quotaon -p /home'], 'logs' => []], $run, $label.': ');
        }

        $userOnly = $this->quotaFixCheckCommandsRun(false, 'usrjquota=aquota.user,jqfmt=vfsv1', ['rc' => 0, 'stdout' => "user quota on /home (/dev/md1) is off\n", 'stderr' => ''], ['aquota.user' => str_repeat("\0", 8)]);
        $this->assertSame(['quotacheck -vumncb /home'], $userOnly['checks']);
    }

    public function testQuotaFixCheckCommandsSkipRecoveryUnlessEveryDeclaredTypeIsVerifiablyOff(): void
    {
        $journaled = 'usrjquota=aquota.user,grpjquota=aquota.group,jqfmt=vfsv1';
        $zero = ['aquota.user' => str_repeat("\0", 64), 'aquota.group' => str_repeat("\0", 64)];
        $cases = [
            'group still on' => [$journaled, ['rc' => 1, 'stdout' => "group quota on /home (/dev/md1) is on\nuser quota on /home (/dev/md1) is off\n", 'stderr' => '']],
            'both still on' => [$journaled, ['rc' => 2, 'stdout' => "group quota on /home (/dev/md1) is on\nuser quota on /home (/dev/md1) is on\n", 'stderr' => '']],
            'rc says off but no state lines' => [$journaled, ['rc' => 0, 'stdout' => '', 'stderr' => '']],
            'rc says off but group line missing' => [$journaled, ['rc' => 0, 'stdout' => "user quota on /home (/dev/md1) is off\n", 'stderr' => '']],
            'off lines for another mount' => [$journaled, ['rc' => 0, 'stdout' => "group quota on /srv (/dev/md2) is off\nuser quota on /srv (/dev/md2) is off\n", 'stderr' => '']],
            'off lines but non-zero rc' => [$journaled, ['rc' => 1, 'stdout' => "group quota on /home (/dev/md1) is off\nuser quota on /home (/dev/md1) is off\n", 'stderr' => "quotaon: error\n"]],
            'localized output' => [$journaled, ['rc' => 0, 'stdout' => "Benutzer Quota auf /home (/dev/md1) ist aus\n", 'stderr' => '']],
            'runner returned garbage' => [$journaled, ['stdout' => 'x']],
        ];
        foreach ($cases as $label => [$options, $state]) {
            $run = $this->quotaFixCheckCommandsRun(false, $options, $state, $zero);
            $this->pmssAssertArraySubsetSame(['checks' => [], 'commands' => ['quotaon -p /home']], $run, $label.': ');
        }

        $none = $this->quotaFixCheckCommandsRun(false, 'defaults', ['rc' => 0, 'stdout' => '', 'stderr' => ''], $zero);
        $this->pmssAssertArraySubsetSame(['checks' => [], 'commands' => []], $none);

        ['dir' => $dir] = $this->pmssMountFixtureCreate('pmss-quota-check-', '');
        $commands = [];
        $logs = [];
        $this->assertSame([], \pmssQuotaFixCheckCommands(false,
            self::pmssMakeCallbacks(['command' => ['rc' => 0, 'stdout' => "user quota on /home (/dev/md1) is off\n", 'stderr' => '']], $commands)['command'],
            $this->pmssMakeArrayLogger($logs), $dir.'/missing/fstab', $dir));
        $this->assertSame([], $commands);
        $this->assertSame(1, count($logs));
    }

    public function testQuotaFileHeaderInvalidOnlyForAnExistingFileQuotacheckRejects(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-quota-header-');
        $cases = [
            ['user', pack('VV', 0xd9c01f11, 1), false],
            ['user', pack('VV', 0xd9c01f11, 0), false],
            ['group', pack('VV', 0xd9c01927, 1).'tail', false],
            ['user', str_repeat("\0", 8), true],
            ['group', pack('VV', 0xd9c01f11, 1), true],
            ['user', pack('NN', 0xd9c01f11, 1), true],
            ['user', pack('VV', 0xd9c01f11, 2), true],
            ['user', pack('V', 0xd9c01f11), true],
            ['group', '', true],
            ['project', str_repeat("\0", 8), false],
        ];
        foreach ($cases as $index => [$type, $content, $expected]) {
            $path = $this->pmssWriteFile($dir.'/case'.$index, $content);
            $this->assertSame($expected, \pmssQuotaFileHeaderInvalid($path, $type), 'case '.$index);
        }
        $this->assertFalse(\pmssQuotaFileHeaderInvalid($dir.'/missing', 'user'));
        $this->assertFalse(\pmssQuotaFileHeaderInvalid($dir, 'user'));
    }

    public function testQuotaHeaderReadClosesStreamsAndPreservesThrowables(): void
    {
        // Isolate native read faults; no quota file or quota command is touched.
        $script = 'namespace QuotaHeaderStreamFixture; require_once '.var_export(dirname(__DIR__, 2).'/testing/filesystem.php', true).';'.<<<'PHP'
function is_file($path) { return $GLOBALS['fault'] !== 'missing'; }
function fopen($path, $mode) {
    $GLOBALS['events'][] = ['open', $mode];
    return $GLOBALS['fault'] === 'open-false' ? false : ($GLOBALS['stream'] = \pmssTestingMemoryStreamCreate());
}
function fread($handle, $length) {
    $GLOBALS['events'][] = ['read', $length];
    if ($GLOBALS['failure'] !== null) throw $GLOBALS['failure'];
    return $GLOBALS['fault'] === 'read-false' ? false : hex2bin($GLOBALS['header']);
}
function fclose($handle) {
    return \pmssTestingMemoryStreamClose($handle, $GLOBALS['events']);
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/quota/recovery.php', 'QuotaHeaderStreamFixture');
        $observe = <<<'PHP'
$results = [];
foreach ($cases as [$type, $header, $fault]) {
    $GLOBALS['fault'] = $fault;
    $GLOBALS['header'] = $header;
    $GLOBALS['failure'] = $fault === 'exception' ? new \RuntimeException('read failure')
        : ($fault === 'error' ? new \Error('read failure') : null);
    $GLOBALS['stream'] = null;
    $GLOBALS['events'] = [];
    [$result, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\pmssQuotaFileHeaderInvalid',
        ['/fixture/aquota.'.$type, $type]);
    $results[] = [$result, $caught !== null && $caught === $GLOBALS['failure'],
        is_resource($GLOBALS['stream']), $GLOBALS['events']];
}
echo json_encode($results);
PHP;
        // Keep the user/group v0/v1 decisions and all pre-open refusal paths.
        $cases = [
            ['user', '111fc0d900000000', 'ok', false],
            ['user', '111fc0d901000000', 'ok', false],
            ['group', '2719c0d900000000', 'ok', false],
            ['group', '2719c0d901000000', 'ok', false],
            ['group', '111fc0d901000000', 'ok', true],
            ['user', '111fc0d902000000', 'ok', true],
            ['user', '111fc0d9', 'ok', true],
            ['group', '', 'ok', true],
            ['user', '', 'read-false', false],
            ['user', '', 'exception', null],
            ['group', '', 'error', null],
            ['user', '', 'open-false', false],
            ['group', '', 'missing', false],
            ['project', '', 'ok', false],
        ];
        $rows = [];
        foreach ($cases as [$type, $header, $fault, $expected]) {
            $events = $type === 'project' || $fault === 'missing' ? [] : [['open', 'rb']];
            if ($events !== [] && $fault !== 'open-false') {
                $events[] = ['read', 8];
                $events[] = ['close'];
            }
            $rows[] = [$expected, in_array($fault, ['exception', 'error'], true), false, $events];
        }
        $this->assertSame($rows, $this->pmssRunInlinePhpJson($script.'$cases = '.var_export($cases, true).';'.$observe));
    }
}
