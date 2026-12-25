<?php
namespace PMSS\Tests;

require_once __DIR__.'/WelcomeViewFixture.php';

final class welcomeQuotaMissingWarningTest extends TestCase
{
    use WelcomeViewFixture;
    private function makeWelcomeSafetyFixture(): string
    {
        $source = $this->pmssReadRepoFile('etc/skel/www/welcome.php');
        $start = strpos($source, 'function pmssWelcomePageStateBuild');
        $end = strpos($source, 'function pmssWelcomeVendorRead');
        $this->assertTrue($start !== false, 'welcome.php page-state helpers should remain present');
        $this->assertTrue($end !== false && $end > $start, 'welcome.php vendor reader should follow safety helpers');

        $dir = $this->pmssMakeTempDir('pmss-welcome-safety-');
        $www = $dir.'/www';
        $this->pmssWriteFile($www.'/scriptsInc.php', $this->pmssReadRepoFile('etc/skel/www/scriptsInc.php'));
        foreach (array('Format', 'Files', 'Frontend', 'Bonus', 'Cgroup', 'Backup',
            'RestoreTar', 'Restore', 'AppProcess', 'AppsHtml', 'AppsStatus', 'ActionJs') as $part) {
            $name = 'scriptsInc'.$part.'.php';
            $this->pmssWriteFile($www.'/'.$name, $this->pmssReadRepoFile('etc/skel/www/'.$name));
        }
        $fixture = $www.'/welcomeSafety.php';
        return $this->pmssWriteFile($fixture, "<?php\nrequire_once __DIR__.'/scriptsInc.php';\n".substr($source, $start, $end - $start));
    }

    private function runWelcomePageStateBonusQuota(string $home): int
    {
        $fixture = $this->makeWelcomeSafetyFixture();
        $output = $this->pmssRunInlinePhpRequire(
            $fixture,
            'if (!function_exists("pmssWelcomeVendorRead")) { function pmssWelcomeVendorRead() { return array("name" => "Pulsed Media"); } }'
            .'if (!function_exists("pmssWelcomeContextualMessageBuild")) { function pmssWelcomeContextualMessageBuild($quotaInfo) { return ""; } }'
            .'if (!function_exists("pmssWelcomeDelugeStateBuild")) { function pmssWelcomeDelugeStateBuild($username, $path) { return array("canRotate" => false, "passwordNotice" => "", "password" => ""); } }'
            .'if (!function_exists("pmssWelcomeCoreServiceStatusesRead")) { function pmssWelcomeCoreServiceStatusesRead() { return array("rtorrent" => "unknown", "lighttpd" => "unknown"); } }'
            .'if (!function_exists("pmssWelcomeUserConfigNumber")) { function pmssWelcomeUserConfigNumber($key, $allowSymlink = false) { return null; } }'
            .'chdir('.var_export($home, true).');'
            .'$state = pmssWelcomePageStateBuild();'
            .'echo json_encode(array("bonusQuota" => $state["bonusQuota"]));',
            [],
            '2>&1'
        );
        $decoded = $this->pmssDecodeJsonArray($output);
        $this->assertTrue(is_int($decoded['bonusQuota'] ?? null), 'Expected bonusQuota JSON integer, got: '.$output);
        return $decoded['bonusQuota'];
    }

    private function makeWelcomeUsageFixture(): string
    {
        return $this->welcomeViewFixture($this->pmssMakeTempPath('pmss-welcome-usage-', '.php'),
            ['scriptsInc.php', 'webCgroupMemoryStatus.php']);
    }

    public function testWelcomeSourceContractsUseSafeCustomerHelpers(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-welcome-helpers-');
        $fixture = $this->welcomeViewFixture($dir.'/welcome.php');
        // The vendor file is customer-served: only a small serialized array that names a vendor is used.
        $vendors = ['array' => serialize(['name' => 'Fixture Vendor', 'url' => 'https://example.invalid']),
            'object' => serialize(['name' => new \stdClass()]), 'oversize' => serialize(['name' => str_repeat('x', 5000)]),
            'nameless' => serialize(['url' => 'https://example.invalid']), 'garbage' => 'not serialized'];
        foreach ($vendors as $case => $content) $this->pmssWriteFile($dir.'/vendor-'.$case, $content);
        $read = $this->pmssRunInlinePhpRequireJson($fixture, '$out = array(); foreach (array('.implode(',', array_map('var_export', array_keys($vendors), array_fill(0, count($vendors), true)))
            .', "missing") as $case) { $out[$case] = pmssWelcomeVendorRead('.var_export($dir.'/vendor-', true).'.$case); } echo json_encode($out);');
        $default = ['name' => 'Pulsed Media'];
        $this->assertSame(['array' => ['name' => 'Fixture Vendor', 'url' => 'https://example.invalid'], 'object' => $default, 'oversize' => $default,
            'nameless' => $default, 'garbage' => $default, 'missing' => $default], $read);
        // Rotating the Deluge password goes through the service helper only, for a marked POST that carries the account password; the page never writes the auth file.
        $home = $this->pmssEnsureDir($dir.'/home/fixtur01');
        $this->pmssWriteFile($home.'/.lighttpd/.htpasswd', 'fixtur01:'.crypt('secret', '$6$rounds=5000$pmsswelcome$')."\n");
        $auth = $this->pmssWriteFile($home.'/.config/deluge/auth', "localclient:dummy-current:10\n");
        $stub = 'function pmssDelugeServicePasswordRotate($user) { file_put_contents('.var_export($dir.'/calls', true).', "rotate ".$user."\n", FILE_APPEND); return "dummy-rotated"; }';
        $post = $stub.'$_SERVER["REQUEST_METHOD"] = "POST"; $_SERVER["HTTP_X_REQUESTED_WITH"] = "XMLHttpRequest"; $_POST["delugePasswordRotate"] = "1"; %s'
            .'echo json_encode(pmssWelcomeDelugeStateBuild("fixtur01", '.var_export($auth, true).'));';
        foreach (['no password' => '', 'wrong password' => '$_POST["password"] = "wrong";', 'array password' => '$_POST["password"] = array("secret");'] as $label => $credentials) {
            $refused = $this->pmssRunInlinePhpRequireJson($fixture, sprintf($post, $credentials));
            $this->assertFalse(file_exists($dir.'/calls'), $label.' rotates nothing');
            $this->assertSame(['canRotate' => true, 'passwordNotice' => 'The password you entered was not accepted. Nothing was changed.', 'password' => ''], $refused, $label);
        }
        $state = $this->pmssRunInlinePhpRequireJson($fixture, sprintf($post, '$_POST["password"] = "secret";'));
        $this->assertSame("rotate fixtur01\n", file_get_contents($dir.'/calls'));
        $this->assertSame(['canRotate' => true, 'passwordNotice' => 'Deluge password rotated. Re-login in Deluge Web UI with the new password below.', 'password' => 'dummy-rotated'], $state);
        $this->assertSame("localclient:dummy-current:10\n", file_get_contents($auth));
        $this->assertTrue(unlink($dir.'/calls'));
        $visit = $this->pmssRunInlinePhpRequireJson($fixture, $stub.'echo json_encode(pmssWelcomeDelugeStateBuild("fixtur01", '.var_export($auth, true).'));');
        $this->assertFalse(file_exists($dir.'/calls'), 'a plain visit rotates nothing');
        $this->assertSame('', $visit['password'], 'a plain visit shows no password');
        // A used figure of zero is a valid quota, not a missing one.
        $this->assertSame('ok', $this->renderWelcomeHome(array('hardLimit' => 100, 'totalSpace' => 50, 'usedBytes' => 0), null, 0)['quotaState']);
        $this->pmssAssertRepoFileContainsAndOmitsStrings('etc/skel/www/welcomeMemory.php', [
            '$readPressureStatus = pmssWebCgroupMemoryStatusRead();',
            '$memory[\'current\'] = (float) $readPressureStatus',
        ], [
            'systemctl show user-',
        ]);
    }

    public function testWelcomeRemoteFetchRejectsUnexpectedEndpoints(): void
    {
        $output = $this->pmssRunInlinePhpRequire($this->makeWelcomeUsageFixture(),
            'echo json_encode(array('
            .'"http" => pmssWelcomeRemoteFetch("http://pulsedmedia.com/clients/announcementsrss.php") === false,'
            .'"otherHost" => pmssWelcomeRemoteFetch("https://example.invalid/clients/announcementsrss.php") === false,'
            .'"otherPath" => pmssWelcomeRemoteFetch("https://pulsedmedia.com/remote/other.php") === false,'
            .'"credentials" => pmssWelcomeRemoteFetch("https://user:p@pulsedmedia.com/clients/announcementsrss.php") === false,'
            .'"control" => pmssWelcomeRemoteFetch("https://pulsedmedia.com/clients/announcementsrss.php'."\n".'") === false'
            .'));'
        );

        $this->assertSame(
            array(
                'http' => true,
                'otherHost' => true,
                'otherPath' => true,
                'credentials' => true,
                'control' => true,
            ),
            $this->pmssDecodeJsonArray($output)
        );
    }

    public function testWelcomeLocalHelperRejectsTraversalPaths(): void
    {
        $fixture = $this->makeWelcomeSafetyFixture();
        $this->pmssWriteFile(dirname($fixture).'/safeHelper.php', "<?php\nfunction pmssWelcomeSafeHelperLoaded() { return true; }\n");

        $output = $this->pmssRunInlinePhpRequire(
            $fixture,
            'echo json_encode(array('
            .'"empty" => pmssWelcomeRequireLocalHelpers(array()),'
            .'"missing" => pmssWelcomeRequireLocalHelpers(array("safeHelper.php", "absent.php")),'
            .'"batchTraversal" => pmssWelcomeRequireLocalHelpers(array("safeHelper.php", "../safeHelper.php")),'
            .'"invalid" => pmssWelcomeRequireLocalHelpers(array("safeHelper.php", null)),'
            .'"notLoaded" => function_exists("pmssWelcomeSafeHelperLoaded"),'
            .'"safe" => pmssWelcomeRequireLocalHelper("safeHelper.php"),'
            .'"repeated" => pmssWelcomeRequireLocalHelpers(array("safeHelper.php", "safeHelper.php")),'
            .'"loaded" => function_exists("pmssWelcomeSafeHelperLoaded"),'
            .'"traversal" => pmssWelcomeRequireLocalHelper("../safeHelper.php"),'
            .'"absolute" => pmssWelcomeRequireLocalHelper("/tmp/safeHelper.php")'
            .'));'
        );

        $this->assertSame(
            array('empty' => true, 'missing' => false, 'batchTraversal' => false, 'invalid' => false, 'notLoaded' => false,
                'safe' => true, 'repeated' => true, 'loaded' => true, 'traversal' => false, 'absolute' => false),
            $this->pmssDecodeJsonArray($output)
        );
    }

    public function testWelcomeQuotaReaderAcceptsSerializedArrayContract(): void
    {
        $payload = array('hardLimit' => 200, 'totalSpace' => 100, 'usedBytes' => 25);
        $output = $this->pmssRunInlinePhpRequire($this->makeWelcomeSafetyFixture(),
            '$_GET["quota"] = urlencode(serialize('.var_export($payload, true).'));'
            .'echo json_encode(pmssWelcomeQuotaInfoRead());'
        );

        $this->assertSame($payload, $this->pmssDecodeJsonArray($output));
    }

    public function testWelcomeQuotaReaderRejectsObjectPayloads(): void
    {
        $output = $this->pmssRunInlinePhpRequire($this->makeWelcomeSafetyFixture(),
            '$_GET["quota"] = urlencode(serialize(array("hardLimit" => new stdClass())));'
            .'echo json_encode(pmssWelcomeQuotaInfoRead());'
        );

        $this->assertSame(array(), $this->pmssDecodeJsonArray($output));
    }

    public function testWelcomeQuotaReaderRejectsNonScalarAndOversizeInput(): void
    {
        $arrayOutput = $this->pmssRunInlinePhpRequire($this->makeWelcomeSafetyFixture(),
            '$_GET["quota"] = array("not-scalar");'
            .'echo json_encode(pmssWelcomeQuotaInfoRead());'
        );
        $largeOutput = $this->pmssRunInlinePhpRequire($this->makeWelcomeSafetyFixture(),
            '$_GET["quota"] = str_repeat("x", 8193);'
            .'echo json_encode(pmssWelcomeQuotaInfoRead());'
        );

        $this->assertSame(array(), $this->pmssDecodeJsonArray($arrayOutput));
        $this->assertSame(array(), $this->pmssDecodeJsonArray($largeOutput));
    }

    public function testWelcomeQuotaReaderRejectsPathologicallyDeepInput(): void
    {
        $output = $this->pmssRunInlinePhpRequire($this->makeWelcomeSafetyFixture(),
            '$payload = array(); $cursor =& $payload;'
            .'for ($i = 0; $i < 34; $i++) { $cursor["child"] = array(); $cursor =& $cursor["child"]; }'
            .'$_GET["quota"] = urlencode(serialize($payload));'
            .'echo json_encode(pmssWelcomeQuotaInfoRead());'
        );

        $this->assertSame(array(), $this->pmssDecodeJsonArray($output));
    }

    public function testWelcomePageStateAcceptsPositiveBonusQuota(): void
    {
        $home = $this->pmssMakeUserWebHome('pmss-welcome-bonus-').'/www';
        $this->pmssWriteFile(dirname($home).'/.bonusQuota', "25\n");

        $this->assertSame(25, $this->runWelcomePageStateBonusQuota($home));
    }

    public function testWelcomePageStateRejectsNegativeBonusQuota(): void
    {
        $home = $this->pmssMakeUserWebHome('pmss-welcome-bonus-').'/www';
        $this->pmssWriteFile(dirname($home).'/.bonusQuota', "-10\n");

        $this->assertSame(0, $this->runWelcomePageStateBonusQuota($home));
    }

    public function testWelcomePageStateRejectsSymlinkedBonusQuota(): void
    {
        $home = $this->pmssMakeUserWebHome('pmss-welcome-bonus-').'/www';
        $target = $this->pmssWriteFile(dirname($home).'/.bonusQuotaTarget', "77\n");
        $this->pmssCreateSymlinkOrSkip($target, dirname($home).'/.bonusQuota');

        $this->assertSame(0, $this->runWelcomePageStateBonusQuota($home));
    }

    /**
     * Build the Welcome home quota and traffic view models in a child process and return the
     * rendered status cards plus the alerts strip, exactly as welcome.php composes them.
     *
     * @return array{quotaState:string,quota:string,traffic:string,alerts:string}
     */
    private function renderWelcomeHome(array $quotaInfo, ?int $trafficMonthMiB, int $limitGiB, array $bandwidthState = array(), int $billingServiceId = 0, array $memory = array()): array
    {
        $traffic = $trafficMonthMiB === null ? array('raw' => array()) : array('raw' => array('month' => $trafficMonthMiB));
        $bandwidthState += array('effectiveCapMbit' => 100, 'isReduced' => false);
        $limitState = array('limitGiB' => $limitGiB, 'bonusGiB' => 0, 'effectiveLimitGiB' => $limitGiB, 'limitKnown' => true);
        $output = $this->pmssRunInlinePhpRequire($this->makeWelcomeUsageFixture(),
            '$bandwidth = '.var_export($bandwidthState, true).';'
            .'$quota = pmssWelcomeHomeQuotaStateBuild('.var_export($quotaInfo, true).');'
            .'$traffic = pmssWelcomeHomeTrafficStateBuild('.var_export($traffic, true).', array(), '.var_export($limitState, true).', $bandwidth);'
            .'echo json_encode(array('
            .'"quotaState" => $quota["state"],'
            .'"quota" => pmssWelcomeHomeQuotaMetricHtmlBuild($quota, '.$billingServiceId.'),'
            .'"traffic" => pmssWelcomeHomeTrafficMetricHtmlBuild($traffic, '.$billingServiceId.'),'
            .'"alerts" => pmssWelcomeHomeAlertsHtmlBuild($quota, $traffic, '.var_export($memory, true).', $bandwidth, '.$billingServiceId.')'
            .'));',
            [], '2>&1'
        );
        $this->pmssAssertStringNotContainsString('Undefined', $output);
        return $this->pmssDecodeJsonArray($output);
    }

    public function testWelcomeHomeQuotaMetricHandlesMalformedPayloadWithoutNotice(): void
    {
        $home = $this->renderWelcomeHome(array('hardLimit' => 100, 'totalSpace' => 50), null, 0);
        $this->assertSame('missing', $home['quotaState']);
        $this->assertStringContainsString('Quota info is missing', $home['quota']);
        $this->assertStringContainsAllStrings(array('Quota info is missing', 'If this persists for more than an hour, contact support.'), $home['alerts']);

        foreach (array(array('hardLimit' => 0, 'totalSpace' => 50, 'usedBytes' => 10), array('hardLimit' => 100, 'totalSpace' => 0, 'usedBytes' => 10)) as $zeroLimit) {
            $this->assertSame('missing', $this->renderWelcomeHome($zeroLimit, null, 0)['quotaState']);
        }

        $absent = $this->renderWelcomeHome(array(), null, 0);
        $this->assertSame('none', $absent['quotaState']);
        $this->assertStringContainsString('Open from the panel to see usage', $absent['quota']);
        $this->pmssAssertStringNotContainsString('Quota info is missing', $absent['alerts']);
    }

    public function testWelcomeHomeQuotaMetricShowsUsedOfTotalWithoutBonusNote(): void
    {
        $home = $this->renderWelcomeHome(array('hardLimit' => 100, 'totalSpace' => 50, 'usedBytes' => 10), null, 0);

        $this->assertSame('ok', $home['quotaState']);
        $this->assertStringContainsAllStrings(array('<div class="h-metric-l">Storage</div>', '10 B<span>of 50 B</span>', '20.0% used'), $home['quota']);
        $this->assertStringContainsAndOmitsStrings([], ['burst limit', 'No bonus is applied'], $home['quota']);
        $this->assertSame('', $home['alerts']);
    }

    public function testWelcomeHomeQuotaMetricFlagsOverQuotaBurstLimit(): void
    {
        $home = $this->renderWelcomeHome(array('hardLimit' => 200, 'totalSpace' => 100, 'usedBytes' => 150), null, 0, array(), 42);

        $this->assertSame('over', $home['quotaState']);
        $this->assertStringContainsAllStrings(array('150.0% used · burst limit 200 B', 'class="t-bad"', 'Add storage', 'type=configoptions&amp;id=42'), $home['quota']);
        $this->assertStringContainsAllStrings(array('Over your storage quota', 'You are allowed to burst quota up to 7 days.'), $home['alerts']);
    }

    /** Storage bar: blue under 75%, yellow from 75%, amber from 90%, red over 100%; the upgrade link stays at 90%. */
    public function testWelcomeHomeStorageBarStepsYellowAtSeventyFiveAmberAtNinetyRedOverHundred(): void
    {
        // Percent is used/total rounded to one decimal: 749 of 1000 B reads 74.9%, 750 reads 75.0%.
        $cases = array(
            array(749, '74.9% used', 's-base', false),
            array(750, '75.0% used', 't-note', false),
            array(899, '89.9% used', 't-note', false),
            array(900, '90.0% used', 't-warn', true),
            array(1000, '100.0% used', 't-warn', true),
            array(1001, '100.1% used', 't-bad', true),
        );
        foreach ($cases as $case) {
            list($used, $label, $tone, $linked) = $case;
            $home = $this->renderWelcomeHome(array('hardLimit' => 2000, 'totalSpace' => 1000, 'usedBytes' => $used), null, 0, array(), 42);
            $forbidden = array_map(function ($other) { return 'class="'.$other.'"'; }, array_values(array_diff(array('s-base', 't-note', 't-warn', 't-bad'), array($tone))));
            $linkParts = array('Add storage', 'type=configoptions&amp;id=42');
            $this->assertStringContainsAndOmitsStrings(array_merge(array($label, 'class="'.$tone.'"'), $linked ? $linkParts : array()),
                array_merge($forbidden, $linked ? array() : $linkParts), $home['quota'], $label.': ');
        }

        // Without a billing service the amber bar carries no upgrade link.
        $unbilled = $this->renderWelcomeHome(array('hardLimit' => 2000, 'totalSpace' => 1000, 'usedBytes' => 950), null, 0);
        $this->assertStringContainsAndOmitsStrings(array('95.0% used', 'class="t-warn"'), array('Add storage'), $unbilled['quota']);
    }

    /** The yellow step is storage only: the traffic and memory bars keep blue until their own 80% amber. */
    public function testWelcomeHomeTrafficAndMemoryBarsHaveNoYellowStep(): void
    {
        $traffic = $this->renderWelcomeHome(array(), 768000, 1000, array(), 42);
        $this->assertStringContainsAndOmitsStrings(array('75.0% · ', 'class="s-base"'), array('t-note', 't-warn', 'Add traffic'), $traffic['traffic']);

        $memory = $this->pmssRunInlinePhpRequire($this->makeWelcomeUsageFixture(),
            'echo pmssWelcomeHomeMemoryMetricHtmlBuild(array("limitBytes" => 1000, "processBytes" => 750, "cacheBytes" => null, "currentBytes" => 750));',
            [], '2>&1');
        $this->assertStringContainsAndOmitsStrings(array('75.0% used', 'class="s-base"'), array('t-note', 't-warn'), $memory);

        $tones = $this->pmssRunInlinePhpRequireJson($this->makeWelcomeUsageFixture(),
            'echo json_encode(array(pmssWelcomeHomeTone(79.9, 80), pmssWelcomeHomeTone(80.0, 80), pmssWelcomeHomeTone(100.0, 80), pmssWelcomeHomeTone(100.1, 80)));',
            [], '2>&1');
        $this->assertSame(array('s-base', 't-warn', 't-warn', 't-bad'), $tones);
    }

    public function testWelcomeHomeYellowToneHasItsOwnColorToken(): void
    {
        $this->pmssAssertRepoFileContainsAndOmitsStrings('etc/skel/www/welcome.php', array('--note:#', '.h-bar .t-note{background:var(--note)}', '.h-bar .t-warn{background:var(--warn)}'));
    }

    public function testWelcomeOverQuotaAlertNamesTheAccountsOwnGraceDeadline(): void
    {
        $until = time() + 3 * 86400 - 600;
        $home = $this->renderWelcomeHome(array('hardLimit' => 200, 'totalSpace' => 100, 'usedBytes' => 150, 'graceUntil' => $until), null, 0);

        $this->assertStringContainsAllStrings(
            array('Over your storage quota', 'Your burst period ends in about 3 days', 'around '.gmdate('j M Y H:i', $until).' UTC', 'will shut down automatically'),
            $home['alerts']
        );
        // The constant policy sentence must not stand in for the account's own remaining grace.
        $this->assertStringContainsAndOmitsStrings([], ['You are allowed to burst quota up to 7 days.'], $home['alerts']);
    }

    public function testWelcomeOverQuotaAlertCountsDownInHoursOnTheLastDay(): void
    {
        $hours = $this->renderWelcomeHome(array('hardLimit' => 200, 'totalSpace' => 100, 'usedBytes' => 150, 'graceUntil' => time() + 5 * 3600 - 60), null, 0);
        $this->assertStringContainsString('Your burst period ends in about 5 hours', $hours['alerts']);
    }

    public function testWelcomeOverQuotaAlertStatesWhenGraceHasEnded(): void
    {
        $ended =$this->renderWelcomeHome(array('hardLimit' => 200, 'totalSpace' => 100, 'usedBytes' => 150, 'graceUntil' => time() - 10), null, 0);
        $this->assertStringContainsAllStrings(array('Your burst period has ended', 'Writes are now limited to your quota'), $ended['alerts']);
        $this->assertStringContainsAndOmitsStrings([], ['You are allowed to burst quota up to 7 days.', 'ends in about'], $ended['alerts']);
    }

    public function testWelcomeOverQuotaAlertShowsNoGraceWhileUnderTheSoftLimit(): void
    {
        $home = $this->renderWelcomeHome(array('hardLimit' => 200, 'totalSpace' => 100, 'usedBytes' => 50, 'graceUntil' => time() + 86400), null, 0);

        $this->assertSame('', $home['alerts']);
    }

    public function testWelcomeHomeTrafficMetricHandlesMalformedPayloadWithoutNotice(): void
    {
        $home = $this->renderWelcomeHome(array(), null, 100);

        $this->assertStringContainsString('Usage data is unavailable right now', $home['traffic']);
        $this->assertSame('', $home['alerts']);
    }

    public function testWelcomeHomeTrafficMetricShowsUsedAndLimit(): void
    {
        $home = $this->renderWelcomeHome(array(), 433152, 1000);

        $this->assertStringContainsAllStrings(
            array('<div class="h-metric-l">Traffic · 30 days</div>', '423 GiB', '<span>of 1,000 GiB</span>', '42.3% · ', 'full port speed'),
            $home['traffic']
        );
        $this->pmssAssertStringNotContainsString('Add traffic', $home['traffic']);
        $this->assertSame('', $home['alerts']);
    }

    public function testWelcomeHomeTrafficMetricOffersAddTrafficFromEightyPercent(): void
    {
        $home = $this->renderWelcomeHome(array(), 819200, 1000, array(), 42);

        $this->assertStringContainsAllStrings(array('80.0% · ', 'class="t-warn"', 'Add traffic', 'type=configoptions&amp;id=42'), $home['traffic']);
        $this->assertSame('', $home['alerts']);

        $unbilled = $this->renderWelcomeHome(array(), 819200, 1000);
        $this->pmssAssertStringNotContainsString('Add traffic', $unbilled['traffic']);
    }

    public function testWelcomeTrafficDisclosureShowsApproachWarning(): void
    {
        $output = $this->pmssRunInlinePhpRequire($this->makeWelcomeUsageFixture(),
            'echo pmssWelcomeTrafficDisclosureHtmlBuild(80.0, array("effectiveCapMbit" => 100, "isReduced" => false), 42, false);',
            [], '2>&1'
        );
        $this->assertStringContainsAllStrings(
            ['Current effective: full plan port speed', 'Usage: <b>80.0%</b> of monthly traffic cap.', 'Approaching monthly traffic cap', 'Add extra traffic to your plan', 'type=configoptions&amp;id=42'],
            $output
        );
        $this->pmssAssertStringNotContainsString('Undefined', $output);
    }

    public function testWelcomeHomeAlertsShowOverCapWithoutThrottle(): void
    {
        foreach (array(120 => 1228800, 248 => 2539520) as $percent => $month) {
            $home = $this->renderWelcomeHome(array(), $month, 1000, array('effectiveCapMbit' => 25, 'isReduced' => false), 42);

            $this->assertStringContainsAllStrings(
                array('Over your monthly traffic limit', 'Over monthly traffic cap', number_format($percent - 100, 1).'% over cap',
                    'While over the cap, datacenter external outbound (TO internet) bandwidth can be limited to 25 Mbps.',
                    'Datacenter internal and inbound bandwidth is unrestricted.', 'Add extra traffic to your plan', 'type=configoptions&amp;id=42'),
                $home['alerts']
            );
            $this->assertStringContainsAndOmitsStrings([], ['Approaching monthly traffic cap',
                'Current effective: full plan port speed', 'Throttled to', 'h-alert-bad'], $home['alerts']);
            $this->assertStringContainsAllStrings(array('class="t-bad"', 'full port speed', 'Add traffic', 'type=configoptions&amp;id=42'), $home['traffic']);
        }
    }

    public function testWelcomeHomeAlertsShowActiveThrottleDisclosure(): void
    {
        $state = array('defaultCapMbit' => 100, 'effectiveCapMbit' => 25, 'isReduced' => true);
        $home = $this->renderWelcomeHome(array(), 1536000, 1000, $state);

        $this->assertStringContainsAllStrings(
            array('h-alert h-alert-bad', 'Over your monthly traffic limit', 'Current effective: 25 Mbps (reduced)', 'Throttled to 25 Mbps', '50.0% over cap',
                'Throttle lift requires 3 consecutive days under cap.', 'Datacenter external outbound (TO internet) bandwidth is limited to 25 Mbps.',
                'Add extra traffic to your plan', 'knowledgebase.php?action=displayarticle&amp;id=36'),
            $home['alerts']
        );
        $this->pmssAssertStringNotContainsString('can be limited to', $home['alerts']);
        $this->assertStringContainsString('<b>speed reduced</b>', $home['traffic']);
    }

    public function testWelcomeHomeLeavesUnlimitedPlanWithoutOverCapWarning(): void
    {
        $home = $this->renderWelcomeHome(array(), 2539520, 0);

        $this->assertStringContainsAllStrings(array('2,480 GiB', '<span>out · unlimited</span>', 'full port speed'), $home['traffic']);
        $this->pmssAssertStringNotContainsString('of 0 GiB', $home['traffic']);
        $this->assertSame('', $home['alerts']);
    }

    public function testWelcomeHomeAlertsShowCooldownDisclosure(): void
    {
        $state = array('defaultCapMbit' => 100, 'effectiveCapMbit' => 25, 'isReduced' => true, 'throttleFileMtime' => time() - 86400);
        $home = $this->renderWelcomeHome(array(), 921600, 1000, $state);

        $this->assertStringContainsAllStrings(
            array('Traffic speed is reduced', 'Throttle cooldown active', 'current ceiling is 25 Mbps', 'remaining under-cap cooldown: about 2 days', 'Add extra traffic to your plan'),
            $home['alerts']
        );
        $this->assertStringContainsAndOmitsStrings([], ['Over your monthly traffic limit', 'can be limited to'], $home['alerts']);
    }

    public function testWelcomeHomeAlertsReportMemoryThrottleAndOverLimit(): void
    {
        $throttled = array('status' => 'THROTTLED', 'oom_events' => 0, 'max_events' => 0);
        $cases = array(
            'throttled' => array(array('limitBytes' => 100, 'processBytes' => 50, 'pressureStatus' => $throttled), 'RAM throttle active'),
            'over' => array(array('limitBytes' => 100, 'processBytes' => 150), 'RAM limit exceeded'),
            'overAfterOom' => array(array('limitBytes' => 100, 'processBytes' => 150, 'pressureStatus' => array('oom_events' => 1) + $throttled), 'RAM limit exceeded'),
        );
        foreach ($cases as $name => list($memory, $expected)) {
            $this->assertStringContainsString($expected, $this->renderWelcomeHome(array(), null, 0, array(), 0, $memory)['alerts'], $name);
        }
        $this->assertSame('', $this->renderWelcomeHome(array(), null, 0, array(), 0, array('limitBytes' => 100, 'processBytes' => 50))['alerts']);
    }

    public function testWelcomeMemorySectionSnapshots(): void
    {
        $fixture = $this->makeWelcomeUsageFixture();
        $home = $this->pmssMakeUserWebHome('pmss-welcome-memory-', 'home').'/www';
        $output = $this->pmssRunInlinePhpRequire(
            $fixture,
            '$home = '.var_export($home, true).';'
            .'chdir($home);'
            .'@mkdir("../.config", 0755, true);'
            .'file_put_contents("../.config/pmss-user.json", json_encode(array("ramMiB" => 1024)));'
            .'file_put_contents("../.resourceData", serialize(array("memory" => array("current" => 536870912, "anon" => 268435456, "file" => 134217728))));'
            .'$basePressure = array("available" => true, "status" => "LOW", "status_color" => "#81c784", "throttle_events" => 0, "max_events" => 0, "oom_events" => 0, "oom_kill_events" => 0, "message" => "");'
            .'$cases = array();'
            .'$cases["low"] = pmssWelcomeMemorySectionHtmlBuild($basePressure);'
            .'$cases["throttled"] = pmssWelcomeMemorySectionHtmlBuild(array_replace($basePressure, array("status" => "THROTTLED", "status_color" => "#d2691e", "throttle_events" => 3, "message" => "Your service is running at reduced speed due to memory pressure. Reducing active tasks or upgrading your plan will restore full speed.")));'
            .'$cases["oom"] = pmssWelcomeMemorySectionHtmlBuild(array_replace($basePressure, array("status" => "THROTTLED", "status_color" => "#d2691e", "throttle_events" => 3, "oom_events" => 1, "message" => "Your service is running at reduced speed due to memory pressure. Reducing active tasks or upgrading your plan will restore full speed.")));'
            .'echo json_encode($cases);',
            [],
            '2>&1'
        );

        $html = $this->pmssDecodeJsonArray($output);
        // A quarter of the limit in use: the gauge shows process, cache and limit, the pressure status shows its name and event count.
        foreach ($html as $name => $section) {
            $this->assertStringContainsAllStrings(['RAM Info', 'Process:', 'Cache:', 'Limit:', 'Memory pressure:'], $section, $name);
            $this->assertStringNotContainsString('RAM LIMIT EXCEEDED', $section, $name);
        }
        $this->assertStringContainsAllStrings(['&#9679; LOW', '#81c784', 'Throttle events: 0'], $html['low']);
        $this->assertStringNotContainsString('RAM THROTTLE ACTIVE', $html['low']);
        $this->assertStringNotContainsString('reduced speed', $html['low']);
        // Throttled without an out-of-memory event: the throttle notice and the reason are shown.
        $this->assertStringContainsAllStrings(['&#9679; THROTTLED', '#d2691e', 'Throttle events: 3', 'RAM THROTTLE ACTIVE', 'running at reduced speed due to memory pressure'], $html['throttled']);
        // With an out-of-memory event the throttle notice gives way to the pressure line alone.
        $this->assertStringContainsAllStrings(['&#9679; THROTTLED', 'Throttle events: 3', 'running at reduced speed due to memory pressure'], $html['oom']);
        $this->assertStringNotContainsString('RAM THROTTLE ACTIVE', $html['oom']);
    }

    public function testWelcomeGaugeHtmlAndColorSnapshot(): void
    {
        if (!function_exists('createGauge')) {
            $source = $this->pmssReadRepoFile('etc/skel/www/welcome.php');
            $start = strpos($source, 'function createStackedGauge');
            $this->assertTrue($start !== false, 'welcome.php gauge helpers should remain present');

            $tail = substr($source, $start);
            $tail = preg_replace('/\?>\s*$/', '', $tail);
            $fixture = $this->pmssMakeTempPath('pmss-welcome-gauge-', '.php');
            require_once $this->pmssWriteFile($fixture, "<?php\n".$tail);
        }

        // A plain gauge shows its percentage and title, a bar as wide as the maximum, and the footer text.
        $single = $this->createGauge('Used / Limit', 'Used / Limit<br />Bonus', 75, 90);
        $this->assertStringContainsAllStrings(['title="Used / Limit"', '>75%<', 'width: 90%', 'Used / Limit<br />Bonus'], $single);
        // A stacked gauge draws its segments in order and never lets them add up to more than the whole bar.
        $stacked = $this->createStackedGauge('Process: 1 | Cache: 2', 'Process: 1 | Cache: 2', 66.7, array(
            array('width' => 33.3, 'color' => '#aabbcc'),
            array('width' => 22.2, 'color' => '#ddeeff'),
            array('width' => 44.5, 'color' => 'transparent'),
        ));
        $this->assertStringContainsAllStrings(['>66.7%<', 'width: 33.3%; background-color: #aabbcc', 'width: 22.2%; background-color: #ddeeff', 'background-color: transparent'], $stacked);
        $this->assertTrue(strpos($stacked, '#aabbcc') < strpos($stacked, '#ddeeff') && strpos($stacked, '#ddeeff') < strpos($stacked, 'transparent'));
        $clamped = $this->createStackedGauge('Wide', 'Wide', 125, array(array('width' => 80, 'color' => '#111111'), array('width' => 80, 'color' => '#222222')));
        $this->assertStringContainsAllStrings(['width: 80%; background-color: #111111', 'width: 20%; background-color: #222222'], $clamped);
        // An unusable number is drawn as an empty gauge, never as text such as INF.
        $infinite = $this->createGauge('Infinite', 'Infinite', INF, INF);
        $this->assertStringContainsAllStrings(['>0%<', 'width: 0%'], $infinite);
        $this->assertStringNotContainsString('INF', $infinite);
        $this->assertSame(
            array('-10' => '90ee99', '0' => '99e699', '50' => 'c4bf99', '100' => 'ee9999', '101' => 'FF4040'),
            array('-10' => $this->gaugeColor(-10), '0' => $this->gaugeColor(0), '50' => $this->gaugeColor(50), '100' => $this->gaugeColor(100), '101' => $this->gaugeColor(101))
        );
    }

    private function createGauge($titleText, $footerText, $percent, $percentMax = 0): string
    {
        /** @var callable(mixed,mixed,mixed,mixed): string $builder */
        $builder = 'createGauge';
        return $builder($titleText, $footerText, $percent, $percentMax);
    }

    private function createStackedGauge($titleText, $footerText, $percent, array $segments): string
    {
        /** @var callable(mixed,mixed,mixed,array<int,array<string,mixed>>): string $builder */
        $builder = 'createStackedGauge';
        return $builder($titleText, $footerText, $percent, $segments);
    }

    private function gaugeColor($percent): string
    {
        /** @var callable(mixed): string $color */
        $color = 'gaugeColor';
        return $color($percent);
    }

}
