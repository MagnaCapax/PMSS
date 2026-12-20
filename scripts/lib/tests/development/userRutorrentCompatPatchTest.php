<?php
namespace PMSS\Tests {

require_once dirname(__DIR__, 2).'/update/users.php';
require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';

class UserRutorrentCompatPatchTest extends TestCase
{
    public function testCompatibilityPatchesLegacyTargets(): void
    {
        foreach ($this->compatPatchCases() as $case) {
            $home = $this->pmssMakeTrackedUserHomeTree('pmss-rutorrent-root-', 'dummy', $case['dir']);
            $path = $this->pmssWriteRelativeFile($home, $case['path'], $case['legacy']);

            \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
            $content = $this->pmssAssertFileContainsAllStrings($path, [$case['expected']]);
            $this->pmssAssertStringNotContainsString($case['unexpected'], $content);
        }
    }

    public function testCompatibilityAddsIntervalGuardToPreviouslyPatchedSettings(): void
    {
        $home = $this->pmssMakeTrackedUserHomeTree('pmss-rutorrent-root-', 'dummy', 'www/rutorrent/php');
        $path = $this->pmssWriteRelativeFile($home, 'www/rutorrent/php/settings.php', "prefix\n\t\t\$tm = getdate();\n\t\t\$startAt = mktime(\$tm[\"hours\"],\n\t\t\t((integer)(\$tm[\"minutes\"]/((int)\$interval)))*((int)\$interval)+((int)\$interval),\nsuffix\n");

        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        $content = $this->pmssAssertFileContainsAllStrings($path, ["\$interval = (int)\$interval;\n\t\tif(\$interval<1)\n\t\t\t\$interval = 30;"]);
        $this->assertEquals(1, substr_count($content, '$interval = (int)$interval;'));
        $this->assertStringContainsString('((integer)($tm["minutes"]/((int)$interval)))*((int)$interval)+((int)$interval),', $content);
    }

    public function testCompatibilityLeavesPatchedTargetsUntouched(): void
    {
        foreach ($this->compatPatchCases() as $case) {
            $this->assertCompatibilityContentUntouched($case, $case['patched']);
        }
    }

    public function testCompatibilitySkipsMissingTargets(): void
    {
        foreach ($this->compatPatchCases() as $case) {
            $home = $this->pmssMakeTrackedUserHomeTree('pmss-rutorrent-root-', 'dummy', $case['dir']);

            \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
            $this->assertTrue(!file_exists($home.'/'.$case['path']));
        }
    }

    public function testCompatibilitySkipsSymlinkedTargets(): void
    {
        foreach ($this->compatPatchCases() as $case) {
            $home = $this->pmssMakeTrackedUserHomeTree('pmss-rutorrent-root-', 'dummy', $case['dir']);
            $target = $this->pmssWriteFile($this->pmssMakeTempPhpPath('pmss-user-rutorrent-', 'symlink-target'), $case['legacy']);
            @symlink($target, $home.'/'.$case['path']);

            \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
            $this->assertEquals($case['legacy'], (string) file_get_contents($target));
        }
    }

    public function testCompatibilityLeavesNonMatchingContentUntouched(): void
    {
        foreach ([
            [
                'dir' => 'www/rutorrent/php',
                'path' => 'www/rutorrent/php/settings.php',
                'content' => "prefix\n\$interval = \$interval * 60;\nsuffix\n",
            ],
            [
                'dir' => 'www/rutorrent/plugins/rss',
                'path' => 'www/rutorrent/plugins/rss/action.php',
                'content' => "before\nflush();\nafter\n",
            ],
            [
                'dir' => 'www/rutorrent/plugins/throttle',
                'path' => 'www/rutorrent/plugins/throttle/throttle.php',
                'content' => "new rXMLRPCCommand( \"set_upload_rate\", 1048576 )\nnew rXMLRPCCommand( \"set_download_rate\", 1048576 )\n",
            ],
            [
                'dir' => 'www/rutorrent/plugins/check_port',
                'path' => 'www/rutorrent/plugins/check_port/conf.php',
                'content' => "<?php\n\$useWebsite = \"portchecker\";\n",
            ],
        ] as $case) {
            $this->assertCompatibilityContentUntouched($case, $case['content']);
        }
    }

    public function testCompatibilityPatchesAllKnownTargetsInSinglePass(): void
    {
        $home = $this->pmssMakeTrackedUserHomeTree('pmss-rutorrent-root-', 'dummy', 'www/rutorrent/php');
        $settingsPath = $this->pmssWriteRelativeFile($home, 'www/rutorrent/php/settings.php', "\t\t\$tm = getdate();\n\t\t\$startAt = mktime(\$tm[\"hours\"],\n\t\t\t((integer)(\$tm[\"minutes\"]/\$interval))*\$interval+\$interval,\n");
        $snoopyPath = $this->pmssWriteRelativeFile($home, 'www/rutorrent/php/Snoopy.class.inc', "\tvar \$accept\t\t\t=\t\"image/gif, image/x-xbitmap, image/jpeg, image/pjpeg, */*\";\n");
        $rssPath = $this->pmssWriteRelativeFile($home, 'www/rutorrent/plugins/rss/action.php', "ob_flush();\n");
        $hddquotaPath = $this->pmssWriteRelativeFile($home, 'www/rutorrent/plugins/hddquota/action.php', "return \$field;\n");
        $throttlePath = $this->pmssWriteRelativeFile(
            $home,
            'www/rutorrent/plugins/throttle/throttle.php',
            "new rXMLRPCCommand( \"set_upload_rate\", MAX_SPEED )\nnew rXMLRPCCommand( \"set_download_rate\", MAX_SPEED )\n"
        );

        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);

        $this->pmssAssertFileContainsAllStrings($settingsPath, ["\$interval = (int)\$interval;\n\t\tif(\$interval<1)\n\t\t\t\$interval = 30;",
            '((integer)($tm["minutes"]/((int)$interval)))*((int)$interval)+((int)$interval),']);
        $snoopyContent = $this->pmssAssertFileContainsAllStrings($snoopyPath, ['text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8']);
        $this->pmssAssertStringNotContainsString('image/x-xbitmap', $snoopyContent);
        $this->pmssAssertFileContainsAllStrings($rssPath, ['@ob_flush();']);
        $this->pmssAssertFileContainsAllStrings($hddquotaPath, ['return (int) $field;']);
        $throttleContent = $this->pmssAssertFileContainsAllStrings($throttlePath, ['new rXMLRPCCommand( "set_upload_rate", 327625*1024 )',
            'new rXMLRPCCommand( "set_download_rate", 327625*1024 )']);
        $this->pmssAssertStringNotContainsString('MAX_SPEED', $throttleContent);
    }

    public function testThrottlePinIgnoresStaleConstantsAndHealsZeroedCopiesIdempotently(): void
    {
        $relative = 'www/rutorrent/plugins/throttle/throttle.php';
        $skeleton = $this->pmssReadRepoFile('etc/skel/'.$relative);
        foreach ([3072, 327625] as $constant) {
            foreach (['MAX_SPEED', '0'] as $rate) {
                $source = str_replace('327625*1024', $constant.'*1024', $skeleton);
                $expected = $source;
                foreach (['upload', 'download'] as $direction) {
                    $anchor = 'new rXMLRPCCommand( "set_'.$direction.'_rate", MAX_SPEED )';
                    $source = str_replace($anchor, 'new rXMLRPCCommand( "set_'.$direction.'_rate", '.$rate.' )', $source);
                    $expected = str_replace($anchor, 'new rXMLRPCCommand( "set_'.$direction.'_rate", 327625*1024 )', $expected);
                }
                $home = $this->pmssMakeTrackedUserHomeTree('pmss-rutorrent-pin-', 'fixtur01', dirname($relative));
                $target = $this->pmssWriteRelativeFile($home, $relative, $source);
                \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
                // Full-file equality preserves zero-rate guards, named channels and unrelated bytes.
                $this->assertSame($expected, file_get_contents($target));
                clearstatcache(true, $target);
                $inode = stat($target)['ino'];
                \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
                clearstatcache(true, $target);
                $this->assertSame($expected, file_get_contents($target));
                $this->assertSame($inode, stat($target)['ino']);
            }
        }
    }

    public function testCreatePluginHashesWithMktorrentOnlyWhereTheBinaryExists(): void
    {
        $relative = 'www/rutorrent/plugins/create/conf.php';
        // The stock per-user copy is the skeleton file; the ask is "use mktorrent", not "use the internal hasher".
        $stock = $this->pmssReadRepoFile('etc/skel/'.$relative);
        $home = $this->pmssMakeTrackedUserHomeTree('pmss-rutorrent-create-', 'fixtur01', dirname($relative));
        $target = $this->pmssWriteRelativeFile($home, $relative, $stock);

        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        $patched = (string) file_get_contents($target);
        $this->assertStringContainsString("'mktorrent'", $patched);
        $this->assertStringNotContainsString('$useExternal = false;', $patched);
        // Evaluated the way getPluginConf() loads it: mktorrent only when the binary is present, else the internal hasher.
        $useExternal = null;
        $evaluate = static function () use ($patched, &$useExternal): void {
            eval('?>'.$patched);
        };
        $evaluate();
        $this->assertSame(is_executable('/usr/bin/mktorrent') ? 'mktorrent' : false, $useExternal);
        // Unrelated plugin settings survive the rewrite.
        $this->assertStringContainsString('$recentTrackersMaxCount = 15;', $patched);

        clearstatcache(true, $target);
        $inode = stat($target)['ino'];
        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        clearstatcache(true, $target);
        $this->assertSame($patched, file_get_contents($target));
        $this->assertSame($inode, stat($target)['ino']);
    }

    public function testCreatePluginKeepsAnAccountThatChoseAnotherCreator(): void
    {
        $relative = 'www/rutorrent/plugins/create/conf.php';
        $chosen = str_replace('$useExternal = false;', '$useExternal = "transmissioncreate";', $this->pmssReadRepoFile('etc/skel/'.$relative));
        $this->assertStringContainsString('"transmissioncreate"', $chosen);
        $home = $this->pmssMakeTrackedUserHomeTree('pmss-rutorrent-create-', 'fixtur01', dirname($relative));
        $target = $this->pmssWriteRelativeFile($home, $relative, $chosen);

        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        $this->assertSame($chosen, file_get_contents($target));
    }

    public function testDefaultPortCheckerIsDisabledWithoutRewritingOnSecondPass(): void
    {
        $relative = 'www/rutorrent/plugins/check_port/conf.php';
        $stock = $this->pmssReadRepoFile('etc/skel/'.$relative);
        $anchor = '$useWebsite = "yougetsignal";';
        $this->assertSame(1, substr_count($stock, $anchor));
        $expected = str_replace($anchor, '$useWebsite = false;', $stock);
        $home = $this->pmssMakeTrackedUserHomeTree('pmss-rutorrent-check-port-', 'fixtur01', dirname($relative));
        $target = $this->pmssWriteRelativeFile($home, $relative, $stock);

        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        $this->assertSame($expected, file_get_contents($target));
        $inode = stat($target)['ino'];
        // A second maintenance pass must leave the already-disabled copy untouched.
        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        clearstatcache(true, $target);
        $this->assertSame($expected, file_get_contents($target));
        $this->assertSame($inode, stat($target)['ino']);
    }

    public function testSkeletonHddquotaTooltipLabelsTheBurstCeilingAsTemporary(): void
    {
        // The tooltip is the only burst signal below the soft limit; it must not read as available space.
        $this->pmssAssertRepoFileContainsString('etc/skel/www/rutorrent/plugins/hddquota/init.js', 'Temporary burst ceiling: ');
        $this->pmssAssertRepoFileContainsString('etc/skel/www/rutorrent/plugins/hddquota/init.js', 'time-limited, not extra space');
        $this->assertStringNotContainsString(' Burst limit: ', $this->pmssReadRepoFile('etc/skel/www/rutorrent/plugins/hddquota/init.js'));
    }

    public function testSkeletonSnoopyInflatesOnAnyHeaderCasing(): void
    {
        // HTTP header names are case-insensitive and HTTP/2 sends them lowercase, so the plain
        // HTTP path ($currentHeader) and the curl-dumped HTTPS path ($header) must both match.
        $source = $this->pmssReadRepoFile('etc/skel/www/rutorrent/php/Snoopy.class.inc');
        foreach (['currentHeader', 'header'] as $variable) {
            $this->assertSame(1, preg_match_all('/preg_match\("(\/[^"]*Content-Encoding[^"]*\/[a-z]*)", \$'.$variable.'\)/', $source, $found), $variable);
            $pattern = $found[1][0];
            foreach (["Content-Encoding: gzip\r\n", "content-encoding: gzip\r\n", "CONTENT-ENCODING: gzip\r\n",
                "content-encoding:gzip\r\n", "Content-Encoding:   gzip\n"] as $line) {
                $this->assertSame(1, preg_match($pattern, $line), $variable.' must inflate for '.json_encode($line));
            }
            foreach (["Content-Encoding: identity\r\n", "X-Content-Encoding: gzip\r\n", "Accept-Encoding: gzip\r\n"] as $line) {
                $this->assertSame(0, preg_match($pattern, $line), $variable.' must not inflate for '.json_encode($line));
            }
        }
        // curl --compressed would decode the body while the dumped header still says gzip: inflating twice.
        $this->pmssAssertStringNotContainsString('--compressed', $source);
    }

    public function testCompatibilityRebuildsSkeletonFilesAndIsIdempotent(): void
    {
        $cases = $this->compatPatchCases();
        // Alternative legacy anchors share a final block; reverse each block once.
        $seen = [];
        $cases = array_values(array_filter($cases, static function ($case) use (&$seen) {
            $key = $case['path']."\0".$case['patched'];
            if (isset($seen[$key])) return false;
            $seen[$key] = true;
            return true;
        }));
        foreach (['php/settings.php', 'plugins/httprpc/action.php', 'plugins/erasedata/init.php'] as $relative) {
            $path = 'www/rutorrent/'.$relative;
            $expected = $this->pmssReadRepoFile('etc/skel/'.$path);
            $legacy = $expected;
            // Reverse all applicable patches, including the pre-existing interval fixes.
            foreach (array_reverse($cases) as $case) {
                if ($case['path'] !== $path) continue;
                $patched = substr($case['patched'], strlen("prefix\n"), -strlen("\nsuffix\n"));
                $original = substr($case['legacy'], strlen("prefix\n"), -strlen("\nsuffix\n"));
                $this->assertSame(1, substr_count($legacy, $patched), $relative);
                $legacy = str_replace($patched, $original, $legacy);
            }
            $home = $this->pmssMakeTrackedUserHomeTree('pmss-rutorrent-root-', 'dummy', dirname($path));
            $target = $this->pmssWriteRelativeFile($home, $path, $legacy);
            \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
            $this->assertSame($expected, file_get_contents($target), $relative);
            $metadata = stat($target);
            \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
            clearstatcache(true, $target);
            $this->assertSame($expected, file_get_contents($target), $relative.' second pass');
            $this->assertSame($metadata['ino'], stat($target)['ino'], $relative.' must not be rewritten');
        }
    }

    public function testRatioGroupCommandsPreserveLegacyArgumentsAndAdaptModernSetters(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-rutorrent-ratio-');
        // Capture this helper's arguments before XMLRPC's separate legacy alias handling.
        $this->pmssWriteRelativeFile($dir, 'xmlrpc.php', <<<'PHP'
<?php
class rXMLRPCCommand {
    public $command;
    public $args;
    public function __construct($command, $args) { $this->command = $command; $this->args = $args; }
}
PHP
        );
        $this->pmssWriteRelativeFile($dir, 'cache.php', '<?php');
        $script = 'set_include_path('.var_export($dir, true).'); require '
            .var_export($this->pmssRepoPath('etc/skel/www/rutorrent/php/settings.php'), true).';'
            . <<<'PHP'
$settings = (new ReflectionClass('rTorrentSettings'))->newInstanceWithoutConstructor();
PHP
            .FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([0x903, 0x904, 0x908, 0xfff, 0x1000, 0x100f, 0x1010, 0x1019] as $version) {
    $settings->iVersion = $version;
    foreach (['view', 'ratio.min', 'ratio.max', 'ratio.upload', 'enable'] as $name) {
        foreach ([$name, $name.'.set'] as $command) {
            foreach ([12, [12], [], null, ''] as $args) {
                $rpc = $settings->getRatioGroupCommand('rat_1', $command, $args);
                $rows[] = [$version, $command, $args, $rpc->command, $rpc->args];
            }
        }
    }
}
PHP);
        $rows = $this->pmssRunInlinePhpJson($script);
        $this->assertSame(400, count($rows));
        foreach ($rows as [$version, $command, $args, $name, $actual]) {
            $modern = $version >= 0x1000;
            $prefix = !$modern && $version >= 0x904 && strpos($command, 'enable') !== 0 ? 'group2.' : 'group.';
            $expected = $args;
            if ($modern && substr($command, -4) === '.set') {
                $expected = is_array($args) ? $args : [$args];
                array_unshift($expected, '');
            }
            $this->assertSame($prefix.'rat_1.'.$command, $name);
            $this->assertSame($expected, $actual);
        }
    }

    public function testRoundOneAccountsConvergeToSkeletonWithoutRewritingOnSecondPass(): void
    {
        $groups = [];
        foreach (\pmssUserRutorrentRpcCompatibilityPatches() as [$path, $legacy, $patched]) {
            $groups[$path][$patched][] = $legacy;
        }
        foreach (['php/settings.php', 'plugins/httprpc/action.php'] as $relative) {
            $expected = $this->pmssReadRepoFile('etc/skel/www/rutorrent/'.$relative);
            $roundOne = $expected;
            foreach (array_reverse($groups[$relative], true) as $patched => $alternatives) {
                // Only the alias/function alternatives and fixed setters changed in round 2.
                if (count($alternatives) === 1 && strpos($patched, '$req->success($trusted') === false) continue;
                $this->assertSame(1, substr_count($roundOne, $patched), $relative);
                $roundOne = str_replace($patched, end($alternatives), $roundOne);
            }
            $this->assertTrue($roundOne !== $expected, $relative.' needs round-2 changes');
            $home = $this->pmssMakeTrackedUserHomeTree('pmss-rutorrent-root-', 'dummy', 'www/rutorrent/'.dirname($relative));
            $target = $this->pmssWriteRelativeFile($home, 'www/rutorrent/'.$relative, $roundOne);
            \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
            $this->assertSame($expected, file_get_contents($target), $relative);
            $inode = stat($target)['ino'];
            \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
            clearstatcache(true, $target);
            $this->assertSame($expected, file_get_contents($target), $relative.' second pass');
            $this->assertSame($inode, stat($target)['ino']);
        }
    }

    public function testObtainUsesVersionedDhtAndPortAliases(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-rutorrent-aliases-');
        $this->pmssWriteRelativeFile($dir, 'xmlrpc.php', <<<'PHP'
<?php
class rXMLRPCCommand {
    public $command;
    public function __construct($command, $args = null) { $this->command = $command; }
}
class rXMLRPCRequest {
    public $val = [];
    public $important;
    private $command;
    public function __construct($command) { $this->command = $command->command; }
    public function run() {
        $this->val = [$GLOBALS['version']];
        return $this->command === 'system.client_version';
    }
    public function success() { $this->val = [13]; return true; }
}
PHP
        );
        $this->pmssWriteRelativeFile($dir, 'cache.php', '<?php');
        $phpDir = $this->pmssRepoPath('etc/skel/www/rutorrent/php');
        foreach (['0.9.8', '0.15.255', '0.16.0', '0.16.15', '0.16.16', '0.16.17', '0.16.18', '0.16.25'] as $version) {
            // A separate process respects methods-0.9.4.php's require_once lifecycle.
            $script = '$version = '.var_export($version, true).'; set_include_path('
                .var_export($dir.PATH_SEPARATOR.$phpDir, true).'); require '
                .var_export($phpDir.'/settings.php', true).';'
                .'$settings = (new ReflectionClass("rTorrentSettings"))->newInstanceWithoutConstructor();'
                .'$settings->obtain(); echo json_encode([$settings->iVersion, $settings->aliases]);';
            [$numeric, $aliases] = $this->pmssRunInlinePhpJson($script);
            $this->assertSame($numeric >= 0x1000 ? ['name' => 'dht.mode.set', 'prm' => 1] : null, $aliases['dht'] ?? null, $version);
            foreach (['range', 'random'] as $name) {
                $prefix = $numeric >= 0x1012 ? 'network.listen.port.' : 'network.port_';
                $this->assertSame(['name' => $prefix.$name, 'prm' => 0], $aliases['get_port_'.$name], $version);
                $this->assertSame(['name' => $prefix.$name.'.set', 'prm' => 1], $aliases['set_port_'.$name], $version);
            }
            foreach (['get_port_open' => 0, 'set_port_open' => 1, 'port_open' => 0] as $name => $parameters) {
                if ($numeric >= 0x1012) $this->assertSame(['name' => 'cat', 'prm' => $parameters], $aliases[$name], $version);
                else $this->assertTrue(!isset($aliases[$name]) || $aliases[$name]['name'] !== 'cat', $version);
            }
        }
    }

    public function testSetpropsTrustRequiresEveryNameToBeFromBundledUi(): void
    {
        $source = $this->pmssReadRepoFile('etc/skel/www/rutorrent/plugins/httprpc/action.php');
        preg_match('/if\(\$req->success\((\$trusted && [^\n]+)\)\)/', $source, $match);
        $this->assertTrue(isset($match[1]), 'setprops trust decision must be present');
        $script = '$decision = '.var_export($match[1], true).';'.FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
$allowed = ['superseed', 'ulslots', 'pex', 'peers_min', 'peers_max', 'tracker_numwant'];
$cases = array_merge([[], $allowed, ['pex', 'pex']], array_map(function ($s) { return [$s]; }, $allowed));
foreach (['', 'custom1', 'execute', 'peers_max.set', 'peers_max=', 'PEX', 'peers_min ', '<methodName>execute</methodName>'] as $name) {
    $cases[] = [$name];
    $cases[] = ['pex', $name];
    $cases[] = [$name, 'pex'];
}
foreach ([0x908, 0xfff, 0x1000, 0x1019] as $version) {
    $trusted = $version >= 0x1000;
    foreach ($cases as $ss) $rows[] = [$version, $ss, eval('return '.$decision.';')];
}
PHP);
        foreach ($this->pmssRunInlinePhpJson($script) as [$version, $properties, $actual]) {
            $expected = $version >= 0x1000;
            foreach ($properties as $property) {
                if (!in_array($property, ['superseed', 'ulslots', 'pex', 'peers_min', 'peers_max', 'tracker_numwant'], true)) $expected = false;
            }
            $this->assertSame($expected, $actual, json_encode([$version, $properties]));
        }
    }

    public function testOnlyFixedHttprpcModesUseTrustedCalls(): void
    {
        // The real plugin action runs per mode against a stand-in XML-RPC layer that records what success() is told.
        $tree = $this->pmssMakeTempDir('pmss-httprpc-', 0700);
        foreach (['action.php', 'rpccache.php'] as $file) {
            $this->pmssWriteFile($tree.'/plugins/httprpc/'.$file, $this->pmssReadRepoFile('etc/skel/www/rutorrent/plugins/httprpc/'.$file));
        }
        $this->pmssWriteFile($tree.'/php/util.php', "<?php\nfunction cachedEcho(\$c, \$t) {}\nfunction safe_json_encode(\$r) { return ''; }\n");
        $this->pmssWriteFile($tree.'/php/xmlrpc.php', <<<'PHP'
<?php
function getCmd($c) { return $c; }
class rXMLRPCCommand { function __construct($c, $p = null) {} function addParameter($p) {} function addParameters($p) {} }
class rXMLRPCRequest {
    public $val = [];
    public $fault = false;
    function __construct($c = null) { $this->val = array_fill(0, 120, '0'); }
    function addCommand($c) {}
    function getCommandsCount() { return 1; }
    function success($trusted = false) { $GLOBALS['calls'][] = $trusted; return getenv('STUB_RESULT') === '1' && count($GLOBALS['calls']) === 1; }
}
class rTorrentSettings { public $iVersion; function correctDirectory($d) { return true; } static function get() { $s = new self; $s->iVersion = (int) getenv('RT_VERSION'); return $s; } }
PHP
        );
        $this->pmssWriteFile($tree.'/plugins/httprpc/run.php', "<?php\nchdir(__DIR__);\n\$calls = [];\n\$HTTP_RAW_POST_DATA = getenv('POST');\n"
            ."register_shutdown_function(function () { echo json_encode(\$GLOBALS['calls']); });\nrequire __DIR__.'/action.php';\n");
        $run = function (string $mode, int $version, bool $result = false) use ($tree): array {
            // A hostile command name and values ride along with every request.
            $post = 'mode='.$mode.'&hash=0123456789ABCDEF0123456789ABCDEF01234567&cmd='.rawurlencode('evil.command=').'&s=x&v=1&cid=1';
            $output = $this->pmssRunShellCommand($this->pmssBuildArgvCommand([PHP_BINARY, $tree.'/plugins/httprpc/run.php']),
                ['POST' => $post, 'RT_VERSION' => (string) $version, 'STUB_RESULT' => $result ? '1' : '0'], '2>/dev/null');
            return $this->pmssDecodeJsonArray($output);
        };

        foreach ([0x908, 0x1019] as $version) {
            foreach (['trkstate', 'setprio', 'dsetprio', 'setlabel', 'snub', 'ban', 'kick', 'add_peer'] as $mode) {
                $this->assertSame([$version >= 0x1000], $run($mode, $version), $mode.' uses the trusted call only on a new enough rTorrent');
            }
            foreach (['list', 'fls', 'prs', 'trk', 'ttl', 'prp', 'trkall', 'setsettings', 'setul', 'setdl', 'getchunks'] as $mode) {
                $calls = $run($mode, $version);
                $this->assertTrue($calls !== [] && array_unique($calls) === [false], $mode.' never asks for a trusted call');
            }
        }
        // The fixed settings getters may be trusted; the getters a client names are sent separately and never are.
        $this->assertSame([true, false], $run('stg', 0x1019, true));
        $this->assertSame([false], $run('stg', 0x908, true));
    }
    public function testRpcCompatibilityAnchorsAreUniqueAndDoNotOverlap(): void
    {
        $byPath = [];
        foreach (\pmssUserRutorrentRpcCompatibilityPatches() as [$path, $legacy, $patched]) {
            $source = $this->pmssReadRepoFile('etc/skel/www/rutorrent/'.$path);
            $this->assertSame(1, substr_count($source, $patched), $path);
            // Check both supported input generations independently, including alternatives.
            $byPath[$path][$patched][] = $legacy;
        }
        foreach ($byPath as $path => $groups) {
            foreach ([0, 1] as $variant) {
                $replacements = [];
                foreach ($groups as $patched => $alternatives) {
                    $replacements[] = [$alternatives[min($variant, count($alternatives)-1)], $patched];
                }
                $source = $this->pmssReadRepoFile('etc/skel/www/rutorrent/'.$path);
                foreach (array_reverse($replacements) as [$legacy, $patched]) {
                    $source = str_replace($patched, $legacy, $source);
                }
                $end = 0;
                $ranges = [];
                foreach ($replacements as [$legacy]) {
                    $this->assertSame(1, substr_count($source, $legacy), $path);
                    $start = strpos($source, $legacy);
                    $ranges[] = [$start, $start + strlen($legacy)];
                }
                sort($ranges);
                foreach ($ranges as [$start, $stop]) {
                    $this->assertTrue($start >= $end, $path.' overlapping anchors');
                    $end = $stop;
                }
            }
        }
    }

    private function assertCompatibilityContentUntouched(array $case, string $content): void
    {
        $home = $this->pmssMakeTrackedUserHomeTree('pmss-rutorrent-root-', 'dummy', $case['dir']);
        $path = $this->pmssWriteRelativeFile($home, $case['path'], $content);

        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        $this->assertEquals($content, (string) file_get_contents($path));
    }

    private function compatPatchCases(): array
    {
        $cases = [
            [
                'dir' => 'www/rutorrent/plugins/check_port',
                'path' => 'www/rutorrent/plugins/check_port/conf.php',
                'legacy' => "prefix\n\$useWebsite = \"yougetsignal\";\nsuffix\n",
                'patched' => "prefix\n\$useWebsite = false;\nsuffix\n",
                'expected' => '$useWebsite = false;',
                'unexpected' => '$useWebsite = "yougetsignal";',
            ],
            [
                'dir' => 'www/rutorrent/php',
                'path' => 'www/rutorrent/php/settings.php',
                'legacy' => "prefix\n\t\t\$tm = getdate();\n\t\t\$startAt = mktime(\$tm[\"hours\"],\n\t\t\t((integer)(\$tm[\"minutes\"]/\$interval))*\$interval+\$interval,\nsuffix\n",
                'patched' => "prefix\n\t\t\$tm = getdate();\n\t\t\$interval = (int)\$interval;\n\t\tif(\$interval<1)\n\t\t\t\$interval = 30;\n\t\t\$startAt = mktime(\$tm[\"hours\"],\n\t\t\t((integer)(\$tm[\"minutes\"]/((int)\$interval)))*((int)\$interval)+((int)\$interval),\nsuffix\n",
                'expected' => '((integer)($tm["minutes"]/((int)$interval)))*((int)$interval)+((int)$interval),',
                'unexpected' => '((integer)($tm["minutes"]/$interval))*$interval+$interval,',
            ],
            [
                'dir' => 'www/rutorrent/plugins/rss',
                'path' => 'www/rutorrent/plugins/rss/action.php',
                'legacy' => "before\nob_flush();\nafter\n",
                'patched' => "before\n@ob_flush();\nafter\n",
                'expected' => '@ob_flush();',
                'unexpected' => "\nob_flush();\n",
            ],
            [
                'dir' => 'www/rutorrent/php',
                'path' => 'www/rutorrent/php/Snoopy.class.inc',
                'legacy' => "prefix\n\tvar \$accept\t\t\t=\t\"image/gif, image/x-xbitmap, image/jpeg, image/pjpeg, */*\";\nsuffix\n",
                'patched' => "prefix\n\tvar \$accept\t\t\t=\t\"text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8\";\nsuffix\n",
                'expected' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
                'unexpected' => 'image/x-xbitmap',
            ],
            [
                'dir' => 'www/rutorrent/php',
                'path' => 'www/rutorrent/php/Snoopy.class.inc',
                'legacy' => "prefix\n\t\t\tif (preg_match(\"/Content-Encoding: gzip/\", \$currentHeader) )\nsuffix\n",
                'patched' => "prefix\n\t\t\tif (preg_match(\"/^Content-Encoding:\\s*gzip/im\", \$currentHeader) )\nsuffix\n",
                'expected' => 'preg_match("/^Content-Encoding:\s*gzip/im", $currentHeader)',
                'unexpected' => '"/Content-Encoding: gzip/"',
            ],
            [
                'dir' => 'www/rutorrent/php',
                'path' => 'www/rutorrent/php/Snoopy.class.inc',
                'legacy' => "prefix\n\t\t\t\tif (preg_match(\"/Content-Encoding: gzip/\", \$header) )\nsuffix\n",
                'patched' => "prefix\n\t\t\t\tif (preg_match(\"/^Content-Encoding:\\s*gzip/im\", \$header) )\nsuffix\n",
                'expected' => 'preg_match("/^Content-Encoding:\s*gzip/im", $header)',
                'unexpected' => '"/Content-Encoding: gzip/"',
            ],
            [
                'dir' => 'www/rutorrent/plugins/hddquota',
                'path' => 'www/rutorrent/plugins/hddquota/action.php',
                'legacy' => "prefix\n        return \$field;\nsuffix\n",
                'patched' => "prefix\n        return (int) \$field;\nsuffix\n",
                'expected' => 'return (int) $field;',
                'unexpected' => 'return $field;',
            ],
        ];
        // Include either direction healed independently after a partially completed update.
        foreach (['MAX_SPEED', '0'] as $upload) {
            foreach (['MAX_SPEED', '0'] as $download) {
                $legacy = 'new rXMLRPCCommand( "set_upload_rate", '.$upload." )\n"
                    .'new rXMLRPCCommand( "set_download_rate", '.$download.' )';
                $patched = "new rXMLRPCCommand( \"set_upload_rate\", 327625*1024 )\n"
                    .'new rXMLRPCCommand( "set_download_rate", 327625*1024 )';
                $cases[] = [
                    'dir' => 'www/rutorrent/plugins/throttle',
                    'path' => 'www/rutorrent/plugins/throttle/throttle.php',
                    'legacy' => "prefix\n".$legacy."\nsuffix\n",
                    'patched' => "prefix\n".$patched."\nsuffix\n",
                    'expected' => $patched,
                    'unexpected' => $legacy,
                ];
            }
        }
        // One fixture per new delivery entry extends every existing safety scenario.
        foreach (\pmssUserRutorrentRpcCompatibilityPatches() as [$path, $legacy, $patched]) {
            $cases[] = [
                'dir' => 'www/rutorrent/'.dirname($path),
                'path' => 'www/rutorrent/'.$path,
                'legacy' => "prefix\n".$legacy."\nsuffix\n",
                'patched' => "prefix\n".$patched."\nsuffix\n",
                'expected' => $patched,
                'unexpected' => "prefix\n".$legacy."\nsuffix\n",
            ];
        }
        return $cases;
    }

}

}
