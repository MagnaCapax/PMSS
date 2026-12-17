<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/log.php';
require_once dirname(__DIR__, 2).'/update/apps/arr.php';

class ArrInstallerNoExecPolicyTest extends TestCase
{
    public function testSharedOwnershipStepLoadsArrWithoutAutoloadingTreeHelper(): void
    {
        $this->assertSame('/opt/Radarr', \pmssArrAppConfig('Radarr', \PMSS_ARR_APP_BRANCHES['Radarr'])['install_path']);
    }

    /**
     * The installer legitimately shells out to curl/tar/mv and to `dpkg
     * --print-architecture`; what it must never do is treat an artifact in the
     * install tree, old or new, as something to run: root runs this against a tree
     * an account may own.
     */
    public function testUpdateNeverExecutesBinariesFromTheOldOrTheNewTree(): void
    {
        $base = $this->pmssMakeTempDir('pmss-arr-update-', 0700);
        $marker = static function (string $name) use ($base): string { return $base.'/ran-'.$name; };
        $program = static function (string $name) use ($marker): string { return "#!/bin/sh\ntouch ".escapeshellarg($marker($name))."\n"; };
        $this->pmssWriteExecutableFile($base.'/opt/Radarr/Radarr', $program('old'));
        $this->pmssWriteExecutableFile($base.'/release/Radarr/Radarr', $program('new'));
        $this->pmssCreateTarGzArchive($base.'/Radarr.develop.9.9.9.linux.tar.gz', $base.'/release', ['Radarr']);
        $this->pmssWriteFile($base.'/releases.json', json_encode([['assets' => [[
            'name' => 'Radarr.develop.9.9.9.linux.tar.gz', 'browser_download_url' => 'file://'.$base.'/Radarr.develop.9.9.9.linux.tar.gz',
        ]]]]));
        $config = ['install_path' => $base.'/opt/Radarr', 'releases_url' => $base.'/releases.json'] + \pmssArrAppConfig('Radarr', \PMSS_ARR_APP_BRANCHES['Radarr']);

        [$ignored, $output] = $this->pmssCaptureStdout(static function () use ($config): void { \pmssArrUpdate($config); });

        $this->assertSame("9.9.9\n", @file_get_contents($base.'/opt/Radarr/version.txt'), 'The release was installed: '.$output);
        $this->assertStringContainsString('ran-new', (string) file_get_contents($base.'/opt/Radarr/Radarr'));
        $this->assertSame([], glob($base.'/ran-*'), 'No binary of the old or the new install was run');
    }

    public function testInstalledVersionReadUsesMetadataOnlyAndIgnoresBinaries(): void
    {
        $installPath = $this->pmssMakeTempDir('pmss-arr-install-', 0700);

        // An executable that would daemonize if run must never be consulted.
        $binary = $installPath.'/Radarr';
        $this->pmssWriteExecutableFile($binary, "#!/usr/bin/env bash\ntouch ".escapeshellarg($installPath.'/EXECUTED')."\nprintf '9.9.9\\n'\n");
        $this->assertTrue(\pmssArrInstalledVersionRead($installPath) === null, 'no metadata means no version');
        $this->assertFalse(is_file($installPath.'/EXECUTED'), 'version detection must not execute the installed binary');

        // Metadata is the only accepted source.
        $this->pmssWriteFile($installPath.'/version.txt', "6.2.0.10390\n");
        $this->assertSame('6.2.0.10390', \pmssArrInstalledVersionRead($installPath));
    }

    public function testInstalledVersionReadRejectsSymlinkedVersionMarkers(): void
    {
        $installPath = $this->pmssMakeTempDir('pmss-arr-symlink-', 0700);
        $outside = $this->pmssWriteFile($this->pmssMakeTempFile('pmss-arr-outside-'), "1.2.3\n");
        $this->pmssCreateSymlinkOrSkip($outside, $installPath.'/version.txt');

        $this->assertTrue(
            \pmssArrInstalledVersionRead($installPath) === null,
            'root must not follow a version marker symlink planted in a foreign-owned install tree'
        );
    }

    public function testReleaseAssetSelectionPrefersTargetArchitectureOverGenericBuild(): void
    {
        $asset = \pmssArrReleaseAssetSelect([
            [
                'assets' => [
                    ['name' => 'Radarr.develop.1.2.3.linux-arm64.tar.gz', 'browser_download_url' => 'https://example.invalid/arm64'],
                    ['name' => 'Radarr.develop.1.2.3.linux.tar.gz', 'browser_download_url' => 'https://example.invalid/generic'],
                    ['name' => 'Radarr.develop.1.2.3.linux-x64.tar.gz', 'browser_download_url' => 'https://example.invalid/x64'],
                ],
            ],
        ], '/Radarr\.(?:develop|master)\.([0-9.]+).*linux.*tar\.gz/i', 'amd64');

        // The captured version is normalized through pmssArrVersionExtract so it matches
        // the value read back from version.txt; the raw greedy capture is "1.2.3." and a
        // trailing separator would make every comparison unequal and reinstall forever.
        $this->assertSame(['1.2.3', 'https://example.invalid/x64', 'Radarr.develop.1.2.3.linux-x64.tar.gz'], $asset);
    }

    public function testReleaseAssetVersionMatchesTheValuePersistedAndReadBack(): void
    {
        $asset = \pmssArrReleaseAssetSelect([
            ['assets' => [[
                'name' => 'Radarr.develop.6.2.0.10390.linux-core-x64.tar.gz',
                'browser_download_url' => 'https://example.invalid/x64',
            ]]],
        ], '/Radarr\.(?:develop|master)\.([0-9.]+).*linux.*tar\.gz/i', 'amd64');

        $installPath = $this->pmssMakeTempDir('pmss-arr-roundtrip-', 0700);
        $this->pmssWriteFile($installPath.'/version.txt', $asset[0].PHP_EOL);

        $this->assertSame(
            $asset[0],
            \pmssArrInstalledVersionRead($installPath),
            'the persisted version must round-trip, otherwise every update reinstalls every app'
        );
    }

    public function testReleaseActivationPathGuardHandlesSafeAndUnsafeBoundaries(): void
    {
        $workDir = \pmssCreatePrivateTempDir('pmss-arr-work-');
        $this->assertTrue(is_string($workDir));
        $extractPath = $workDir.'/Radarr';
        $installParent = $this->pmssMakeTempDir('pmss-arr-install-', 0700);
        @mkdir($extractPath, 0700);

        $this->assertTrue(\pmssArrReleaseActivationPathsAreSafe(
            $workDir,
            'pmss-arr-work-',
            $extractPath,
            $installParent.'/Radarr'
        ));

        $this->assertFalse(\pmssArrReleaseActivationPathsAreSafe(
            $workDir,
            'pmss-arr-work-',
            $extractPath,
            '/opt'
        ));

        $linkWorkDir = $this->pmssMakeTempDir('pmss-arr-work-', 0700);
        $linkExtractPath = $linkWorkDir.'/Radarr';
        $outside = $this->pmssMakeTempDir('pmss-arr-outside-', 0700);
        $this->pmssCreateSymlinkOrSkip($outside, $linkExtractPath);

        $this->assertFalse(\pmssArrReleaseActivationPathsAreSafe(
            $linkWorkDir,
            'pmss-arr-work-',
            $linkExtractPath,
            $installParent.'/Radarr'
        ));
    }
}
