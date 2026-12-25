<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/InputObservationTestCase.php';

/** An account whose login is locked and whose expiry has passed is parked, whatever its web root says (ADR 0406). */
class UserLockedExpiredParkedTest extends InputObservationTestCase
{
    protected function pmssTempDirFixtureArguments(): array { return ['tempDir', 'pmss-locked-expired-']; }

    /** One shadow file with the given records; the hash fields are placeholders, never real credentials. */
    private function shadow(array $records): string
    {
        $lines = ["root:*:19000:0:99999:7:::", "fixtur00:\$y\$j9T\$placeholder:19000:0:99999:7:::"];
        foreach ($records as $record) $lines[] = $record;
        return $this->pmssWriteFile($this->tempDir.'/shadow', implode("\n", $lines)."\n");
    }

    /** The predicate answers for each record shape; day 20000 is the "today" of the run. */
    public function testOnlyALockedHashWithAPassedExpiryCounts(): void
    {
        $locked = '!$y$j9T$placeholder';
        $now = 20000 * 86400 + 3600;
        $cases = [
            'locked, expiry 1 (what suspend.php writes)' => [$locked, '1', true],
            'locked, expiry yesterday' => [$locked, '19999', true],
            'locked, expiry today' => [$locked, '20000', false],
            'locked, expiry tomorrow' => [$locked, '20001', false],
            'locked, far-future expiry (unsuspend.php)' => [$locked, '30000', false],
            'locked, no expiry' => [$locked, '', false],
            'unlocked, expiry 1 (terminateUser.php)' => ['$y$j9T$placeholder', '1', false],
            'unlocked, far-future expiry' => ['$y$j9T$placeholder', '47482', false],
            'unlocked, no expiry' => ['$y$j9T$placeholder', '', false],
            'locked with no password at all' => ['!', '1', true],
            'doubly locked' => ['!!', '1', true],
            'star hash is not a lock' => ['*', '1', false],
            'expiry zero' => [$locked, '0', true],
            'expiry with leading zeros' => [$locked, '0001', true],
            'expiry minus one' => [$locked, '-1', false],
            'expiry not a number' => [$locked, 'soon', false],
            'expiry too long' => [$locked, '99999999', false],
            'expiry with a space' => [$locked, '1 ', false],
        ];
        $records = [];
        foreach (array_keys($cases) as $index => $label) {
            [$hash, $expire] = $cases[$label];
            $records[] = 'case'.$index.':'.$hash.':19000:0:99999:7::'.$expire.':';
        }
        $records[] = 'short:'.$locked.':19000:0:99999:7:';
        $records[] = 'xcase0:'.$locked.':19000:0:99999:7::1:';
        $shadow = $this->shadow($records);
        $script = $this->pmssObservationLibraryFixture('LockedExpiredFixture', 'scripts/lib/user/shadow.php', '')
            .'$shadow = '.var_export($shadow, true).'; $now = '.var_export($now, true).'; $out = [];'
            .'for ($i = 0; $i < '.count($cases).'; $i++) $out[] = pmssUserShadowLockedAndExpired("case".$i, $shadow, $now);'
            .'$out[] = pmssUserShadowLockedAndExpired("short", $shadow, $now);'
            // A record that only starts with the same letters is another account.
            .'$out[] = pmssUserShadowLockedAndExpired("case", $shadow, $now); $out[] = pmssUserShadowLockedAndExpired("xcase", $shadow, $now);'
            .'$out[] = pmssUserShadowLockedAndExpired("missing", $shadow, $now); $out[] = pmssUserShadowLockedAndExpired("", $shadow, $now);'
            .'$out[] = pmssUserShadowLockedAndExpired("case0:x", $shadow, $now); $out[] = pmssUserShadowLockedAndExpired("case0", "/nonexistent/shadow", $now);'
            .'echo json_encode($out);';
        $expected = array_merge(array_map(static function (array $case): bool { return $case[2]; }, array_values($cases)), [false, false, false, false, false, false, false]);
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
        // The real clock is used without $now: a 1970 expiry is long past.
        $clock = $this->pmssObservationLibraryFixture('LockedExpiredClockFixture', 'scripts/lib/user/shadow.php', '')
            .'echo json_encode([pmssUserShadowLockedAndExpired("case0", '.var_export($shadow, true).')]);';
        $this->assertSame([true], $this->pmssRunInlinePhpJson($clock));
    }

    /** A shadow file that is a link is never read. */
    public function testALinkedShadowFileAnswersFalse(): void
    {
        $shadow = $this->shadow(['link01:!$y$j9T$placeholder:19000:0:99999:7::1:']);
        $this->pmssCreateSymlinkOrSkip($shadow, $this->tempDir.'/shadow-link');
        $script = $this->pmssObservationLibraryFixture('LockedExpiredLinkFixture', 'scripts/lib/user/shadow.php', '')
            .'echo json_encode([pmssUserShadowLockedAndExpired("link01", '.var_export($shadow, true).', 2000000000),'
            .' pmssUserShadowLockedAndExpired("link01", '.var_export($this->tempDir.'/shadow-link', true).', 2000000000)]);';
        $this->assertSame([true, false], $this->pmssRunInlinePhpJson($script));
    }

    /** The watchdog's predicate: the lock-and-expiry pair parks an account with a normal web root; the other states keep their answers. */
    public function testParkedFollowsTheShadowPairBesideTheWebRootAndMovedState(): void
    {
        $this->pmssWriteFile($this->tempDir.'/home/fixtur01/www/index.php', 'keep');
        $this->pmssWriteFile($this->tempDir.'/home/fixtur02/www/index.php', 'keep');
        $this->pmssWriteFile($this->tempDir.'/home/fixtur03/www/index.php', 'keep');
        $this->pmssWriteFile($this->tempDir.'/home/fixtur04/www/index.php', 'keep');
        // fixtur03 is unlocked with a far-future expiry, so only its marker parks it; fixtur04 has no record, so only its moved state does.
        $shadow = $this->shadow(['fixtur01:!$y$j9T$placeholder:19000:0:99999:7::1:', 'fixtur02:$y$j9T$placeholder:19000:0:99999:7::47482:',
            'fixtur03:$y$j9T$placeholder:19000:0:99999:7::47482:']);
        mkdir($this->tempDir.'/home/fixtur03/www-disabled');
        $script = $this->pmssObservationLibraryFixture('LockedExpiredParkedFixture', 'scripts/lib/user/watchdog.php',
            'function pmssUserMovedUntil($user) { return $user === "fixtur04" ? "2026-01-01" : null; }')
            .'$root = '.var_export($this->tempDir.'/home', true).'; $shadow = '.var_export($shadow, true).'; $out = [];'
            // Locked and expired with the web root in place; an active account; a suspended one with its marker; a moved one; no account.
            .'foreach (["fixtur01", "fixtur02", "fixtur03", "fixtur04", "missing"] as $user) $out[$user] = pmssUserServicesParked($user, $root, $shadow);'
            .'echo json_encode($out);';
        $this->assertSame(['fixtur01' => true, 'fixtur02' => false, 'fixtur03' => true, 'fixtur04' => true, 'missing' => true], $this->pmssRunInlinePhpJson($script));
    }
}
