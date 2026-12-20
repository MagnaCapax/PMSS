<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once dirname(__DIR__, 2).'/update/distUpgrade.php';

class DistUpgradeHelpersTest extends LibraryFixtureTestCase
{
    /** @var string */
    private $tmpDir;

    protected function pmssTempDirFixtureArguments(): array { return ['tmpDir', 'pmss-dist-upgrade-helpers-']; }

    public function testDistUpgradeFacadeLoadsDecomposedHelperSurface(): void
    {
        $this->assertSame(
            ['action' => 'upgrade', 'from' => '10', 'to' => '11', 'message' => 'Requested maximum is 12; performing safe incremental upgrade to 11.'],
            \pmssResolveDistUpgradeStep('10', '12')
        );
    }

    public function testResolveTargetVersionAcceptsNumbersAndCodenames(): void
    {
        foreach ([
            '10' => '10', 'buster' => '10', 'bullseye' => '11', 'Bookworm' => '12', 'TRIXIE' => '13',
            'jessie' => '', 'stretch' => '', '8' => '', '9' => '', '10 ' => '', '' => '', 'nonesuch' => '',
        ] as $input => $expected) {
            $this->assertEquals($expected, \pmssResolveTargetVersion((string) $input), 'target '.$input);
        }
    }

    public function testResolveDistUpgradeStepHonorsMaximum(): void
    {
        $cases = [
            ['10', '12', ['action' => 'upgrade', 'from' => '10', 'to' => '11', 'message' => 'Requested maximum is 12; performing safe incremental upgrade to 11.']],
            ['11', '13', ['action' => 'upgrade', 'from' => '11', 'to' => '12', 'message' => 'Requested maximum is 13; performing safe incremental upgrade to 12.']],
            ['12', '13', ['action' => 'upgrade', 'from' => '12', 'to' => '13', 'message' => '']],
            ['11', '11', ['action' => 'noop', 'from' => '11', 'to' => null, 'message' => 'No dist-upgrade required: current version is 11 and requested maximum is 11.']],
            ['13', '13', ['action' => 'noop', 'from' => '13', 'to' => null, 'message' => 'No dist-upgrade required: current version is 13 and requested maximum is 13.']],
            ['9', '13', ['action' => 'noop', 'from' => null, 'to' => null, 'message' => 'No upgrade recipe for Debian 9']],
            ['13', '14', ['action' => 'noop', 'from' => null, 'to' => null, 'message' => 'No upgrade recipe for Debian 13']],
            ['12', '11', ['action' => 'error', 'from' => '12', 'to' => null, 'message' => 'Safety halt: Current version is 12 but the requested maximum is 11.']],
            ['13', '12', ['action' => 'error', 'from' => '13', 'to' => null, 'message' => 'Safety halt: Current version is 13 but the requested maximum is 12.']],
            ['14', '13', ['action' => 'error', 'from' => '14', 'to' => null, 'message' => 'Safety halt: Current version is 14 but the requested maximum is 13.']],
        ];

        foreach ($cases as [$current, $max, $expected]) {
            $plan = \pmssResolveDistUpgradeStep($current, $max);
            $this->assertSame($expected, $plan, "plan for {$current}/{$max}");
        }
    }

    public function testDistUpgradeAptCommandPreservesKnownActions(): void
    {
        $env = 'DEBIAN_FRONTEND=noninteractive APT_LISTCHANGES_FRONTEND=none';
        $opts = ' -y -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold';

        foreach ([
            ['install', 'fuse-overlayfs nginx-full', $env.' apt-get install'.$opts.' fuse-overlayfs nginx-full'],
            ['upgrade', '', $env.' apt-get upgrade'.$opts],
            ['full-upgrade', '', $env.' apt-get full-upgrade'.$opts],
        ] as [$action, $arguments, $expected]) {
            $this->assertSame($expected, \pmssDistUpgradeAptCommand($env, $action, $arguments));
        }
    }

    public function testDistUpgradeAptEnvCarriesUnattendedRecoveryVariables(): void
    {
        [$env, $hasTty] = \pmssDistUpgradeAptEnv(false);

        $this->assertEquals(false, $hasTty);
        $this->assertStringContainsAllStrings([
            'DEBIAN_FRONTEND=noninteractive',
            'APT_LISTCHANGES_FRONTEND=none',
            'UCF_FORCE_CONFDEF=1',
            'UCF_FORCE_CONFOLD=1',
            'NEEDRESTART_MODE=a',
        ], $env);
    }

    public function testDistUpgradeAptCommandRejectsShellShapedInput(): void
    {
        foreach ([
            ['install; reboot', 'libcrypt1', 'Unsafe dist-upgrade apt action'],
            ['install', 'libcrypt1; reboot', 'Unsafe dist-upgrade apt arguments'],
            ['install', "libcrypt1\nnginx", 'Unsafe dist-upgrade apt arguments'],
            ['install', '/tmp/package.deb', 'Unsafe dist-upgrade apt arguments'],
        ] as [$action, $arguments, $message]) {
            $this->assertThrows(\InvalidArgumentException::class, static function () use ($action, $arguments): void {
                \pmssDistUpgradeAptCommand('DEBIAN_FRONTEND=noninteractive', $action, $arguments);
            }, $message);
        }
    }

    public function testBootReadinessParsers(): void
    {
        $cases = [
            ['', false],
            ["Personalities : [raid1]\nunused devices: <none>\n", false],
            ["md0 : active raid1 sda1[0] sdb1[1]\n      104320 blocks [2/2] [UU]\n", false],
            ["md0 : active raid1 sda1[0] sdb1[1]\n      104320 blocks [2/1] [U_]\n", true],
            ["md0 : active raid1 sda1[0] sdb1[1]\n      104320 blocks [2/1] [_U]\n", true],
            ["md0 : active raid1 sda1[0] sdb1[1]\n      104320 blocks [2/2] [UU]\nmd1 : active raid1 sdc1[0] sdd1[1]\n      104320 blocks [2/1] [U_]\n", true],
        ];

        foreach ($cases as [$mdstat, $expected]) {
            $this->assertEquals($expected, \pmssMdstatHasDegradedArrays($mdstat));
        }
    }

    public function testVerifyDistUpgradeBootReadinessReportsConfigStates(): void
    {
        $mdstatPath = $this->tmpDir.'/mdstat';
        $grubPath = $this->tmpDir.'/grub.cfg';
        $mdadmConfigPath = $this->tmpDir.'/mdadm.conf';
        $initramfsMdadmPath = $this->tmpDir.'/initramfs-mdadm';

        foreach ([
            [
                "md0 : active raid1 sda1[0] sdb1[1]\n      104320 blocks [2/2] [UU]\n",
                str_repeat('menuentry test\n', 100),
                "ARRAY /dev/md0 metadata=1.2 UUID=abc\n",
                "BOOT_DEGRADED=true\n",
                [
                    '[SKIP] dist-upgrade: RAID arrays appear healthy',
                    '[SKIP] dist-upgrade: grub config present',
                    '[SKIP] dist-upgrade: mdadm ARRAY definitions found',
                    '[SKIP] dist-upgrade: BOOT_DEGRADED=true is configured',
                ],
            ],
            [
                "md0 : active raid1 sda1[0] sdb1[1]\n      104320 blocks [2/1] [U_]\n",
                str_repeat('menuentry test\n', 100),
                "DEVICE partitions\nMAILADDR root\n",
                "BOOT_DEGRADED=false\n",
                [
                    'degraded RAID array detected',
                    'lacks ARRAY definitions',
                    'missing BOOT_DEGRADED=true',
                ],
            ],
        ] as [$mdstat, $grub, $mdadmConfig, $initramfsMdadm, $needles]) {
            $this->pmssWriteFiles($this->tmpDir, [
                'mdstat' => $mdstat, 'grub.cfg' => $grub,
                'mdadm.conf' => $mdadmConfig, 'initramfs-mdadm' => $initramfsMdadm,
            ]);

            list(, $output) = $this->pmssCaptureStdout(function () use ($mdstatPath, $grubPath, $mdadmConfigPath, $initramfsMdadmPath): void {
                \pmssVerifyDistUpgradeBootReadiness($mdstatPath, $grubPath, $mdadmConfigPath, $initramfsMdadmPath);
            });
            $this->assertStringContainsAllStrings($needles, $output);
        }
    }

    public function testRewriteAppliesTheTargetTemplateBeforeTheSedRewrites(): void
    {
        // #1119: the archive-to-live rewrite sent bullseye-security to a pool that no longer serves
        // packages; the target's own template is applied to sources.list first instead.
        $run = function (string $template): array {
            return $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('DistRewriteFixture', 'scripts/lib/update/distUpgrade/sources.php',
                ' $GLOBALS["events"] = []; $GLOBALS["template"] = '.var_export($template, true).';'
                .'function pmssDistUpgradeIsAllowedMajor($major) { return in_array($major, ["11", "12"], true); }'
                .'function pmssDebianCodenameFromMajor($major) { return [11 => "bullseye", 12 => "bookworm"][$major] ?? ""; }'
                .'function logMessage($message) {} function pmssLoadRepoTemplate($codename) { return $GLOBALS["template"]; }'
                .'function pmssSafeWriteSources($content, $label) { $GLOBALS["events"][] = ["template", $content, $label]; return true; }'
                .'function runCommand($command) { $GLOBALS["events"][] = ["sed", $command]; }')
                .'pmssRewriteSources("11", "12"); echo json_encode($GLOBALS["events"]);');
        };
        $withTemplate = $run("deb http://example.invalid/debian bookworm main\n");
        $this->assertSame(['template', "deb http://example.invalid/debian bookworm main\n", 'Bookworm (dist-upgrade)'], $withTemplate[0]);
        $this->assertTrue(count($withTemplate) > 1, 'the lists the template does not own are still rewritten');
        foreach (array_slice($withTemplate, 1) as $event) {
            $this->assertStringContainsString(' /etc/apt/sources.list.d/*.list', $event[1]);
            $this->assertSame(0, preg_match('~ /etc/apt/sources\.list$~', $event[1]), 'the template-owned sources.list is not rewritten again: '.$event[1]);
        }
        $without = $run('');
        $this->assertSame('sed', $without[0][0], 'no template: nothing is written first');
        $this->assertTrue(in_array("sed -i 's/\\<bullseye\\>/bookworm/g' /etc/apt/sources.list", array_column($without, 1), true), 'the codename is rewritten in sources.list');
        $this->assertTrue(in_array("sed -i 's/\\<bullseye\\>/bookworm/g' /etc/apt/sources.list.d/*.list", array_column($without, 1), true));
        $this->pmssAssertRepoFileContainsString('etc/seedbox/config/template.sources.bullseye',
            'archive.debian.org/debian-security bullseye-security',
            'the bullseye template points bullseye-security at the archive');
    }
}
