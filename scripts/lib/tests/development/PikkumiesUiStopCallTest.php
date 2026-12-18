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

        // The password change: the part of scripts/changePw.php that ends the account's agent sessions runs with the
        // commands it issues recorded (the script as a whole sets the system password and needs a machine of its own).
        $source = $this->pmssReadRepoFile('scripts/changePw.php');
        $start = strpos($source, '// A panel password change also invalidates vanilla Hermes browser sessions.');
        $end = strpos($source, '// Sync password to qBittorrent if installed.');
        $this->assertTrue($start !== false && $end !== false && $end > $start);
        $block = substr($source, $start, $end - $start);
        $installer = 'as:fixtur01 \'/home/fixtur01/bin/install-hermes\' rotate-session >/dev/null 2>&1';
        $pikkumies = static function (string $verb): string {
            return 'nopam:fixtur01 HOME=\'/home/fixtur01\' /usr/bin/php \'/home/fixtur01/bin/pikkumiesHermesUi.php\' '.$verb.' >/dev/null 2>&1';
        };
        foreach ([['both', [$installer, $pikkumies('stop-simplified'), $pikkumies('rotate-session')]], ['link', [$installer]], ['none', []]] as [$scenario, $expected]) {
            $script = 'namespace ChangePwAgentsFixture; $GLOBALS["commands"] = []; $GLOBALS["scenario"] = '.var_export($scenario, true).'; $username = "fixtur01"; $homeDir = "/home/fixtur01";'
                .'function is_file($path) { return $GLOBALS["scenario"] !== "none"; } function is_executable($path) { return true; }'
                .'function is_link($path) { return $GLOBALS["scenario"] === "link" && substr($path, -21) === "pikkumiesHermesUi.php"; }'
                .'function pmssBuildUserShellCommand($user, $command) { return "as:".$user." ".$command; } function pmssBuildUserShellNoPamCommand($user, $command) { return "nopam:".$user." ".$command; }'
                .'function exec($command) { $GLOBALS["commands"][] = $command; }'
                .$block.' echo json_encode($GLOBALS["commands"]);';
            $commands = $this->pmssRunInlinePhpJson('eval('.var_export($script, true).');');
            $this->assertSame($expected, $commands, $scenario);
            foreach ($commands as $command) $this->assertStringNotContainsString('ui stop', $command);
        }
    }
}
