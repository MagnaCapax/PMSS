<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';

/** Freeze audit payloads and web-stack observations without writing logs or starting services. */
class UserLifecycleAuditCharacterizationTest extends LibraryFixtureTestCase
{
    public function testAuditMergeOrderAndTextBytes(): void
    {
        $result = $this->auditHarness(<<<'PHP'
pmssUserLifecycleContextLogStatusMessage('suspend', 'validate', 'fixtur01', 'ERR', 'original', [
    'status' => 'WARN', 'message' => "line\nnext", 'step' => "check\tpath", 'ts' => 'fixed',
    'event' => 'custom_event', 'username' => 'fixtur02',
]);
pmssUserLifecycleContextLogHomeInfo('unsuspend', 'start', 'fixtur01', '/fixture/home');
$GLOBALS['allowed'] = false;
pmssUserLifecycleContextLog('test', 'ignored', 'fixtur01');
echo json_encode($GLOBALS['events']);
PHP
        );
        $base = [
            'event' => 'custom_event', 'action' => 'suspend', 'phase' => 'validate', 'username' => 'fixtur02',
            'operator_user' => 'operator', 'operator_uid' => 42, 'host' => 'fixture-host',
            'ssh_connection' => 'connection', 'ssh_client' => null, 'sudo_user' => 'operator',
            'pmss_correlation_id' => 'correlation', 'argv' => ['fixture.php', 'fixtur01'],
            'status' => 'WARN', 'message' => "line\nnext", 'step' => "check\tpath", 'ts' => 'fixed',
        ];
        $this->pmssAssertArraySubsetSame([0 => ['json', $base],
            1 => ['text', 'user=fixtur02 action=suspend phase=validate status=WARN step=check path msg=line next']], $result);
        $home = array_merge(array_slice($base, 0, 12), [
            'event' => 'user_unsuspend', 'action' => 'unsuspend', 'phase' => 'start', 'username' => 'fixtur01',
            'status' => 'INFO', 'home_dir' => '/fixture/home', 'ts' => 'fixed',
        ]);
        $this->pmssAssertArraySubsetSame([2 => ['json', $home],
            3 => ['text', 'user=fixtur01 action=unsuspend phase=start status=INFO']], $result);
        $this->assertSame(4, count($result));
    }

    /** The audit row keeps the shape of the call and masks the words that carry an account credential (ADR 0410). */
    public function testArgvCredentialWordsAreMaskedAndEveryOtherWordIsKept(): void
    {
        $s = 'Fx9-fixture_word';
        $m = '[REDACTED]';
        $add = '/scripts/addUser.php';
        $pw = '/scripts/changePw.php';
        $re = '/scripts/recreateUser.php';
        $cases = [
            [[$add, 'fixtur01', $s, '1024', '200'], [$add, 'fixtur01', $m, '1024', '200']],
            [[$add, 'fixtur01', $s, '1024', '200', '--app-profile=default', '--io-weight=320'], [$add, 'fixtur01', $m, '1024', '200', '--app-profile=default', '--io-weight=320']],
            [[$add, 'fixtur01', '--password='.$s, '--ram-mib=1024', '--disk-quota-gib=200'], [$add, 'fixtur01', '--password='.$m, '--ram-mib=1024', '--disk-quota-gib=200']],
            [[$add, '--user=fixtur01', '--password='.$s, '--ram-mib=1024'], [$add, '--user=fixtur01', '--password='.$m, '--ram-mib=1024']],
            // Declared values do not occupy positional slots; unknown options and -- do not take a value.
            [[$add, 'fixtur01', '--password', $s, '--ram-mib', '1024', '--disk-quota-gib', '200'], [$add, 'fixtur01', '--password', $m, '--ram-mib', '1024', '--disk-quota-gib', '200']],
            [[$add, '--ram-mib', '1024', 'fixtur01', $s, '200'], [$add, '--ram-mib', '1024', 'fixtur01', $m, '200']],
            [[$add, '--ram-mib', '1024', '--disk-quota-gib', '200', 'fixtur01', $s], [$add, '--ram-mib', '1024', '--disk-quota-gib', '200', 'fixtur01', $m]],
            [[$add, '--ram-mib', '1024', '--debug', 'fixtur01', $s, '--disk-quota-gib=200'], [$add, '--ram-mib', '1024', '--debug', 'fixtur01', $m, '--disk-quota-gib=200']],
            [[$add, '--ram-mib', '1024', '--password-stdin', 'fixtur01', $s, '--disk-quota-gib=200'], [$add, '--ram-mib', '1024', '--password-stdin', 'fixtur01', $m, '--disk-quota-gib=200']],
            [[$add, '--ram-mib', '1024', '--', 'fixtur01', $s, '--disk-quota-gib=200'], [$add, '--ram-mib', '1024', '--', 'fixtur01', $m, '--disk-quota-gib=200']],
            [[$add, '--ram-mib', '1024', '-v', '-vx', '-n7', 'fixtur01', $s, '--disk-quota-gib=200'], [$add, '--ram-mib', '1024', '-v', '-vx', '-n7', 'fixtur01', $m, '--disk-quota-gib=200']],
            // A dashed word after a declared option is its value, even when it resembles another option.
            [[$add, '--io-weight', '320', '--ram-mib', '--debug', 'fixtur01', $s, '--ram-mib=1024', '--disk-quota-gib=200'], [$add, '--io-weight', '320', '--ram-mib', '--debug', 'fixtur01', $m, '--ram-mib=1024', '--disk-quota-gib=200']],
            [[$add, '--ram-mib', '--password', 'fixtur01', $s, '--ram-mib=1024', '--disk-quota-gib=200'], [$add, '--ram-mib', '--password', 'fixtur01', $m, '--ram-mib=1024', '--disk-quota-gib=200']],
            [[$add, '--ram-mib', '--secret', 'fixtur01', $s, '--ram-mib=1024', '--disk-quota-gib=200'], [$add, '--ram-mib', '--secret', 'fixtur01', $m, '--ram-mib=1024', '--disk-quota-gib=200']],
            [[$add, '--ram-mib', '--password=metadata', '--io-weight', '--token=metadata', 'fixtur01', $s, '--ram-mib=1024', '--io-weight=320', '--disk-quota-gib=200'], [$add, '--ram-mib', '--password=metadata', '--io-weight', '--token=metadata', 'fixtur01', $m, '--ram-mib=1024', '--io-weight=320', '--disk-quota-gib=200']],
            [[$add, '--user', 'fixtur01', '--password', '-'.$s, '--ram-mib', '1024', '--disk-quota-gib', '200'], [$add, '--user', 'fixtur01', '--password', $m, '--ram-mib', '1024', '--disk-quota-gib', '200']],
            [[$add, '--user=fixtur01', '--password', '--', '--ram-mib=1024', '--disk-quota-gib=200'], [$add, '--user=fixtur01', '--password', $m, '--ram-mib=1024', '--disk-quota-gib=200']],
            // Empty words are positional; a bare value option does not consume them.
            [[$add, '--ram-mib', '1024', '--io-weight', '', $s, '--user=fixtur01', '--disk-quota-gib=200'], [$add, '--ram-mib', '1024', '--io-weight', '', $m, '--user=fixtur01', '--disk-quota-gib=200']],
            [[$add, '--user=fixtur01', '--password', '', $s, '--ram-mib=1024', '--disk-quota-gib=200'], [$add, '--user=fixtur01', '--password', '', $m, '--ram-mib=1024', '--disk-quota-gib=200']],
            // These names are masked by audit policy but remain unknown options to the addUser parser.
            [[$add, '--passwd', 'placeholder', $s, '--user=fixtur01', '--ram-mib=1024', '--disk-quota-gib=200'], [$add, '--passwd', $m, $m, '--user=fixtur01', '--ram-mib=1024', '--disk-quota-gib=200']],
            [[$add, '--secret', 'placeholder', $s, '--user=fixtur01', '--ram-mib=1024', '--disk-quota-gib=200'], [$add, '--secret', $m, $m, '--user=fixtur01', '--ram-mib=1024', '--disk-quota-gib=200']],
            [[$add, '--token', 'placeholder', $s, '--user=fixtur01', '--ram-mib=1024', '--disk-quota-gib=200'], [$add, '--token', $m, $m, '--user=fixtur01', '--ram-mib=1024', '--disk-quota-gib=200']],
            [[$add, '--user=fixtur01', '--secret', '--password', $s, '--ram-mib=1024', '--disk-quota-gib=200'], [$add, '--user=fixtur01', '--secret', $m, $m, '--ram-mib=1024', '--disk-quota-gib=200']],
            [[$add, '--secret', '--ram-mib', '1024', 'fixtur01', $s, '--disk-quota-gib=200'], [$add, '--secret', $m, '1024', 'fixtur01', $m, '--disk-quota-gib=200']],
            [[$add, '--ram-mib', '1024', '--disk-quota-gib', '200', "--password\n", 'fixtur01', $s], [$add, '--ram-mib', '1024', '--disk-quota-gib', '200', "--password\n", 'fixtur01', $m]],
            [[$add, 'fixtur01', '-', '--ram-mib=1024', '--disk-quota-gib=200'], [$add, 'fixtur01', $m, '--ram-mib=1024', '--disk-quota-gib=200']],
            [[$add, 'fixtur01', '--password='.$s, '--password', '--token='.$s, '--ram-mib=1024', '--disk-quota-gib=200'], [$add, 'fixtur01', '--password='.$m, '--password', $m, '--ram-mib=1024', '--disk-quota-gib=200']],
            [[$add, 'fixtur01', '--', $s], [$add, 'fixtur01', '--', $m]],
            [['addUser.php', 'fixtur01', $s], ['addUser.php', 'fixtur01', $m]],
            [[$pw, 'fixtur01', $s], [$pw, 'fixtur01', $m]],
            [[$pw, '--jsonl', 'fixtur01', $s], [$pw, '--jsonl', 'fixtur01', $m]],
            [[$pw, 'fixtur01', '--jsonl'], [$pw, 'fixtur01', '--jsonl']],
            [[$pw, '--password-stdin', 'fixtur01'], [$pw, '--password-stdin', 'fixtur01']],
            [[$pw, 'fixtur01', '-'.$s], [$pw, 'fixtur01', $m]],
            [[$pw, '--', 'fixtur01', '-'.$s], [$pw, '--', 'fixtur01', $m]],
            [[$pw, 'fixtur01', '--jsonl', $s, '--password-stdin'], [$pw, 'fixtur01', '--jsonl', $m, '--password-stdin']],
            [[$pw, 'fixtur01', '--password='.$s, 'metadata'], [$pw, 'fixtur01', $m, 'metadata']],
            [[$pw, 'fixtur01', '--', '--jsonl', 'metadata'], [$pw, 'fixtur01', '--', $m, 'metadata']],
            [[$pw, '--jsonl', 'fixtur01', '--', '--password-stdin', 'metadata'], [$pw, '--jsonl', 'fixtur01', '--', $m, 'metadata']],
            [[$re, 'fixtur01', '1024', '200', $s], [$re, 'fixtur01', '1024', '200', $m]],
            [[$re, 'fixtur01', '1024', '200', '--token='.$s], [$re, 'fixtur01', '1024', '200', $m]],
            [[$re, 'fixtur01', '1024', '200', '--password'], [$re, 'fixtur01', '1024', '200', $m]],
            [[$re, 'fixtur01', '1024', '200', ''], [$re, 'fixtur01', '1024', '200', $m]],
            [[$re, 'fixtur01', '1024', '200'], [$re, 'fixtur01', '1024', '200']],
            [['/scripts/other.php', 'fixtur01', '--token='.$s], ['/scripts/other.php', 'fixtur01', '--token='.$m]],
            [['/scripts/other.php', '--secret', $s, 'fixtur01'], ['/scripts/other.php', '--secret', $m, 'fixtur01']],
            [['/scripts/other.php', '--passwd', $s, '--token', $s], ['/scripts/other.php', '--passwd', $m, '--token', $m]],
            [['/scripts/other.php', '--passwd='.$s, '--secret='.$s], ['/scripts/other.php', '--passwd='.$m, '--secret='.$m]],
            [['/scripts/other.php', '--password='.$s."\n"], ['/scripts/other.php', '--password='.$m]],
            [['/scripts/other.php', "--password\n", "--passwd\n", "--secret\n", "--token\n", 'metadata'], ['/scripts/other.php', "--password\n", "--passwd\n", "--secret\n", "--token\n", 'metadata']],
            [['/scripts/other.php', '--password-stdin', 'fixtur01'], ['/scripts/other.php', '--password-stdin', 'fixtur01']],
            [['/scripts/suspend.php', 'fixtur01'], ['/scripts/suspend.php', 'fixtur01']],
            [['/scripts/terminateUser.php', '--confirm', 'fixtur01'], ['/scripts/terminateUser.php', '--confirm', 'fixtur01']],
            [['/scripts/userSetting.php', 'set', 'fixtur01', 'scheduledConfigBackup', 'true'], ['/scripts/userSetting.php', 'set', 'fixtur01', 'scheduledConfigBackup', 'true']],
            [[$add], [$add]],
            [[], []],
        ];
        // addUser.php has loaded its parser before it writes a row; the audit masking reads the parser's option list from it.
        $rows = $this->auditHarness('require_once '.var_export($this->pmssRepoPath('scripts/lib/user/add/cli.php'), true).'; $rows = []; foreach ('.var_export(array_column($cases, 0), true).' as $argv) {'
            .' $GLOBALS["events"] = []; $GLOBALS["argv"] = $argv; pmssUserLifecycleContextLog("add", "step", "fixtur01"); $rows[] = $GLOBALS["events"][0][1]; }'
            .' unset($GLOBALS["argv"]); $GLOBALS["events"] = []; pmssUserLifecycleContextLog("add", "step", "fixtur01"); $rows[] = $GLOBALS["events"][0][1];'
            .' echo json_encode($rows);');
        $this->assertSame(count($cases) + 1, count($rows));
        foreach ($cases as $n => $case) {
            $this->assertSame($case[1], $rows[$n]['argv'], 'case '.$n);
            // The row as written holds the credential nowhere, whatever field it would sit in.
            $this->assertTrue(strpos((string) json_encode($rows[$n]), $s) === false, 'case '.$n);
            $this->assertSame('fixtur01', $rows[$n]['username']);
            $this->assertSame('user_add', $rows[$n]['event']);
        }
        $this->assertSame([], $rows[count($cases)]['argv']);
    }

    /** Whatever password the real addUser parser reads from a generated command line is masked, and no other word changes (ADR 0410). */
    public function testAddUserPasswordTheParserReadsIsTheOnlyWordMasked(): void
    {
        $out = $this->auditHarness('require_once '.var_export($this->pmssRepoPath('scripts/lib/user/add/cli.php'), true).';'.<<<'PHP'
$s = 'Fx9-fixture_word';
$options = [['--ram-mib', '2048'], ['--disk-quota-gib', '300'], ['--app-profile', 'default'], ['--io-weight', '320'], ['--docker-enabled', 'true']];
$spell = static function (array $o): array { return [[$o[0].'='.$o[1]], [$o[0], $o[1]]]; };
$splice = static function (array $words, int $at, array $put): array { return array_merge(array_slice($words, 0, $at), $put, array_slice($words, $at)); };
$permute = static function (array $items) use (&$permute): array {
    if (count($items) <= 1) { return [$items]; }
    $all = [];
    foreach ($items as $k => $item) {
        $rest = $items; unset($rest[$k]);
        foreach ($permute(array_values($rest)) as $tail) { array_unshift($tail, $item); $all[] = $tail; }
    }
    return $all;
};
$words = ['fixtur01', $s, '1024', '200'];
$lines = [];
// Legacy positional words with one or two options, each spelled both ways, at several places.
foreach ($options as $i => $a) {
    foreach ($spell($a) as $fa) {
        for ($g = 0; $g <= count($words); $g++) {
            $one = $splice($words, $g, $fa);
            $lines[] = $one;
            foreach ($options as $j => $b) {
                foreach ($j > $i ? $spell($b) : [] as $fb) {
                    foreach ([0, 2, count($one)] as $h) { $lines[] = $splice($one, $h, $fb); }
                }
            }
        }
    }
}
// Words the parser does not take a value for, alone and next to a spaced option.
foreach ([['--debug'], ['-v'], ['--'], ['--password-stdin'], ['-']] as $noise) {
    for ($g = 0; $g <= count($words); $g++) {
        $one = $splice($words, $g, $noise);
        $lines[] = $one;
        foreach ($spell($options[0]) as $fa) {
            for ($h = 0; $h <= count($one); $h++) { $lines[] = $splice($one, $h, $fa); }
        }
    }
}
// Named user, password, RAM and disk in every order and both spellings.
$groups = [[['fixtur01'], ['--user=fixtur01'], ['--user', 'fixtur01']], [['--password='.$s], ['--password', $s]],
    [['--ram-mib=1024'], ['--ram-mib', '1024']], [['--disk-quota-gib=200'], ['--disk-quota-gib', '200']]];
foreach ($groups[0] as $u) { foreach ($groups[1] as $p) { foreach ($groups[2] as $r) { foreach ($groups[3] as $d) {
    foreach ($permute([0, 1, 2, 3]) as $order) {
        $line = [];
        foreach ($order as $k) { $line = array_merge($line, [$u, $p, $r, $d][$k]); }
        $lines[] = $line;
    }
} } } }
$compared = 0; $unmasked = []; $changes = [];
foreach ($lines as $line) {
    $argv = array_merge(['/scripts/addUser.php'], $line);
    try {
        $password = pmssAddUserParseCli($argv)['user']['password'];
    } catch (\InvalidArgumentException $e) {
        continue;
    }
    if ($password === '') { continue; }
    $compared++;
    $masked = pmssUserAuditArgvRedact($argv);
    foreach ($argv as $n => $word) {
        if ($masked[$n] === $password || substr($masked[$n], -strlen($password) - 1) === '='.$password) { $unmasked[] = $argv; break; }
        $isPassword = $word === $password || strpos($word, '--password=') === 0 || ($n > 0 && $argv[$n - 1] === '--password');
        if ($isPassword === ($masked[$n] === $word)) { $changes[] = $argv; break; }
    }
}
echo json_encode(['lines' => count($lines), 'compared' => $compared, 'unmasked' => array_slice($unmasked, 0, 3), 'changes' => array_slice($changes, 0, 3)]);
PHP
        );
        $this->assertSame([], $out['unmasked'], 'a password the parser reads survives in the audit argv: '.json_encode($out['unmasked']));
        $this->assertSame([], $out['changes'], 'a word other than the parsed password changed, or the password did not: '.json_encode($out['changes']));
        // Most generated lines are valid addUser calls; a parser that rejected them all would pass the checks above for nothing.
        $this->assertTrue($out['compared'] > 1400, 'only '.$out['compared'].' of '.$out['lines'].' generated lines were comparable');
    }

    /** The audit masking reads addUser's option list from its parser, so addUser.php must load the parser unconditionally. */
    public function testAddUserLoadsItsParserForTheAuditMasking(): void
    {
        $this->assertSame(1, preg_match('/^require_once __DIR__\.\'\/lib\/user\/add\/cli\.php\';$/m', $this->pmssReadRepoFile('scripts/addUser.php')));
    }

    public function testWebStackResultAndAuditUseTheSameObservation(): void
    {
        foreach ([
            [true, 7, [], 7, null],
            [false, 7, [], 7, ['lighttpd', 'php-cgi']],
            [false, 0, ['php-cgi'], 1, ['lighttpd']],
            [false, 0, ['lighttpd'], 1, ['php-cgi']],
            [false, 0, ['lighttpd', 'php-cgi'], 0, []],
            [false, 7, ['lighttpd', 'php-cgi'], 0, []],
        ] as $case) {
            $result = $this->auditHarness('$case = '.var_export($case, true).';'.<<<'PHP'
$checks = [];
$rc = pmssUserLifecycleWebStackStartAndVerify('unsuspend', 'fixtur01', $case[0],
    static function ($action, $user, $step, $command, $dry) use ($case): int { return $case[1]; },
    static function ($user, $process) use ($case, &$checks): bool {
        $checks[] = $process;
        return in_array($process, $case[2], true);
    });
echo json_encode(['rc' => $rc, 'checks' => $checks, 'events' => $GLOBALS['events']]);
PHP);
            $this->pmssAssertArraySubsetSame(['rc' => $case[3], 'checks' => $case[0] ? [] : ['lighttpd', 'php-cgi']], $result);
            if ($case[4] === null) {
                $this->assertSame([], $result['events']);
                continue;
            }
            $payload = $result['events'][0][1];
            $this->pmssAssertArraySubsetSame(['start_rc' => $case[1], 'status' => $case[4] === [] ? 'OK' : 'ERR',
                'message' => $case[4] === [] ? 'Per-user lighttpd and php-cgi are running' : 'Per-user web stack failed to start'], $payload);
            $this->assertSame($case[4] === [] ? null : $case[4], $payload['missing_processes'] ?? null);
            $this->assertSame(2, count($result['events']));
        }
    }

    private function auditHarness(string $body): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('LifecycleAuditFixture',
            'scripts/lib/userLifecycle.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/userLifecycle.php'), true).';'.<<<'PHP'
$GLOBALS['events'] = []; $GLOBALS['allowed'] = true; $GLOBALS['argv'] = ['fixture.php', 'fixtur01'];
function pmssUserLogAllowed() { return $GLOBALS['allowed']; }
function pmssJsonLineAppend($path, $payload) { $GLOBALS['events'][] = ['json', $payload]; }
function pmssLogAppendTimestampedLine($path, $text) { $GLOBALS['events'][] = ['text', $text]; }
function posix_geteuid() { return 42; }
function posix_getpwuid($uid) { return ['name' => 'fallback']; }
function gethostname() { return 'fixture-host'; }
function date($format) { return 'fixed'; }
function getenv($key) {
    return ['SUDO_USER' => 'operator', 'SSH_CONNECTION' => 'connection', 'PMSS_CORRELATION_ID' => 'correlation'][$key] ?? false;
}
PHP, ['user/lifecycleLog.php', 'user/lifecycleServices.php']).$body);
    }
}
