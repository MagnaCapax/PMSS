<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/EntrypointFixtureTestCase.php';
require_once dirname(__DIR__, 2).'/certbotSetup.php';

class SetupLetsEncryptTest extends EntrypointFixtureTestCase
{
    public function testHostEmailResolutionUsesConfiguredAddressAndFleetFallback(): void
    {
        $config = $this->pmssMakeTempDir('pmss-certbot-email-').'/letsencrypt-email';
        $this->assertSame('noreplies@pulsedmedia.com', \pmssSetupLetsEncryptEmailResolve('box.pulsedmedia.com', $config));
        $this->assertSame(null, \pmssSetupLetsEncryptEmailResolve('box.example.com', $config));
        $this->assertSame(null, \pmssSetupLetsEncryptEmailResolve('box.pulsedmedia.com.evil.test', $config));

        $this->pmssWriteFile($config, "owner@example.com\n");
        $this->assertSame('owner@example.com', \pmssSetupLetsEncryptEmailResolve('box.example.com', $config));

        $this->pmssWriteFile($config, "bad address\n");
        $this->assertSame(null, \pmssSetupLetsEncryptEmailResolve('box.pulsedmedia.com', $config));
        $this->pmssWriteFile($config, '');
        $this->assertSame(null, \pmssSetupLetsEncryptEmailResolve('box.pulsedmedia.com', $config));

        // An explicitly configured dangling link must suppress the fleet email fallback.
        $this->assertTrue(unlink($config));
        $this->assertTrue(symlink($config.'.missing', $config));
        $this->assertSame(null, \pmssSetupLetsEncryptEmailResolve('box.pulsedmedia.com', $config));
    }

    /** Build the shared hermetic certbot setup options used by these tests. */
    private function pmssLetsEncryptTestOptions(array $overrides = []): array
    {
        return array_replace([
            'cronPath' => $this->pmssMakeTempDir('pmss-certbot-cron-').'/certbot',
            'createNginxConfigCommand' => 'create-nginx',
            'nginxReloadCommand' => 'reload-nginx',
        ] + self::pmssMakeCallbacks([
            'fileExists' => false, 'commandRunner' => ['rc' => 0, 'stdout' => '', 'stderr' => ''],
        ]), $overrides);
    }

    public function testRejectsMissingEmailArgument(): void
    {
        $output = $this->pmssRunRepoPhpScript('scripts/util/setupLetsEncrypt.php');

        $this->assertStringContainsString('You need to pass e-mail address to this script', $output);
    }

    public function testRejectsMalformedEmailWithoutDomain(): void
    {
        $output = $this->pmssRunRepoPhpScript('scripts/util/setupLetsEncrypt.php', ['user@']);

        $this->assertStringContainsString('You need valid e-mail address', $output);
    }

    public function testRejectsWhitespaceBearingEmailArgument(): void
    {
        $output = $this->pmssRunRepoPhpScript('scripts/util/setupLetsEncrypt.php', ['user@example.com --help']);

        $this->assertStringContainsString('You need valid e-mail address', $output);
    }

    public function testRequiresSharedHostnameValidationForLetsEncryptDomain(): void
    {
        // Run the CLI main with the host name read from a fixture; the certbot run is recorded instead of executed.
        $path = $this->pmssRepoPath('scripts/util/setupLetsEncrypt.php');
        $source = $this->pmssEntrypointFileSource('scripts/util/setupLetsEncrypt.php', ['__DIR__' => var_export(dirname($path), true), '__FILE__' => var_export($path, true)]);
        $script = <<<'PHP'
namespace CertbotCliFixture;
function pmssRunCliEntrypointWithArgv(...$args) {}
function pmssHostnameRead() { return $GLOBALS['hostname']; }
function pmssDetectDistro() { return ['codename' => 'bookworm']; }
function pmssSetupLetsEncryptRun(...$args) { $GLOBALS['runs'][] = $args; }
PHP;
        $script .= 'eval('.var_export('namespace CertbotCliFixture;'.$source, true).');';
        $names = ['-d evil', 'a b', 'nodot', 'x;id', 'evil.example.com;id', '-d.example.com', '$(id).example.com', 'a..example.com', '', "ok.example.com\nsecond.example.com", '  Box.Example.COM '];
        $script .= '$out = []; foreach ('.var_export($names, true).' as $name) { $GLOBALS["hostname"] = $name; $GLOBALS["runs"] = []; ob_start();'
            .' $rc = pmssSetupLetsEncryptMain(["setupLetsEncrypt.php", "user@example.com"]); $out[] = [$rc, ob_get_clean(), $GLOBALS["runs"]]; } echo json_encode($out);';
        $results = $this->pmssRunInlinePhpJson($script);
        $this->assertSame(count($names), count($results));
        $last = array_pop($results);
        foreach ($results as $index => $result) {
            $this->assertSame([1, "Unable to determine valid hostname for Let's Encrypt", []], $result, 'Host name '.var_export($names[$index], true).' must stop the setup before certbot');
        }
        $this->assertSame([0, '', [['box.example.com', 'user@example.com', 'bookworm']]], $last, 'A valid host name is lowercased and reaches the setup');
    }


    public function testSharedSetupBuildsShellEscapedCertbotCommand(): void
    {
        $commands = [];
        list($ignored, $stdout) = $this->pmssCaptureStdout(function () use (&$commands): void {
            \pmssSetupLetsEncryptRun('example.com', 'user@example.com', 'bullseye', $this->pmssLetsEncryptTestOptions([
                'commandRunner' => static function (string $command, string $description) use (&$commands): array {
                    $commands[] = ['command' => $command, 'description' => $description];
                    return ['rc' => 0, 'stdout' => $description."\n", 'stderr' => ''];
                },
            ]));
        });

        $this->assertStringContainsString('Install certbot packages', $stdout);
        $this->assertStringContainsString('Request Let\'s Encrypt certificate', $stdout);
        $this->assertEquals('Request Let\'s Encrypt certificate', array_column($commands, 'description')[1] ?? '');
        $certRequestCommand = array_column($commands, 'command')[1] ?? '';
        $this->assertStringContainsString(
            "/usr/bin/certbot 'certonly' '-d' 'example.com' '-n' '--nginx' '--agree-tos' '--email' 'user@example.com'",
            $certRequestCommand
        );
    }

    public function testSharedSetupSkipsCertRequestWhenLiveCertificateExists(): void
    {
        $commands = [];
        $cronPath = $this->pmssWriteFile($this->pmssMakeTempDir('pmss-certbot-cron-existing-').'/certbot', "existing\n");

        list($ignored, $stdout) = $this->pmssCaptureStdout(function () use (&$commands, $cronPath): void {
            \pmssSetupLetsEncryptRun('example.com', 'user@example.com', 'bullseye', $this->pmssLetsEncryptTestOptions([
                'cronPath' => $cronPath,
                'fileExists' => static function (string $path) use ($cronPath): bool {
                    return $path === '/etc/letsencrypt/live/example.com' || $path === $cronPath;
                },
                'commandRunner' => static function (string $command, string $description) use (&$commands): array {
                    $commands[] = ['command' => $command, 'description' => $description];
                    return ['rc' => 0, 'stdout' => $description."\n", 'stderr' => ''];
                },
            ]));
        });

        $this->assertStringContainsString('Install certbot packages', $stdout);
        $this->assertStringNotContainsString('Request Let\'s Encrypt certificate', $stdout);
        $this->assertEquals(
            ['Install certbot packages', 'Rebuild nginx configuration', 'Reload nginx'],
            array_column($commands, 'description')
        );
    }

    public function testSharedSetupWritesRenewalCronWhenMissing(): void
    {
        $cronPath = $this->pmssMakeTempDir('pmss-certbot-cron-missing-').'/certbot';

        \pmssSetupLetsEncryptRun('example.com', 'user@example.com', 'bullseye', $this->pmssLetsEncryptTestOptions([
            'cronPath' => $cronPath,
            'fileExists' => static function (string $path): bool {
                return $path === '/etc/letsencrypt/live/example.com';
            },
        ]));

        $this->assertEquals(\pmssSetupLetsEncryptRenewalCronContents(), (string) file_get_contents($cronPath));
        $this->assertEquals('644', substr(sprintf('%o', fileperms($cronPath)), -3));
    }

    public function testSharedSetupFailsLoudlyWhenNginxReloadFails(): void
    {
        $cronPath = $this->pmssMakeTempDir('pmss-certbot-cron-fail-').'/certbot';

        $this->assertThrowsRuntime(function () use ($cronPath): void {
            \pmssSetupLetsEncryptRun('example.com', 'user@example.com', 'bullseye', $this->pmssLetsEncryptTestOptions([
                'cronPath' => $cronPath,
                'fileExists' => static function (string $path): bool {
                    return $path === '/etc/letsencrypt/live/example.com';
                },
                'commandRunner' => static function (string $command, string $description): array {
                    if ($description === 'Reload nginx') {
                        return ['rc' => 1, 'stdout' => '', 'stderr' => 'reload failed'];
                    }
                    return ['rc' => 0, 'stdout' => '', 'stderr' => ''];
                },
            ]));
        }, 'Reload nginx failed (rc=1): reload failed');
    }

    public function testSharedSetupRejectsInvalidCommandRunnerPayload(): void
    {
        $this->assertThrowsRuntime(function (): void {
            \pmssSetupLetsEncryptRun('example.com', 'user@example.com', 'bullseye', $this->pmssLetsEncryptTestOptions(
                self::pmssMakeCallbacks(['commandRunner' => 'not-a-command-result'])));
        }, 'Install certbot packages returned invalid command result');
    }

    public function testSharedSetupBootstrapsMissingBusterCertbotBinary(): void
    {
        $commands = [];

        \pmssSetupLetsEncryptRun('example.com', 'user@example.com', 'buster', $this->pmssLetsEncryptTestOptions([
            'commandRunner' => static function (string $command, string $description) use (&$commands): array {
                $commands[] = ['command' => $command, 'description' => $description];
                return ['rc' => 0, 'stdout' => '', 'stderr' => ''];
            },
        ]));

        $this->assertEquals(
            [
                'Create certbot virtualenv',
                'Upgrade certbot pip',
                'Install certbot virtualenv packages',
                'Link certbot binary',
                'Request Let\'s Encrypt certificate',
                'Rebuild nginx configuration',
                'Reload nginx',
            ],
            array_column($commands, 'description')
        );
        $this->assertStringContainsAllStrings(
            [
                "python3 '-m' 'venv' '/opt/certbot/'",
                "/opt/certbot/bin/pip 'install' '--upgrade' 'pip'",
                "/opt/certbot/bin/pip 'install' 'certbot' 'certbot-nginx'",
                "ln '-s' '/opt/certbot/bin/certbot' '/usr/bin/certbot'",
            ],
            implode("\n", array_column($commands, 'command'))
        );
    }

    public function testSharedSetupRebuildsBrokenBusterVenvWhenVersionCheckFails(): void
    {
        // Post-dist-upgrade: /opt/certbot exists but the Python it was built against is gone.
        // The version check must catch this and force a rebuild, otherwise renewals fail
        // silently for 90 days until the cert expires (Refs #484).
        $commands = [];

        \pmssSetupLetsEncryptRun('example.com', 'user@example.com', 'buster', $this->pmssLetsEncryptTestOptions([
            'fileExists' => static function (string $path): bool {
                return $path === '/opt/certbot/bin/certbot' || $path === '/usr/bin/certbot';
            },
            'commandRunner' => static function (string $command, string $description) use (&$commands): array {
                $commands[] = $description;
                if ($description === 'Verify certbot virtualenv functional') {
                    return ['rc' => 1, 'stdout' => '', 'stderr' => 'ModuleNotFoundError'];
                }
                return ['rc' => 0, 'stdout' => '', 'stderr' => ''];
            },
        ]));

        $this->assertEquals(
            [
                'Verify certbot virtualenv functional',
                'Remove broken certbot virtualenv',
                'Create certbot virtualenv',
                'Upgrade certbot pip',
                'Install certbot virtualenv packages',
                'Request Let\'s Encrypt certificate',
                'Rebuild nginx configuration',
                'Reload nginx',
            ],
            $commands
        );
    }

    public function testSharedSetupSkipsRebuildWhenBusterVenvHealthCheckPasses(): void
    {
        // Healthy venv with cert already present: version check returns rc=0 and no
        // rebuild commands are emitted; cert request also skipped because liveCertPath exists.
        $commands = [];

        \pmssSetupLetsEncryptRun('example.com', 'user@example.com', 'buster', $this->pmssLetsEncryptTestOptions([
            'fileExists' => static function (string $path): bool {
                return $path === '/opt/certbot/bin/certbot'
                    || $path === '/usr/bin/certbot'
                    || strpos($path, '/etc/letsencrypt/live/') === 0;
            },
            'commandRunner' => static function (string $command, string $description) use (&$commands): array {
                $commands[] = $description;
                return ['rc' => 0, 'stdout' => 'certbot 2.1.0', 'stderr' => ''];
            },
        ]));

        $this->assertEquals(
            [
                'Verify certbot virtualenv functional',
                'Rebuild nginx configuration',
                'Reload nginx',
            ],
            $commands
        );
    }

    public function testRenewalCronUsesPython3NotPython2(): void
    {
        // The jitter pre-command must be python3 (present on every supported release); `python` is absent on
        // bookworm and later, and the && chain then never reached certbot renew.
        $cron = \pmssSetupLetsEncryptRenewalCronContents();
        $this->assertStringContainsString(" root python3 -c 'import random; import time; time.sleep", $cron);
        $this->assertSame(0, preg_match('/\bpython -c\b/', $cron));
        $this->assertSame(1, preg_match("~' && /usr/bin/certbot renew\n\\z~", $cron), 'The cron line ends by running certbot renew');
    }
}
