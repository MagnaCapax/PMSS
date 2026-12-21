<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/EntrypointFixtureTestCase.php';
require_once dirname(__DIR__, 2).'/torrentClients/catalog.php';
require_once dirname(__DIR__, 2).'/torrentClients/store.php';
require_once dirname(__DIR__, 2).'/torrentClients/projection.php';
require_once dirname(__DIR__, 2).'/user/watchdog.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/configureSettings.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/configureTorrentClientsSwitch.php';

/** Exercise the pinned catalog and customer selection without a live daemon. */
final class TorrentClientsCuratedRtorrentTest extends EntrypointFixtureTestCase
{
    private function entries(): array
    {
        return array_values(array_filter(\pmssTorrentClientsCatalogLoad(
            dirname(__DIR__, 4).'/etc/seedbox/config/torrentClients.json'), static function ($entry) {
                return $entry['client'] === 'rtorrent';
            }));
    }

    public function testPinnedStaticEntryPreservesSystemBuildWith016Default(): void
    {
        [$system, $entry] = $this->entries();
        $this->assertSame(['client' => 'rtorrent', 'version' => 'system', 'url' => [], 'sha256' => '',
            'kind' => 'system', 'compatFamily' => 'rtorrent', 'cve' => [], 'disabled' => false,
            'isDefault' => false, 'binary' => '/usr/local/bin/rtorrent'], $system);
        $defaults = array_values(array_filter($this->entries(), static function (array $candidate): bool { return $candidate['isDefault']; }));
        $this->assertSame(['0.16'], array_column($defaults, 'compatFamily'), 'Exactly one default, from the 0.16 family');
        $this->pmssAssertArraySubsetSame(['kind' => 'static', 'compatFamily' => '0.9.8'], $entry);
        $this->assertMatches('/\A[a-f0-9]{64}\z/', $entry['sha256']);
        $this->assertFalse($entry['isDefault']);
        // Offered again with the bundled ruTorrent compatibility patches (ADR 0146).
        $this->assertFalse($entry['disabled']);
    }

    public function testInstalledProjectionReachesGenericPickerAndExecutorLaunch(): void
    {
        $root = $this->pmssMakeTempDir('pmss-rtorrent-curated-');
        $store = $root.'/pmss/clients';
        $this->pmssEnsureDir(dirname($store));
        $entry = $this->entries()[1];
        // Executable fixture bytes stand in for the separately verified upstream artifact.
        $bytes = "#!/bin/sh\nprintf 'selected-rtorrent'\n";
        $entry['sha256'] = hash('sha256', $bytes);
        // Exercise the mechanism, not the catalog's current offer.
        $entry['disabled'] = false;
        $this->pmssWithEnv(['PMSS_TORRENT_CLIENTS_STORE_ROOT' => $store], function () use ($entry, $root, $store, $bytes): void {
            $projection = $root.'/public/catalog.json';
            $this->assertTrue(\pmssTorrentClientsProjectionWrite([$entry], $projection));
            $this->assertSame([], \pmssConfigureTorrentClientVersionsRead($projection, 'rtorrent'));
            $this->assertSame(['rtorrent/0.9.8-r16' => 'installed'], \pmssTorrentClientsStoreConverge([$entry], [
                'root' => $store,
                'install' => static function ($row, $binary) use ($bytes): bool {
                    return file_put_contents($binary, $bytes) === strlen($bytes);
                },
            ] + self::pmssMakeCallbacks(['free' => 10 * 1024 ** 3, 'size' => 0, 'log' => null])));
            $this->assertTrue(\pmssTorrentClientsProjectionWrite([$entry], $projection));
            $this->assertSame(['0.9.8-r16'], array_keys(\pmssConfigureTorrentClientVersionsRead($projection, 'rtorrent')));
            $home = $root.'/t';
            $this->pmssEnsureDir($home.'/bin/rtorrent');
            $binary = $store.'/rtorrent/0.9.8-r16/rtorrent';
            symlink(dirname($binary), $home.'/bin/rtorrent/default');
            $this->assertSame($binary, \pmssTorrentClientResolve($home, 'rtorrent', $projection, $store));
            $result = $this->pmssExecShellCommand(\pmssRtorrentExecutorCommand($home, $projection, $store), [], '');
            $this->pmssAssertArraySubsetSame(['rc' => 0, 'lines' => ['selected-rtorrent']], $result);
            $this->assertFalse(is_link($store.'/rtorrent/default'));
            unlink($binary);
            $this->assertTrue(\pmssTorrentClientsProjectionWrite([$entry], $projection));
            $this->assertSame([], \pmssConfigureTorrentClientVersionsRead($projection, 'rtorrent'));
        });
    }

    public function testSystemRepointAndRestartPreflightPreserveStoppedAccounts(): void
    {
        $home = $this->pmssMakeTempDir('pmss-rtorrent-switch-');
        $this->pmssEnsureDir($home.'/bin/rtorrent');
        symlink('/missing', $home.'/bin/rtorrent/default');
        $this->assertTrue(\pmssConfigureTorrentClientOtherRepoint($home, 'rtorrent', 'system'));
        $this->assertFalse(is_link($home.'/bin/rtorrent/default'));
        $this->assertTrue(\pmssConfigureTorrentClientOtherStop($home, 'rtorrent'));
        $this->assertFalse(\pmssConfigureTorrentClientOtherStart($home, 'rtorrent', 'system'));
        $this->assertFalse(\pmssConfigureTorrentClientOtherStart($home, 'rtorrent', '0.9.8-r16'));
        $this->assertFalse(file_exists($home.'/www/.rtorrentRestart'));
        $this->pmssWriteFile($home.'/.rtorrentDisable', '');
        $result = \pmssConfigureTorrentClientOtherSwitch($home,
            ['client' => 'rtorrent', 'version' => '0.9.8-r16'],
            ['versions' => ['0.9.8-r16' => ['kind' => 'static']]]);
        $this->assertSame(409, $result['status']);
        $this->assertFalse(is_dir($home.'/.config'));
    }

    public function testWatchdogAcceptsSameMajorMainThreadWithSelectedStorePath(): void
    {
        $root = $this->pmssMakeTempDir('pmss-rtorrent-watchdog-');
        $probe = $root.'/pgrep';
        // Mimic pgrep matching the 0.9.8 main thread; never inspect a live PID.
        $this->pmssWriteExecutableFile($probe, "#!/bin/sh\ncase \"\$*\" in *'^rtorrent'*) printf '123\\n';; *) exit 1;; esac\n");
        $this->pmssWithPathPrefix($root, function (): void {
            $this->assertSame([123], \pmssUserWatchdogProcessPids('fixtur01', '^rtorrent'));
        });
    }

    /** Run the real executor script with every child and sleep replaced by shims; returns the number of children launched and its log. */
    private function executorRun(bool $stopped): array
    {
        $home = $this->pmssMakeTempDir('pmss-executor-stop-');
        $this->pmssWriteFile($home.'/.scriptsInc.php', '<?php');
        if ($stopped) $this->pmssWriteFile($home.'/.rtorrentDisable', '');
        $source = $this->pmssEntrypointFileSource('etc/skel/.rtorrentExecute.php', []);
        $script = $this->pmssWriteFile($home.'/.rtorrentExecute.php', <<<'PHP'
<?php
namespace PMSS\ExecutorStopFixture;
$children = 0;
$logs = [];
function writeLog($message) { $GLOBALS['logs'][] = $message; }
function sleep($seconds) { return 0; }
function system($command) { return ''; }
function proc_open($command, $descriptors, &$pipes) {
    if (++$GLOBALS['children'] === 2) throw new \RuntimeException('fixture complete');
    return fopen('php://memory', 'w+');
}
function proc_get_status($process) { return ['running' => false, 'signaled' => false, 'exitcode' => 0]; }
function proc_close($process) { fclose($process); return -1; }
register_shutdown_function(static function () { echo json_encode(['children' => $GLOBALS['children'], 'logs' => $GLOBALS['logs']]); });
try {
PHP
            .$source
            ."\n} catch (\\RuntimeException \$error) {\nif (\$error->getMessage() !== 'fixture complete') throw \$error;\n}\n");
        return $this->pmssRunInlinePhpJson('chdir('.var_export($home, true).'); require '.var_export($script, true).';', [], '2>&1');
    }

    public function testExecutorStaysStoppedWhileTheStopMarkerExists(): void
    {
        // Stop in Apps must hold: with the stop marker the executor launches nothing and leaves; without it a child starts.
        $stopped = $this->executorRun(true);
        $this->assertSame(0, $stopped['children']);
        $this->assertTrue(in_array('rtorrent stopped in Apps (.rtorrentDisable); executor exiting', $stopped['logs'], true));
        $running = $this->executorRun(false);
        $this->assertTrue($running['children'] >= 1, 'Without the marker the executor launches rTorrent');
    }
    public function testRtorrent016EntriesArePinnedAndLaunchWithDeprecatedRedirects(): void
    {
        $root = $this->pmssMakeTempDir('pmss-rtorrent-016-');
        $store = $root.'/clients';
        $projection = $root.'/catalog.json';
        $rows = [];
        foreach ($this->entries() as $row) {
            if ($row['kind'] === 'system') continue;
            // The fixture prints its argv so the test sees the exact launch arguments.
            $this->pmssWriteExecutableFile($store.'/rtorrent/'.$row['version'].'/rtorrent', "#!/bin/sh\nprintf '%s|' \"\$@\"\n");
            $row['disabled'] = false;
            $rows[] = $row;
        }
        $this->pmssWithEnv(['PMSS_TORRENT_CLIENTS_STORE_ROOT' => $store], function () use ($rows, $projection): void {
            $this->assertTrue(\pmssTorrentClientsProjectionWrite($rows, $projection));
        });
        $home = $root.'/t';
        $this->pmssEnsureDir($home.'/bin/rtorrent');
        $caDefault = 'branch = "network.http.cacert=", "cat=", "network.http.capath=", "cat=", '
            .'"network.http.cacert.set=/etc/ssl/certs/ca-certificates.crt"';
        // Existing rc files need no regeneration; only 0.16 receives the IPv6 command.
        $this->pmssWriteFiles($home, ['.rtorrent.rc' => "try_import = .rtorrent.rc.custom\n",
            '.rtorrent.rc.custom' => "network.http.cacert.set = /custom/ca.pem\n"]);
        foreach (['0.16.25', '0.16.26', '0.9.8-r16', '0.9.8-stickz7.2'] as $version) {
            symlink($store.'/rtorrent/'.$version, $home.'/bin/rtorrent/default');
            $result = $this->pmssExecShellCommand(\pmssRtorrentExecutorCommand($home, $projection, $store), [], '');
            $this->pmssAssertArraySubsetSame(['rc' => 0, 'lines' => ['-O|'.$caDefault.'|'
                .(strpos($version, '0.16.') === 0 ? '-D|-O|network.block.ipv6.set = yes|' : '')]], $result);
            $this->assertSame("try_import = .rtorrent.rc.custom\n", file_get_contents($home.'/.rtorrent.rc'));
            $this->assertSame("network.http.cacert.set = /custom/ca.pem\n", file_get_contents($home.'/.rtorrent.rc.custom'));
            unlink($home.'/bin/rtorrent/default');
        }
        $this->assertFalse(\pmssRtorrentDeprecatedRedirects('0.16.25', $root.'/missing.json'));
    }

    public function testTemplateGuardsTheOnlyRcLinesThatDifferBetweenFamilies(): void
    {
        $rc = $this->pmssReadRepoFile('etc/seedbox/config/template.rtorrent.rc');
        // 0.16 rejects encoding.add even with -D; it must only run inside the 0.9.8 branch.
        $this->assertSame(1, preg_match_all('/encoding\.add/', preg_replace('/^#.*$/m', '', $rc)));
        $this->assertStringContainsString('branch = ((equal, ((system.client_version)), ((cat, "0.9.8")))), '
            .'((encoding.add, utf8)), ((cat))', $rc);
        // ADR 0114: every build binds IPv4; the IPv6 block is catch-wrapped because 0.9.8 has no such command.
        $this->assertMatches('/^network\.bind_address\.set = 0\.0\.0\.0$/m', $rc);
        $this->assertMatches('/^catch = \{"network\.block\.ipv6\.set=yes"\}$/m', $rc);
        $this->assertSame(0, preg_match('/^encoding\.add/m', $rc));
    }
    public function testProjectionDoesNotOfferDisabledInstalledBuilds(): void
    {
        $root = $this->pmssMakeTempDir('pmss-rtorrent-disabled-');
        $store = $root.'/clients';
        $projection = $root.'/catalog.json';
        $rows = [];
        foreach ($this->entries() as $row) {
            if ($row['kind'] === 'system') continue;
            $this->pmssWriteRelativeFile($store, 'rtorrent/'.$row['version'].'/rtorrent', "#!/bin/sh\n");
            // Model withdrawal independently of which versions the shipped catalog offers.
            $row['disabled'] = $row['version'] !== '0.9.8-stickz7.2';
            $row['isDefault'] = false;
            $rows[] = $row;
        }
        $this->pmssWithEnv(['PMSS_TORRENT_CLIENTS_STORE_ROOT' => $store], function () use ($rows, $projection): void {
            $this->assertTrue(\pmssTorrentClientsProjectionWrite($rows, $projection));
        });
        // Every installed build is on disk; only the enabled one is offered.
        $this->assertSame(['0.9.8-stickz7.2'], array_keys(\pmssConfigureTorrentClientVersionsRead($projection, 'rtorrent')));
        $home = $root.'/t';
        $this->pmssEnsureDir($home.'/bin/rtorrent');
        symlink($store.'/rtorrent/0.16.25', $home.'/bin/rtorrent/default');
        // An account that selected a now-disabled build runs the system build again.
        $this->assertSame('/usr/local/bin/rtorrent', \pmssRtorrentExecutorCommand($home, $projection, $store));
    }
}
