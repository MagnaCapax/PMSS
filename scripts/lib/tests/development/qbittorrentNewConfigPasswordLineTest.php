<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../user/qbittorrent.php';
require_once __DIR__.'/../../user/qbittorrentWebUiAuth.php';

/** A qBittorrent.conf that userConfig creates always has a WebUI password line (ADR 0102). */
class qbittorrentNewConfigPasswordLineTest extends TestCase
{
    private function renderedTemplate(): string
    {
        $template = $this->pmssReadRepoFile('etc/seedbox/config/template.qbittorrent.conf');
        return str_replace(['##username', '##port', '##uploadThrottleLine'], ['fixtur01', '29000', ''], $template);
    }

    public function testUserConfigAddsThePasswordLineBeforeWritingANewConfig(): void
    {
        // Run the new-config block of userConfig.php (render, sentinel, write) with the writer recorded: the file that
        // would be written already carries the single WebUI password line.
        $source = $this->pmssReadRepoFile('scripts/util/userConfig.php');
        $start = strpos($source, '$qbittorrentConfig = str_replace(');
        $end = strpos($source, "        if (!pmssNetworkPortFileWrite(sprintf('/home/%s/.qbittorrentPort'");
        $this->assertTrue($start !== false && $end !== false && $start < $end, 'New qBittorrent config block found');
        $script = <<<'PHP'
namespace NewQbittorrentConfigFixture;
function pmssWriteUserFile($path, $content, $owner, $mode) { $GLOBALS['written'] = [$path, $content, $owner, $mode]; return true; }
function pmssQbittorrentThrottleSeedRecord($user, $home, $throttle) { return true; }
PHP;
        $script .= 'require_once '.var_export($this->pmssRepoPath('scripts/lib/user/qbittorrent.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/user/qbittorrentWebUiAuth.php'), true).';'
            .'$user = ["name" => "fixtur01"]; $qbittorrentPort = 29000; $throttle = 0; $expectedHome = "/home/fixtur01";'
            .'$qbittorrentConfigFile = "/home/fixtur01/.config/qBittorrent/qBittorrent.conf";'
            .'$qbittorrentTemplate = '.var_export($this->pmssReadRepoFile('etc/seedbox/config/template.qbittorrent.conf'), true).';'
            .substr($source, $start, $end - $start)
            .'echo json_encode(array_merge($GLOBALS["written"] ?? [], [pmssQbittorrentWebUiAuthSentinel()]));';
        $run = $this->pmssExecInlinePhp($script);
        [$path, $config, $owner, $mode, $sentinel] = $this->pmssDecodeJsonArray($run['output'], $run['output']);
        $this->assertSame(['/home/fixtur01/.config/qBittorrent/qBittorrent.conf', 'fixtur01', 0600], [$path, $owner, $mode]);
        $this->assertSame(1, substr_count($config, 'WebUI\\Password_PBKDF2='), 'exactly one password line in the new config');
        $this->assertStringContainsString('WebUI\\Password_PBKDF2='.$sentinel, $config);
        $this->assertStringContainsString('WebUI\\LocalHostAuth=true', $config);
        $this->assertStringContainsString('fixtur01', $config);
    }

    public function testTheRenderedTemplateGetsTheSentinelAndNoOtherPassword(): void
    {
        $config = pmssQbittorrentWebUiAuthForce($this->renderedTemplate());
        $this->assertSame(1, substr_count($config, 'WebUI\\Password_PBKDF2='), 'exactly one password line');
        $this->assertStringContainsAllStrings(['WebUI\\Password_PBKDF2='.pmssQbittorrentWebUiAuthSentinel(),
            'WebUI\\LocalHostAuth=true'], $config);
    }

    public function testAnAccountPasswordReplacesTheSentinel(): void
    {
        $config = pmssQbittorrentWebUiAuthForce($this->renderedTemplate());
        $hash = pmssQbittorrentPasswordHashGenerate('correct horse battery');
        $config = pmssQbittorrentConfigUpsert($config, 'Preferences', 'WebUI\\Password_PBKDF2', $hash);
        $this->assertSame(1, substr_count($config, 'WebUI\\Password_PBKDF2='), 'still exactly one password line');
        $this->assertStringContainsString('WebUI\\Password_PBKDF2='.$hash, $config);
        $this->assertStringNotContainsString(pmssQbittorrentWebUiAuthSentinel(), $config);
    }
}
