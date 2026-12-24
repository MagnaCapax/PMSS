<?php
namespace PMSS\Tests;

require_once dirname(__DIR__, 3).'/util/userConfigLighttpd.php';

class LighttpdProxyFragmentsTest extends TestCase
{
    private function proxyFragmentFixture(): array
    {
        $directory = $this->pmssMakeTempDir('pmss-lighttpd-proxy-');
        return [
            $directory,
            $directory.'/pmss-rclone.conf',
            \pmssLighttpdManagedProxyFragment('rclone', 'demo', 4001),
        ];
    }

    private function managedProxyFragments(): array
    {
        return [
            'rclone' => \pmssLighttpdManagedProxyFragment('rclone', 'demo', 4001),
            'qbittorrent' => \pmssLighttpdManagedProxyFragment('qbittorrent', 'demo', 4002),
            'invidious' => \pmssLighttpdManagedProxyFragment('invidious', 'demo', 4003),
            'deluge' => \pmssLighttpdManagedProxyFragment('deluge', 'demo', 4004),
        ];
    }

    public function testTemplateDoesNotEmbedManagedProxyPaths(): void
    {
        $template = $this->pmssReadRepoFile('etc/seedbox/config/template.lighttpd');

        foreach ([
            '/user-##username/rclone/' => 'rclone proxy must be in custom fragment',
            '/user-##username/qbittorrent/' => 'qBittorrent proxy must be in custom fragment',
        ] as $needle => $message) {
            $this->assertStringNotContainsString($needle, $template, $message);
        }
    }

    public function testTemplateLoadsRedirectModuleForManagedProxyRedirects(): void
    {
        $this->pmssAssertRepoFileContainsString('etc/seedbox/config/template.lighttpd', '"mod_redirect",');
    }

    public function testManagedProxyFragmentsUseValidLighttpdHttpVariableSyntax(): void
    {
        $fragments = $this->managedProxyFragments();
        foreach ($fragments as $name => $fragment) {
            $this->assertStringContainsAndOmitsStrings(
                ['$HTTP["url"] =~ ' => $name.' fragment must use lighttpd $HTTP matcher'],
                ['\\$HTTP["url"]' => $name.' fragment must not escape lighttpd $HTTP matcher'], $fragment);
        }

        $rcloneFragment = $fragments['rclone'];
        $this->assertStringContainsAndOmitsStrings(['$REQUEST_HEADER["Content-Length"]'],
            ['\\$REQUEST_HEADER["Content-Length"]' => 'rclone fragment must not escape lighttpd $REQUEST_HEADER matcher'], $rcloneFragment);
    }

    public function testManagedProxyFragmentsEnableWebSocketUpgradeForwarding(): void
    {
        foreach ($this->managedProxyFragments() as $name => $fragment) {
            $this->assertStringContainsAllStrings([
                'proxy.header = (',
                '"upgrade" => "enable"',
            ], $fragment, $name.' proxy fragment must pass WebSocket upgrade requests');
        }
    }

    public function testQbittorrentFragmentRedirectsBasePathWithoutTrailingSlash(): void
    {
        $fragment = \pmssLighttpdManagedProxyFragment('qbittorrent', 'demo', 4002);

        $this->assertStringContainsAllStrings([
            '$HTTP["url"] == "/user-demo/qbittorrent" {',
            'url.redirect = ( "" => "/user-demo/qbittorrent/" )',
            '$HTTP["url"] =~ "^/user-demo/qbittorrent/" {',
            '"/user-demo/qbittorrent/"  => "/"',
        ], $fragment);
        $this->assertStringContainsAndOmitsStrings([], ['"/user-demo/qbittorrent" => ""',
            '$HTTP["url"] =~ "^/user-demo/qbittorrent($|/)" {'], $fragment);
    }

    public function testQbittorrentFragmentPreservesBrowserVisibleOrigin(): void
    {
        $fragment = \pmssLighttpdManagedProxyFragment('qbittorrent', 'demo', 4002);

        $this->assertStringContainsAllStrings([
            'proxy.replace-http-host = "disable"',
            'proxy.forwarded = ( "for" => 1,',
            '"host" => 1',
        ], $fragment);
        $this->assertStringContainsAndOmitsStrings([], ['setenv.set-request-header = ( "Origin"',
            'setenv.set-request-header = ( "Referer"'], $fragment);
    }

    public function testOnlyQbittorrentFragmentStripsPanelAuthorization(): void
    {
        $fragments = $this->managedProxyFragments();
        $this->assertStringContainsString(
            'setenv.set-request-header = ( "Authorization" => "" )',
            $fragments['qbittorrent']
        );
        $this->assertStringNotContainsString('auth.require = ()', $fragments['qbittorrent']);
        foreach (['rclone', 'invidious'] as $proxyName) {
            $this->assertStringNotContainsString('"Authorization"', $fragments[$proxyName]);
        }
        // Deluge has no gate either, so it empties only a Basic Authorization header (never a Bearer token).
        $this->assertStringContainsString('$REQUEST_HEADER["Authorization"] =~ "^Basic "', $fragments['deluge']);
    }

    public function testCatalogProxyAuthorizationPolicyPreservesPanelGate(): void
    {
        // Only opted-in catalog routes discard the panel credential; only Bearer rows drop the gate.
        foreach (['copyparty', 'slskd', 'scryer', 'qui'] as $app) {
            $fragment = \pmssLighttpdManagedProxyFragment($app, 'fixtur01', 23001);
            if ($app === 'qui') {
                $this->assertStringNotContainsString('"Authorization"', $fragment);
            } else {
                $this->assertStringContainsString('setenv.set-request-header = ( "Authorization" => "" )', $fragment);
            }
            if ($app === 'scryer' || $app === 'slskd') {
                $this->assertSame(1, substr_count($fragment, 'auth.require = ()'));
            } else {
                $this->assertStringNotContainsString('auth.require', $fragment);
            }
            $this->assertStringContainsAllStrings([
                '$HTTP["url"] =~ "^/user-fixtur01/'.$app.'/" {',
                'url.redirect = ( "" => "/user-fixtur01/'.$app.'/" )',
                '"host" => "127.0.0.1"', '"port" => 23001', '"upgrade" => "enable"',
            ], $fragment);
        }
        $this->assertSame('', \pmssLighttpdManagedProxyFragment('unknown', 'fixtur01', 23001));
    }

    public function testScryerBearerRouteStripsOnlyPanelBasic(): void
    {
        // Scryer authenticates with its own Bearer token, so only the panel Basic header is removed (ADR 0111).
        $fragment = \pmssLighttpdManagedProxyFragment('scryer', 'fixtur01', 23001);
        $rule = substr($fragment, (int)strpos($fragment, '$HTTP["url"] =~ "^/user-fixtur01/scryer/" {'));
        $this->assertStringContainsString(
            "  auth.require = ()\n"
                .'  $REQUEST_HEADER["Authorization"] =~ "^Basic " {'."\n"
                .'    setenv.set-request-header = ( "Authorization" => "" )'."\n  }\n",
            $rule
        );
        // No unconditional blank remains, so the Bearer token reaches Scryer.
        $this->assertSame(0, preg_match('/^  setenv\.set-request-header = \( "Authorization" => "" \)$/m', $fragment));
        $this->assertStringNotContainsString('^Bearer', $fragment);
        // The trailing-slash redirect stays behind the panel gate.
        $redirect = substr($fragment, 0, (int)strpos($fragment, '$HTTP["url"] =~'));
        $this->assertStringContainsAndOmitsStrings(['url.redirect = ( "" => "/user-fixtur01/scryer/" )'], ['auth.require'], $redirect);
    }

    public function testSlskdBearerRouteStripsOnlyPanelBasic(): void
    {
        // slskd's web client sends its own Bearer token on every API call, so only the panel Basic header is removed
        // (ADR 0111, #1259). The hub's WebSocket and SSE requests carry the token in the query string instead.
        $fragment = \pmssLighttpdManagedProxyFragment('slskd', 'fixtur01', 23001);
        $rule = substr($fragment, (int)strpos($fragment, '$HTTP["url"] =~ "^/user-fixtur01/slskd/" {'));
        $this->assertStringContainsString(
            "  auth.require = ()\n"
                .'  $REQUEST_HEADER["Authorization"] =~ "^Basic " {'."\n"
                .'    setenv.set-request-header = ( "Authorization" => "" )'."\n  }\n",
            $rule
        );
        // No unconditional blank remains, so the Bearer token reaches slskd.
        $this->assertSame(0, preg_match('/^  setenv\.set-request-header = \( "Authorization" => "" \)$/m', $fragment));
        $this->assertStringNotContainsString('^Bearer', $fragment);
        // The trailing-slash redirect stays behind the panel gate, and the proxy still forwards the hub's upgrade.
        $redirect = substr($fragment, 0, (int)strpos($fragment, '$HTTP["url"] =~'));
        $this->assertStringContainsAndOmitsStrings(['url.redirect = ( "" => "/user-fixtur01/slskd/" )'], ['auth.require'], $redirect);
        $this->assertStringContainsString('"upgrade" => "enable"', $rule);
    }

    public function testGatedCatalogRowsKeepUnconditionalAuthorizationStrip(): void
    {
        // Rows that keep the panel gate render exactly as before the Bearer flag existed.
        foreach (['copyparty'] as $app) {
            $fragment = \pmssLighttpdManagedProxyFragment($app, 'fixtur01', 23001);
            $this->assertStringNotContainsString('$REQUEST_HEADER["Authorization"]', $fragment);
            $this->assertSame(1, preg_match('/^  setenv\.set-request-header = \( "Authorization" => "" \)$/m', $fragment));
        }
    }

    public function testDisabledGateWithoutStripLeavesAuthorizationUntouched(): void
    {
        // Deluge/rclone-style rules keep their output: no header handling unless the row asks for it.
        $rule = \pmssLighttpdProxyRuleFragment('^/user-demo/x/', 4100, [], true);
        $this->assertStringContainsAndOmitsStrings(['auth.require = ()'], ['Authorization'], $rule);
    }

    public function testCopypartySchemeOverridesRetainAuthorizationStripping(): void
    {
        $fragment = \pmssLighttpdManagedProxyFragment('copyparty', 'fixtur01', 23001);
        foreach (['http', 'https'] as $scheme) {
            $this->assertStringContainsString(
                '  $HTTP["scheme"] == "'.$scheme."\" {\n"
                    .'    setenv.set-request-header = ( "X-PMSS-Forwarded-Proto" => "'.$scheme.'", "Authorization" => "" )',
                $fragment
            );
        }
    }

    public function testRcloneFragmentAddsZeroContentLengthOnlyForBodylessPosts(): void
    {
        $fragment = \pmssLighttpdManagedProxyFragment('rclone', 'demo', 4001);

        $this->assertStringContainsAllStrings(['$HTTP["request-method"] == "POST" {', '$REQUEST_HEADER["Content-Length"] == "" {', 'setenv.set-request-header = ( "Content-Length" => "0" )'], $fragment);
    }

    public function testOnlyRcloneFragmentTouchesContentLengthHeader(): void
    {
        $fragments = $this->managedProxyFragments();
        $this->assertStringContainsString('Content-Length', $fragments['rclone']);

        foreach (['qbittorrent', 'invidious', 'deluge'] as $proxyName) {
            $this->assertStringNotContainsString(
                'Content-Length',
                $fragments[$proxyName],
                $proxyName.' proxy should not rewrite request bodies'
            );
        }
    }

    public function testProxyFragmentUrlConditionPatternsNormalizeLayout(): void
    {
        $fragment = "  \$HTTP[\"url\"]\t=~  \"^/user-demo/rclone/\"   {\n"
            ."    auth.require = ()\n"
            ."  }\n"
            ."\$HTTP[\"url\"] == \"/user-demo/rclone\" {\n  }\n";

        $this->assertSame(
            ['^/user-demo/rclone/'],
            \pmssLighttpdProxyFragmentUrlConditionPatterns($fragment)
        );
    }

    public function testProxyFragmentSiblingConflictMatchesExactConditional(): void
    {
        [$directory, $managedPath, $managedFragment] = $this->proxyFragmentFixture();
        $this->pmssWriteFile(
            $directory.'/legacy.conf',
            "  \$HTTP[\"url\"]\t=~  \"^/user-demo/rclone/\" {\n  auth.require = ()\n}\n"
        );

        $this->assertSame(true, \pmssLighttpdProxyFragmentSiblingConflict($managedPath, $managedFragment));
    }

    public function testProxyFragmentSiblingConflictIgnoresMentionsAndDifferentPaths(): void
    {
        [$directory, $managedPath, $managedFragment] = $this->proxyFragmentFixture();
        $this->pmssWriteFile(
            $directory.'/legacy.conf',
            "# \$HTTP[\"url\"] =~ \"^/user-demo/rclone/\" {\n"
            ."\$HTTP[\"url\"] =~ \"^/user-demo/other/\" {\n  auth.require = ()\n}\n"
        );

        $this->assertSame(false, \pmssLighttpdProxyFragmentSiblingConflict($managedPath, $managedFragment));
    }

    public function testProxyFragmentSiblingConflictExcludesManagedTarget(): void
    {
        [, $managedPath, $managedFragment] = $this->proxyFragmentFixture();
        $this->pmssWriteFile($managedPath, $managedFragment);

        $this->assertSame(false, \pmssLighttpdProxyFragmentSiblingConflict($managedPath, $managedFragment));
    }

    public function testProxyFragmentSiblingConflictFailsClosedForSymlink(): void
    {
        [$directory, $managedPath, $managedFragment] = $this->proxyFragmentFixture();
        $outsidePath = $this->pmssWriteFile($directory.'/outside-fragment', $managedFragment);
        $this->assertTrue(symlink($outsidePath, $directory.'/legacy.conf'));

        $this->assertSame(null, \pmssLighttpdProxyFragmentSiblingConflict($managedPath, $managedFragment));
    }

    public function testManagedProxyFragmentYieldsWithoutMutatingSibling(): void
    {
        [$directory, $managedPath, $managedFragment] = $this->proxyFragmentFixture();
        $legacyPath = $directory.'/legacy.conf';
        $legacyFragment = "# customer rule\n".$managedFragment;
        $this->pmssWriteFile($legacyPath, $legacyFragment);

        $this->assertTrue(\pmssLighttpdWriteManagedProxyFragment('rclone', 'demo', 4001, $managedPath));
        $this->assertFalse(file_exists($managedPath));
        $this->assertSame($legacyFragment, file_get_contents($legacyPath));

        unlink($legacyPath);
        $this->assertTrue(\pmssLighttpdWriteManagedProxyFragment('rclone', 'demo', 4001, $managedPath));
        $this->assertSame($managedFragment, file_get_contents($managedPath));
    }

    public function testManagedProxyFragmentRemovesOwnedCollisionSide(): void
    {
        [$directory, $managedPath, $managedFragment] = $this->proxyFragmentFixture();
        $this->pmssWriteFiles($directory, [basename($managedPath) => $managedFragment, 'legacy.conf' => $managedFragment]);

        $this->assertTrue(\pmssLighttpdWriteManagedProxyFragment('rclone', 'demo', 4001, $managedPath));
        $this->assertFalse(file_exists($managedPath));
        $this->assertTrue(file_exists($directory.'/legacy.conf'));
    }

    public function testManagedProxyFragmentPreservesOwnedFileWhenScanIsUnsafe(): void
    {
        [$directory, $managedPath, $managedFragment] = $this->proxyFragmentFixture();
        $this->pmssWriteFile($managedPath, 'existing managed fragment');
        $outsidePath = $this->pmssWriteFile($directory.'/outside-fragment', $managedFragment);
        $this->assertTrue(symlink($outsidePath, $directory.'/legacy.conf'));

        $this->assertFalse(\pmssLighttpdWriteManagedProxyFragment('rclone', 'demo', 4001, $managedPath));
        $this->assertSame('existing managed fragment', file_get_contents($managedPath));
    }
}
