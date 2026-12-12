<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update/apps/pythonVenv.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';

class PythonVenvHelperTest extends TestCase
{
    public function testCustomMissingPythonWarningOverridesDefaultLabelMessage(): void
    {
        $messages = [];

        $this->pmssWithEnv(['PATH' => ''], function () use (&$messages): void {
            $result = \pmssPythonVenvEnsure(
                '/tmp/pmss-python-venv-test-missing',
                'FlexGet',
                $this->pmssMakeArrayLogger($messages),
                '[WARN] Skipping FlexGet install: python3 missing from PATH'
            );

            $this->assertEquals('', $result);
        });

        $this->assertEquals(['[WARN] Skipping FlexGet install: python3 missing from PATH'], $messages);
    }

    public function testDefaultMissingPythonWarningStillUsesLabel(): void
    {
        $messages = [];

        $this->pmssWithEnv(['PATH' => ''], function () use (&$messages): void {
            $result = \pmssPythonVenvEnsure(
                '/tmp/pmss-python-venv-test-default',
                'pyLoad',
                $this->pmssMakeArrayLogger($messages)
            );

            $this->assertEquals('', $result);
        });

        $this->assertEquals(['[WARN] Skipping pyLoad setup: python3 missing'], $messages);
    }

    public function testFailedVenvCreationStopsBeforeProbingPartialEnvironment(): void
    {
        $messages = [];
        $root = $this->pmssMakeTempDir('pmss-python-venv-create-fail-');
        $venvDir = $root.'/venv';
        $pythonPath = $this->pmssMakeExecutableStub('python3', "#!/bin/sh\nexit 23\n", 'pmss-python-create-fail-');
        $this->pmssResetRuntimeProfile();

        $this->pmssWithEnv(['PATH' => $pythonPath], function () use (&$messages, $venvDir): void {
            $this->assertSame('', \pmssPythonVenvEnsure($venvDir, 'pyLoad', $this->pmssMakeArrayLogger($messages)));
        });

        $this->assertEquals(['[WARN] pyLoad virtualenv creation failed; skipping setup'], $messages);
        $this->assertTrue($this->pmssFindProfileCommand('Creating pyLoad virtualenv') !== null);
        $this->assertEquals(null, $this->pmssFindProfileCommand('Upgrading pyLoad virtualenv tooling'));
    }

    public function testEmptyPipOutputTriggersRebuildAndRecovers(): void
    {
        // #1340: pip whose files are empty exits 0 and prints nothing; the exit
        // code used to pass the health check and the venv was never repaired.
        $messages = [];
        $venvDir = $this->pmssMakeTempDir('pmss-python-venv-empty-pip-').'/venv';
        $this->pmssWriteExecutableFile($venvDir.'/bin/python', "#!/bin/sh\nexit 0\n");
        $workingPython = "#!/bin/sh\n"
            ."if [ \"\$2\" = \"pip\" ]; then echo \"pip 24.0 from stub (python 3.11)\"; fi\n"
            ."exit 0\n";
        $python3Stub = "#!/bin/sh\n"
            ."if [ \"\$2\" = \"venv\" ]; then\n"
            ."  for last; do :; done\n"
            ."  mkdir -p \"\$last/bin\"\n"
            ."  printf '%s' ".escapeshellarg($workingPython)." > \"\$last/bin/python\"\n"
            ."  chmod +x \"\$last/bin/python\"\n"
            ."fi\n"
            ."exit 0\n";
        $stubPath = $this->pmssMakeExecutableStub('python3', $python3Stub, 'pmss-python-rebuild-');
        $this->pmssResetRuntimeProfile();

        $result = null;
        $this->pmssWithPathPrefix($stubPath, function () use (&$messages, &$result, $venvDir): void {
            $result = \pmssPythonVenvEnsure($venvDir, 'Deluge', $this->pmssMakeArrayLogger($messages));
        });

        $this->assertSame($venvDir.'/bin/python', $result);
        $this->assertTrue($this->pmssFindProfileCommand('Rebuilding Deluge virtualenv (pip unusable)') !== null);
        $this->assertSame([], $messages);
    }

    public function testHealthyPipOutputSkipsRebuild(): void
    {
        $messages = [];
        $venvDir = $this->pmssMakeTempDir('pmss-python-venv-healthy-pip-').'/venv';
        $this->pmssWriteExecutableFile($venvDir.'/bin/python',
            "#!/bin/sh\nif [ \"\$2\" = \"pip\" ]; then echo \"pip 24.0 from stub (python 3.11)\"; fi\nexit 0\n");
        $stubPath = $this->pmssMakeExecutableStub('python3', "#!/bin/sh\nexit 0\n", 'pmss-python-healthy-');
        $this->pmssResetRuntimeProfile();

        $result = null;
        $this->pmssWithPathPrefix($stubPath, function () use (&$messages, &$result, $venvDir): void {
            $result = \pmssPythonVenvEnsure($venvDir, 'Deluge', $this->pmssMakeArrayLogger($messages));
        });

        $this->assertSame($venvDir.'/bin/python', $result);
        $this->assertEquals(null, $this->pmssFindProfileCommand('Rebuilding Deluge virtualenv'));
    }

    public function testInstallerLogsMissingCliWhenPackagesFinishWithoutBinary(): void
    {
        $messages = [];
        $venvDir = $this->pmssMakeTempDir('pmss-python-venv-missing-cli-');
        $this->pmssWriteExecutableFile($venvDir.'/bin/python', "#!/bin/sh\nif [ \"\$3\" = \"--version\" ]; then echo \"pip 24.0 from stub (python 3.11)\"; fi\nexit 0\n");
        $stubPath = $this->pmssMakeExecutableStub('python3', "#!/bin/sh\nexit 0\n", 'pmss-python-path-');
        $linkPath = $this->pmssMakeTempFile('pmss-flexget-link-');

        $this->pmssWithPathPrefix($stubPath, function () use (&$messages, $venvDir, $linkPath): void {
            \pmssPythonVenvInstallCli(
                $venvDir,
                'FlexGet',
                [['Installing FlexGet', 'flexget']],
                $venvDir.'/bin/flexget',
                $linkPath,
                '[WARN] Skipping FlexGet install: python3 missing from PATH',
                '[WARN] FlexGet binary missing after install',
                $this->pmssMakeArrayLogger($messages)
            );
        });

        $this->assertEquals(['[WARN] FlexGet binary missing after install'], $messages);
    }

    public function testInstallerLinksCliWhenBinaryExists(): void
    {
        $messages = [];
        $venvDir = $this->pmssMakeTempDir('pmss-python-venv-link-cli-');
        $this->pmssWriteExecutableFile($venvDir.'/bin/python', "#!/bin/sh\nif [ \"\$3\" = \"--version\" ]; then echo \"pip 24.0 from stub (python 3.11)\"; fi\nexit 0\n");
        $stubPath = $this->pmssMakeExecutableStub('python3', "#!/bin/sh\nexit 0\n", 'pmss-python-path-');
        $cliBin = $venvDir.'/bin/pyload';
        $linkPath = $this->pmssMakeTempDir('pmss-python-link-dir-').'/pyload';
        $this->pmssWriteExecutableFile($cliBin, "#!/bin/sh\nexit 0\n");
        $this->pmssResetRuntimeProfile();

        $this->pmssWithPathPrefix($stubPath, function () use (&$messages, $venvDir, $cliBin, $linkPath): void {
            \pmssPythonVenvInstallCli(
                $venvDir,
                'pyLoad',
                [['  Installing pyLoad (pyload-ng)  ', '  pyload-ng  ']],
                $cliBin,
                $linkPath,
                '[WARN] Skipping pyLoad setup: python3 missing from PATH',
                '[WARN] pyLoad binary missing after install',
                $this->pmssMakeArrayLogger($messages)
            );
        });

        $this->assertEquals([], $messages);
        $this->assertTrue(is_link($linkPath), 'Expected installer to create a CLI symlink');
        $this->assertEquals($cliBin, readlink($linkPath));
        $this->assertSame(
            \pmssBuildCommand($venvDir.'/bin/python', ['-m', 'pip', 'install', '--upgrade']).' pyload-ng',
            $this->pmssFindProfileCommand('Installing pyLoad (pyload-ng)')
        );
    }

    public function testFailedCliLinkPublicationReportsFailure(): void
    {
        $messages = [];
        $venvDir = $this->pmssMakeTempDir('pmss-python-venv-link-fail-');
        $this->pmssWriteExecutableFile($venvDir.'/bin/python', "#!/bin/sh\nif [ \"\$3\" = \"--version\" ]; then echo \"pip 24.0 from stub (python 3.11)\"; fi\nexit 0\n");
        $cliBin = $venvDir.'/bin/pyload';
        $this->pmssWriteExecutableFile($cliBin, "#!/bin/sh\nexit 0\n");
        $linkPath = $venvDir.'/missing-parent/pyload';
        $stubPath = $this->pmssMakeExecutableStub('python3', "#!/bin/sh\nexit 0\n", 'pmss-python-path-');

        $this->pmssWithPathPrefix($stubPath, function () use (&$messages, $venvDir, $cliBin, $linkPath): void {
            \pmssPythonVenvInstallCli(
                $venvDir, 'pyLoad', [['Installing pyLoad', 'pyload-ng']], $cliBin, $linkPath,
                '[WARN] pyLoad setup: python3 missing', '[WARN] pyLoad binary missing after install',
                $this->pmssMakeArrayLogger($messages)
            );
        });

        $this->assertEquals(['[WARN] pyLoad CLI link publication failed'], $messages);
        $this->assertTrue(!is_link($linkPath));
    }

    public function testFailedPackageInstallDoesNotPublishExistingCli(): void
    {
        $messages = [];
        $venvDir = $this->pmssMakeTempDir('pmss-python-venv-failed-install-');
        $this->pmssWriteExecutableFiles($venvDir.'/bin', [
            'python' => "#!/bin/sh\nif [ \"\$3\" = \"--version\" ]; then echo \"pip 24.0 from stub (python 3.11)\"; exit 0; fi\nif [ \"\$5\" = bad-package ]; then exit 23; fi\nexit 0\n",
            'pyload' => "#!/bin/sh\nexit 0\n",
        ]);
        $linkPath = $this->pmssMakeTempDir('pmss-python-failed-link-').'/pyload';
        $stubPath = $this->pmssMakeExecutableStub('python3', "#!/bin/sh\nexit 0\n", 'pmss-python-path-');
        $this->pmssResetRuntimeProfile();

        $this->pmssWithPathPrefix($stubPath, function () use (&$messages, $venvDir, $linkPath): void {
            \pmssPythonVenvInstallCli(
                $venvDir,
                'pyLoad',
                [['Installing first package', 'bad-package'], ['Installing second package', 'other-package']],
                $venvDir.'/bin/pyload',
                $linkPath,
                '[WARN] pyLoad setup: python3 missing',
                '[WARN] pyLoad binary missing after install',
                $this->pmssMakeArrayLogger($messages)
            );
        });

        $this->assertEquals(['[WARN] pyLoad package install failed; leaving CLI link unchanged'], $messages);
        $this->assertTrue(!file_exists($linkPath) && !is_link($linkPath));
        $this->assertTrue($this->pmssFindProfileCommand('Installing first package') !== null);
        $this->assertEquals(null, $this->pmssFindProfileCommand('Installing second package'));
    }

    public function testFailedToolingUpgradeDoesNotPublishExistingCli(): void
    {
        $messages = [];
        $venvDir = $this->pmssMakeTempDir('pmss-python-venv-failed-tooling-');
        $this->pmssWriteExecutableFiles($venvDir.'/bin', [
            'python' => "#!/bin/sh\nif [ \"\$3\" = \"--version\" ]; then echo \"pip 24.0 from stub (python 3.11)\"; exit 0; fi\nif [ \"\$5\" = pip ]; then exit 23; fi\nexit 0\n",
            'pyload' => "#!/bin/sh\nexit 0\n",
        ]);
        $linkPath = $this->pmssMakeTempDir('pmss-python-tooling-link-').'/pyload';
        $stubPath = $this->pmssMakeExecutableStub('python3', "#!/bin/sh\nexit 0\n", 'pmss-python-path-');
        $this->pmssResetRuntimeProfile();

        $this->pmssWithPathPrefix($stubPath, function () use (&$messages, $venvDir, $linkPath): void {
            \pmssPythonVenvInstallCli(
                $venvDir,
                'pyLoad',
                [['Installing pyLoad', 'pyload-ng']],
                $venvDir.'/bin/pyload',
                $linkPath,
                '[WARN] pyLoad setup: python3 missing',
                '[WARN] pyLoad binary missing after install',
                $this->pmssMakeArrayLogger($messages)
            );
        });

        $this->assertEquals(['[WARN] pyLoad virtualenv tooling upgrade failed; skipping package install'], $messages);
        $this->assertTrue(!file_exists($linkPath) && !is_link($linkPath));
        $this->assertTrue($this->pmssFindProfileCommand('Upgrading pyLoad virtualenv tooling') !== null);
        $this->assertEquals(null, $this->pmssFindProfileCommand('Installing pyLoad'));
    }

    public function testInstallerRejectsUnsafeInstallStepsBeforeRunningCommands(): void
    {
        $cases = [
            [['Installing bad package', 'package; rm -rf /']],
            [['Installing bad package', "package\nother"]],
            [['Installing bad package']],
            [[[], 'package']],
            [['Installing bad package', ['package']]],
            [['', 'package']],
        ];
        // Exercise both fields before, inside, and after text, including bytes trim removes.
        foreach (["\0", "\t", "\n", "\r", "\x0B", "\x1F", "\x7F"] as $byte) {
            foreach (\pmssTestingFieldMutations(['Installing package', 'package'], [0, 1],
                [$byte.'package', 'pack'.$byte.'age', 'package'.$byte]) as [, $step]) {
                $cases[] = [['Installing valid package', 'package'], $step];
            }
        }
        foreach ($cases as $installSteps) {
            $messages = [];
            $this->pmssResetRuntimeProfile();

            \pmssPythonVenvInstallCli(
                '/tmp/pmss-python-venv-invalid-step',
                'FlexGet',
                $installSteps,
                '/tmp/pmss-python-venv-invalid-step/bin/flexget',
                '/tmp/pmss-python-venv-invalid-link',
                '[WARN] Skipping FlexGet install: python3 missing from PATH',
                '[WARN] FlexGet binary missing after install',
                $this->pmssMakeArrayLogger($messages)
            );

            $this->assertEquals(['[WARN] Skipping FlexGet install: unsafe install step'], $messages);
            $this->assertEquals([], $this->pmssProfileCommands());
        }
    }

    public function testInstallerRejectsUnsafePathInputsBeforeRunningCommands(): void
    {
        foreach ([
            ['', 'FlexGet', '/tmp/cli', '/tmp/link', '[WARN] Skipping FlexGet virtualenv setup: unsafe venv path'],
            ["/tmp/venv\0bad", 'FlexGet', '/tmp/cli', '/tmp/link', '[WARN] Skipping FlexGet virtualenv setup: unsafe venv path'],
            ['/tmp/venv', 'FlexGet', '', '/tmp/link', '[WARN] Skipping FlexGet install: unsafe CLI path'],
            ['/tmp/venv', 'FlexGet', "/tmp/cli\0bad", '/tmp/link', '[WARN] Skipping FlexGet install: unsafe CLI path'],
            ['/tmp/venv', 'FlexGet', '/tmp/cli', '', '[WARN] Skipping FlexGet install: unsafe CLI path'],
            ['/tmp/venv', "Flex\nGet", '/tmp/cli', '/tmp/link', '[WARN] Skipping Python virtualenv setup: unsafe label'],
        ] as $case) {
            $messages = [];
            $this->pmssResetRuntimeProfile();

            \pmssPythonVenvInstallCli(
                $case[0],
                $case[1],
                [['Installing FlexGet', 'flexget']],
                $case[2],
                $case[3],
                '[WARN] Skipping FlexGet install: python3 missing from PATH',
                '[WARN] FlexGet binary missing after install',
                $this->pmssMakeArrayLogger($messages)
            );

            $this->assertEquals([$case[4]], $messages);
            $this->assertEquals([], $this->pmssProfileCommands());
        }
    }
}
