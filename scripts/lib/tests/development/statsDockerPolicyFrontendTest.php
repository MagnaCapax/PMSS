<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class StatsDockerPolicyFrontendTest extends TestCase
{
    /** A POST that tries to change the Docker policy changes nothing: same policy block, no notice, no new file. */
    public function testStatsPageKeepsDockerPolicyReadOnlyInsideCustomerTree(): void
    {
        $this->pmssWithCustomerPanelRender(function (string $home, callable $render, string $runRoot): void {
            $listing = function () use ($home): array {
                $files = [];
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($home, \FilesystemIterator::SKIP_DOTS)) as $file) {
                    $files[substr($file->getPathname(), strlen($home))] = $file->isLink() ? -1 : $file->getSize();
                }
                ksort($files);
                return $files;
            };
            $block = static function (string $html): string {
                return preg_match('/Docker policy:.*?handled by platform tooling\./s', $html, $m) === 1 ? $m[0] : '';
            };
            $get = $render('stats.php', ['minBytes' => 5000, 'query' => ''])['stdout'];
            $before = $listing();

            $bootstrap = $this->pmssWriteFile($runRoot.'/post-bootstrap.php', "<?php\nrequire ".var_export($runRoot.'/php-cli-bootstrap.php', true).";\n"
                ."\$_SERVER['REQUEST_METHOD'] = 'POST';\n\$_POST = ['docker_toggle_state' => 'enabled', 'dockerEnabled' => '1', 'docker_enabled' => '1'];\n\$_REQUEST = \$_POST;\n");
            $run = $this->pmssExecShellCommand('sh -c '.escapeshellarg('cd '.escapeshellarg($home.'/www').' && '.escapeshellarg(PHP_BINARY)
                .' -d allow_url_fopen=0 -d '.escapeshellarg('auto_prepend_file='.$bootstrap).' stats.php'),
                ['HOME' => $home, 'USER' => 'renderuser', 'PMSS_HOME_DIR' => dirname($home), 'PMSS_TEST_MODE' => '1', 'SERVER_NAME' => 'render.test'], '2>/dev/null');

            $this->assertSame(0, $run['rc']);
            $this->assertStringContainsAllStrings(['Docker policy:', 'Platform managed'], $run['output']);
            $this->assertStringNotContainsString('Unable to update Docker policy', $run['output']);
            $this->assertSame($block($get), $block($run['output']), 'a POST must not change the Docker policy block');
            $this->assertSame($before, $listing(), 'a POST must not create or change files in the account');
        });
    }
    public function testStatsRenderShowsReadOnlyDockerPolicy(): void
    {
        $html = $this->pmssRenderCustomerPanelPage('stats.php');

        $this->assertStringContainsAndOmitsStrings(['Docker policy:', 'Platform managed'], ['docker_toggle_state'], $html);
    }
}
