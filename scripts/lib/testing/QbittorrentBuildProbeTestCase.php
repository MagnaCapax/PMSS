<?php
/** Compose paired qBittorrent build-probe exports beside caller-owned fault shims. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/FunctionObservationTestCase.php';
require_once __DIR__.'/../user/qbittorrentBuildProbe.php';
require_once dirname(__DIR__, 3).'/etc/skel/www/qbittorrentBuildProbe.php';

abstract class QbittorrentBuildProbeTestCase extends FunctionObservationTestCase
{
    /** Keep declaration order and substitutions identical for both probe implementations. */
    protected function buildProbeFixtureSource(string $namespace, array $functions, string $shims, bool $cleaners = false): string
    {
        $names = ['pmssQbittorrentBuildProbe', 'pmssQbittorrentFrontendBuildProbe'];
        $cleanup = ['pmssQbittorrentBuildProbeClean', 'pmssQbittorrentFrontendBuildProbeClean'];
        return $this->pmssObservationFunctionsFixture($namespace, $cleaners ? $cleanup : $names, $shims,
            $functions, $cleaners ? [] : array_fill_keys($cleanup, 'profileClean'));
    }
}
