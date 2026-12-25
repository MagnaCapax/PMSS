<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/nginxConfig/userConfigsGenerate.php';
require_once dirname(__DIR__, 2).'/nginxConfig/templates.php';
require_once dirname(__DIR__, 2).'/nginxUserHosts.php';

/** Render the public-body opt-in against private homes, root-store fixtures and output directories. */
class NginxPublicRequestStreamingTest extends TestCase
{
    protected function pmssTempDirFixtureArguments(): array { return ['tempDir', 'pmss-nginx-stream-']; }

    private function context(array $settings = []): array
    {
        $this->pmssWriteFiles($this->tempDir.'/home/strmtst', ['.rtorrent.rc' => '', '.lighttpd.conf' => '']);
        $this->pmssWriteFile($this->tempDir.'/ports/lighttpd-strmtst', '15000');
        $this->pmssEnsureDir($this->tempDir.'/users');
        $this->pmssEnsureDir($this->tempDir.'/conf.d');
        $this->pmssWriteFile($this->tempDir.'/config/users/strmtst.json', json_encode($settings + [
            'ramMiB' => 512, 'rtorrentPort' => 5000, 'quota' => 5, 'quotaBurst' => 6]));
        $templates = \pmssNginxUserSubdomainTemplates();
        return ['homeBase' => $this->tempDir.'/home', 'runtimePortDir' => $this->tempDir.'/ports',
            'nginxUsersDir' => $this->tempDir.'/users', 'subdomainConfigDir' => $this->tempDir.'/conf.d',
            'subdomainEnabled' => true, 'subdomainBase' => 'stream.example.test',
            'userConfigStore' => new \UserConfigStore($this->tempDir.'/config'),
            'userTemplate' => $this->pmssReadRepoFile('etc/seedbox/config/template.nginx-user'),
            'suspendedTemplate' => $this->pmssReadRepoFile('etc/seedbox/config/template.nginx-user-suspended'),
            'movedTemplate' => $this->pmssReadRepoFile('etc/seedbox/config/template.nginx-user-moved'),
            'movedNoticeTemplate' => $this->pmssReadRepoFile('etc/seedbox/config/template.moved.notice.html'),
            'publicSubdomainTemplate' => $templates['public'], 'publicSuspendedTemplate' => $templates['publicSuspended'],
            'publicMovedTemplate' => $templates['publicMoved']];
    }

    private function render(array $ctx): array
    {
        $this->assertSame(PMSS_NGINX_USER_CONFIG_GENERATED, \pmssCreateNginxConfigGenerateUser('strmtst', $ctx, true));
        $outputs = [file_get_contents($ctx['nginxUsersDir'].'/strmtst'),
            file_get_contents($ctx['subdomainConfigDir'].'/pmss-user-strmtst.conf')];
        foreach ($outputs as $output) $this->assertStringNotContainsString('##publicRequestBuffering##', $output);
        return $outputs;
    }

    public function testDefaultOutputIsByteIdenticalToRenderingWithoutTheNewTemplateSlot(): void
    {
        $ctx = $this->context();
        $buffered = $this->render($ctx);
        // Model the pre-feature templates by removing only the newly added slot line.
        foreach (['userTemplate', 'publicSubdomainTemplate'] as $key) {
            $ctx[$key] = str_replace("##publicRequestBuffering##\n", '', $ctx[$key]);
        }
        $this->assertSame($this->render($ctx), $buffered);
        foreach ($buffered as $output) $this->assertStringNotContainsString('proxy_request_buffering', $output);
    }

    public function testOptInChangesOnlyTheTwoPublicPathsAndBothSubdomainListeners(): void
    {
        $buffered = $this->render($this->context());
        [$paths, $subdomain] = $streamed = $this->render($this->context(['publicRequestStreaming' => true]));
        foreach (['/public-strmtst/', '/~strmtst/'] as $selector) {
            $this->assertSame(1, preg_match('~location '.preg_quote($selector, '~').' \{(.*?)\n\}~s', $paths, $block));
            $this->assertSame(1, substr_count($block[1], 'proxy_request_buffering off;'));
        }
        $this->assertSame(2, substr_count($paths, 'proxy_request_buffering off;'));
        $servers = array_slice(explode("\nserver {", $subdomain), 1);
        $this->assertSame(2, count($servers));
        foreach ($servers as $server) $this->assertSame(1, substr_count($server, 'proxy_request_buffering off;'));
        // The panel, Deluge, WebDAV, timeouts, body sizes and connection limits retain their exact bytes.
        foreach ($streamed as $i => $output) {
            $this->assertSame($buffered[$i], str_replace("        proxy_request_buffering off;\n", '', $output));
        }
        $ctx = $this->context();
        $ctx['publicRequestStreaming'] = true;
        $this->assertTrue(\pmssCreateNginxConfigWriteSubdomainConfigs($ctx, 'strmtst', 'stream.example.test', false,
            15000, 'service.mcx.fi cluster.mcx.fi'));
        $this->assertStringContainsString('server_name strmtst.stream.example.test service.mcx.fi cluster.mcx.fi;',
            file_get_contents($ctx['subdomainConfigDir'].'/pmss-user-strmtst.conf'));
    }

    public function testFalseAndMalformedStoredValuesStayBufferedDespiteAHomeOptIn(): void
    {
        foreach ([false, 'false', '0', 0, null, '', 'garbage', "true\0", 2, 1.5, [], [true], new \stdClass()] as $value) {
            $ctx = $this->context(['publicRequestStreaming' => $value]);
            $this->pmssWriteFile($ctx['homeBase'].'/strmtst/.config/pmss-user.json', '{"publicRequestStreaming":true}');
            foreach ($this->render($ctx) as $output) $this->assertStringNotContainsString('proxy_request_buffering', $output);
        }
    }

    public function testMissingCorruptAndUnreadableStoreStayBuffered(): void
    {
        $ctx = $this->context(['publicRequestStreaming' => true]);
        $path = $this->tempDir.'/config/users/strmtst.json';
        unlink($path);
        foreach ($this->render($ctx) as $output) $this->assertStringNotContainsString('proxy_request_buffering', $output);
        $this->pmssWriteFile($path, '{broken');
        foreach ($this->render($ctx) as $output) $this->assertStringNotContainsString('proxy_request_buffering', $output);
        unlink($path);
        // A directory cannot be read as a store file, even when the testing machine runs as root.
        mkdir($path);
        foreach ($this->render($ctx) as $output) $this->assertStringNotContainsString('proxy_request_buffering', $output);
    }

    public function testSuspendedAndMovedAccountsNeverStreamAndStripAnySlot(): void
    {
        $ctx = $this->context(['publicRequestStreaming' => true, 'movedUntil' => '2026-11-30']);
        foreach (['suspendedTemplate', 'movedTemplate', 'publicSuspendedTemplate', 'publicMovedTemplate'] as $key) {
            $ctx[$key] .= "\n##publicRequestBuffering##\n";
        }
        foreach ($this->render($ctx) as $output) $this->assertStringNotContainsString('proxy_request_buffering', $output);
        mkdir($ctx['homeBase'].'/strmtst/www-disabled');
        foreach ($this->render($ctx) as $output) $this->assertStringNotContainsString('proxy_request_buffering', $output);
    }
}
