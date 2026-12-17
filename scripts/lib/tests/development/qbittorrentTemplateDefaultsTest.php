<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class QbittorrentTemplateDefaultsTest extends TestCase
{
    public function testTemplatePinsWebUiProtectionDefaults(): void
    {
        $this->pmssAssertRepoFileContainsAllStrings('etc/seedbox/config/template.qbittorrent.conf', ["WebUI\\CSRFProtection=true\n", "WebUI\\ClickjackingProtection=true\n", "WebUI\\HostHeaderValidation=false\n"]);
    }

}
