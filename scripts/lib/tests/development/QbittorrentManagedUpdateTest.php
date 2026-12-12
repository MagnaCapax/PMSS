<?php
/** Verify stopped-only qBittorrent managed writes during HTTP maintenance. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

final class QbittorrentManagedUpdateTest extends TestCase
{
    public function testUpdateGateUsesAccountPidsAfterAuthAndContinuesOtherMaintenance(): void
    {
        $script = <<<'PHP'
namespace ManagedProcFixture;
// Model a same-UID user service in another mount namespace without a config mount.
function posix_getpwuid($uid) { return false; }
function glob(...$args) { return ['/proc/101']; }
function readlink($path) { return strpos($path, '/self/') !== false ? 'mnt:[host]' : 'mnt:[user]'; }
function file_get_contents($path) {
    return ['/proc/101/comm' => "qbittorrent-nox\n", '/proc/101/cmdline' => "qbittorrent-nox\0",
        '/proc/101/status' => "Uid:\t424242 424242 424242 424242\n"][$path] ?? '';
}
function realpath($path) { throw new \RuntimeException('must not resolve account config'); }
function file(...$args) { throw new \RuntimeException('must not inspect config mounts'); }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/user/qbittorrentAccountProcess.php', 'ManagedProcFixture');
        $script .= <<<'PHP'
namespace ManagedUpdateFixture;
function pmssUserContextIdentity($ctx) { return [$ctx['user'], $ctx['home']]; }
function runUserStep(...$args) { return 0; }
function pmssUserLog($user, $message) { $GLOBALS['logs'][] = $message; }
function pmssQbittorrentWebUiAuthEnsure(...$args) { $GLOBALS['calls'][] = 'auth'; return $GLOBALS['killed']; }
function posix_getpwnam($user) { $GLOBALS['calls'][] = 'account'; return $GLOBALS['account']; }
function pmssQbittorrentAccountPids(...$args) {
    $GLOBALS['calls'][] = 'pids';
    $GLOBALS['pidArgs'] = $args;
    return $GLOBALS['pids'] === 'namespace' ? \ManagedProcFixture\pmssQbittorrentAccountPids(...$args) : $GLOBALS['pids'];
}
function pmssQbittorrentApplyManagedConfig($user, $path, &$keys) {
    $GLOBALS['calls'][] = 'managed';
    $GLOBALS['writeArgs'] = [$user, $path];
    $keys = $GLOBALS['changed'] ? ['BitTorrent/Session\DiskCacheSize'] : [];
    return $GLOBALS['changed'];
}
function pmssDelugeApplyManagedConfig(...$args) { $GLOBALS['calls'][] = 'deluge'; return false; }
function file_exists($path) { return false; }
function is_dir($path) { return true; }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/update/users/http.php', 'ManagedUpdateFixture');
        $script .= <<<'PHP'
$runs = [];
foreach ([
    [false, ['uid' => 424242], [], true],
    [false, ['uid' => 424242], [101], true],
    [true, ['uid' => 424242], [101], true],
    [false, ['uid' => 424242], 'namespace', true],
    [false, false, [], true],
    [false, ['uid' => 424242], [], false],
    [true, false, [101], true],
] as [$killed, $account, $pids, $changed]) {
    $GLOBALS['killed'] = $killed; $GLOBALS['account'] = $account;
    $GLOBALS['pids'] = $pids; $GLOBALS['changed'] = $changed;
    $GLOBALS['logs'] = $GLOBALS['calls'] = [];
    $GLOBALS['pidArgs'] = $GLOBALS['writeArgs'] = null;
    pmssUserConfigureHttp(['user' => 'fixtur01', 'home' => '/fixture/fixtur01', 'user_esc' => "'fixtur01'"]);
    $runs[] = ['calls' => $GLOBALS['calls'], 'logs' => $GLOBALS['logs'],
        'pidArgs' => $GLOBALS['pidArgs'], 'writeArgs' => $GLOBALS['writeArgs']];
}
echo json_encode($runs);
PHP;
        $runs = $this->pmssRunInlinePhpJson($script);
        foreach ([0, 5] as $i) {
            $this->assertSame(['auth', 'account', 'pids', 'managed', 'deluge'], $runs[$i]['calls']);
        }
        $this->assertSame(['auth', 'account', 'managed', 'deluge'], $runs[2]['calls']);
        $this->assertSame(null, $runs[2]['pidArgs'], 'SIGKILL permits the write despite a still-listed PID');
        foreach ([1, 3, 4, 6] as $i) {
            $this->assertSame(null, $runs[$i]['writeArgs']);
            $this->assertSame(1, count($runs[$i]['logs']));
            $this->assertStringContainsString('left for a pass that finds the client stopped', $runs[$i]['logs'][0]);
            $this->assertSame('deluge', end($runs[$i]['calls']));
        }
        foreach ([0, 1, 3, 5] as $i) {
            $this->assertSame(['/proc', 424242, ''], $runs[$i]['pidArgs']);
        }
        foreach ([4, 6] as $i) {
            $this->assertSame(['auth', 'account', 'deluge'], $runs[$i]['calls']);
            $this->assertStringContainsString('account UID unavailable', $runs[$i]['logs'][0]);
        }
        $this->assertSame(['fixtur01', '/fixture/fixtur01/.config/qBittorrent/qBittorrent.conf'], $runs[0]['writeArgs']);
        $this->assertSame(['Refreshed PMSS-managed qBittorrent settings: '.json_encode(['BitTorrent/Session\DiskCacheSize'], JSON_UNESCAPED_SLASHES)], $runs[0]['logs']);
        $this->assertSame([], $runs[5]['logs'], 'unchanged configs produce no refresh line');
    }
}
