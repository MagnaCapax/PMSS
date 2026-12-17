<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class PanelUrlUserinfoTest extends TestCase
{
    public function testCustomerEntryHeadsStripUrlUserinfo(): void
    {
        // A page opened as https://user:pass@host/ would send the credentials on in Referer and history: every entry page strips them.
        $script = "<script>var u = new URL(location.href); if (u.username || u.password) { u.username = ''; u.password = ''; location.replace(u.href); }</script>";
        foreach (array('index.php', 'welcome.php', 'apps.php', 'configure.php', 'info.php', 'filemanager.php', 'console.php', 'panelSessionPage.php') as $file) {
            $source = str_replace("\\'", "'", $this->pmssReadRepoFile('etc/skel/www/'.$file));
            $this->assertTrue(substr_count($source, $script) >= 1, $file.' must clean its HTML head.');
        }
    }

    public function testCustomerPhpDoesNotBuildCredentialUrls(): void
    {
        foreach (glob($this->pmssRepoPath('etc/skel/www/*.php')) ?: array() as $path) {
            $source = (string) file_get_contents($path);
            $this->assertFalse((bool) preg_match('~https?://[^\s\x27"<>/]+:[^\s\x27"<>/]+@~i', $source), basename($path));
            $this->assertFalse((bool) preg_match('~://[^\n;]{0,160}\$user(?:name)?[^\n;]{0,160}\$pass(?:word)?[^\n;]{0,160}@~i', $source), basename($path));
        }
    }
}
