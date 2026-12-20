<?php
/** Verify managed qBittorrent writes report changed section/key names without values. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';

final class QbittorrentManagedWriteTest extends LibraryFixtureTestCase
{
    public function testChangedKeyReportCoversRemovalsListenFillMirrorsAndFailedWrites(): void
    {
        $runs = $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('ManagedWriteFixture', 'scripts/lib/user/qbittorrentManagedConfig.php',
            ' require_once '.var_export($this->pmssRepoPath('scripts/lib/user/qbittorrent.php'), true).';'.<<<'PHP'
function pmssQbittorrentCompatFamily($user) { return $GLOBALS['family']; }
// Exercise the real transform while replacing only filesystem publication.
function pmssQbittorrentConfigMutate($user, $mutator, $path) {
    if (!$GLOBALS['read']) return false;
    $before = $GLOBALS['config'];
    $after = $mutator($before);
    if (!is_string($after) || $before === $after || !$GLOBALS['write']) return false;
    $GLOBALS['config'] = $after;
    return true;
}
PHP).FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([
    ['', "[Preferences]\nWebUI\\Password_PBKDF2=fixture-secret\n", true, true],
    ['lt1.2', "[BitTorrent]\nSession\\DiskIOType=fixture-old-value\n", true, true],
    ['5.3', "[Meta]\nMigrationVersion=11\n[WebUI]\nCSRFProtection=false\n", true, true],
    ['', "[BitTorrent]\nSession\\Interface=tun0\n", true, true],
    ['', "[Preferences]\n", true, false],
    ['', "[Preferences]\n", false, true],
] as [$family, $config, $read, $write]) {
    $GLOBALS['family'] = $family; $GLOBALS['config'] = $config;
    $GLOBALS['read'] = $read; $GLOBALS['write'] = $write;
    $keys = ['stale'];
    $written = pmssQbittorrentApplyManagedConfig('fixtur01', '/fixture/config', $keys);
    $rows[] = ['written' => $written, 'keys' => $keys, 'config' => $GLOBALS['config']];
    if ($written) {
        $keys = ['stale'];
        $again = pmssQbittorrentApplyManagedConfig('fixtur01', '/fixture/config', $keys);
        $rows[count($rows) - 1]['again'] = [$again, $keys];
    }
}
PHP));
        foreach ([0, 1, 2, 3] as $i) {
            $this->assertTrue($runs[$i]['written']);
            $this->assertSame([false, []], $runs[$i]['again']);
            $this->assertSame(count($runs[$i]['keys']), count(array_unique($runs[$i]['keys'])));
            foreach ($runs[$i]['keys'] as $key) {
                $this->assertSame(1, preg_match('/\A(?:BitTorrent|Preferences|WebUI)\/[A-Za-z\x5c]+\z/', $key));
                $this->assertStringNotContainsString('=', $key);
                $this->assertStringNotContainsString('fixture-', $key);
            }
        }
        $this->assertTrue(in_array('BitTorrent/Session\DiskCacheSize', $runs[0]['keys'], true));
        $this->assertTrue(in_array('BitTorrent/Session\InterfaceAddress', $runs[0]['keys'], true));
        $this->assertFalse(in_array('Preferences/WebUI\Password_PBKDF2', $runs[0]['keys'], true));
        $this->assertStringContainsString('WebUI\Password_PBKDF2=fixture-secret', $runs[0]['config']);
        $this->assertTrue(in_array('BitTorrent/Session\DiskIOType', $runs[1]['keys'], true));
        $this->assertStringNotContainsString('Session\DiskIOType=', $runs[1]['config']);
        foreach (['Preferences/WebUI\CSRFProtection', 'WebUI/CSRFProtection'] as $key) {
            $this->assertTrue(in_array($key, $runs[2]['keys'], true));
        }
        $this->assertFalse(in_array('BitTorrent/Session\InterfaceAddress', $runs[3]['keys'], true));
        foreach ([4, 5] as $i) {
            $this->assertFalse($runs[$i]['written']);
            $this->assertSame([], $runs[$i]['keys'], 'failed publication or read cannot report a change');
            $this->assertSame("[Preferences]\n", $runs[$i]['config']);
        }
    }
}
