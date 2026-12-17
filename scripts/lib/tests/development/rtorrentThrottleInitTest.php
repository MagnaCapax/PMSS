<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class RtorrentThrottleInitTest extends TestCase
{
    public function testStartupHelperRestoresThrottleForCurrentUser(): void
    {
        $fixture = $this->startupFixture('return true;');
        $result = $this->pmssExecArgvCommand([PHP_BINARY, $fixture['script']]);

        $this->assertSame(0, $result['rc'], $result['output']);
        $observed = $this->pmssReadJsonArrayFile($fixture['observed'], null, 'Expected throttle helper observation');
        $this->assertMatches('/^[a-z_][a-z0-9_-]{0,31}$/D', (string) ($observed['user'] ?? ''));
        $this->assertSame($fixture['php_root'], (string) ($observed['cwd'] ?? ''));
    }

    public function testStartupHelperReturnsFailureWhenRestoreFails(): void
    {
        $fixture = $this->startupFixture('return false;');
        $result = $this->pmssExecArgvCommand([PHP_BINARY, $fixture['script']]);

        $this->assertSame(1, $result['rc'], 'Failed throttle restore should return non-zero');
    }

    public function testStartupHelperFailsSoftWhenPluginIsMissing(): void
    {
        $home = $this->pmssMakeTempDir('pmss-rtorrent-throttle-missing-');
        $script = $home.'/.rtorrentThrottleInit.php';
        $this->pmssEnsureDir($home.'/www/rutorrent/php');
        copy($this->pmssRepoPath('etc/skel/.rtorrentThrottleInit.php'), $script);

        $result = $this->pmssExecArgvCommand([PHP_BINARY, $script]);

        $this->pmssAssertArraySubsetSame(['rc' => 1, 'output' => ''], $result);
    }

    public function testStartupHelperPreservesCustomNamedThrottleDefinitions(): void
    {
        foreach ([
            "throttle.up = thr_0, 64\n",
            "throttle_down = thr_1, 128\n",
        ] as $customConfig) {
            $fixture = $this->startupFixture('return true;');
            $this->pmssWriteFile(dirname($fixture['script']).'/.rtorrent.rc.custom', $customConfig);

            $result = $this->pmssExecArgvCommand([PHP_BINARY, $fixture['script']]);

            $this->assertSame(0, $result['rc'], $result['output']);
            $this->assertFalse(is_file($fixture['observed']), 'Custom named throttle should skip plugin restore');
        }
    }

    public function testStartupHelperIgnoresCommentedCustomThrottleExample(): void
    {
        $fixture = $this->startupFixture('return true;');
        $this->pmssWriteFile(dirname($fixture['script']).'/.rtorrent.rc.custom', "# throttle.up = thr_0, 64\n");

        $result = $this->pmssExecArgvCommand([PHP_BINARY, $fixture['script']]);

        $this->assertSame(0, $result['rc'], $result['output']);
        $this->assertTrue(is_file($fixture['observed']), 'Commented example should not suppress plugin restore');
    }

    public function testSkeletonSchedulesAndDistributesStartupHelper(): void
    {
        $customConfig = $this->pmssAssertRepoFileContainsAndOmitsStrings('etc/skel/.rtorrent.rc.custom', [], ['initplugins.php']);
        $this->assertSame(1, substr_count($customConfig,
            'schedule2 = throttle_init,5,0,"execute.nothrow=sh,-c,php ~/.rtorrentThrottleInit.php& exit 0"'));

        // The skeleton update delivers the helper to an account that already exists.
        $home = $this->pmssMakeTempDir('pmss-throttle-delivery-home-');
        $skeleton = $this->pmssMakeTempDir('pmss-throttle-delivery-skel-');
        $this->pmssEnsureDir($home.'/fixtur01');
        $this->pmssWriteFile($skeleton.'/.rtorrentThrottleInit.php', $this->pmssReadRepoFile('etc/skel/.rtorrentThrottleInit.php'));
        $this->pmssRunInlinePhp('require '.var_export($this->pmssRepoPath('scripts/lib/update.php'), true).'; require '.var_export($this->pmssRepoPath('scripts/lib/update/users.php'), true)
            .'; pmssUserApplySkeletonFiles(["user" => "fixtur01", "home" => getenv("PMSS_HOME_DIR")."/fixtur01"]);', ['PMSS_HOME_DIR' => $home, 'PMSS_SKEL_DIR' => $skeleton], '2>&1');
        $this->assertSame($this->pmssReadRepoFile('etc/skel/.rtorrentThrottleInit.php'), $this->pmssReadFileOrEmpty($home.'/fixtur01/.rtorrentThrottleInit.php'));
    }

    /** Build a customer-home fixture with a narrow throttle plugin stub. */
    private function startupFixture(string $obtainResult): array
    {
        $home = $this->pmssMakeTempDir('pmss-rtorrent-throttle-');
        $phpRoot = $this->pmssEnsureDir($home.'/www/rutorrent/php');
        $script = $home.'/.rtorrentThrottleInit.php';
        $observed = $home.'/throttle-observed.json';
        copy($this->pmssRepoPath('etc/skel/.rtorrentThrottleInit.php'), $script);
        $this->pmssWriteFile($home.'/www/rutorrent/plugins/throttle/throttle.php', '<?php
class rThrottle
{
    public static function load()
    {
        return new self();
    }
    public function obtain()
    {
        file_put_contents('.var_export($observed, true).', json_encode([
            "user" => $_SERVER["REMOTE_USER"] ?? "",
            "cwd" => getcwd(),
        ]));
        '.$obtainResult.'
    }
}
');

        return ['script' => $script, 'observed' => $observed, 'php_root' => $phpRoot];
    }
}
