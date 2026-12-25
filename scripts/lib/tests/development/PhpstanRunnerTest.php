<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/** Exercise wrapper dispatch and configuration without downloading or running an analyser. */
class PhpstanRunnerTest extends TestCase
{
    public function testSerialModeUsesConfigurationAndPreservesAnalyserStatus(): void
    {
        // PHPStan 1.10.66 rejects --no-parallel before analysing; 7 stands for an analyser result.
        $bin = $this->pmssMakeExecutableStub('phpstan', <<<'SH'
#!/bin/sh
for argument; do
    if [ "$argument" = '--no-parallel' ]; then echo 'unsupported option'; exit 64; fi
done
printf '%s\n' "$@"
exit 7
SH
            , 'pmss-phpstan-');
        foreach ([null, '1'] as $serial) {
            $result = $this->pmssExecArgvCommand(['bash', $this->pmssRepoPath('scripts/testing/phpstan.sh'),
                '--level=3', 'scripts/lib/user/deluge.php'],
                ['PMSS_PHPSTAN_BIN' => $bin.'/phpstan', 'PHPSTAN_DISABLE_PARALLEL' => $serial]);
            $this->assertSame(7, $result['rc'], $result['output']);
            $this->assertStringContainsString('--memory-limit=3G', $result['output']);
            $this->assertStringContainsString('scripts/lib/user/deluge.php', $result['output']);
        }
    }

    public function testOnlyExplicitSerialSwitchLimitsTheWorkerPool(): void
    {
        foreach ([null, '', '0', 'true', '1'] as $serial) {
            $parameters = $this->pmssRunInlinePhpJson('$config = require '
                .var_export($this->pmssRepoPath('scripts/testing/phpstanSources.php'), true)
                .'; echo json_encode($config["parameters"]);', ['PHPSTAN_DISABLE_PARALLEL' => $serial]);
            $this->assertSame($serial === '1' ? 1 : 2, $parameters['parallel']['maximumNumberOfProcesses'] ?? null);
        }
    }
}
