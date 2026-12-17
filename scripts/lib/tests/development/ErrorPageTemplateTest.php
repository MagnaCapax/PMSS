<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class ErrorPageTemplateTest extends TestCase
{
    public function testNginxTemplateKeepsErrorAndTestfileGuards(): void
    {
        $contents = $this->pmssReadRepoFile('etc/seedbox/config/template.nginx-site-default');
        $this->assertStringContainsAllStrings([
            'error_page 401 /error-401.html;', 'error_page 403 /error-403.html;',
            'limit_conn_zone $binary_remote_addr zone=testfile:10m;', 'location = /testfile {', 'limit_conn testfile 16;', 'limit_conn_status 429;',
            'try_files $uri $uri/ =404;',
        ], $contents);
        $this->assertStringNotContainsString('try_files $uri $uri/ /index.html;', $contents);
    }

    public function testLandingPageKeepsLinksAndImagePool(): void
    {
        $this->pmssAssertRepoFileContainsAndOmitsStrings('var/www/index.html', [
            'https://pulsedmedia.com/clients/clientarea.php',
            'https://wiki.pulsedmedia.com/wiki/Getting_Started_with_the_Seedbox_Dashboard',
            'https://pulsedmedia.com/clients/knowledgebase.php?action=displayarticle&amp;id=108',
            'https://pulsedmedia.com/clients/submitticket.php',
            "e.textContent='https://'+location.host+'/user-YOURUSERNAME/'",
        ], ['innerHTML']);
    }

    public function testSuspendedPageInlineBackgroundMatchesBody(): void
    {
        $contents = $this->pmssReadRepoFile('var/www/error-suspended.html');
        $this->assertEquals(1, preg_match('/<style>(.*?)<\/style>/s', $contents, $style));
        $this->assertEquals(1, preg_match('/\bhtml\s*\{[^}]*background:\s*(#[0-9a-fA-F]{6})\s*;/', $style[1], $html));
        $this->assertEquals(1, preg_match('/\bbody\s*\{[^}]*background:\s*(#[0-9a-fA-F]{6})\s*;/', $style[1], $body));
        $this->assertEquals($body[1], $html[1]);
    }

    public function testErrorPageSourceContractsStayReadable(): void
    {
        $this->pmssAssertRepoFileContainsAllStrings('etc/seedbox/config/template.lighttpd', ['server.errorfile-prefix    = "/home/##username/www/error-"']);
    }

    public function testNginxTemplatesUsePerUser502FallbackPages(): void
    {
        require_once dirname(__DIR__, 3).'/lib/nginxConfig/templates.php';

        $contents = $this->pmssReadRepoFile('etc/seedbox/config/template.nginx-user');
        $this->assertStringContainsAllStrings(['error_page 502 /error-502-##username.html;', 'location = /error-502-##username.html {', 'try_files $uri /error-502.html;'], $contents, 'user template: ');
        $this->assertStringContainsString('location ^~ /suspended_images/', \pmssNginxUserSubdomainTemplates()['publicSuspended']);
    }
}
