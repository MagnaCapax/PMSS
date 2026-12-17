<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/pikkumiesPanel.php';

final class PikkumiesPanelTest extends TestCase
{
    /** A synthetic customer tree keeps eligibility checks off the real host. */
    private function fixture()
    {
        $home = $this->pmssMakeTempDir('pmss-pikkumies-panel-');
        $this->pmssWriteFiles($home, ['marker' => '', 'billing/fixtur01' => "123\n"], 0777);
        $binary = $home.'/.mcxPikkumies/pikkumies/bin/pikkumies';
        $this->pmssWriteExecutableFile($binary, "#!/bin/sh\n", 0700, 0700);
        $this->pmssEnsureDir($home.'/.mcxPikkumies/pikkumies/local', 0777);
        return $home;
    }

    private function state($home, $name = 'fixtur01')
    {
        return \pmssPikkumiesPanelStateRead($home, $name, 'node.example.com');
    }

    public function testEligibleAccountHasServiceOriginAndSimplifiedDefault(): void
    {
        $home = $this->fixture();
        $state = $this->state($home);
        $this->assertTrue($state['visible']);
        $this->pmssAssertArraySubsetSame(['mode' => 'simplified',
            'origin' => 'https://node.example.com/user-fixtur01/pikkumies/'], $state);
    }

    public function testHostMarkerAndBillingAreNotNeeded(): void
    {
        $home = $this->fixture();
        unlink($home.'/marker');
        $this->assertTrue($this->state($home)['visible']);
        unlink($home.'/billing/fixtur01');
        $this->assertSame('https://node.example.com/user-fixtur01/pikkumies/', $this->state($home)['origin']);
    }

    public function testBillingIsIrrelevantButPanelIdentityMustBeValid(): void
    {
        $home = $this->fixture();
        $this->pmssWriteFile($home.'/billing/fixtur01', "0\n");
        $this->assertTrue($this->state($home)['visible']);
        $this->pmssWriteFile($home.'/billing/fixtur01', "123\n");
        $this->assertFalse($this->state($home, '../fixtur01')['visible']);
        $this->assertSame('', \pmssPikkumiesPanelStateRead($home, 'fixtur01', 'invalid')['origin']);
    }

    public function testHermesSectionWorksWithoutMarkerOrBillingButNeedsSafeInstaller(): void
    {
        $home = $this->fixture();
        $this->pmssWriteFile($home.'/bin/install-hermes', "#!/bin/sh\n", 0777);
        $none = array('visible' => false, 'origin' => '', 'mode' => 'simplified', 'off' => false);
        $this->assertTrue(\pmssAgentsSectionVisible($none, $home));
        unlink($home.'/marker');
        $this->assertTrue(\pmssAgentsSectionVisible($none, $home));
        symlink($home.'/billing/fixtur01', $home.'/marker');
        $this->assertTrue(\pmssAgentsSectionVisible($none, $home));
        unlink($home.'/marker');
        $this->pmssWriteFile($home.'/marker', '');
        unlink($home.'/bin/install-hermes');
        $this->assertFalse(\pmssAgentsSectionVisible($none, $home));
        $this->assertTrue(\pmssAgentsSectionVisible($this->state($home), $home));
    }

    public function testOffHidesTabButKeepsConfigureState(): void
    {
        $home = $this->fixture();
        $marker = $home.'/.mcxPikkumies/pikkumies/local/eternals.off';
        $this->pmssWriteFile($marker, '');
        $state = $this->state($home);
        $this->assertFalse($state['visible']);
        $this->assertTrue($state['off']);
        $this->assertTrue($state['origin'] !== '');
        unlink($marker);
        symlink($home.'/missing', $marker);
        $this->assertFalse($this->state($home)['visible']);
    }

    public function testOnlyTheKnownPreferenceEnablesPowerUser(): void
    {
        $home = $this->fixture();
        $path = $home.'/.config/pmss/ui/pikkumies-interface';
        $this->pmssWriteFile($path, "power-user\n", 0700);
        $this->assertSame('power-user', $this->state($home)['mode']);
        $this->pmssWriteFile($path, "unknown\n");
        $this->assertSame('simplified', $this->state($home)['mode']);
    }
}
