<?php
/** Compose paired qBittorrent build-probe exports and case traversal beside caller-owned fault shims. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/FunctionObservationTestCase.php';
require_once __DIR__.'/../user/qbittorrentBuildProbe.php';
require_once dirname(__DIR__, 3).'/etc/skel/www/qbittorrentBuildProbe.php';

abstract class QbittorrentBuildProbeTestCase extends FunctionObservationTestCase
{
    private const PROBES = ['pmssQbittorrentBuildProbe', 'pmssQbittorrentFrontendBuildProbe'];
    private const CLEANERS = ['pmssQbittorrentBuildProbeClean', 'pmssQbittorrentFrontendBuildProbeClean'];

    /** Keep declaration order and substitutions identical for both probe implementations. */
    protected function buildProbeFixtureSource(string $namespace, array $functions, string $shims, bool $cleaners = false): string
    {
        return $this->pmssObservationFunctionsFixture($namespace, $cleaners ? self::CLEANERS : self::PROBES, $shims,
            $functions, $cleaners ? [] : array_fill_keys(self::CLEANERS, 'profileClean'));
    }

    /** Visit both implementations in export order, keeping cases, shims and result rows at child top level. */
    protected function buildProbeRowsSource(array $cases, string $scenario, bool $cleaners = false): string
    {
        return '$cases = '.var_export($cases, true).';'.$this->pmssObservationRowsSource(
            'foreach ('.var_export($cleaners ? self::CLEANERS : self::PROBES, true).' as $probe) {'
            ."\n".$scenario."\n}");
    }
}
