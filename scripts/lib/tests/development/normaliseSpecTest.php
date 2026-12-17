<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../common/updateBootstrapShim.php';

class NormaliseSpecTest extends TestCase
{
    public function testNormalisesSpecs(): void
    {
        foreach ([
            'git main' => 'git/main',
            'main' => 'git/main',
            'release 2025-07-12' => 'release:2025-07-12',
            'release:' => 'release',
            'release/' => 'release',
            'git/dev:2024-07-01' => 'git/dev:2024-07-01',
            'git/https://example.com/repo.git:beta' => 'git/https://example.com/repo.git:beta',
            '  git    dev  ' => 'git/dev',
            'https://example.com/repo.git' => 'git/https://example.com/repo.git',
            'release_1' => 'release:_1',
            "git\nmain" => 'git/main',
            'release' => 'release',
            'git/dev:2025-02-03 12:34' => 'git/dev:2025-02-03 12:34',
            '@@bad??!!' => '',
        ] as $input => $expected) {
            $this->assertEquals($expected, normaliseSpec($input), 'Spec: '.$input);
        }
    }

    public function testDefaultSpecFormat(): void
    {
        // The stored spec is read from this test's own file, so a host's real version marker never decides the default.
        $dir = $this->pmssMakeTempDir('pmss-normalise-spec-');
        $parsed = \parseArguments(['update.php'], $dir.'/absent-version');
        $this->assertEquals('git/main', $parsed['spec'] ?? '');

        $this->pmssWriteFile($dir.'/version', "release:2025-07-12@2025-07-12T00:00:00Z\n");
        $this->assertEquals('release:2025-07-12', \parseArguments(['update.php'], $dir.'/version')['spec'] ?? '');
        $this->assertEquals('git/dev', \parseArguments(['update.php', 'git/dev'], $dir.'/version')['spec'] ?? '');
    }

    public function testParseArgumentsCharacterizationCases(): void
    {
        foreach ([
            'mode flags and legacy scripts-only alias' => [['update.php', 'release', '--dry-run', '--scriptonly', \SELF_UPDATE_SKIP_FLAG], ['dry_run' => true, 'dist_upgrade' => false, 'skip_self_update' => true, 'scripts_only' => true, 'spec' => 'release', 'repo' => null, 'branch' => null]],
            'dist-upgrade value' => [['update.php', 'git/dev', '--dist-upgrade=11'], ['dry_run' => false, 'dist_upgrade' => '11', 'skip_self_update' => false, 'scripts_only' => false, 'spec' => 'git/dev', 'repo' => null, 'branch' => null]],
            'dist-upgrade requires explicit cap later' => [['update.php', 'git/dev', '--dist-upgrade'], ['dry_run' => false, 'dist_upgrade' => true, 'skip_self_update' => false, 'scripts_only' => false, 'spec' => 'git/dev', 'repo' => null, 'branch' => null]],
            'repo branch override replaces positional spec' => [['update.php', 'release', '--repo= https://example.test/repo.git ', '--branch= beta '], ['dry_run' => false, 'dist_upgrade' => false, 'skip_self_update' => false, 'scripts_only' => false, 'spec' => 'git/https://example.test/repo.git:beta', 'repo' => 'https://example.test/repo.git', 'branch' => 'beta']],
        ] as $label => $case) {
            [$argv, $expected] = $case;
            $this->assertEquals($expected, \parseArguments($argv), $label);
        }
    }
}
