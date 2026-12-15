<?php
/** Stage Welcome view helpers for isolated rendering fixtures. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

trait WelcomeViewFixture
{
    /** Load the real throttle reader and its HTML projection without executing the page entrypoint. */
    private function welcomeTrafficFixtureSource(): string
    {
        $source = $this->pmssReadRepoFile('etc/skel/www/welcome.php');
        $parts = '';
        foreach ([['pmssWelcomeTrafficBandwidthStateBuild', 'pmssWelcomeTrafficDefaultCapMbitRead'],
            ['pmssWelcomeTrafficUpgradeUrlBuild', 'pmssWelcomeTrafficDisclosureHtmlBuild']] as [$first, $next]) {
            $start = strpos($source, 'function '.$first.'(');
            $end = strpos($source, 'function '.$next.'(');
            $this->assertTrue($start !== false && $end > $start);
            $parts .= substr($source, $start, $end - $start);
        }
        return $parts;
    }

    /** The helper tail contains definitions only; imports retain caller-selected order. */
    private function welcomeViewFixture(string $path, array $helpers = ['scriptsInc.php']): string
    {
        $source = $this->pmssReadRepoFile('etc/skel/www/welcome.php');
        $start = strpos($source, 'function pmssWelcomeTrafficUpgradeUrlBuild');
        $this->assertTrue($start !== false, 'welcome.php view helpers should remain present');
        $prefix = "<?php\n";
        foreach ($helpers as $helper) {
            $prefix .= 'require_once '.var_export($this->pmssRepoPath('etc/skel/www/'.$helper), true).";\n";
        }
        return $this->pmssWriteFile($path, $prefix.preg_replace('/\?>\s*$/', '', substr($source, $start)));
    }

    /** Run the home view in a child, retaining offline probes and optional catalog overlays. */
    private function runWelcomeHome(string $script, bool $offline = false, ?array $toggle = null, bool $formatOnly = false): array
    {
        // Written per call: the harness removes each test's temporary files when the test ends.
        $fixtureDir = $this->pmssMakeTempDir('pmss-welcome-home-');
        if ($toggle !== null) $this->pmssWriteFile($fixtureDir.'/toggleAppCatalog.php', '<?php return '.var_export($toggle, true).';');
        $fixture = $this->welcomeViewFixture($fixtureDir.'/welcome.php', [$formatOnly ? 'scriptsIncFormat.php' : 'scriptsInc.php']);
        // Offline: URL streams are off in the child, so a credit-service read fails at once instead of reaching the network.
        $output = $offline
            ? $this->pmssRunShellCommand($this->pmssBuildArgvCommand([PHP_BINARY, '-d', 'allow_url_fopen=0', '-r',
                'require '.var_export($fixture, true).'; '.$script]), [], '2>&1')
            : $this->pmssRunInlinePhpRequire($fixture, $script, [], '2>&1');
        $this->pmssAssertStringNotContainsString('Undefined', $output);
        return $this->pmssDecodeJsonArray($output);
    }
}
