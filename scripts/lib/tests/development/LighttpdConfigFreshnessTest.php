<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 3).'/util/userConfigLighttpd.php';

class LighttpdConfigFreshnessTest extends TestCase
{
    private $home;

    protected function pmssTempDirFixtureArguments(): array { return ['home', 'pmss-lighttpd-freshness-', 0700]; }

    protected function setUp(): void
    {
        parent::setUp();
        $this->pmssEnsureDir($this->home.'/.lighttpd/custom.d');
    }

    private function writeConfigFile(string $relativePath, string $content, int $mtime): string
    {
        $path = $this->pmssWriteRelativeFile($this->home, $relativePath, $content);
        touch($path, $mtime);

        return $path;
    }

    public function testNewestConfigMtimeIncludesCustomFragments(): void
    {
        $mainConfig = $this->writeConfigFile('.lighttpd.conf', 'main', 100);
        $this->writeConfigFile('.lighttpd/custom', 'custom', 110);
        $this->writeConfigFile('.lighttpd/custom.d/pmss-rclone.conf', 'rclone', 120);
        $this->writeConfigFile('.lighttpd/custom.d/pmss-deluge.conf', 'deluge', 130);
        // Keep directory-entry changes separate from the declared file mtimes.
        touch($this->home.'/.lighttpd/custom.d', 1);

        $this->assertSame(130, \pmssLighttpdNewestConfigMtime($this->home, $mainConfig));
    }

    public function testConfigNewerThanProcessTriggersReload(): void
    {
        $mainConfig = $this->writeConfigFile('.lighttpd.conf', 'main', 100);
        $this->writeConfigFile('.lighttpd/custom.d/pmss-deluge.conf', 'deluge', 200);
        touch($this->home.'/.lighttpd/custom.d', 1);

        $this->assertTrue(\pmssLighttpdConfigNewerThanProcess($this->home, $mainConfig, 150));
    }

    public function testProcessNewerThanConfigDoesNotReload(): void
    {
        $mainConfig = $this->writeConfigFile('.lighttpd.conf', 'main', 100);
        $this->writeConfigFile('.lighttpd/custom.d/pmss-deluge.conf', 'deluge', 200);
        touch($this->home.'/.lighttpd/custom.d', 1);

        $this->assertFalse(\pmssLighttpdConfigNewerThanProcess($this->home, $mainConfig, 250));
    }

    public function testMissingProcessStartFailsSoft(): void
    {
        $mainConfig = $this->writeConfigFile('.lighttpd.conf', 'main', 100);
        $this->writeConfigFile('.lighttpd/custom.d/pmss-deluge.conf', 'deluge', 200);

        $this->assertFalse(\pmssLighttpdConfigNewerThanProcess($this->home, $mainConfig, null));
    }

    public function testFragmentRemovalIsVisibleToTheFreshnessCheck(): void
    {
        $mainConfig = $this->writeConfigFile('.lighttpd.conf', 'main', 100);
        $fragment = $this->writeConfigFile('.lighttpd/custom.d/pmss-media-stack.conf', 'media', 120);
        // Creating the fragment moved the directory mtime to now; pin it so only the
        // unlink below can make the check true.
        touch($this->home.'/.lighttpd/custom.d', 1);
        $processStartTime = time() - 60;
        clearstatcache();
        $this->assertFalse(\pmssLighttpdConfigNewerThanProcess($this->home, $mainConfig, $processStartTime));

        // What --uninstall does: delete the fragment. The surviving files' mtimes do not
        // move, so before #874 the reload never fired and the removed proxy routes kept
        // answering 503. Unlinking moves the parent directory's mtime, which is the
        // signal the watched set now carries.
        unlink($fragment);
        clearstatcache();

        $this->assertTrue(\pmssLighttpdConfigNewerThanProcess($this->home, $mainConfig, $processStartTime));
    }

    public function testAddingAnyCustomDirectoryEntryTriggersReload(): void
    {
        $mainConfig = $this->writeConfigFile('.lighttpd.conf', 'main', 100);
        touch($this->home.'/.lighttpd/custom.d', 1);
        $processStartTime = time() - 60;
        clearstatcache();
        $this->assertFalse(\pmssLighttpdConfigNewerThanProcess($this->home, $mainConfig, $processStartTime));

        // Even a non-.conf entry with an old file mtime changes the directory.
        $this->writeConfigFile('.lighttpd/custom.d/readme.txt', 'added', 100);
        clearstatcache();

        $this->assertTrue(\pmssLighttpdConfigNewerThanProcess($this->home, $mainConfig, $processStartTime));
    }

    public function testContentEditToExistingNonConfFileDoesNotTriggerReload(): void
    {
        $mainConfig = $this->writeConfigFile('.lighttpd.conf', 'main', 100);
        $this->writeConfigFile('.lighttpd/custom.d/readme.txt', 'original', 110);
        touch($this->home.'/.lighttpd/custom.d', 1);

        $this->writeConfigFile('.lighttpd/custom.d/readme.txt', 'edited', 300);
        clearstatcache();

        $this->assertFalse(\pmssLighttpdConfigNewerThanProcess($this->home, $mainConfig, 150));
    }

    /** A fixed sub-second reading for the watched files, with a call counter. */
    private function exactReader(?float $value, int &$calls): callable
    {
        return static function (string $home, string $config) use ($value, &$calls): ?float {
            $calls++;
            return $value;
        };
    }

    /** Config on disk with whole-second mtime 1794000101; the second holds the process start 1794000101.31. */
    private function sameSecondConfig(): string
    {
        $mainConfig = $this->writeConfigFile('.lighttpd.conf', 'main', 1794000101);
        touch($this->home.'/.lighttpd/custom.d', 1);
        clearstatcache();

        return $mainConfig;
    }

    /** A boot fraction of .81 made every whole-second start read up to 0.81 s early: a config written just before the restart looked newer. */
    public function testConfigWrittenBeforeTheExactStartInTheSameSecondIsNotNewer(): void
    {
        $mainConfig = $this->sameSecondConfig();
        $calls = 0;
        // The truncated start is 1794000100; the exact one is 1794000101.31; the config was written at .11.
        $this->assertFalse(\pmssLighttpdConfigNewerThanProcess($this->home, $mainConfig, 1794000100, 1794000101.31, $this->exactReader(1794000101.11, $calls)));
        $this->assertSame(1, $calls);
    }

    public function testConfigWrittenAfterTheExactStartInTheSameSecondIsNewer(): void
    {
        $mainConfig = $this->sameSecondConfig();
        $calls = 0;
        $this->assertTrue(\pmssLighttpdConfigNewerThanProcess($this->home, $mainConfig, 1794000100, 1794000101.31, $this->exactReader(1794000101.61, $calls)));
        // A fragment rewritten after the start inside the start's own second (Refs #1241) is caught now, not only in a later second.
        $this->assertTrue(\pmssLighttpdConfigNewerThanProcess($this->home, $mainConfig, 1794000101, 1794000101.31, $this->exactReader(1794000101.95, $calls)));
        $this->assertFalse(\pmssLighttpdConfigNewerThanProcess($this->home, $mainConfig, 1794000101, 1794000101.31, $this->exactReader(1794000101.05, $calls)));
    }

    public function testSubSecondReadingIsOnlyAskedForWhenTheSecondsTie(): void
    {
        $mainConfig = $this->sameSecondConfig();
        $calls = 0;
        $reader = $this->exactReader(1794000101.11, $calls);
        $this->assertTrue(\pmssLighttpdConfigNewerThanProcess($this->home, $mainConfig, 1794000099, 1794000100.9, $reader));
        $this->assertFalse(\pmssLighttpdConfigNewerThanProcess($this->home, $mainConfig, 1794000102, 1794000102.2, $reader));
        $this->assertSame(0, $calls);
    }

    public function testWithoutASubSecondReadingTheWholeSecondRuleStays(): void
    {
        $mainConfig = $this->sameSecondConfig();
        $calls = 0;
        // No exact start: today's rule, config second 101 is newer than start second 100.
        $this->assertTrue(\pmssLighttpdConfigNewerThanProcess($this->home, $mainConfig, 1794000100));
        $this->assertTrue(\pmssLighttpdConfigNewerThanProcess($this->home, $mainConfig, 1794000100, null, $this->exactReader(1794000101.11, $calls)));
        $this->assertFalse(\pmssLighttpdConfigNewerThanProcess($this->home, $mainConfig, 1794000101));
        // Exact start known but the files' fractions are not: the same fallback, never a skipped restart.
        $this->assertTrue(\pmssLighttpdConfigNewerThanProcess($this->home, $mainConfig, 1794000100, 1794000101.31, $this->exactReader(null, $calls)));
        $this->assertSame(1, $calls);
    }

    public function testExactMtimeReadsTheFractionTheFilesystemHolds(): void
    {
        $mainConfig = $this->writeConfigFile('.lighttpd.conf', 'main', 1794000090);
        $fragment = $this->writeConfigFile('.lighttpd/custom.d/pmss-openclaw.conf', 'oc', 1794000090);
        // PHP's touch() takes whole seconds only; coreutils sets the fraction.
        foreach ([$fragment => '@1794000101.25', $this->home.'/.lighttpd/custom.d' => '@1794000100.5'] as $path => $stamp) {
            exec('touch -d '.escapeshellarg($stamp).' -- '.escapeshellarg($path), $ignored, $rc);
            if ($rc !== 0) {
                throw new SkipTest('touch -d unavailable');
            }
        }
        clearstatcache();

        $exact = \pmssLighttpdNewestConfigMtimeExact($this->home, $mainConfig);
        $this->assertTrue($exact !== null && abs($exact - 1794000101.25) < 0.001, 'newest fraction read back: '.var_export($exact, true));
        // No watched file at all gives no reading.
        $this->assertSame(null, \pmssLighttpdNewestConfigMtimeExact($this->home.'/missing', $this->home.'/missing/.lighttpd.conf'));
    }
}
