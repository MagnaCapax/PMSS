<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/EntrypointFixtureTestCase.php';
require_once __DIR__.'/../../user/traffic.php';
require_once __DIR__.'/../../user/trafficLimit.php';

class UserTrafficStateHelpersTest extends EntrypointFixtureTestCase
{
    protected function pmssTempDirFixtureArguments(): array { return ['tempDir', 'pmss-traffic-state-']; }

    public function testSharedTrafficPayloadReaderReturnsSerializedArrays(): void
    {
        $path = $this->tempDir.'/traffic-data-array';
        $expected = ['raw' => ['month' => 1536.4], 'extra' => ['week' => 12]];
        $this->pmssWriteSerializedFixture($path, $expected);

        $this->assertEquals($expected, \pmssReadSerializedArrayFile($path));
    }

    public function testSharedTrafficReadersRejectSymlinkedFile(): void
    {
        $target = $this->tempDir.'/traffic-data-target';
        $this->pmssWriteSerializedFixture($target, ['raw' => ['month' => 2048]]);
        $link = $this->tempDir.'/traffic-data-link-for-array-reader';
        $this->pmssCreateSymlinkOrSkip($target, $link);

        $this->assertEquals(null, \pmssReadSerializedArrayFile($link));
        $this->assertEquals(0, \pmssReadUserTrafficMonth($link));
    }

    public function testReadUserTrafficMonthHandlesPayloadCases(): void
    {
        foreach ([
            ['missing', null, 0],
            ['invalid', 'not serialized', 0],
            ['missing-raw', serialize([]), 0],
            ['null-raw', serialize(['raw' => null]), 0],
            ['empty-raw', serialize(['raw' => []]), 0],
            ['string-raw', serialize(['raw' => '1536']), 0],
            ['integer-raw', serialize(['raw' => 1536]), 0],
            ['boolean-raw', serialize(['raw' => true]), 0],
            ['object-raw', serialize(['raw' => (object) ['month' => 1536]]), 0],
            ['array-month', serialize(['raw' => ['month' => [1536]]]), 0],
            ['object-month', serialize(['raw' => ['month' => (object) ['value' => 1536]]]), 0],
            ['missing-month', serialize(['raw' => ['week' => 128]]), 0],
            ['valid', serialize(['raw' => ['month' => 1536.4]]), 1536],
        ] as [$name, $payload, $expected]) {
            $path = $this->tempDir.'/traffic-data-'.$name;
            if ($payload !== null) $this->pmssWriteFile($path, $payload);

            $this->assertEquals($expected, \pmssReadUserTrafficMonth($path), 'case '.$name);
        }
    }

    public function testTrafficRawMonthPreservesNumericConversions(): void
    {
        foreach ([
            [0, 0.0],
            ['0', 0.0],
            [1536, 1536.0],
            [1536.4, 1536.4],
            ['1536.4', 1536.4],
            [-12, -12.0],
            ['1e3', 1000.0],
        ] as [$month, $expected]) {
            $this->assertSame($expected, \pmssTrafficRawMonthMiB(['raw' => ['month' => $month]]));
        }
    }

    public function testTrafficDataPathsUseEnvOverrideAndModeSuffix(): void
    {
        $this->pmssWithEnv(['PMSS_HOME_DIR' => $this->tempDir.'/home'], function (): void {
            $paths = \pmssTrafficDataPaths('fixtur01');

            $this->assertEquals($this->tempDir.'/home/fixtur01/.trafficDataIngressLocal', $paths['ingressLocal']);
        });
    }

    public function testTrafficDataPathsExposeCanonicalKeys(): void
    {
        $this->assertEquals([
            'normal' => $this->tempDir.'/home/fixtur01/.trafficData',
            'local' => $this->tempDir.'/home/fixtur01/.trafficDataLocal',
            'ingress' => $this->tempDir.'/home/fixtur01/.trafficDataIngress',
            'ingressLocal' => $this->tempDir.'/home/fixtur01/.trafficDataIngressLocal',
        ], \pmssTrafficDataPaths('fixtur01', $this->tempDir.'/home'));
    }

    public function testTrafficDataPathKeyCharacterizationCoversModeAndBucketMatrix(): void
    {
        $this->assertEquals([
            'normal',
            'local',
            'ingress',
            'ingressLocal',
            'normal',
        ], [
            \pmssTrafficDataPathKey(false, 'egress'),
            \pmssTrafficDataPathKey(true, 'egress'),
            \pmssTrafficDataPathKey(false, 'ingress'),
            \pmssTrafficDataPathKey(true, 'ingress'),
            \pmssTrafficDataPathKey(false, 'bogus'),
        ]);
    }

    public function testManagedDirsEnsureContinuesAfterUnsafeDirectory(): void
    {
        $unsafeTarget = $this->pmssEnsureDir($this->tempDir.'/runtime-target');
        $unsafePath = $this->tempDir.'/runtime-link';
        $safePath = $this->tempDir.'/runtime-safe';
        $failures = [];
        $this->pmssCreateSymlinkOrSkip($unsafeTarget, $unsafePath);

        \pmssManagedDirsEnsure([
            $unsafePath => 0755,
            $safePath => 0600,
        ], $this->pmssMakeArrayLogger($failures));

        $this->assertEquals([$unsafePath], $failures);
        $this->assertTrue(is_dir($safePath));
    }

    public function testManagedSerializedTargetsWriteKeepsHealthyTargetsAfterFailure(): void
    {
        $goodPath = $this->tempDir.'/traffic-data-good';
        $badTarget = $this->tempDir.'/traffic-data-target';
        $badPath = $this->tempDir.'/traffic-data-link-for-writer';
        $payload = ['raw' => ['month' => 42.0], 'daily' => []];
        $failures = [];
        $this->pmssWriteFile($badTarget, 'seed');
        $this->pmssCreateSymlinkOrSkip($badTarget, $badPath);

        $result = \pmssManagedSerializedTargetsWrite(serialize($payload), [
            [$goodPath, 'root', 0600, false],
            [$badPath, 'root', 0600, false],
        ], $this->pmssMakeArrayLogger($failures));

        $this->assertFalse($result);
        $this->assertEquals([$badPath], $failures);
        $this->assertEquals($payload, \pmssReadSerializedArrayFile($goodPath));
        $this->assertEquals('seed', file_get_contents($badTarget));
    }

    public function testTrafficSeedInitialStateSeedsHomePayloadsAndReportsRuntimeWarnings(): void
    {
        $homeDir = $this->tempDir.'/home';
        $runtimeDir = $this->tempDir.'/runtime';
        $messages = [];
        $this->pmssEnsureDir($homeDir.'/fixtur01');

        $this->assertFalse(\pmssTrafficSeedInitialState('fixtur01', $homeDir, $runtimeDir, $this->pmssMakeArrayLogger($messages)));

        $expected = ['raw' => array_fill_keys(array_keys(\pmssStatsCompareTimesBuild(0)), 0.0), 'daily' => []];
        foreach ([
            $homeDir.'/fixtur01/.trafficData',
            $homeDir.'/fixtur01/.trafficDataLocal',
        ] as $path) {
            $this->assertEquals($expected, \pmssReadSerializedArrayFile($path));
        }
        $this->pmssAssertMessagesContain($messages, '[WARN] Failed to write traffic state for fixtur01 at '.$runtimeDir.'/trafficStats/fixtur01');
        $this->pmssAssertMessagesContain($messages, '[WARN] Failed to write traffic state for fixtur01-localnet at '.$runtimeDir.'/trafficStats/fixtur01-localnet');
    }

    public function testReadUserTrafficStatesRejectsInvalidUsernameBeforePathResolution(): void
    {
        $this->pmssWriteFile(
            $this->tempDir.'/home/fixtur01/evil/.trafficData',
            serialize(['raw' => ['month' => 4096]])
        );

        $this->pmssWithEnv(['PMSS_HOME_DIR' => $this->tempDir.'/home'], function (): void {
            $this->assertEquals([], \pmssReadUserTrafficStates('fixtur01/evil'));
        });
    }

    public function testTrafficLimitAndStatsPathsHonorExplicitBases(): void
    {
        $this->assertEquals([
            'limit' => $this->tempDir.'/home/fixtur01/.trafficLimit',
            'stats' => $this->tempDir.'/runtime/trafficStats/fixtur01-localnet',
        ], [
            'limit' => \pmssTrafficLimitPath('fixtur01', $this->tempDir.'/home'),
            'stats' => \pmssTrafficStatsPath('fixtur01-localnet', null, $this->tempDir.'/runtime'),
        ]);
    }

    public function testTrafficStorageSaveRejectsSymlinkedRuntimeStatsFile(): void
    {
        $runtime = $this->tempDir.'/runtime';
        $target = $this->pmssWriteFile($this->tempDir.'/runtime-target', 'keep-me');
        $statsPath = \pmssTrafficStatsPath('fixtur01', null, $runtime);
        // The stats file is published as root:root and its directory is 0600, so the save runs as root: as any other account it
        // fails before it meets the link and proves nothing. A user namespace that maps the caller to root stands in for root.
        $script = 'require_once '.var_export(dirname(__DIR__, 2).'/user/traffic.php', true).'; $messages = [];'
            .'$storage = new TrafficStorage(["home_dir" => '.var_export($this->tempDir.'/home', true).', "runtime_dir" => '.var_export($runtime, true)
            .', "logger" => static function ($line) use (&$messages) { $messages[] = $line; }]);'
            .'$storage->ensureRuntime(); symlink('.var_export($target, true).', '.var_export($statsPath, true).');'
            .'$storage->save("fixtur01", ["raw" => ["month" => 2048]]);'
            .'echo json_encode(["messages" => $messages, "link" => is_link('.var_export($statsPath, true).'), "target" => file_get_contents('.var_export($target, true).')]);';
        $argv = [PHP_BINARY, '-r', $script];
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            $prefix = ['/usr/bin/unshare', '--user', '--map-root-user'];
            if (!is_executable('/usr/bin/unshare') || $this->pmssExecShellCommand($this->pmssBuildArgvCommand(array_merge($prefix, ['true'])))['rc'] !== 0) {
                throw new SkipTest('needs root or unprivileged user namespaces (unshare --user --map-root-user)');
            }
            $argv = array_merge($prefix, $argv);
        }
        $run = $this->pmssExecShellCommand($this->pmssBuildArgvCommand($argv));
        // The stats directory is 0600; open it so the test cleanup can remove what the save left in it.
        @chmod($runtime.'/trafficStats', 0700);
        $result = json_decode((string) end($run['lines']), true);
        $this->assertTrue(is_array($result), 'the save could not run as root: '.substr($run['output'], 0, 600));

        $this->assertEquals('keep-me', $result['target']);
        $this->assertTrue($result['link']);
        $this->pmssAssertMessagesContain($result['messages'], '[WARN] Failed to write traffic state for fixtur01 at '.$statsPath);
    }

    public function testTrafficStorageEnsureRuntimeRejectsSymlinkedRuntimeDir(): void
    {
        $messages = [];
        $targetRuntime = $this->pmssEnsureDir($this->tempDir.'/runtime-target');
        $runtimeLink = $this->tempDir.'/runtime-link';
        $this->pmssCreateSymlinkOrSkip($targetRuntime, $runtimeLink);

        $storage = new \TrafficStorage([
            'home_dir' => $this->tempDir.'/home',
            'runtime_dir' => $runtimeLink,
            'logger' => $this->pmssMakeArrayLogger($messages),
        ]);

        $storage->ensureRuntime();

        $this->assertTrue(is_link($runtimeLink));
        $this->assertTrue(!is_dir($targetRuntime.'/trafficStats'));
        $this->pmssAssertMessagesContain($messages, '[WARN] Unable to prepare traffic runtime directory '.$runtimeLink);
    }

    public function testTrafficStorageSaveRejectsSymlinkedHomeTrafficFile(): void
    {
        $homeDir = $this->tempDir.'/home';
        $runtimeDir = $this->tempDir.'/runtime';
        $messages = [];
        $this->pmssEnsureDir($homeDir.'/fixtur01');

        $storage = new \TrafficStorage([
            'home_dir' => $homeDir,
            'runtime_dir' => $runtimeDir,
            'logger' => $this->pmssMakeArrayLogger($messages),
        ]);
        $storage->ensureRuntime();

        $target = $this->pmssWriteFile($this->tempDir.'/home-target', 'keep-home');
        $homeTrafficPath = \pmssTrafficDataPaths('fixtur01', $homeDir)['normal'];
        $this->pmssCreateSymlinkOrSkip($target, $homeTrafficPath);

        $storage->save('fixtur01', ['raw' => ['month' => 4096]]);

        $this->assertEquals('keep-home', file_get_contents($target));
        $this->assertTrue(is_link($homeTrafficPath));
        $this->pmssAssertMessagesContain($messages, '[WARN] Failed to write traffic state for fixtur01 at '.$homeTrafficPath);
    }

    public function testTrafficStorageSavePreservesIngressLocalnetRouting(): void
    {
        $homeDir = $this->tempDir.'/home';
        $statsDir = $this->tempDir.'/trafficStats';
        $payload = ['raw' => ['month' => 4096], 'daily' => ['today' => 2048]];
        $this->pmssEnsureDir($homeDir.'/fixtur01');
        $this->pmssEnsureDir($statsDir);

        $storage = new \TrafficStorage([
            'home_dir' => $homeDir,
            'stats_dir' => $statsDir,
            'traffic_mode' => 'ingress',
        ]);
        $storage->save('fixtur01-localnet', $payload);

        $this->assertEquals($payload, \pmssReadSerializedArrayFile($homeDir.'/fixtur01/.trafficDataIngressLocal'));
        $this->assertEquals($payload, \pmssReadSerializedArrayFile($statsDir.'/fixtur01-localnet'));
    }

    public function testTrafficStorageSaveRejectsInvalidUserKeys(): void
    {
        $storage = new \TrafficStorage([
            'home_dir' => $this->tempDir.'/home',
            'runtime_dir' => $this->tempDir.'/runtime',
        ]);
        $storage->ensureRuntime();

        foreach ([
            '../evil' => [
                $this->tempDir.'/runtime/trafficStats/../evil',
                $this->tempDir.'/home/../evil/.trafficData',
            ],
            'fixtur01-localnet-extra' => [
                $this->tempDir.'/runtime/trafficStats/fixtur01-localnet-extra',
                $this->tempDir.'/home/fixtur01/.trafficDataIngressLocal',
            ],
        ] as $userKey => $unexpectedPaths) {
            $storage->save($userKey, ['raw' => ['month' => 1024]]);
            foreach ($unexpectedPaths as $path) {
                $this->assertTrue(!file_exists($path), $userKey.' wrote '.$path);
            }
        }
    }

    public function testTrafficLimitReadGiBFileRejectsSymlinkedFile(): void
    {
        $target = $this->pmssWriteFile($this->tempDir.'/limit-target', "500\n");
        $link = $this->tempDir.'/limit-link';
        $this->pmssCreateSymlinkOrSkip($target, $link);

        $this->assertEquals(0, \pmssTrafficLimitReadGiBFile($link));
    }

    public function testIntegerSettingReaderRejectsLinkedOversizedAndControlEntries(): void
    {
        $path = $this->tempDir.'/limit-managed';
        $parser = static function ($raw, ?string &$error): ?int {
            return \pmssIntegerSettingParseNonNegative($raw, 'GiB', $error);
        };
        $this->pmssWriteFile($path, "500\n");
        $this->assertTrue(link($path, $this->tempDir.'/limit-second-name'));
        $this->assertSame(0, \pmssIntegerSettingFileRead($path, $parser));

        unlink($this->tempDir.'/limit-second-name');
        $this->pmssWriteFile($path, str_repeat('5', 257));
        $this->assertSame(0, \pmssIntegerSettingFileRead($path, $parser));
        $this->pmssWriteFile($path, "500\0");
        $this->assertSame(0, \pmssIntegerSettingFileRead($path, $parser));
    }

    public function testTrafficLimitReadGiBFileHandlesContentCases(): void
    {
        foreach ([
            ['missing', null, 0],
            ['plain', "500\n", 500],
            ['suffixed', "750GiB\n", 750],
            ['invalid', "five hundred\n", 0],
        ] as [$name, $payload, $expected]) {
            $path = $this->tempDir.'/limit-'.$name;
            if ($payload !== null) $this->pmssWriteFile($path, $payload);

            $this->assertEquals($expected, \pmssTrafficLimitReadGiBFile($path), 'case '.$name);
        }
    }

    public function testIntegerSettingFileReadOrNullTellsAbsentFromUnreadable(): void
    {
        foreach ([
            ['missing', null, 0],
            ['plain', "500\n", 500],
            ['suffixed', "750GiB\n", 750],
            ['zero', "0\n", 0],
            ['invalid', "five hundred\n", null],
            ['empty', '', null],
        ] as [$name, $payload, $expected]) {
            $path = $this->tempDir.'/limit-or-null-'.$name;
            if ($payload !== null) $this->pmssWriteFile($path, $payload);

            $this->assertSame($expected, \pmssIntegerSettingFileReadOrNull($path, 'pmssTrafficLimitParseGiB'), 'case '.$name);
        }
        $dir = $this->tempDir.'/limit-or-null-dir';
        mkdir($dir);
        $this->assertSame(null, \pmssIntegerSettingFileReadOrNull($dir, 'pmssTrafficLimitParseGiB'), 'a directory is present but unreadable');
    }

    public function testTrafficLimitsCronKeepsThrottleWhenLimitUnreadable(): void
    {
        // A limit that cannot be read is not "unlimited": the throttle stays as it is and nothing is changed for the account.
        $unreadable = $this->observeTrafficLimitsCron('directory');
        $this->assertSame([], $unreadable['events'], 'nothing is cleared or reconciled for an unreadable limit');
        $this->assertTrue(strpos($unreadable['stdout'], "Keeping fixtur01's throttle state, traffic limit file unreadable") !== false, $unreadable['stdout']);
        // A limit that is really absent means unlimited: the throttle is cleared.
        $this->assertSame([['clear', 'fixtur01']], $this->observeTrafficLimitsCron('absent')['events']);
        // A readable limit goes on to the usage check; without usage data the throttle is only reconciled, never cleared as unlimited.
        $this->assertSame([['reconcile', 'fixtur01']], $this->observeTrafficLimitsCron('500')['events']);
    }

    public function testTrafficLimitStateReadHandlesBaseAndBonusCases(): void
    {
        foreach ([
            ['combined', "5\n", "2GiB\n", ['limitGiB' => 5, 'bonusGiB' => 2, 'effectiveLimitGiB' => 7, 'limitKnown' => true]],
            ['bonus-only', null, "9\n", ['limitGiB' => 0, 'bonusGiB' => 9, 'effectiveLimitGiB' => 0, 'limitKnown' => false]],
            // A display value: a bonus above the base is shown as the enforcer applies it (ADR 0213).
            ['bonus-above-base', "5\n", "20\n", ['limitGiB' => 5, 'bonusGiB' => 20, 'effectiveLimitGiB' => 25, 'limitKnown' => true]],
            ['bonus-at-base', "5\n", "5\n", ['limitGiB' => 5, 'bonusGiB' => 5, 'effectiveLimitGiB' => 10, 'limitKnown' => true]],
        ] as [$name, $limitPayload, $bonusPayload, $expected]) {
            $limitPath = $this->tempDir.'/traffic-limit-'.$name;
            $bonusPath = $this->tempDir.'/bonus-traffic-'.$name;
            if ($limitPayload !== null) $this->pmssWriteFile($limitPath, $limitPayload);
            $this->pmssWriteFile($bonusPath, $bonusPayload);

            $this->assertEquals($expected, \pmssTrafficLimitStateRead($limitPath, $bonusPath), 'case '.$name);
        }
    }

    public function testTrafficLimitKnownMatchesBothReaderCopies(): void
    {
        // Separate processes ensure function_exists guards cannot hide either implementation.
        foreach (['etc/skel/www/userTrafficLimit.php', 'scripts/lib/user/trafficLimit.php'] as $reader) {
            foreach ([null, '', " \t\n", 'invalid', '-1', "0\n", "500GiB\n"] as $index => $payload) {
                $path = $this->tempDir.'/known-limit-'.$index;
                if ($payload !== null) $this->pmssWriteFile($path, $payload);
                $output = $this->pmssRunInlinePhpRequire($this->pmssRepoPath($reader),
                    'echo json_encode(pmssTrafficLimitStateRead('.var_export($path, true).'));', [], '2>&1');
                $state = $this->pmssDecodeJsonArray($output);
                $this->assertSame($index >= 5, $state['limitKnown'], $reader.' case '.$index);
                $this->assertSame($index === 6 ? 500 : 0, $state['limitGiB'], $reader.' case '.$index);
            }
            $path = $this->pmssEnsureDir($this->tempDir.'/known-limit-directory');
            $output = $this->pmssRunInlinePhpRequire($this->pmssRepoPath($reader),
                'echo json_encode(pmssTrafficLimitStateRead('.var_export($path, true).'));', [], '2>&1');
            $this->assertSame(false, $this->pmssDecodeJsonArray($output)['limitKnown'], $reader.' non-file');
        }
    }


    /** Run scripts/cron/trafficLimits.php for fixtur01 with its limit file absent, a directory, or holding a GiB value; throttle actions recorded. */
    private function observeTrafficLimitsCron(string $limit): array
    {
        $runtime = $this->pmssMakeTempDir('pmss-traffic-cron-runtime-');
        $this->pmssEnsureDir($runtime.'/trafficLimits');
        if ($limit === 'directory') mkdir($runtime.'/trafficLimits/fixtur01');
        elseif ($limit !== 'absent') $this->pmssWriteFile($runtime.'/trafficLimits/fixtur01', $limit."\n");
        $source = $this->pmssEntrypointSource($this->pmssReadRepoFile('scripts/cron/trafficLimits.php'), '/^require_once [^\n]+;\n/m');
        $script = 'namespace { require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/outputFixture.php'), true).';require_once '.var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/user/trafficLimit.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/user/userConfigStore.php'), true).';'
            .'} namespace TrafficCronFixture { use UserConfigStore;'.<<<'PHP'
function pmssCronLockAcquire($name) { return true; }
function pmssDirEnsureExists($dir, $mode) { return true; }
function pmssListManagedUsersResult($script) { return []; }
function pmssListManagedUsersFromResult($result) { return ['fixtur01']; }
function networkLoadConfig() { return []; }
function pmssTrafficLimitThrottlePolicyFromNetworkConfig($config) { return ['defaultTrafficCapMbit' => 0, 'overageThrottleStages' => [], 'progressiveThrottleEnabled' => false, 'progressiveThrottleFloorPercent' => 0, 'progressiveThrottleGracePercent' => 0]; }
function pmssTrafficStatsPath($user) { return '/nonexistent/trafficStats/'.$user; }
function pmssLogFormatTimestampedLine($message) { return $message."\n"; }
function pmssTrafficLimitThrottleClearUnlimited($user, $marker) { $GLOBALS['events'][] = ['clear', $user]; return true; }
function pmssTrafficLimitThrottleReconcileWithoutUsage($user, $marker, $period) { $GLOBALS['events'][] = ['reconcile', $user]; }
function networkFireqosReconcile($config, $users) {}
$GLOBALS['events'] = [];
\pmssTestingStdoutShutdownCapture(static function ($output) { return json_encode(['events' => $GLOBALS['events'], 'stdout' => $output]); });
PHP;
        $script .= 'eval('.var_export('namespace TrafficCronFixture; use UserConfigStore;'.$source, true).'); }';
        $run = $this->pmssExecInlinePhp($script, ['PMSS_RUNTIME_DIR' => $runtime]);
        $result = json_decode((string) end($run['lines']), true);
        $this->assertTrue(is_array($result), 'traffic limits cron fixture run failed: '.str_replace("\n", ' // ', substr($run['output'], 0, 1200)));
        return $result;
    }
}
