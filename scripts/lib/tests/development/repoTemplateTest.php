<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update/repositories.php';
require_once dirname(__DIR__, 2).'/update/apt.php';

class RepoTemplateTest extends TestCase
{
    private $tmpSources;

    private const TRIXIE_TEMPLATE = 'etc/seedbox/config/template.sources.trixie';
    private const BULLSEYE_TEMPLATE = 'etc/seedbox/config/template.sources.bullseye';

    protected function setUp(): void
    {
        $this->tmpSources = $this->pmssMakeTempFile('pmss-sources-');
        $this->pmssTrackEnvOverrides(['PMSS_APT_SOURCES_PATH' => $this->tmpSources]);
    }

    public function testRefreshRepositoriesSkipsWhenVersionUnknown(): void
    {
        [$plan, $logs] = $this->pmssArrayLoggerCapture(function (callable $logger): array {
            return pmssRepositoryUpdatePlan('debian', 0, $logger);
        });

        $this->assertEquals('reuse', $plan['mode']);
        $this->pmssAssertMessagesContain($logs, 'reusing existing sources');
    }

    /**
     * What apt itself reads out of a shipped sources template, as "release|component|site" per package index. Nothing is
     * fetched: apt only parses the file.
     *
     * @return string[]
     */
    private function aptPackageIndexes(string $template): array
    {
        if (!is_executable('/usr/bin/apt-get')) throw new SkipTest('apt-get is not installed on this machine, so apt does not read the template here');
        $dir = $this->pmssMakeTempDir('pmss-apt-targets-');
        foreach (['parts', 'lists/partial', 'cache'] as $sub) $this->pmssEnsureDir($dir.'/'.$sub);
        $this->pmssWriteFile($dir.'/sources.list', $this->pmssReadRepoFile($template));
        $run = $this->pmssExecArgvCommand(['/usr/bin/apt-get', 'indextargets', '--no-release-info', '--format', '$(RELEASE)|$(COMPONENT)|$(SITE)|$(CREATED_BY)',
            '-o', 'Dir::Etc::sourcelist='.$dir.'/sources.list', '-o', 'Dir::Etc::sourceparts='.$dir.'/parts',
            '-o', 'Dir::State::lists='.$dir.'/lists', '-o', 'Dir::Cache='.$dir.'/cache'], [], '2>&1');
        $this->assertSame(0, $run['rc'], $run['output']);
        $rows = [];
        foreach ($run['lines'] as $line) {
            $parts = explode('|', $line) + ['', '', '', ''];
            if ($parts[3] === 'Packages') $rows[$parts[0].'|'.$parts[1].'|'.$parts[2]] = true;
        }
        $this->assertTrue($rows !== [], 'apt found no package index in '.$template.': '.$run['output']);
        return array_keys($rows);
    }

    public function testShippedTrixieTemplateRetainsExpectedSuitesAndComponents(): void
    {
        $rows = $this->aptPackageIndexes(self::TRIXIE_TEMPLATE);
        foreach (['trixie|non-free-firmware', 'trixie|main', 'trixie-security|main', 'trixie-updates|main', 'trixie-backports|main'] as $expected) {
            $this->assertTrue(count(preg_grep('~^'.preg_quote($expected, '~').'\|~', $rows)) >= 1, 'apt reads no '.$expected.' index from the trixie template: '.implode(' ', $rows));
        }
    }

    public function testShippedBullseyeTemplateUsesArchivedSecurityPocket(): void
    {
        // The live security mirror keeps a frozen bullseye-security index but no longer serves its packages.
        $rows = $this->aptPackageIndexes(self::BULLSEYE_TEMPLATE);
        $this->assertTrue(in_array('bullseye-security|main|http://archive.debian.org/debian-security', $rows, true), implode(' ', $rows));
        $this->assertSame([], array_values(preg_grep('~security\.debian\.org~', $rows)), 'the live security mirror is not used for bullseye');
    }
}
