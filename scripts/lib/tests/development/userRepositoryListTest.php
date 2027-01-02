<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once __DIR__.'/../../testing/InlinePhpJsonTestTrait.php';

// Match the on-disk path and class name for the filesystem helper; both
// file and class are named `userFilesystem` on case-sensitive systems.
require_once dirname(__DIR__, 2).'/user/userFilesystem.php';

class UserRepositoryListTest extends LibraryFixtureTestCase
{
    use InlinePhpJsonTestTrait;

    /** GH#990: discovery uses provisioning evidence, never a healthy-config requirement. */
    public function testProvisionedDiscoveryRetainsDamagedAndLegacyAccounts(): void
    {
        $root = $this->pmssMakeTempDir('pmss-provisioned-discovery-');
        $this->pmssWriteFiles($root, [
            'config/users/fixtur02.json' => '{}',
            'config/users/fixtur03.json' => 'broken json',
            'config/users/fixtur05.json' => '{}', // Missing home still needs maintenance.
            'config/users/fixtur09.json' => '{}', // Missing system account stays excluded.
            'home/fixtur04/.rtorrent.rc' => '',
            'home/fixtur07/.config/keep' => '',
            'home/fixtur11/www/index.html' => '', // Generic home content is not evidence.
        ]);
        $this->assertTrue(symlink($root.'/missing', $root.'/config/users/fixtur06.json'));
        $this->assertTrue(symlink($root.'/missing', $root.'/home/fixtur07/.rtorrent.rc'));
        $script = $this->pmssLibraryFixture('ProvisionedDiscoveryFixture', ['scripts/lib/user/userFilesystem.php', 'scripts/lib/users.php'],
            ' require_once '.var_export($this->pmssRepoPath('scripts/lib/user/userRepository.php'), true).';'.<<<'PHP'
class UserConfigStore extends \UserConfigStore {}
class UserRepository extends \UserRepository {}
// Only discovery inputs are synthetic; config/marker observations use real temp files.
function opendir($path) { return false; }
function file($path, $flags) {
    $rows = [];
    for ($index = 1; $index <= 11; ++$index) {
        $user = sprintf('fixtur%02d', $index);
        $rows[] = $user.':x:1000:1000::/home/'.$user.':/bin/bash';
    }
    return $rows;
}
function pmssUserAccountLookup($name) { return $name === 'fixtur09' ? null : ['name' => $name]; }
PHP
        ).<<<'PHP'
$store = new UserConfigStore();
echo json_encode(['all' => users::listHomeUsers(), 'provisioned' => users::listHomeUsers(true),
    'invalidRecord' => $store->hasRecord('../fixtur02')]);
PHP;
        $legacy = ['fixtur08' => [], 'fixtur10' => null];
        foreach ([$legacy, ['users' => $legacy]] as $aggregate) {
            $this->pmssWriteFile($root.'/runtime/users.json', json_encode($aggregate));
            $result = $this->pmssRunInlinePhpJson($script, [
                'PMSS_CONFIG_DIR' => $root.'/config', 'PMSS_HOME_DIR' => $root.'/home', 'PMSS_TEST_MODE' => '1',
            ]);
            $this->assertSame(['fixtur01', 'fixtur02', 'fixtur03', 'fixtur04', 'fixtur05',
                'fixtur06', 'fixtur07', 'fixtur08', 'fixtur10', 'fixtur11'], $result['all']);
            $this->assertSame(['fixtur02', 'fixtur03', 'fixtur04', 'fixtur05',
                'fixtur06', 'fixtur07', 'fixtur08', 'fixtur10'], $result['provisioned']);
            $this->assertFalse($result['invalidRecord']);
        }
    }

    public function testUpdaterRequestsProvisionedAccountsBeforeSummaryCounting(): void
    {
        // GH#990: the maintenance total counts provisioned accounts, not every directory under /home.
        $summary = $this->pmssDecodeFinalJsonArray($this->pmssExecInlinePhp($this->pmssLibraryFixture('UpdateUsersFixture', 'scripts/lib/update/userMaintenance.php', ' '.<<<'PHP'
class UserConfigStore {}
class users {
    public static function listHomeUsers($provisionedOnly = false) { return $provisionedOnly ? ['fixtur02', 'fixtur01'] : ['fixtur02', 'fixtur01', 'fixtur07', 'fixtur08']; }
}
function logMessage($message) {}
function pmssLogJson($payload) {}
function pmssUserRefreshSignature($sha) { return 'signature'; }
function pmssUserRefreshAlreadyDone($user, $signature) { return true; }
function pmssUserRefreshStateRestrict() { $GLOBALS['restricted'] = ($GLOBALS['restricted'] ?? 0) + 1; }
function pmssUserCgroupSliceSelfHeal($user, $store) { return true; }
PHP
            ).'$summary = pmssUpdateAllUsers("fixture-sha"); echo json_encode($summary + ["restricted" => $GLOBALS["restricted"] ?? 0]);', ['PMSS_TEST_MODE' => '1']), 'updater fixture run failed: ');
        $this->assertSame(2, $summary['total'], 'only the provisioned accounts are counted');
        $this->assertSame(2, $summary['processed']);
        $this->assertSame(1, $summary['restricted'], 'the marker folder is restricted although every account resumes');
    }
}
