<?php
/** Verify account-local qBittorrent scratch preparation and child environments. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../user/qbittorrentRestoreAccount.php';

final class QbittorrentTmpdirTest extends FunctionObservationTestCase
{
    public function testWatchdogCreatesScratchAsPartOfStoppedPreparation(): void
    {
        $this->pmssTrackTempRootAsHomeRoot();
        $home = $this->pmssMakeTempDir('pmss-qbt-account-tmp-');
        $before = getenv('TMPDIR');
        $this->assertTrue(\pmssQbittorrentAccountWatchdog($home, false, [
            'restore' => function ($home): bool {
                $this->assertSame(0700, fileperms($home.'/.tmp') & 0777);
                return true;
            },
        ]));
        $this->assertSame($before, getenv('TMPDIR'));
    }

    public function testAllGuardedStartsGiveTheChildAPrivateDirectoryAndRestoreTheEnvironment(): void
    {
        foreach (['common', 'apps', 'configure', 'resolver'] as $entry) {
            foreach ([null, '', '/fixture/previous-tmp'] as $previous) {
                $home = $this->pmssMakeTempDir('pmss-qbt-tmp-');
                $this->pmssWithEnv(['TMPDIR' => $previous], function () use ($home, $entry): void {
                    $before = getenv('TMPDIR');
                    $launches = 0;
                    $launch = function () use ($home, &$launches): bool {
                        $launches++;
                        $child = $this->pmssExecArgvCommand([PHP_BINARY, '-r', 'echo getenv("TMPDIR");']);
                        $this->assertSame(0, $child['rc']);
                        $this->assertSame($home.'/.tmp', $child['output']);
                        $this->assertSame(0700, fileperms($home.'/.tmp') & 0777);
                        return true;
                    };
                    $ops = ['system' => true, 'build' => '4.5.2', 'attempts' => 1, 'launch' => $launch]
                        + self::pmssMakeCallbacks(['accountPids' => [], 'restore' => true, 'throttle' => true,
                            'pids' => [101], 'listeners' => [], 'read' => '23456', 'runningVersion' => 'system']);
                    if ($entry === 'common') $ok = \pmssQbittorrentFrontendStart($home, $launch, $ops);
                    elseif ($entry === 'apps') $ok = \pmssCustomerTorrentClientToggleStart('qbittorrent', $launch, $home, null, $ops);
                    elseif ($entry === 'configure') $ok = \pmssConfigureTorrentClientStart($home, 'system', $ops);
                    else $ok = \pmssTorrentClientResolverLaunch($home, 'qbittorrent', false, $ops);
                    $this->assertTrue($ok);
                    $this->assertSame(1, $launches);
                    $this->assertSame($before, getenv('TMPDIR'));
                });
            }
        }
    }

    public function testFilesAndLinksRefuseBeforeRestoreForGuardedAndWatchdogStarts(): void
    {
        $this->pmssTrackTempRootAsHomeRoot();
        foreach (['file', 'directory-link', 'dangling-link'] as $layout) {
            $home = $this->pmssMakeTempDir('pmss-qbt-tmp-refuse-');
            $target = $home.'/target';
            if ($layout === 'file') $this->pmssWriteFile($home.'/.tmp', 'keep');
            else {
                if ($layout === 'directory-link') $this->pmssEnsureDir($target);
                symlink($target, $home.'/.tmp');
            }
            $unreachable = static function (): void { throw new \RuntimeException('Unsafe scratch reached restore or launch'); };
            $notice = '';
            $this->assertFalse(\pmssQbittorrentFrontendStart($home, $unreachable, [
                'restore' => $unreachable,
                'notice' => static function ($home, $message) use (&$notice): void { $notice = $message; },
            ] + self::pmssMakeCallbacks(['accountPids' => []])));
            $this->assertStringContainsString('~/.tmp', $notice);
            $this->assertFalse(\pmssQbittorrentAccountWatchdog($home, false, ['restore' => $unreachable]));
            $this->assertStringContainsString('~/.tmp', file_get_contents($home.'/.config/pmss/torrentClients/qbittorrent.notice'));
            $this->assertFalse(file_exists($home.'/.config/pmss/torrentClients/qbittorrent.refused'));
            if ($layout === 'file') $this->assertSame('keep', file_get_contents($home.'/.tmp'));
            else $this->assertSame($target, readlink($home.'/.tmp'));
        }
    }

    public function testFailedAndThrowingLaunchesRestoreTheExactEarlierEnvironment(): void
    {
        foreach ([null, '', '/fixture/previous-tmp'] as $previous) foreach ([false, true] as $throws) {
            $home = $this->pmssMakeTempDir('pmss-qbt-tmp-cleanup-');
            $this->pmssWithEnv(['TMPDIR' => $previous], function () use ($home, $throws): void {
                $before = getenv('TMPDIR');
                $failure = new \RuntimeException('fixture launch failure');
                try {
                    $this->assertFalse(\pmssQbittorrentFrontendStart($home, static function () use ($throws, $failure): bool {
                        if ($throws) throw $failure;
                        return false;
                    }, ['build' => '4.5.2'] + self::pmssMakeCallbacks([
                        'accountPids' => [], 'restore' => true, 'throttle' => true, 'notice' => null,
                    ])));
                    $this->assertFalse($throws);
                } catch (\RuntimeException $caught) { $this->assertSame($failure, $caught); }
                $this->assertSame($before, getenv('TMPDIR'));
            });
        }
    }

    public function testFailedEnvironmentAssignmentNeverLaunches(): void
    {
        $home = $this->pmssMakeTempDir('pmss-qbt-tmp-env-fail-');
        $source = $this->pmssObservationFunctionsFixture('QbittorrentTmpdirFixture',
            ['pmssQbittorrentFrontendStart'], <<<'PHP'
function putenv($assignment) { return false; }
PHP
        , []);
        $this->assertSame([false, 0, true], $this->pmssRunInlinePhpJson($source.'$home = '.var_export($home, true).';'.<<<'PHP'
$launches = 0; $notice = '';
$ok = pmssQbittorrentFrontendStart($home, static function () use (&$launches) { $launches++; }, [
    'build' => '4.5.2', 'accountPids' => static function () { return []; },
    'restore' => static function () { return true; }, 'throttle' => static function () { return true; },
    'notice' => static function ($home, $message) use (&$notice) { $notice = $message; },
]);
echo json_encode([$ok, $launches, strpos($notice, 'TMPDIR') !== false]);
PHP));
    }

    public function testUnwritableDirectoryRefusesUnderAnUnprivilegedIdentity(): void
    {
        $home = $this->pmssMakeTempDir('pmss-qbt-tmp-unwritable-');
        $this->pmssEnsureDir($home.'/.tmp', 0500);
        $source = 'require_once '.var_export($this->pmssRepoPath('etc/skel/www/qbittorrentStart.php'), true).';';
        $source .= '$home = '.var_export($home, true).';'.<<<'PHP'
if (posix_geteuid() === 0) {
    $account = posix_getpwnam('nobody');
    if (!$account || !posix_initgroups($account['name'], $account['gid'])
        || !posix_setgid($account['gid']) || !posix_setuid($account['uid'])) exit(77);
}
$notice = '';
$ok = pmssQbittorrentFrontendStart($home, static function () { throw new RuntimeException('Unsafe launch'); }, [
    'accountPids' => static function () { return []; },
    'restore' => static function () { throw new RuntimeException('Unsafe restore'); },
    'notice' => static function ($home, $message) use (&$notice) { $notice = $message; },
]);
echo json_encode([$ok, strpos($notice, '~/.tmp') !== false]);
PHP;
        $result = $this->pmssExecInlinePhp($source);
        if ($result['rc'] === 77) throw new SkipTest('Unprivileged fixture identity unavailable');
        $this->assertSame(0, $result['rc']);
        $this->assertSame([false, true], json_decode($result['output'], true));
    }
}
