<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once dirname(__DIR__, 2).'/user/add/cli.php';
require_once dirname(__DIR__, 2).'/user/add/userConfigApply.php';
require_once dirname(__DIR__, 2).'/user/userConfigRuntime.php';

/** GPU policy uses the existing operator CLI and durable payload, never home markers. */
class GpuEnabledConfigTest extends LibraryFixtureTestCase
{
    public function testGpuOptionUsesTheDockerBooleanVocabularyAndRejectsMalformedValues(): void
    {
        $this->assertSame(null, \pmssUserConfigParseGpuEnabledOption(null));
        foreach (['true', '1', 'yes', 'on', ' TRUE '] as $value) {
            $this->assertSame(true, \pmssUserConfigParseGpuEnabledOption($value));
        }
        foreach (['false', '0', 'no', 'off', ' FALSE '] as $value) {
            $this->assertSame(false, \pmssUserConfigParseGpuEnabledOption($value));
        }
        foreach ([true, false, 1, [], new \stdClass(), '', 'invalid', '-1', 'true;id', "false\0"] as $value) {
            $this->assertThrows(\InvalidArgumentException::class, static function () use ($value): void {
                \pmssUserConfigParseGpuEnabledOption($value);
            }, '--gpu-enabled');
        }
    }

    public function testAddUserAcceptsBothOptionFormsAndForwardsCanonicalValues(): void
    {
        $base = ['addUser.php', 'fixtur01', 'rand', '1024', '200'];
        $default = \pmssAddUserParseCli($base)['user'];
        $this->assertFalse(array_key_exists('gpuEnabled', $default));
        $this->assertStringNotContainsString('--gpu-enabled=', \pmssAddUserBuildUserConfigCommand($default));
        foreach (['true' => true, 'false' => false] as $raw => $expected) {
            foreach ([['--gpu-enabled='.$raw], ['--gpu-enabled', $raw]] as $options) {
                $user = \pmssAddUserParseCli(array_merge($base, $options))['user'];
                $this->assertSame($expected, $user['gpuEnabled']);
                $this->assertStringContainsString("'--gpu-enabled=".$raw."'", \pmssAddUserBuildUserConfigCommand($user));
            }
        }
        foreach (['--gpu-enabled', '--gpu-enabled=', '--gpu-enabled=invalid'] as $option) {
            $this->assertThrows(\InvalidArgumentException::class, static function () use ($base, $option): void {
                \pmssAddUserParseCli(array_merge($base, [$option]));
            });
        }
        $this->assertStringContainsString('--gpu-enabled=true|false', \pmssAddUserCliUsage());
    }

    public function testPayloadDefaultsOnAndPreservesOrOverridesStoredPolicy(): void
    {
        $this->assertSame(true, \pmssUserConfigPayloadNormalise([])['gpuEnabled']);
        $store = new class { public function applyFallbacks($username, $payload): array { return $payload; } };
        $user = ['name' => 'fixtur01', 'memory' => 1024, 'quota' => 200];
        foreach ([[[], null, true], [['gpuEnabled' => false], null, false],
            [['gpuEnabled' => false], true, true], [['gpuEnabled' => true], false, false],
            [[], false, false]] as [$existing, $option, $expected]) {
            $payload = \pmssUserConfigPayloadBuild($store, $existing, $user, [], null, $option);
            $this->assertSame($expected, \pmssUserConfigPayloadNormalise($payload)['gpuEnabled']);
        }
    }

    public function testGpuPolicyReadsTheConfigStoreAndRejectsInvalidNames(): void
    {
        $store = new class extends \UserConfigStore {
            public function get(string $username): ?array {
                return $username === 'fixtur01' ? ['gpuEnabled' => false] : [];
            }
        };
        $this->assertFalse(\pmssUserGpuEnabled('fixtur01', $store));
        $this->assertTrue(\pmssUserGpuEnabled('fixtur02', $store));
        $this->assertFalse(\pmssUserGpuEnabled('../bad', $store));
    }

    public function testOnlyChangedValidIntelAccountsConvergeAndOnlyEnabledAccountsJoinRender(): void
    {
        foreach ([
            ['fixtur01', [], false, true, ['deny']],
            ['fixtur01', ['gpuEnabled' => false], true, true, ['deny', 'group']],
            ['fixtur01', ['gpuEnabled' => false], false, true, []],
            ['fixtur01', [], true, true, []],
            ['fixtur01', [], false, false, []],
            ['bad;id', [], false, true, []],
        ] as [$name, $existing, $enabled, $intel, $expected]) {
            $events = [];
            $ops = self::pmssMakeCallbacks(['intel' => $intel, 'deny' => null, 'group' => null], $events);
            \pmssUserConfigApplyGpuPolicy($name, $existing, ['gpuEnabled' => $enabled], $ops['intel'], $ops['deny'], $ops['group']);
            $this->assertSame($expected, array_values(array_diff($events, ['intel'])));
        }
    }

    /**
     * Run the reconfiguration for fixtur01 with the store, the account lookup and the GPU policy applier replaced by recorders.
     *
     * @return array{0:array<int,string>,1:string} the order of what happened, and everything printed
     */
    private function reconfigure(array $argv, bool $storeAccepts): array
    {
        $lib = dirname(__DIR__, 2);
        $script = $this->pmssLibraryFixture('GpuReconfigureFixture', 'scripts/lib/user/userConfigPrepare.php', <<<'PHP'
require_once LIB.'/user/add/cli.php';
require_once LIB.'/user/add/userConfigApply.php';
require_once LIB.'/user/userConfigRuntime.php';
class UserConfigStore {
    public function get($name) { return ['ramMiB' => 1024, 'quota' => 200]; }
    public function applyFallbacks($name, $payload) { return $payload; }
    public function persist($name, $payload) { $GLOBALS['events'][] = 'persist'; return getenv('STORE_ACCEPTS') === '1'; }
}
function pmssPasswdEntryLookup($name) { $GLOBALS['events'][] = 'lookup'; return ['uid' => 1234, 'gid' => 1234, 'dir' => '/home/fixtur01']; }
function pmssUserAccountLookup($name) { return null; }
function file_exists($path) { return $path === '/home/fixtur01' || \file_exists($path); }
function pmssUserConfigApplyGpuPolicy($name, $existing, $payload) { $GLOBALS['events'][] = 'apply gpuEnabled='.json_encode($payload['gpuEnabled'] ?? null); }
function pmssCliExitWithStderr($message, $code) { fwrite(STDERR, $message); exit($code); }
$GLOBALS['events'] = [];
register_shutdown_function(static function () { fwrite(STDOUT, "\nEVENTS ".json_encode($GLOBALS['events'])); });
PHP
            )."pmssUserConfigPrepare(".var_export($argv, true).');';
        $run = $this->pmssExecInlinePhpWithTempStderr(str_replace('LIB', var_export($lib, true), $script), ['STORE_ACCEPTS' => $storeAccepts ? '1' : '0']);
        $this->assertTrue(preg_match('/\nEVENTS (.*)\z/s', $run['result']['output'], $m) === 1, $run['result']['output']);
        return [json_decode($m[1], true), $run['result']['output'].file_get_contents($run['stderrPath'])];
    }

    /** The GPU option is checked before the account is looked up, and the policy is applied only once the store has taken the new setting. */
    public function testReconfigureParsesBeforeLookupAndAppliesOnlyAfterSuccessfulPersistence(): void
    {
        $argv = ['userConfig.php', 'fixtur01', '1024', '200'];
        [$events, $output] = $this->reconfigure(array_merge($argv, ['--gpu-enabled=sometimes']), true);
        $this->assertSame([], $events, 'a bad value must stop before the account is looked up');
        $this->assertStringContainsString('--gpu-enabled', $output);

        [$events, $output] = $this->reconfigure(array_merge($argv, ['--gpu-enabled=false']), true);
        $this->assertSame(['lookup', 'persist', 'apply gpuEnabled=false'], $events, $output);

        [$events, $output] = $this->reconfigure(array_merge($argv, ['--gpu-enabled=false']), false);
        $this->assertSame(['lookup', 'persist'], $events, 'a refused store write must not reach the device policy');
        $this->assertStringContainsString('failed to persist user config', $output);
    }
}
