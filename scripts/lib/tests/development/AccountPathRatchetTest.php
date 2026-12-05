<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/accountPathRatchet/scan.php';

/** Adversarial source-only cases for the weakness-class detector and its per-operation baseline. */
final class AccountPathRatchetTest extends TestCase
{
    public function testEveryDirectSinkAndBothCopyRenameArgumentsAreCovered(): void
    {
        foreach (['chown', 'chgrp', 'chmod', 'rename', 'copy', 'unlink', 'rmdir', 'mkdir',
            'file_put_contents', 'symlink', 'touch'] as $name) {
            $this->assertFindingCount(1, $this->scan($name."(\$accountHome.'/file', 'value');"), $name);
        }
        foreach (['copy', 'rename', 'symlink'] as $name) {
            $this->assertFindingCount(1, $this->scan($name."('/source', \$homeDir.'/destination');"), $name.' destination');
        }
    }

    public function testAssignmentsInterpolationAndAccountWritableSourcesPropagate(): void
    {
        $cases = [
            '$first = $homeDir; $second = $first."/state"; chown($second, 0);',
            '$path = "/home/{$user}/state"; unlink($path);',
            '$entry = posix_getpwnam($user); $root = $entry["dir"]; touch($root."/state");',
            '$path = $accountWritableDir."/state"; mkdir($path);',
            '$files = glob($home."/*"); foreach ($files as $file) { chmod($file, 0600); }',
            'function apply($value) { chown($value, 0); } apply($home."/state");',
            'function apply($value) { chown($value, 0); } function relay($arg) { apply($arg); } relay($home);',
            'chown(/* path */ $homeDir . /* suffix */ "/state", 0);',
            '$root = "/home"; $path = $root."/".$user; chown($path, 0);',
            'function selected() { return "/home/account"; } chown(selected()."/state", 0);',
            'chown(pmssUserHomeFilePath($user, "state"), 0);',
        ];
        foreach ($cases as $source) $this->assertFindingCount(1, $this->scan($source), $source);
    }

    public function testShellMutationsAndArchiveExtractionUseTheSameTaint(): void
    {
        foreach (['chown', 'chmod', 'chgrp', 'rm', 'cp', 'mv', 'ln', 'tar', 'unzip'] as $command) {
            foreach (['exec', 'shell_exec', 'system', 'passthru', 'popen', 'proc_open'] as $launcher) {
                $this->assertFindingCount(1, $this->scan($launcher.'("'.$command.' -- ".escapeshellarg($home));'), $launcher.' '.$command);
            }
        }
        foreach (['runStep', 'runProvisionStep', 'runUserStep'] as $launcher) {
            $this->assertFindingCount(1, $this->scan($launcher.'("label", "tar xf archive -C ".$home);'));
        }
        $this->assertFindingCount(1, $this->scan('$cmd = "rm -rf ".$home; exec($cmd);'));
        $this->assertFindingCount(1, $this->scan('$zip->extractTo($home."/unpacked");'));
        $this->assertFindingCount(1, $this->scan('`chmod 600 $home/state`;'));
        $this->assertFindingCount(2, $this->scan('`chmod 600 $home/state`; `chown root $home/other`;'));
        $this->assertFindingCount(1, $this->scan('$cmd = "chmod"; $cmd .= " 600 ".$home; exec($cmd);'));
        $this->assertFindingCount(1, $this->scan('exec("chmod 600 $home)");'));
        $this->assertFindingCount(1, $this->scan('exec("chmod 600 {$home}");'));
    }

    public function testManagedBoundariesDoNotHideSiblingOrNestedRawCalls(): void
    {
        $safe = [
            'pmssWriteUserFile($home."/state", "data", $user, 0600);',
            'pmssReplaceAccountFile($user, $home, $home."/state", "data", 0600);',
            'pmssInodeSafeRewriteRegularFile($home, $home."/state", $rewrite);',
            'pmssAccountPathRun($user, $home, [$home], "mkdir -- ".$home);',
            'exec(pmssBuildUserShellCommand($user, "chmod 600 ".$home));',
            '$cmd = pmssBuildUserShellCommand($user, "chmod 600 ".$home); exec($cmd);',
            '// chown($home, 0);', 'echo "chown(\$home, 0)";',
            'file_put_contents("/var/lib/pmss/state", $home);',
        ];
        foreach ($safe as $source) $this->assertSame([], $this->scan($source), $source);
        foreach ([
            'pmssWriteUserFile($home."/a", "data", $user, 0600); chown($home."/b", 0);',
            'pmssWriteUserFile($home."/a", chown($home."/b", 0), $user, 0600);',
            'exec(pmssBuildUserShellCommand($user, "true")."; chmod 600 ".$home);',
            'if (pmssPathTargetIsSafe($home."/state")) chown($home."/state", 0);',
            '$cmd = pmssBuildUserShellCommand($user, "true"); $cmd .= "; rm -rf ".$home; exec($cmd);',
        ] as $source) $this->assertFindingCount(1, $this->scan($source), $source);
    }

    public function testBaselinePinsEachOccurrenceAndRequiresReasons(): void
    {
        $source = 'function apply() { chown($home, 0); }';
        $finding = $this->scan($source)[0];
        $debt = AccountPathRatchet\baseline($finding['key']."\tReviewed initial inventory\n");
        $this->assertSame([], AccountPathRatchet\unreviewed($this->scan("\n".$source), $debt));
        $this->assertFindingCount(1, AccountPathRatchet\unreviewed($this->scan(str_replace('0', '1', $source)), $debt));
        $this->assertFindingCount(1, AccountPathRatchet\unreviewed($this->scan(str_replace('chown($home, 0);', 'chown($home, 0); chown($home, 0);', $source)), $debt));
        $this->assertSame([], AccountPathRatchet\unreviewed([], $debt));
        foreach ([$finding['key']."\t", 'malformed', $finding['key']."\tReason\n".$finding['key']."\tAgain"] as $bad) {
            $caught = false;
            try { AccountPathRatchet\baseline($bad); } catch (\RuntimeException $error) { $caught = true; }
            $this->assertTrue($caught, 'Malformed baseline must fail closed');
        }
    }

    public function testInertNegativeControlFailsOnlyWhenExplicitlyScanned(): void
    {
        $path = 'scripts/lib/tests/fixtures/accountPathBareChown.php';
        $this->assertFalse(AccountPathRatchet\inScope($path));
        $this->assertTrue(AccountPathRatchet\inScope('scripts/example.php'));
        $this->assertSame([], AccountPathRatchet\unreviewed([], []));
        $findings = AccountPathRatchet\scan((string) file_get_contents($this->pmssRepoPath($path)), $path);
        $this->assertFindingCount(1, AccountPathRatchet\unreviewed($findings, []));
        $this->assertSame('chown', $findings[0]['operation']);
        $this->assertSame('accountPathBareChownFixture', $findings[0]['function']);
    }

    private function scan(string $source): array
    {
        return AccountPathRatchet\scan("<?php\n".$source, 'scripts/fixture.php');
    }

    private function assertFindingCount(int $expected, array $findings, string $message = ''): void
    {
        $this->assertSame($expected, count($findings), $message);
    }
}
