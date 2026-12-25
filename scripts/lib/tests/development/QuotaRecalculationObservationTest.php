<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/EntrypointFixtureTestCase.php';
require_once __DIR__.'/../../quota/state.php';

class QuotaRecalculationObservationTest extends EntrypointFixtureTestCase
{
    /** A real temporary stamp and fstab; every host command is injected. */
    private function observe(string $options, $result, int $mounted = 0, bool $stamped = true, ?callable $duringProbe = null): array
    {
        ['dir' => $dir, 'fstab' => $fstab] = $this->pmssMountFixtureCreate('pmss-quota-observe-',
            "UUID=home /home ext4 {$options} 0 0\n");
        $stamp = $dir.'/stamp';
        if ($stamped) $this->pmssWriteFile($stamp, "completed\n");
        $commands = $logs = [];
        $runner = static function ($command) use ($result, $mounted, $duringProbe, $stamp, &$commands) {
            $commands[] = $command;
            if ($command === 'mountpoint -q /home') return ['rc' => $mounted, 'stdout' => '', 'stderr' => ''];
            if ($duringProbe !== null) $duringProbe($stamp);
            return $result;
        };
        $removed = \pmssQuotaHomeRecalculationInvalidate($runner, $this->pmssMakeArrayLogger($logs), $fstab, $stamp);
        clearstatcache(true, $stamp);
        // Returning enforcement to on must not erase the debt recorded by this observation.
        $needed = \pmssQuotaHomeRecalculationNeeded(static function () { return ['rc' => 2]; },
            $this->pmssMakeArrayLogger($logs), $fstab, $stamp);
        return [$removed, is_file($stamp), $commands, $logs, $needed, $stamp];
    }

    public function testOnlyAnObservedDeclaredShortfallInvalidatesAndSurvivesReturnToOn(): void
    {
        foreach ([['usrquota', 0], ['grpquota', 0], ['usrquota,grpquota', 0],
            ['usrjquota=aquota.user,grpjquota=aquota.group', 1]] as [$options, $rc]) {
            $run = $this->observe($options, ['rc' => $rc, 'stdout' => "user quota on /home (/dev/md1) is off\n", 'stderr' => '']);
            $this->assertSame([true, false, ['quotaon -p /home', 'mountpoint -q /home']], array_slice($run, 0, 3));
            $this->pmssAssertMessagesContain($run[3], 'next update will recount');
            $this->assertTrue($run[4], 'Re-enabled quota cannot restore an invalidated completion stamp');
        }
    }

    public function testHealthyHostsKeepStampAndUpdateSkip(): void
    {
        foreach ([['usrquota', 1], ['grpquota', 1], ['usrquota,grpquota', 2],
            ['usrquota,usrjquota=aquota.user', 1], ['usrquota,grpquota', 3]] as [$options, $rc]) {
            $run = $this->observe($options, ['rc' => $rc, 'stdout' => "user quota on /home (/dev/md1) is on\n", 'stderr' => '']);
            $this->assertSame([false, true], array_slice($run, 0, 2));
            $this->assertSame(['quotaon -p /home'], $run[2], 'Healthy counts need no mountpoint command');
            $this->assertSame([], $run[3]);
            $this->assertFalse($run[4]);
            $this->assertSame("completed\n", file_get_contents($run[5]));
        }
    }

    public function testNoStampOrNoDeclarationsNeverProbes(): void
    {
        $off = ['rc' => 0, 'stdout' => 'off', 'stderr' => ''];
        foreach ([['usrquota', false, false], ['defaults', true, true]] as [$options, $stamped, $exists]) {
            $run = $this->observe($options, $off, 0, $stamped);
            $this->assertSame([false, $exists, [], [], true], array_slice($run, 0, 5));
        }
    }

    public function testUnreadableFstabAndMissingHomeKeepStampWithoutProbing(): void
    {
        $root = $this->pmssMakeTempDir('pmss-quota-fstab-');
        $stamp = $this->pmssWriteFile($root.'/stamp', 'complete');
        $fstab = $this->pmssWriteFile($root.'/fstab', "UUID=root / ext4 defaults 0 0\n");
        foreach ([$root.'/missing', $root, $fstab] as $path) {
            $calls = $logs = [];
            $runner = static function ($command) use (&$calls) { $calls[] = $command; return ['rc' => 0]; };
            $this->assertFalse(\pmssQuotaHomeRecalculationInvalidate($runner, $this->pmssMakeArrayLogger($logs), $path, $stamp));
            $this->assertSame([], $calls);
            $this->assertSame('complete', file_get_contents($stamp));
            $this->assertTrue(\pmssQuotaHomeRecalculationNeeded($runner, $this->pmssMakeArrayLogger($logs), $path, $stamp));
        }
    }

    public function testFailedAndAmbiguousProbesKeepStampAndLog(): void
    {
        $valid = ['rc' => 0, 'stdout' => "user quota on /home (/dev/md1) is off\n", 'stderr' => ''];
        $results = [null, [], ['rc' => '0'], ['rc' => 0.0], ['rc' => -1], ['rc' => 4],
            ['rc' => 124], ['rc' => 137], ['rc' => 126], ['rc' => 127], ['rc' => 255],
            ['rc' => 1, 'stderr' => 'proc_open failed'], ['stdout' => ''],
            ['stdout' => "\0off"], ['stderr' => "quotaon: operation not permitted\n"]];
        foreach ($results as $result) {
            $run = $this->observe('usrquota,grpquota', is_array($result) && $result !== [] ? $result + $valid : $result);
            $this->assertSame([false, true], array_slice($run, 0, 2), var_export($result, true));
            $this->assertSame(['quotaon -p /home'], $run[2], 'An inconclusive count needs no mountpoint command');
            $this->pmssAssertMessagesContain($run[3], 'inconclusive enforcement probe');
        }
        foreach ([1, 32, 124, 137, 127, 255] as $mounted) {
            $run = $this->observe('usrquota,grpquota', $valid, $mounted);
            $this->assertSame([false, true, ['quotaon -p /home', 'mountpoint -q /home']], array_slice($run, 0, 3));
            $this->pmssAssertMessagesContain($run[3], 'keeping recalculation stamp');
        }
    }

    public function testConcurrentRecountRemovalOrReplacementIsNotDeleted(): void
    {
        foreach ([false, true] as $replace) {
            $run = $this->observe('usrquota', ['rc' => 0, 'stdout' => 'off', 'stderr' => ''], 0, true,
                static function ($stamp) use ($replace) {
                    // Rename preserves the old inode, so a new completion has a distinct identity.
                    rename($stamp, $stamp.'.old');
                    if ($replace) file_put_contents($stamp, 'new completion');
                });
            $this->assertSame([false, $replace], array_slice($run, 0, 2));
            $this->assertSame([], $run[3]);
            if ($replace) $this->assertSame('new completion', file_get_contents($run[5]));
        }
    }

    public function testUnlinkFailureIsLoggedWithoutClaimingARecountWasQueued(): void
    {
        ['dir' => $root, 'fstab' => $fstab] = $this->pmssMountFixtureCreate('pmss-quota-unlink-',
            "UUID=home /home ext4 usrquota 0 0\n");
        $stamp = $this->pmssWriteFile($root.'/stamp', 'complete');
        $script = $this->pmssLibraryFixture('QuotaUnlinkFixture', 'scripts/lib/quota/state.php',
            'function unlink($path) { return false; }');
        $script .= '$logs = []; $removed = pmssQuotaHomeRecalculationInvalidate(static function ($command) {
            return ["rc" => 0, "stdout" => "off", "stderr" => ""];
        }, static function ($message) use (&$logs) { $logs[] = $message; }, '
            .var_export($fstab, true).', '.var_export($stamp, true).'); echo json_encode([$removed, $logs]);';
        [$removed, $logs] = $this->pmssRunInlinePhpJson($script);
        $this->assertFalse($removed);
        $this->pmssAssertMessagesContain($logs, 'unable to remove recalculation stamp');
        $this->assertSame('complete', file_get_contents($stamp));
    }
}
