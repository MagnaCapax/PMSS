<?php
/** The operator LSIO entrypoint hands installs to the account and never writes as root (ADR 0121). */

namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../../util/dockerInstallLsio.php';

final class DockerInstallLsioOperatorTest extends TestCase
{
    private const ENTRYPOINT = __DIR__.'/../../../util/dockerInstallLsio.php';

    public function testAccountRequiresAccountOwnedDirectoryThatIsItsPasswdHome(): void
    {
        $home = $this->pmssMakeTempDir('pmss-lsio-operator-home-');
        $root = function_exists('posix_geteuid') && posix_geteuid() === 0;
        if ($root) {
            $this->assertTrue(chown($home, 65534));
            clearstatcache();
        }
        $uid = (int) fileowner($home);
        $entry = static function (string $dir, int $owner): callable {
            return self::pmssMakeCallbacks(['account' => ['name' => 'pmss-test', 'uid' => $owner, 'gid' => $owner, 'dir' => $dir]])['account'];
        };
        $link = $home.'-link';
        $this->pmssCreateSymlinkOrSkip($home, $link);
        $file = $this->pmssWriteFile($home.'/file', 'x');
        try {
            $this->assertSame($home, \pmssDockerInstallLsioOperatorAccount($home, $entry($home, $uid))['dir'] ?? null);
            foreach ([
                [$home, $entry($home.'/other', $uid)],
                [$home, $entry($home, $uid + 1)],
                [$home, self::pmssMakeCallbacks(['account' => false])['account']],
                [$home.'/', $entry($home, $uid)],
                [$link, $entry($link, $uid)],
                [$file, $entry($file, $uid)],
                [$home.'/absent', $entry($home.'/absent', $uid)],
                ['/', $entry('/', 0)],
                ['', $entry('', $uid)],
            ] as [$path, $passwd]) {
                $this->assertSame(null, \pmssDockerInstallLsioOperatorAccount($path, $passwd), $path);
            }
        } finally {
            @unlink($link);
            if ($root) {
                chown($home, 0);
            }
        }
    }

    public function testAccountCommandRunsTheAccountsOwnInstallerWithArgvIntact(): void
    {
        $home = $this->pmssMakeTempDir('pmss-lsio-operator-run-');
        $this->pmssWriteFile($home.'/bin/docker-install-lsio', '<?php echo json_encode(['
            ."'argv' => array_slice(\$argv, 1), 'home' => getenv('HOME'), 'docker' => getenv('DOCKER_HOST')]);");
        $args = ['mariadb', "x'; touch pmss-injected #", '--dry-run'];
        $command = \pmssDockerInstallLsioOperatorCommand(['name' => 'pmss-test', 'uid' => 4321, 'dir' => $home], $args);
        $this->assertStringContainsAndOmitsStrings([], ['/etc/skel', '/scripts/'], $command);
        if (!is_executable('/usr/bin/php')) {
            throw new SkipTest('/usr/bin/php unavailable');
        }
        $result = $this->pmssExecShellCommand('cd '.escapeshellarg($home).' && '.$command);
        $this->assertSame(0, $result['rc'], $result['output']);
        $this->assertSame(
            ['argv' => $args, 'home' => $home, 'docker' => 'unix:///run/user/4321/docker.sock'],
            $this->pmssDecodeJsonArray($result['output'])
        );
        $this->assertFalse(file_exists($home.'/pmss-injected'));
    }

    public function testEntrypointRefusesWithoutAnAccountHomeAndLeavesItUntouched(): void
    {
        $home = $this->pmssMakeTempDir('pmss-lsio-operator-refuse-');
        foreach ([$home, '/'] as $candidate) {
            $result = $this->pmssExecArgvCommand([PHP_BINARY, self::ENTRYPOINT, 'mariadb'],
                ['HOME' => $candidate, 'PATH' => '/usr/bin:/bin']);
            $this->assertSame(1, $result['rc'], $result['output']);
            $this->assertStringContainsString("Set HOME to the account's home directory", $result['output']);
        }
        $this->assertSame(['.', '..'], scandir($home));
    }

    public function testEntrypointRunsTheInstallOnlyThroughTheAccountRunner(): void
    {
        // The entrypoint's own main function runs with its process call recorded: the install goes to the account's runner.
        $account = function_exists('posix_getpwuid') ? posix_getpwuid(posix_geteuid()) : false;
        if (!is_array($account) || posix_geteuid() === 0 || !is_dir((string) $account['dir'])) {
            throw new SkipTest('needs an unprivileged account with a home directory');
        }
        $dir = $this->pmssMakeTempDir('pmss-lsio-entry-', 0700);
        $source = preg_replace(['/\A#![^\n]*\n<\?php\n/', '/^pmssRunCliEntrypointWithArgv\(.*$/m'], '', (string) file_get_contents(self::ENTRYPOINT));
        $source = str_replace('__DIR__', var_export(dirname(self::ENTRYPOINT), true), $source);
        $script = $this->pmssWriteFile($dir.'/entry.php', "<?php\nnamespace LsioEntryFixture;\n"
            ."function passthru(\$command, &\$rc = null) { echo 'RAN: '.\$command.\"\\n\"; \$rc = 0; }\n".$source
            ."\nexit(pmssDockerInstallLsioOperatorMain(['entry.php', 'mariadb', \"x'; touch pmss-injected #\"]));\n");

        $run = $this->pmssExecShellCommand($this->pmssBuildArgvCommand([PHP_BINARY, $script]), ['HOME' => (string) $account['dir'], 'PATH' => '/usr/bin:/bin'], '2>/dev/null');

        $this->assertSame(0, $run['rc'], $run['output']);
        $this->assertMatches('/^RAN: env -i PATH=\S+ (setsid )?runuser (--pty )?-u \''.preg_quote((string) $account['name'], '/').'\' -- sh -c /', $run['output'], 'the install runs as the account');
        $this->assertStringContainsString($account['dir'].'/bin/docker-install-lsio', $run['output']);
        $this->assertStringNotContainsString('/etc/skel', $run['output']);
        $this->assertSame(1, substr_count($run['output'], 'RAN: '), 'the install is handed over exactly once');
    }
}
