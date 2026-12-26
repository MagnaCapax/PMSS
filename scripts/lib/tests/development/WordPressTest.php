<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/configureSettings.php';
require_once dirname(__DIR__, 2).'/nginxUserHosts.php';

/** Exercise the real Configure gate and worker preparation without a network or daemon. */
class WordPressTest extends TestCase
{
    private function home(): string
    {
        $home = $this->pmssEnsureDir($this->pmssMakeTempDir('pmss-blog-').'/fixtur01');
        $this->pmssEnsureDir($home.'/.lighttpd');
        $hash = crypt('test-panel-password', '$6$rounds=5000$pmssblog$');
        $this->pmssWriteFile($home.'/.lighttpd/.htpasswd', 'fixtur01:'.$hash."\n");
        $this->pmssEnsureDir($home.'/bin/wordpress');
        $this->pmssWriteFile($home.'/bin/wordpress/install.sh', "exit 1\n");
        return $home;
    }

    public function testServiceAddressAndConsentAreBoundToThisAccount(): void
    {
        $home = $this->home();
        $this->assertSame('', \pmssWordPressHost($home));
        $this->pmssWriteFile($home.'/.billingId', "00032\n");
        $this->pmssWriteFile($home.'/.billingServiceId', "32.evil\n");
        $this->assertSame(\pmssNginxUserMcxHostname('32'), \pmssWordPressHost($home));
        $this->pmssWriteFile($home.'/.billingServiceId', "00042\n");
        $host = \pmssNginxUserMcxHostname('42');
        $this->assertStringContainsString('https://'.$host.'/blog/', \pmssWordPressCard($home));

        $calls = [];
        $ops = ['run' => static function ($cmd) use (&$calls) { $calls[] = $cmd; return "42\n"; }];
        $request = ['publish' => $host, 'password' => 'test-panel-password'];
        foreach (['wordpressInstall', 'wordpressShowLogin'] as $action) {
            foreach (['', 'wrong', []] as $password) {
                $this->assertSame(403, \pmssConfigureActionApply($home, $action, ['password' => $password] + $request, $ops)['status']);
            }
        }
        foreach (['', [], $host.'/other', \pmssNginxUserMcxHostname('32')] as $url) {
            $this->assertSame(409, \pmssConfigureActionApply($home, 'wordpressInstall', ['publish' => $url] + $request, $ops)['status']);
        }
        $this->assertSame([], $calls);
        $this->assertFalse(file_exists($home.'/.pmss-wordpress'));
        $this->assertSame(202, \pmssConfigureActionApply($home, 'wordpressInstall', $request, $ops)['status']);
        $this->assertSame('installing', \pmssWordPressState($home));
        $this->assertSame(409, \pmssConfigureActionApply($home, 'wordpressInstall', $request, $ops)['status']);
        $this->assertSame(1, count($calls));
        $this->assertStringNotContainsString($request['password'], $calls[0]);
        $this->assertStringNotContainsString($request['password'], file_get_contents(\pmssPanelSessionPaths($home)['log']));
        $this->assertFalse(file_exists($home.'/.request-web-certs'));
    }

    public function testLoginRemainsPrivateUntilReadyAndNeverAppearsInThePage(): void
    {
        $home = $this->home();
        $this->pmssWriteFile($home.'/.billingId', "42\n");
        $base = $this->pmssEnsureDir($home.'/.pmss-wordpress');
        $secret = str_repeat('ab', 24);
        $request = ['password' => 'test-panel-password'];
        $login = static function () use ($home, $request) { return \pmssConfigureActionApply($home, 'wordpressShowLogin', $request); };
        $this->pmssWriteFile($base.'/admin', $secret."\n");
        chmod($base.'/admin', 0600);
        $this->assertSame(409, $login()['status']);
        $this->pmssWriteFile($base.'/status', "ready\n");
        $this->assertSame($secret, $login()['message']);
        $this->assertStringNotContainsString($secret, \pmssWordPressCard($home));
        $this->assertStringNotContainsString($secret, file_get_contents(\pmssPanelSessionPaths($home)['log']));
        chmod($base.'/admin', 0644);
        $this->assertSame(409, $login()['status']);
        chmod($base.'/admin', 0600);
        rename($base.'/admin', $base.'/other');
        symlink($base.'/other', $base.'/admin');
        $this->assertSame(409, $login()['status']);
    }

    public function testWorkerFailureAndStaleStatusAllowRetry(): void
    {
        $home = $this->home();
        $this->pmssWriteFile($home.'/.billingId', "42\n");
        $request = ['password' => 'test-panel-password', 'publish' => \pmssWordPressHost($home)];
        $run = static function () { return ''; };
        $this->assertSame(409, \pmssConfigureActionApply($home, 'wordpressInstall', $request, ['run' => $run])['status']);
        $this->assertSame('files', \pmssWordPressState($home));
        $file = $home.'/.pmss-wordpress/status';
        \pmssConfigureFileWrite($file, "installing\n");
        touch($file, time() - 1000);
        clearstatcache();
        $this->assertSame('timeout', \pmssWordPressState($home));
        $this->assertStringContainsString('Install WordPress and publish', \pmssWordPressCard($home));
    }

    public function testPublishChecksTheLoginAndRollsBackOnlyItsOwnRoute(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-blog-route-');
        $script = <<<'BASH'
set -eu
source "$1"
stage=$(mktemp -d .stage.XXXXXXXX)
HOME=/home/fixtur01
base="$HOME/.pmss-wordpress"
host=1995441b97134134.mcx.fi
fragment=wordpress.conf
blog_route >"$stage/route"
blog_reload() { return 0; }
sleep() { :; }
blog_request() {
    echo "id=\"loginform\" action=\"https://$target/blog/wp-login.php\"" >"$stage/login"
    echo "$response"
}
target=$host
response=302
if blog_publish; then exit 10; fi
[[ ! -e $fragment ]]
response=200
target=unrelated.example
if blog_publish; then exit 11; fi
[[ ! -e $fragment ]]
cp "$stage/route" "$fragment"
if blog_publish; then exit 12; fi
cmp "$stage/route" "$fragment"
target=$host
blog_publish
BASH;
        $runtime = dirname(__DIR__, 4).'/etc/skel/bin/wordpress/runtime.sh';
        exec('cd '.escapeshellarg($dir).' && bash -c '.escapeshellarg($script).' test '.escapeshellarg($runtime), $output, $rc);
        $this->assertSame(0, $rc);
    }

    public function testPrivateProjectAndThreeIndependentSecretsSurviveRetry(): void
    {
        $home = $this->home();
        $dir = $this->pmssEnsureDir($home.'/.pmss-wordpress');
        $worker = dirname(__DIR__, 4).'/etc/skel/bin/wordpress';
        foreach (['compose.yaml', 'nginx.conf', 'bootstrap.php'] as $file) copy($worker.'/'.$file, $home.'/bin/wordpress/'.$file);
        $cmd = 'cd '.escapeshellarg($dir).' && HOME='.escapeshellarg($home).' bash -ec '
            .escapeshellarg('umask 077; stage=$(mktemp -d .stage.XXXXXXXX); host=1995441b97134134.mcx.fi; source '
                .escapeshellarg($worker.'/runtime.sh').'; blog_prepare');
        exec($cmd, $output, $rc);
        $this->assertSame(0, $rc);
        $env = parse_ini_file($dir.'/.env', false, INI_SCANNER_RAW);
        $admin = trim(file_get_contents($dir.'/admin'));
        $this->assertSame(3, count(array_unique([$admin, $env['DB_PASSWORD'], $env['DB_ROOT']])));
        foreach (['admin', '.env'] as $name) $this->assertSame(0600, fileperms($dir.'/'.$name) & 0777);
        exec($cmd, $output, $rc);
        $this->assertSame(0, $rc);
        $this->assertSame($env, parse_ini_file($dir.'/.env', false, INI_SCANNER_RAW));
        $this->assertSame($admin, trim(file_get_contents($dir.'/admin')));
        $this->assertSame([], $output);
        unlink($dir.'/.env');
        exec($cmd, $output, $rc);
        $this->assertTrue($rc !== 0);
        $this->assertSame($admin, trim(file_get_contents($dir.'/admin')));
        unlink($dir.'/admin');
        exec($cmd, $output, $rc);
        $this->assertTrue($rc !== 0);
        $this->assertFalse(file_exists($dir.'/.env'));
    }

    /** `quota -w -p -u` as a test account printed it on a disposable PMSS machine: two header lines, then one row (blocks, quota, limit, grace, files, quota, limit, grace). */
    private function quotaOutput(string $files, string $soft = '15000', string $hard = '18750'): string
    {
        return "Disk quotas for user fixtur01 (uid 1000): \n     Filesystem  blocks   quota   limit   grace   files   quota   limit   grace\n"
            ."       /dev/sdb   39880  12582912 15728640       0    $files   $soft   $hard       0\n";
    }

    private function installAttempt(string $home, string $quotaText, array &$calls): array
    {
        $run = static function ($cmd) use (&$calls) { $calls[] = $cmd; return "42\n"; };
        $quota = static function () use ($quotaText) { return $quotaText; };
        return \pmssConfigureActionApply($home, 'wordpressInstall',
            ['publish' => \pmssWordPressHost($home), 'password' => 'test-panel-password'], ['run' => $run, 'quota' => $quota]);
    }

    public function testFirstInstallTheFileQuotaCannotHoldIsRefusedBeforeAnythingIsCreated(): void
    {
        $home = $this->home();
        $this->pmssWriteFile($home.'/.billingId', "42\n");
        $calls = [];
        // A fresh 12 GiB account: 5,029 files used of a 15,000 soft limit. The measured install needs about 14,000 more.
        $refused = $this->installAttempt($home, $this->quotaOutput('5029'), $calls);
        $this->assertSame(409, $refused['status']);
        $this->assertStringContainsString('about 15,000 free files', $refused['message']);
        $this->assertStringContainsString('this account has 9,971', $refused['message']);
        $this->assertSame([], $calls);
        $this->assertFalse(file_exists($home.'/.pmss-wordpress'));
        // Over the soft limit already (starred): no room at all, and the message says 0.
        $over = $this->installAttempt($home, $this->quotaOutput('16541*'), $calls);
        $this->assertSame(409, $over['status']);
        $this->assertStringContainsString('this account has 0.', $over['message']);
        $this->assertSame([], $calls);
    }

    public function testFileQuotaBoundaryAndUnknownQuotaLetAnInstallThrough(): void
    {
        $home = $this->home();
        $this->pmssWriteFile($home.'/.billingId', "42\n");
        $room = \PMSS_WORDPRESS_REQUIRED_FILES;
        // Exactly the needed room fits; one file less does not.
        $calls = [];
        $this->assertSame(202, $this->installAttempt($home, $this->quotaOutput('5029', (string) (5029 + $room)), $calls)['status']);
        $this->assertSame(1, count($calls));
        foreach (['unlimited soft limit' => $this->quotaOutput('5029', '0', '0'), 'empty' => '', 'not a quota table' => "quota: Cannot connect\n"] as $why => $text) {
            $other = $this->home();
            $this->pmssWriteFile($other.'/.billingId', "42\n");
            $calls = [];
            $this->assertSame(202, $this->installAttempt($other, $text, $calls)['status'], $why);
            $this->assertSame(1, count($calls), $why);
        }
        $short = $this->home();
        $this->pmssWriteFile($short.'/.billingId', "42\n");
        $calls = [];
        $this->assertSame(409, $this->installAttempt($short, $this->quotaOutput('5029', (string) (5028 + $room)), $calls)['status']);
        $this->assertSame([], $calls);
    }

    public function testRetryOfAnExistingProjectSkipsTheRoomCheck(): void
    {
        $home = $this->home();
        $this->pmssWriteFile($home.'/.billingId', "42\n");
        $base = $this->pmssEnsureDir($home.'/.pmss-wordpress');
        $this->pmssWriteFile($base.'/.env', "COMPOSE_PROJECT_NAME=pmss-blog-0123456789abcdef\n");
        $this->pmssWriteFile($base.'/status', "database\n");
        $calls = [];
        // The images are already in the account's count, so a retry needs few new files.
        $this->assertSame(202, $this->installAttempt($home, $this->quotaOutput('16541*'), $calls)['status']);
        $this->assertSame(1, count($calls));
    }

    public function testFailedStepOnAnAccountAtItsFileLimitIsReportedAsTheQuota(): void
    {
        $home = $this->home();
        $this->pmssWriteFile($home.'/.billingId', "42\n");
        $base = $this->pmssEnsureDir($home.'/.pmss-wordpress');
        $this->pmssWriteFile($base.'/status', "route\n");
        $atLimit = static function () { return "Disk quotas for user x (uid 1000): \n     Filesystem  blocks   quota   limit   grace   files   quota   limit   grace\n"
            ."       /dev/sdb  600332  12582912 15728640       0   16950*   15000   18750 1798888116\n"; };
        $roomy = $this->quotaOutput('5029', '50000', '62500');
        $card = \pmssWordPressCard($home, ['quota' => $atLimit]);
        $this->assertStringContainsString('about 15,000 free files in your file quota and this account is at its limit', $card);
        $this->assertStringNotContainsString('public login page', $card);
        $this->assertStringContainsString('Install WordPress and publish', $card);
        $card = \pmssWordPressCard($home, ['quota' => static function () use ($roomy) { return $roomy; }]);
        $this->assertStringContainsString('public login page did not respond', $card);
        // A clean account never calls quota just to draw the card.
        $fresh = $this->home();
        $this->pmssWriteFile($fresh.'/.billingId', "42\n");
        $asked = 0;
        $this->assertStringNotContainsString('role="alert"', \pmssWordPressCard($fresh, ['quota' => static function () use (&$asked) { $asked++; return ''; }]));
        $this->assertSame(0, $asked);
        $this->assertStringContainsString('It needs about 15,000 free files', \pmssWordPressCard($fresh));
    }

    public function testTheDocsNameTheSameRoomTheInstallerChecks(): void
    {
        $docs = file_get_contents(dirname(__DIR__, 4).'/docs/docker-help.md');
        $this->assertStringContainsString('about '.number_format(\PMSS_WORDPRESS_REQUIRED_FILES).' free files', $docs);
    }
}
