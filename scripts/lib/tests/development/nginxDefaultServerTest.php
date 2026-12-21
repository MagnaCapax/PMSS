<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FileModeTestCase.php';

class NginxDefaultServerTest extends FileModeTestCase
{
    public function testSelfSignedCertCommandKeepsValidSubjectAndRejectsShellInput(): void
    {
        require_once dirname(__DIR__, 2).'/nginxConfig/setup.php';

        foreach (['host', 'node.example.test', '192.0.2.1'] as $hostname) {
            $command = \pmssNginxConfigSelfSignedCertCommand($hostname);
            $this->assertSame(
                'openssl req -x509 -nodes -days 365 -newkey rsa:2048 -subj '
                    .escapeshellarg('/C=FI/ST=none/L=none/O=PulsedMedia/CN='.$hostname)
                    .' -keyout /etc/nginx/ssl/nginx.key -out /etc/nginx/ssl/nginx.crt',
                $command
            );
        }

        foreach (['', 'node;id', 'node$(id)', 'node";id', "node\nother", "node\0other", '../node'] as $hostname) {
            $this->assertSame(null, \pmssNginxConfigSelfSignedCertCommand($hostname));
        }
    }

    public function testGlobalConfigWritesReportFailureAndPreserveSuccessfulBytes(): void
    {
        require_once dirname(__DIR__, 2).'/nginxConfig/setup.php';
        $root = $this->pmssMakeTempDir('pmss-nginx-global-write-', 0700);
        $source = $root.'/template';
        $target = $root.'/target';
        $this->pmssWriteFile($source, "template\n");

        $this->assertTrue(\pmssCreateNginxConfigSetupCopy($source, $target));
        $this->assertSame("template\n", file_get_contents($target));
        $this->assertTrue(\pmssCreateNginxConfigSetupWrite($target, "rendered\n"));
        $this->assertSame("rendered\n", file_get_contents($target));

        $this->assertFalse(\pmssCreateNginxConfigSetupCopy($root.'/missing', $target));
        $this->assertSame("rendered\n", file_get_contents($target));
        $this->assertFalse(\pmssCreateNginxConfigSetupWrite($root.'/missing/target', 'config'));
        $this->assertFalse(\pmssCreateNginxConfigSetupWrite($root, 'config'));
    }

    public function testRegexExhaustionPreservesTemplateBytes(): void
    {
        require_once dirname(__DIR__, 2).'/nginxConfig/setup.php';

        $limit = ini_get('pcre.backtrack_limit');
        try {
            // Force the actual PCRE failure without writing a service config.
            ini_set('pcre.backtrack_limit', '0');
            foreach ([
                "server {\n    listen 80;\n}\n",
                "server {\n    listen 443 ssl;\n}\n",
                "listen 80;\nlisten 443 ssl;\n",
                "listen 80 default_server;\n",
                "listen 443 ssl default_server;\n",
            ] as $input) {
                $this->assertSame($input, \pmssNginxConfigEnsureSiteDefaultDefinesDefaultServer($input));
                $this->assertSame(PREG_BACKTRACK_LIMIT_ERROR, preg_last_error());
            }
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }
    }

    public function testSetupDirectoryFailuresUseStderrAndKeepExistingEntries(): void
    {
        require_once __DIR__.'/../../testing/outputFixture.php';
        $root = $this->pmssMakeTempDir('pmss-nginx-setup-dir-', 0700);
        $this->pmssWriteFile($root.'/file', 'keep');
        $stderr = $root.'/stderr';
        $paths = [$root, $root.'/nested/dir', $root.'/file', $root.'/file/child',
            $root.'/file/child/deeper', '', $root."/nul\0dir"];
        $results = $this->pmssRunRepoInlinePhpRequireJson('scripts/lib/nginxConfig/setup.php',
            \pmssTestingCaseRowsSource($paths, '$path = $case; $rows[] = pmssCreateNginxConfigSetupDirectory($path);'),
            [], '2>'.escapeshellarg($stderr));
        $this->assertSame([true, true, false, false, false, false, false], $results);
        $warnings = '';
        foreach (array_slice($paths, 2) as $path) {
            $warnings .= '[WARN] Failed to prepare directory for nginx config: '.$path.PHP_EOL;
        }
        $this->assertSame($warnings, file_get_contents($stderr));
        $this->assertSame('keep', file_get_contents($root.'/file'));
        $this->assertSame(0700, fileperms($root) & 0777);
        $this->assertTrue(is_dir($root.'/nested/dir'));
    }

    public function testSetupDefaultCleanupRetainsGuardsAndReportsRemovalFailure(): void
    {
        $root = $this->pmssMakeTempDir('pmss-nginx-setup-remove-', 0700);
        $this->pmssWriteFile($root.'/remove.conf', 'obsolete');
        $this->pmssWriteFile($root.'/keep.conf', 'keep');
        mkdir($root.'/directory');
        symlink($root.'/keep.conf', $root.'/linked.conf');
        symlink($root.'/missing', $root.'/dangling.conf');
        symlink($root, $root.'/redirected');
        $this->pmssWriteFile($root.'/locked/default.conf', 'retry later');
        $this->pmssWithFileMode($root.'/locked', 0500, 0700, function () use ($root): void {
            // Root can unlink despite mode 0500; exercise this failure only without that privilege.
            $denied = !is_writable($root.'/locked');
            $paths = [$root.'/remove.conf', $root.'/missing', $root.'/directory',
                $root.'/linked.conf', $root.'/dangling.conf', $root.'/redirected/keep.conf'];
            if ($denied) $paths[] = $root.'/locked/default.conf';
            $stderr = $root.'/stderr';
            $output = $this->pmssRunRepoInlinePhpRequire('scripts/lib/nginxConfig/setup.php',
                'foreach ('.var_export($paths, true).' as $path) {'
                .' pmssCreateNginxConfigSetupRemoveDefault($path); } echo "continued";', [], '2>'.escapeshellarg($stderr));
            $this->assertSame('continued', $output);
            $this->assertSame($denied
                ? '[WARN] Failed to remove obsolete account UI default nginx config: '.$root.'/locked/default.conf'.PHP_EOL
                : '', file_get_contents($stderr));
            $this->assertFalse(file_exists($root.'/remove.conf'));
            $this->assertSame('keep', file_get_contents($root.'/keep.conf'));
            $this->assertSame('retry later', file_get_contents($root.'/locked/default.conf'));
            $this->assertTrue(is_dir($root.'/directory'));
            $this->assertTrue(is_link($root.'/linked.conf') && is_link($root.'/dangling.conf'));
        });
    }

    public function testNormalRenderingPreservesExactConfigContract(): void
    {
        require_once dirname(__DIR__, 2).'/nginxConfig/setup.php';

        foreach ([
            '' => '',
            "# no listeners\n" => "# no listeners\n",
            "listen 8080;\n" => "listen 8080;\n",
            "listen 443;\n" => "listen 443;\n",
            "listen 80 default_server;\n" => "listen 80 default_server;\n",
            "listen 443 ssl default_server;\n" => "listen 443 ssl default_server;\n",
            "  listen 80; # http\n  listen 443 ssl; # https\n"
                => "  listen 80 default_server; # http\n  listen 443 ssl default_server; # https\n",
        ] as $input => $expected) {
            $this->assertSame($expected, \pmssNginxConfigEnsureSiteDefaultDefinesDefaultServer($input));
        }
    }

    public function testConfigSetupEnforcesHttpDefaultServerEvenOnStaleTemplates(): void
    {
        require_once dirname(__DIR__, 2).'/nginxConfig/setup.php';

        $input = "server {\n    listen 80;\n}\n";
        $output = \pmssNginxConfigEnsureSiteDefaultDefinesDefaultServer($input);
        $this->assertMatches('/\\blisten\\s+80\\s+default_server\\s*;/', $output);
        $this->assertEquals($output, \pmssNginxConfigEnsureSiteDefaultDefinesDefaultServer($output));
    }

    public function testConfigSetupEnforcesHttpsDefaultServerEvenOnStaleTemplates(): void
    {
        require_once dirname(__DIR__, 2).'/nginxConfig/setup.php';

        $input = "server {\n    listen 443 ssl;\n}\n";
        $output = \pmssNginxConfigEnsureSiteDefaultDefinesDefaultServer($input);
        $this->assertMatches('/\\blisten\\s+443\\s+ssl\\s+default_server\\s*;/', $output);
        $this->assertEquals($output, \pmssNginxConfigEnsureSiteDefaultDefinesDefaultServer($output));
    }

    /**
     * nginx's own verdict on the shipped default site template, with one more server added next to it: what `nginx -t`
     * printed. Two default servers on one port are an error, so a rival that listens as the default on a port the
     * template serves is refused only when the template holds the default there. (The test also tries to bind port 80 and
     * 443, which an unprivileged run may not: the verdict is the "syntax is ok" line, not the exit code.)
     */
    private function nginxVerdictWithRival(string $rivalListen): string
    {
        $nginx = $this->pmssFindNginx();
        if ($nginx === '') throw new SkipTest('nginx is not installed on this machine, so nginx does not read the template here');
        $root = $this->pmssMakeTempDir('pmss-nginx-site-', 0700);
        $certificate = $this->pmssExecArgvCommand(['openssl', 'req', '-x509', '-nodes', '-newkey', 'rsa:2048', '-days', '1', '-subj', '/CN=localhost',
            '-keyout', $root.'/key.pem', '-out', $root.'/cert.pem'], [], '2>&1');
        $this->assertSame(0, $certificate['rc'], $certificate['output']);
        $ssl = 'ssl_certificate '.$root.'/cert.pem; ssl_certificate_key '.$root.'/key.pem;';
        $site = str_replace('||SSL_SETTINGS_CONFIGURED_HERE||', $ssl, $this->pmssReadRepoFile('etc/seedbox/config/template.nginx-site-default'));
        $rival = $rivalListen === '' ? '' : 'server { listen '.$rivalListen.'; server_name rival.example.test; '.(strpos($rivalListen, ' ssl') !== false ? $ssl : '').' }';
        // Every file nginx -t opens is private to this fixture; no host configuration is read.
        $this->pmssWriteFile($root.'/nginx.conf', "pid {$root}/nginx.pid; error_log {$root}/error.log; events {} http { access_log off;\n"
            ."client_body_temp_path {$root}/tmp_body; proxy_temp_path {$root}/tmp_proxy;\n".$site."\n".$rival."\n}");
        return $this->pmssExecArgvCommand([$nginx, '-t', '-p', $root.'/', '-c', $root.'/nginx.conf'], [], '2>&1')['output'];
    }

    public function testDefaultSiteTemplateDefinesHttpDefaultServer(): void
    {
        $output = $this->nginxVerdictWithRival('80 default_server');
        $this->assertStringContainsString('duplicate default server', $output, 'a rival default on port 80 is refused');
        // The same rival on a port the template does not serve is accepted: the refusal is about the template, not the rival.
        $this->assertStringContainsString('syntax is ok', $this->nginxVerdictWithRival('8081 default_server'));
    }

    public function testDefaultSiteTemplateDefinesHttpsDefaultServer(): void
    {
        $output = $this->nginxVerdictWithRival('443 ssl default_server');
        $this->assertStringContainsString('duplicate default server', $output, 'a rival default on port 443 is refused');
        $this->assertStringContainsString('syntax is ok', $this->nginxVerdictWithRival('8444 ssl default_server'));
    }

    public function testDefaultSiteTemplateDoesNotUseDeprecatedSslOnDirective(): void
    {
        $output = $this->nginxVerdictWithRival('');
        $this->assertStringContainsString('syntax is ok', $output);
        $this->assertStringNotContainsString('deprecated', $output, 'nginx has no complaint about the template');
    }
}
