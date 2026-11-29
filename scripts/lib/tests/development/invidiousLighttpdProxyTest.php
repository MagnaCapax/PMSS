<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 3).'/util/userConfigLighttpd.php';

class InvidiousLighttpdProxyTest extends TestCase
{
    public function testFragmentMatchesCharacterization(): void
    {
        $fragment = \pmssLighttpdManagedProxyFragment('invidious', 'fixtur01', 4100);

        $this->assertStringContainsString('"upgrade" => "enable"', $fragment);
        $this->assertSame(['^/user-fixtur01/apps/invidious($|/)'], \pmssLighttpdProxyFragmentUrlConditionPatterns($fragment));
        $this->assertStringNotContainsString('auth.require = ()', $fragment);
        $this->assertSame('abcc4f12582855db0f37678e30b85611456d8c987ab35a241bf837d45feb7d19', hash('sha256', $fragment));
    }

    public function testUserConfigApplyWiresOptionalPortFileAndManagedFragment(): void
    {
        $this->pmssAssertRepoFileContainsAllStrings('scripts/lib/lighttpd/userConfigApply.php', [
            ".invidiousPort",
            "pmssLighttpdWriteManagedProxyFragment('invidious'",
            "pmss-invidious.conf",
            "exec(pmssBuildUserShellCommand(\$thisUser, 'rm -f -- '.escapeshellarg(\$invidiousConfPath)));",
        ]);
    }
}
