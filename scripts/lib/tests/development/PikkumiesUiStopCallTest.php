<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/**
 * The Pikkumies launcher has no `ui stop` verb: words it does not route become a one-shot prompt, which starts a
 * Hermes build (and an agent run where a key exists) in the account. The panel password change (also run by
 * addUser) and the panel logout used to call it; pikkumiesHermesUi.php stop-simplified does the stopping.
 */
class PikkumiesUiStopCallTest extends TestCase
{
    public function testPasswordChangeAndLogoutNeverPassUiStopToTheLauncher(): void
    {
        // Logout, run for real: the account's agent launchers are called with their own verbs and nothing else.
        $home = $this->pmssMakeTempDir('pmss-uistop-home-');
        $log = $home.'/calls.log';
        $this->pmssWriteExecutableFile($home.'/bin/install-hermes', "#!/bin/sh\necho \"install-hermes \$*\" >> ".escapeshellarg($log)."\n");
        // The launcher that has no stop verb: any call to it would start a build in the account.
        $this->pmssWriteExecutableFile($home.'/.mcxPikkumies/pikkumies/bin/pikkumies', "#!/bin/sh\necho \"pikkumies \$*\" >> ".escapeshellarg($log)."\n");
        $this->pmssWriteFile($home.'/bin/pikkumiesHermesUi.php', "<?php\nfile_put_contents(".var_export($log, true).", implode(' ', array_slice(\$argv, 1)).\"\\n\", FILE_APPEND);\n");
        $this->pmssExecInlinePhp('require_once '.var_export($this->pmssRepoPath('etc/skel/www/panelSessionPage.php'), true)
            .'; pmssPanelSessionLogoutStopAgents(["home" => '.var_export($home, true).']);');
        $calls = array_filter(explode("\n", (string) @file_get_contents($log)));
        $this->assertSame(['install-hermes rotate-session', 'stop-simplified', 'rotate-session'], array_values($calls));

        // The password change is a root script with fixed /home paths, so it stays a source check.
        $source = $this->pmssReadRepoFile('scripts/changePw.php');
        $this->pmssAssertStringNotContainsString('ui stop', $source, 'scripts/changePw.php passes `ui stop` to the Pikkumies launcher');
        $this->assertStringContainsAllStrings(['pikkumiesHermesUi.php', 'stop-simplified', 'rotate-session'], $source);
    }
}
