<?php
/** Lock statistics path precedence, environment names and payload field order. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/pmssStats.php';

class StatsContextCharacterizationTest extends TestCase
{
    public function testPathTableKeepsOverridePrecedenceAndDirectoryNormalization(): void
    {
        // scripts/lib/stats/context.php builds these keys in the legacy order.
        $this->pmssWithEnv(['PMSS_STATS_CONFIG_DIR' => '/fixture/env/config/',
            'PMSS_STATS_SOCKET_PATH' => '/fixture/env/socket/',
            'PMSS_STATS_VERSION_FILE' => '/fixture/env/version/',
            'PMSS_STATS_CGROUP_DIR' => '/fixture/env/cgroup/'], function (): void {
            $base = ['user' => 'fixtur01', 'home' => '/fixture/home/'];
            $this->assertSame(['user' => 'fixtur01', 'home' => '/fixture/home',
                'config_dir' => '/fixture/env/config', 'socket_path' => '/fixture/env/socket/',
                'version_file' => '/fixture/env/version/', 'cgroup_dir' => '/fixture/env/cgroup'],
                \pmssStatsResolveContext($base));
            $this->assertSame(['user' => 'fixtur01', 'home' => '/fixture/home',
                'config_dir' => '/fixture/override/config', 'socket_path' => '/fixture/override/socket/',
                'version_file' => '/fixture/override/version/', 'cgroup_dir' => '/fixture/override/cgroup'],
                \pmssStatsResolveContext($base + ['config_dir' => '/fixture/override/config/',
                    'socket_path' => '/fixture/override/socket/', 'version_file' => '/fixture/override/version/',
                    'cgroup_dir' => '/fixture/override/cgroup/']));
        });
    }

    public function testEmptyOverridesSelectDefaultsEvenWithPopulatedEnvironment(): void
    {
        $this->pmssWithEnv(['PMSS_STATS_CONFIG_DIR' => '/fixture/env/config',
            'PMSS_STATS_SOCKET_PATH' => '/fixture/env/socket', 'PMSS_STATS_VERSION_FILE' => '/fixture/env/version'], function (): void {
            foreach ([null, false, 0, '', ' ', 'relative', "\t", "/fixture/invalid\n"] as $value) {
                $this->assertSame(['user' => 'fixtur01', 'home' => '/fixture/home',
                    'config_dir' => '/etc/seedbox/config', 'socket_path' => '/fixture/home/.rtorrent.socket',
                    'version_file' => '/etc/seedbox/config/version', 'cgroup_dir' => '/fixture/cgroup'],
                    \pmssStatsResolveContext(['user' => 'fixtur01', 'home' => '/fixture/home',
                        'config_dir' => $value, 'socket_path' => $value, 'version_file' => $value,
                        'cgroup_dir' => '/fixture/cgroup']));
            }
        });
    }

    public function testMissingBlankAndRelativeEnvironmentPathsSelectDefaults(): void
    {
        foreach ([null, '', ' ', '0', 'relative', "/fixture/invalid\r"] as $value) {
            $this->pmssWithEnv(['PMSS_STATS_CONFIG_DIR' => $value, 'PMSS_STATS_SOCKET_PATH' => $value,
                'PMSS_STATS_VERSION_FILE' => $value], function (): void {
                $this->assertSame(['user' => 'fixtur01', 'home' => '/fixture/home',
                    'config_dir' => '/etc/seedbox/config', 'socket_path' => '/fixture/home/.rtorrent.socket',
                    'version_file' => '/etc/seedbox/config/version', 'cgroup_dir' => '/fixture/cgroup'],
                    \pmssStatsResolveContext(['user' => 'fixtur01', 'home' => '/fixture/home',
                        'cgroup_dir' => '/fixture/cgroup']));
            });
        }
    }
}
