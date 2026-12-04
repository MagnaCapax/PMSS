<?php
/** Isolated quota config/state directories and ratio-file fixtures. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/../tests/common/TestCase.php';

abstract class QuotaTestCase extends TestCase
{
    protected $configDir;
    protected $stateDir;

    /** Retain each suite's prefixes and the existing tracked cleanup/restoration policy. */
    public function setUp(): void
    {
        $this->configDir = $this->pmssMakeTempDir(static::QUOTA_FIXTURE_PREFIX.'config-');
        $this->stateDir = $this->pmssMakeTempDir(static::QUOTA_FIXTURE_PREFIX.'state-');
        $this->pmssEnsureDir($this->configDir.'/users');
        $this->pmssTrackEnvOverrides(['PMSS_CONFIG_DIR' => $this->configDir, 'PMSS_STATE_DIR' => $this->stateDir], true);
    }

    /** Null removes the ratio file; empty and malformed payloads remain literal test inputs. */
    protected function ratioFile(?string $content): void
    {
        @unlink($this->configDir.'/quotaFilesPerGiB');
        if ($content !== null) {
            $this->pmssWriteFile($this->configDir.'/quotaFilesPerGiB', $content);
        }
    }
}
