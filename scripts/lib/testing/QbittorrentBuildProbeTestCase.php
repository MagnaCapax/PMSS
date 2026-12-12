<?php
/** Compose paired qBittorrent build-probe exports beside caller-owned fault shims. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/../tests/common/TestCase.php';
require_once __DIR__.'/processFixture.php';
require_once __DIR__.'/../user/qbittorrentBuildProbe.php';
require_once dirname(__DIR__, 3).'/etc/skel/www/qbittorrentBuildProbe.php';

abstract class QbittorrentBuildProbeTestCase extends TestCase
{
    /** Keep declaration order and substitutions identical for both probe implementations. */
    protected function buildProbeFixtureSource(string $namespace, array $functions, string $shims, bool $cleaners = false): string
    {
        $names = ['pmssQbittorrentBuildProbe', 'pmssQbittorrentFrontendBuildProbe'];
        $cleanup = ['pmssQbittorrentBuildProbeClean', 'pmssQbittorrentFrontendBuildProbeClean'];
        return \PMSS\Testing\ProcessFixture\source($namespace, $functions).$shims
            .\pmssTestingFunctionExports($cleaners ? $cleanup : $names, $namespace,
                $cleaners ? [] : array_fill_keys($cleanup, 'profileClean'));
    }
}
