<?php
/** Verify mdadm counter reads reject corrupt bytes before normalization. */
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/mdadmCheckarray.php';

class MdadmCheckarrayCounterInputSafetyTest extends TestCase
{
    /** @var string */
    private $fixtureRoot;

    protected function pmssTempDirFixtureArguments(): array
    {
        return ['fixtureRoot', 'pmss-mdadm-counter-input-', 0700];
    }

    public function testIntegerReadsRejectNulWithoutChangingValidValues(): void
    {
        // Exercise the shared reader used by minimum-days settings and last-start state.
        $path = $this->fixtureRoot.'/integer';
        foreach (["\0", "\0".'0', "0\0", "\0"."365\0", "3\0".'65',
            "365\0ignored", " \0"."365\r\n"] as $raw) {
            $this->pmssWriteFile($path, $raw);
            $this->pmssAssertNoPhpWarnings(function () use ($path): void {
                $this->assertSame(null, \pmssMdadmCheckarrayReadInteger($path));
            });
            $this->assertSame($raw, file_get_contents($path));
        }
        foreach ([['0', 0], ['000365', 365], [" \t365\r\n", 365],
            [(string) PHP_INT_MAX, PHP_INT_MAX], ['', null], ['365 days', null],
            [(string) PHP_INT_MAX.'0', null]] as [$raw, $expected]) {
            $this->pmssWriteFile($path, $raw);
            $this->assertSame($expected, \pmssMdadmCheckarrayReadInteger($path));
        }
    }

    public function testCorruptSysfsCountersRetainMdstatFallback(): void
    {
        $root = $this->fixtureRoot.'/sys/block';
        $path = $root.'/md0/md/degraded';
        foreach (["\0", "\0".'0', "0\0", "\0"."0\0", "0\0ignored", " \t0\0\r\n", "\0".'1', "1\0"] as $raw) {
            $this->pmssWriteFile($path, $raw, 0700);
            foreach (['[2/2] [UU]' => false, '[2/1] [U_]' => true, '' => null] as $detail => $expected) {
                $this->pmssAssertNoPhpWarnings(function () use ($root, $detail, $expected): void {
                    $this->assertSame($expected, \pmssMdadmCheckarrayEntryDegradedState(
                        ['array' => 'md0', 'detail' => $detail], $root
                    ));
                });
            }
            $this->assertSame($raw, file_get_contents($path));
        }
        // Usable sysfs counters still take precedence over contradictory mdstat data.
        foreach ([['0', false], [" \t000\r\n", false], ['1', true], [" 002\n", true]] as [$raw, $expected]) {
            $this->pmssWriteFile($path, $raw, 0700);
            $this->assertSame($expected, \pmssMdadmCheckarrayEntryDegradedState(
                ['array' => 'md0', 'detail' => $expected ? '[2/2] [UU]' : '[2/1] [U_]'], $root
            ));
        }
    }

    public function testCorruptSysfsZeroCannotSelectDegradedOrUnknownArraysForChecks(): void
    {
        // Only private mdstat/sysfs fixtures are read; no checkarray process is launched.
        $mdstat = $this->pmssWriteRelativeFile($this->fixtureRoot, 'mdstat',
            "md0 : active raid1 sda1[0] [2/1] [U_]\n".
            "md1 : active raid1 sdb1[0]\nmd2 : active raid1 [2/2] [UU]\n", 0700);
        $root = $this->fixtureRoot.'/sys/block';
        foreach (["\0".'0', "0\0", "\0"."0\0", " \t0\0\r\n", "\0"] as $raw) {
            foreach (['md0', 'md1'] as $array) {
                $this->pmssWriteRelativeFile($root, $array.'/md/degraded', $raw, 0700);
            }
            $this->assertSame([
                'fallback_all' => false, 'reason' => '', 'healthy' => ['md2'],
                'degraded' => ['md0'], 'unknown' => ['md1'],
            ], \pmssMdadmCheckarrayPlan($mdstat, $root));
        }
    }
}
