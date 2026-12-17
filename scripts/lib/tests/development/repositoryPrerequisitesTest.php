<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/updateBootstrapShim.php';
require_once dirname(__DIR__, 2).'/update/repositories.php';

class RepositoryPrerequisitesTest extends TestCase
{
    public function testMediaareaBootstrapSkipsWhenKeyPresent(): void
    {
        $tempKey = $this->pmssWriteTempFile('mediaarea-key', 'placeholder');
        $absentKey = dirname($tempKey).'/absent-mediaarea-key';
        // Dry run keeps the bootstrap off /etc/apt and records the key fetch it would start instead of running it.
        $fetchPlanned = function (string $keyPath): ?string {
            $this->pmssResetRuntimeProfile();
            $this->pmssWithTrackedEnv(['PMSS_APT_MEDIAAREA_KEY_PATH' => $keyPath, 'PMSS_DRY_RUN' => '1'], function (): void {
                \pmssEnsureMediaareaRepository();
            });
            return $this->pmssFindProfileCommand('Fetching MediaArea repository key');
        };

        $this->assertSame('true', $fetchPlanned($absentKey), 'Without the key the bootstrap must plan to fetch it');
        $this->assertSame(null, $fetchPlanned($tempKey), 'MediaArea bootstrap should skip when key already present');
    }

    public function testSonarrSourceLineWithSignedByLeavesCommentedLineUntouched(): void
    {
        $line = '# deb https://apt.sonarr.tv/debian bullseye main';
        $this->assertEquals($line, \pmssSonarrSourceLineWithSignedBy($line, '/tmp/sonarr.gpg'));
    }

    public function testSonarrSourceLineWithSignedByLeavesUnrelatedLineUntouched(): void
    {
        $line = 'deb http://deb.debian.org/debian bullseye main';
        $this->assertEquals($line, \pmssSonarrSourceLineWithSignedBy($line, '/tmp/sonarr.gpg'));
    }

    public function testSonarrSourceLineWithSignedByAddsOptionToPlainLine(): void
    {
        $line = 'deb https://apt.sonarr.tv/debian bullseye main';
        $expected = 'deb [signed-by=/tmp/sonarr.gpg] https://apt.sonarr.tv/debian bullseye main';
        $this->assertEquals($expected, \pmssSonarrSourceLineWithSignedBy($line, '/tmp/sonarr.gpg'));
    }

    public function testSonarrSourceLineWithSignedByPreservesExistingOptions(): void
    {
        $line = 'deb [arch=amd64] https://apt.sonarr.tv/debian bullseye main';
        $expected = 'deb [arch=amd64 signed-by=/tmp/sonarr.gpg] https://apt.sonarr.tv/debian bullseye main';
        $this->assertEquals($expected, \pmssSonarrSourceLineWithSignedBy($line, '/tmp/sonarr.gpg'));
    }

    public function testEnsureSonarrKeyScopesLegacySourcesAndRemovesGlobalKey(): void
    {
        $this->withTempSonarrPaths(function (array $paths): void {
            $this->pmssWriteFile($paths['key'], 'scoped-key');
            $this->pmssWriteFile($paths['legacy_key'], 'legacy-key');
            $this->pmssWriteFile($paths['list'], "deb https://apt.sonarr.tv/debian bullseye main\n");

            \pmssEnsureSonarrKey();

            $updated = file_get_contents($paths['list']);
            $this->assertTrue(strpos($updated, 'signed-by='.$paths['key']) !== false);
            $this->assertTrue(!file_exists($paths['legacy_key']));
        });
    }

    public function testEnsureSonarrKeyDoesNotModifyCommentedSourceLines(): void
    {
        $this->withTempSonarrPaths(function (array $paths): void {
            $this->pmssWriteFile($paths['key'], 'scoped-key');
            $this->pmssWriteFile($paths['list'], "# deb https://apt.sonarr.tv/debian bullseye main\n");

            \pmssEnsureSonarrKey();

            $updated = file_get_contents($paths['list']);
            $this->assertEquals("# deb https://apt.sonarr.tv/debian bullseye main\n", $updated);
        });
    }

    private function withTempSonarrPaths(callable $callback): void
    {
        $root = $this->pmssMakeTempDir('pmss-sonarr-', 0700);
        $keyDir = $root.'/keyrings';
        $legacyDir = $root.'/trusted';
        $sourcesDir = $root.'/sources.list.d';
        $sourcesPath = $root.'/sources.list';
        $keyPath = $keyDir.'/sonarr.gpg';
        $legacyKeyPath = $legacyDir.'/sonarr.gpg';
        $listPath = $sourcesDir.'/sonarr.list';

        foreach ([$root, $keyDir, $legacyDir, $sourcesDir] as $dir) {
            $this->pmssEnsureDir($dir, 0700);
        }
        $this->pmssWriteFile($sourcesPath, "deb http://deb.debian.org/debian bullseye main\n");

        $this->pmssWithTrackedEnv([
            'PMSS_APT_KEYRING_DIR' => $keyDir,
            'PMSS_APT_SONARR_KEY_PATH' => $keyPath,
            'PMSS_APT_SONARR_LEGACY_KEY_PATH' => $legacyKeyPath,
            'PMSS_APT_SOURCES_LIST_D_PATH' => $sourcesDir,
            'PMSS_APT_SOURCES_PATH' => $sourcesPath,
        ], function () use ($callback, $root, $keyPath, $legacyKeyPath, $listPath): void {
            $callback([
                'root' => $root,
                'key' => $keyPath,
                'legacy_key' => $legacyKeyPath,
                'list' => $listPath,
            ]);
        });
    }

    // Legacy helper removed; MediaArea key tests now rely on a single temp file override.
}
