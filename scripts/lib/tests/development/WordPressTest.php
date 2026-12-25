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
}
