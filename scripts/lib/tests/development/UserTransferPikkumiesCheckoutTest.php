<?php
/** A migration target's preinstalled Pikkumies checkout steps aside so the source's arrives whole (#1400). */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once dirname(__DIR__, 2).'/userTransfer.php';

class UserTransferPikkumiesCheckoutTest extends TestCase
{
    private const FIXTURE = <<<'PHP'
class RuntimeException extends \RuntimeException {}
function logMessage($message) { $GLOBALS['logs'][] = $message; }
function gmdate($format) { return '20261214T071500Z'; }
PHP;

    public function testSourceProbeReportsTheSourceCheckoutCommit(): void
    {
        $probe = \pmssUserTransferBuildIdentityProbe(['remoteUser' => 'fixtur02', 'hostname' => 'old.example']);
        $this->assertStringContainsAllStrings(['.mcxPikkumies', 'pikkumies=%s', 'rev-parse -q --verify HEAD'], $probe);
        $frame = static function (string $line): array {
            return \pmssUserTransferParseIdentity("PMSS_TRANSFER_IDENTITY_BEGIN uid=2200 gid=2300\n".$line
                ."subuid=110000:2\nsubgid=120000:2\nPMSS_TRANSFER_IDENTITY_END\n");
        };
        $sha = str_repeat('ab', 20);
        $this->assertSame($sha, $frame('pikkumies='.$sha."\n")['pikkumies']);
        $this->assertSame('', $frame("pikkumies=\n")['pikkumies'], 'folder without a readable commit');
        $this->assertSame('', $frame("pikkumies=not a commit; rm -rf /\n")['pikkumies'], 'account output is data');
        $this->assertSame(null, $frame('')['pikkumies'], 'no folder on the source');
    }

    public function testPreinstallIsRecognisedOnlyInTheTargetAccountsMarkedProcesses(): void
    {
        $proc = $this->pmssMakeTempDir('pmss-proc');
        foreach ([101 => [1001, "PATH=/bin\0PIKKUMIES_SKIP_HERMES=1\0"], 102 => [1001, "PIKKUMIES_SKIP_HERMES=10\0"],
            103 => [1002, "PIKKUMIES_SKIP_HERMES=1"], 104 => [1003, "A=1\0"], 106 => [1005, "PIKKUMIES_SKIP_HERMES=1\0"]] as $pid => [$uid, $environ]) {
            mkdir($proc.'/'.$pid);
            file_put_contents($proc.'/'.$pid.'/status', "Name:\tbash\nUid:\t".$uid."\t".$uid."\t".$uid."\t".$uid."\n");
            file_put_contents($proc.'/'.$pid.'/environ', $environ);
        }
        mkdir($proc.'/105');
        // The installer's background documentation fill carries the marker for up to an hour and is not the installer.
        file_put_contents($proc.'/106/cmdline', "php\0/home/acct/.mcxPikkumies/pikkumies/bin/pikkumies\0docs-fill\0");
        mkdir($proc.'/107');
        file_put_contents($proc.'/107/status', "Name:\tphp\nUid:\t1006\t1006\t1006\t1006\n");
        file_put_contents($proc.'/107/environ', "PIKKUMIES_SKIP_HERMES=1\0");
        file_put_contents($proc.'/107/cmdline', "php\0/home/acct/.mcxPikkumies/pikkumies/bin/pikkumies\0docs-fill\0");
        mkdir($proc.'/108');
        file_put_contents($proc.'/108/status', "Name:\tphp\nUid:\t1006\t1006\t1006\t1006\n");
        file_put_contents($proc.'/108/environ', "PIKKUMIES_SKIP_HERMES=1\0");
        file_put_contents($proc.'/108/cmdline', "php\0/home/acct/.mcxPikkumies/pikkumies/bin/pikkumies\0install\0");
        $this->assertFalse(\pmssUserTransferPikkumiesPreinstallRunning(1005, $proc), 'only the documentation fill runs');
        $this->assertTrue(\pmssUserTransferPikkumiesPreinstallRunning(1006, $proc), 'the install beside a documentation fill still counts');
        $this->assertTrue(\pmssUserTransferPikkumiesPreinstallRunning(1001, $proc));
        $this->assertTrue(\pmssUserTransferPikkumiesPreinstallRunning(1002, $proc), 'last entry without a trailing NUL');
        $this->assertFalse(\pmssUserTransferPikkumiesPreinstallRunning(1003, $proc));
        $this->assertFalse(\pmssUserTransferPikkumiesPreinstallRunning(1004, $proc));
        unlink($proc.'/101/environ');
        $this->assertFalse(\pmssUserTransferPikkumiesPreinstallRunning(1001, $proc), 'a process that exited is skipped');
    }

    public function testDecisionTable(): void
    {
        $script = 'namespace TransferPikkumiesFixture; '.self::FIXTURE.<<<'PHP'
function pmssBuildUserShellNoPamCommand($user, $command) { return 'account:'.$user.' '.$command; }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/userTransfer/pikkumiesCheckout.php', 'TransferPikkumiesFixture');
        $script .= <<<'PHP'
$sha = str_repeat('a', 40); $other = str_repeat('b', 40);
$cases = ['into' => [['into' => 'old'], $sha, 0, "present=$other"], 'no source folder' => [[], null, 0, "present=$other"],
    'no target folder' => [[], $sha, 0, ''], 'same commit' => [[], $sha, 0, "present=$sha"],
    'other commit' => [[], $sha, 0, "present=$other"], 'unknown source commit' => [[], '', 0, "present=$sha"],
    'target not a checkout' => [[], $sha, 0, 'present='], 'preinstall finishes' => [[], $sha, 2, "present=$other"],
    'preinstall hangs' => [[], $sha, 999, "present=$other"], 'read fails' => [[], $sha, 0, 'rc=1'],
    'rename fails' => [[], $sha, 0, "present=$other", 1]];
PHP
            .FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ($cases as $name => $case) {
    $GLOBALS['logs'] = $calls = $sleeps = [];
    $busy = $case[2];
    $ops = ['running' => static function () use (&$busy): bool { return $busy-- > 0; },
        'sleep' => static function ($s) use (&$sleeps) { $sleeps[] = $s; },
        'runner' => static function ($label, $command) use (&$calls, $case): int {
            $calls[] = $command;
            $GLOBALS['PMSS_LAST_COMMAND_OUTPUT'] = ['stdout' => $case[3] === 'rc=1' ? '' : $case[3]."\n"];
            return $case[3] === 'rc=1' ? 1 : (count($calls) === 2 ? ($case[4] ?? 0) : 0);
        }];
    $error = null;
    try { pmssUserTransferSetAsidePikkumiesCheckout($case[0] + ['localUser' => 'fixtur01'], $case[1], $ops); }
    catch (RuntimeException $e) { $error = $e->getMessage(); }
    $rows[$name] = [count($calls), $calls[1] ?? '', count($sleeps), $error, implode(' | ', $GLOBALS['logs'])];
}
PHP);
        $r = $this->pmssRunInlinePhpJson($script);
        foreach (['into' => 0, 'no source folder' => 0, 'no target folder' => 1, 'same commit' => 1, 'other commit' => 2,
            'unknown source commit' => 2, 'target not a checkout' => 2, 'preinstall finishes' => 2, 'preinstall hangs' => 0,
            'read fails' => 1, 'rename fails' => 2] as $name => $calls) {
            $this->assertSame($calls, $r[$name][0], $name);
        }
        $aside = '"$HOME/"\'.mcxPikkumies.kept-20261214T071500Z\'';
        $this->assertSame('account:fixtur01 mv -T -- "$HOME/.mcxPikkumies" '.$aside.' && if [ -d '.$aside.'/pikkumies/local ]; then '
            .'mkdir -p -- "$HOME/.mcxPikkumies/pikkumies" && cp -a -- '.$aside.'/pikkumies/local "$HOME/.mcxPikkumies/pikkumies/local"; fi',
            $r['other commit'][1]);
        $this->assertStringContainsString('kept as ~/.mcxPikkumies.kept-20261214T071500Z', $r['other commit'][4]);
        $this->assertSame(2, $r['preinstall finishes'][2]);
        $this->assertSame(120, $r['preinstall hangs'][2], 'bounded wait: 600 s in 5 s steps');
        $this->assertStringContainsString('[WARN] Pikkumies preinstall still running', $r['preinstall hangs'][4]);
        $this->assertSame(null, $r['preinstall hangs'][3], 'a slow preinstall never blocks the move');
        $this->assertStringContainsString('refusing transfer', (string) $r['read fails'][3]);
        $this->assertStringContainsString('Cannot set aside', (string) $r['rename fails'][3]);
    }

    /** Real git and rsync: the moved checkout fast-forwards, keeps the customer's files, and a re-run sets nothing aside. */
    public function testMovedCheckoutFastForwardsAndKeepsCustomerFiles(): void
    {
        foreach (['git', 'rsync'] as $tool) {
            if (trim((string) shell_exec('command -v '.$tool)) === '') { $this->assertTrue(true); return; }
        }
        $root = $this->pmssMakeTempDir('pmss-pikkumies-move');
        $git = static function (string $dir, string $args): string {
            exec('git -C '.escapeshellarg($dir).' -c user.name=t -c user.email=t@e.invalid '.$args.' 2>&1', $out, $rc);
            if ($rc !== 0) throw new \RuntimeException('git '.$args.': '.implode("\n", $out));
            return trim(implode("\n", $out));
        };
        mkdir($root.'/up');
        $git($root.'/up', 'init -q');
        file_put_contents($root.'/up/tool.php', "old\n");
        $git($root.'/up', 'add -A');
        $git($root.'/up', 'commit -qm old');
        $old = $git($root.'/up', 'rev-parse HEAD');
        file_put_contents($root.'/up/tool.php', "version two\n");
        file_put_contents($root.'/up/added.php', "new\n");
        $git($root.'/up', 'add -A');
        $git($root.'/up', 'commit -qm new');
        foreach (['source', 'fixed', 'unfixed'] as $home) {
            mkdir($root.'/'.$home);
            $git($root, 'clone -q '.escapeshellarg($root.'/up').' '.escapeshellarg($root.'/'.$home.'/.mcxPikkumies'));
        }
        $git($root.'/source/.mcxPikkumies', 'reset -q --hard '.$old);
        // Main moves on after the move: git tolerates an untracked file equal to the incoming one, not a changed one.
        file_put_contents($root.'/up/added.php', "newer\n");
        $git($root.'/up', 'commit -qam later');
        // A failed earlier attempt left the target held; that marker belongs to the target and must survive the move.
        mkdir($root.'/fixed/.mcxPikkumies/pikkumies/local', 0777, true);
        file_put_contents($root.'/fixed/.mcxPikkumies/pikkumies/local/eternals.hold', "hold\n");
        mkdir($root.'/source/.mcxPikkumies/memory');
        file_put_contents($root.'/source/.mcxPikkumies/memory/lesson.md', "the customer's note\n");
        // A real source checkout is days older than the target's clone; equal mtimes would let rsync skip changed refs.
        exec('find '.escapeshellarg($root.'/source').' -exec touch -h -d @'.(time() - 172800).' {} +');

        $script = 'namespace TransferPikkumiesFixture; '.self::FIXTURE.<<<'PHP'
function pmssBuildUserShellNoPamCommand($user, $command) { return 'HOME='.escapeshellarg($user).' sh -c '.escapeshellarg($command); }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/userTransfer/pikkumiesCheckout.php', 'TransferPikkumiesFixture');
        $script .= '$home = '.var_export($root.'/fixed', true).'; $head = '.var_export($old, true).';'.<<<'PHP'
$ops = ['running' => static function (): bool { return false; }, 'runner' => static function ($label, $command): int {
    exec($command, $out, $rc);
    $GLOBALS['PMSS_LAST_COMMAND_OUTPUT'] = ['stdout' => implode("\n", $out)."\n"];
    return $rc;
}];
pmssUserTransferSetAsidePikkumiesCheckout(['localUser' => $home], $head, $ops);
$first = glob($home.'/.mcxPikkumies.kept-*');
exec('rsync -a '.escapeshellarg(dirname($home).'/source/.mcxPikkumies/').' '.escapeshellarg($home.'/.mcxPikkumies/'));
pmssUserTransferSetAsidePikkumiesCheckout(['localUser' => $home], $head, $ops);
echo json_encode([count($first), count(glob($home.'/.mcxPikkumies.kept-*')), $GLOBALS['logs'] ?? []]);
PHP;
        [$keptFirst, $keptAfterRerun] = $this->pmssRunInlinePhpJson($script);
        $this->assertSame(1, $keptFirst, 'the target clone at another commit is set aside');
        $this->assertSame(1, $keptAfterRerun, 'a re-run over the copied source checkout sets nothing aside again');
        exec('rsync -a '.escapeshellarg($root.'/source/.mcxPikkumies/').' '.escapeshellarg($root.'/unfixed/.mcxPikkumies/'));

        $fixed = $root.'/fixed/.mcxPikkumies';
        $this->assertSame('', $git($fixed, 'status --porcelain --untracked-files=no'), 'the updater dirty check passes');
        $git($fixed, 'fetch -q origin');
        $git($fixed, 'merge --ff-only -q FETCH_HEAD');
        $this->assertSame("version two\n", file_get_contents($fixed.'/tool.php'));
        $this->assertSame("newer\n", file_get_contents($fixed.'/added.php'));
        $this->assertSame("the customer's note\n", file_get_contents($fixed.'/memory/lesson.md'));
        $this->assertTrue(is_file(glob($root.'/fixed/.mcxPikkumies.kept-*')[0].'/added.php'), 'the set-aside clone is kept whole');
        $this->assertSame("hold\n", file_get_contents($fixed.'/pikkumies/local/eternals.hold'), 'the target hold marker is carried into the new folder');
        $this->assertTrue(is_file(glob($root.'/fixed/.mcxPikkumies.kept-*')[0].'/pikkumies/local/eternals.hold'), 'the set-aside copy keeps its own');

        $unfixed = $root.'/unfixed/.mcxPikkumies';
        $git($unfixed, 'fetch -q origin');
        $refusal = '';
        try { $git($unfixed, 'merge --ff-only -q FETCH_HEAD'); } catch (\RuntimeException $e) { $refusal = $e->getMessage(); }
        $this->assertStringContainsString('untracked working tree files would be overwritten', $refusal,
            'without the aside the copied checkout cannot update: '.$refusal);
    }
}
