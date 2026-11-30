<?php
/** Verify resource metering list-entry guards without account lookups or filesystem writes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/resources/log.php';

class ResourceManagedUserInputSafetyTest extends TestCase
{
    /** Malformed entries cannot interrupt valid neighbours or trigger object conversion. */
    public function testNonScalarEntriesNeverReachTheResolver(): void
    {
        $stringable = new class {
            public $calls = 0;
            public function __toString(): string
            {
                ++$this->calls;
                return 'fixtur03';
            }
        };
        $stream = fopen('php://memory', 'w+');
        $closed = fopen('php://memory', 'w+');
        fclose($closed);
        try {
            foreach ([[], ['fixtur03'], new \stdClass(), $stringable, $stream, $closed] as $entry) {
                $resolved = [];
                $this->pmssAssertNoPhpWarnings(function () use ($entry, &$resolved): void {
                    $this->assertSame(['fixtur01' => 1001, 'fixtur02' => 1002], \pmssResourceLogManagedUserUids(
                        [],
                        static function () use ($entry): array { return ['fixtur01', $entry, 'fixtur02']; },
                        static function (string $user) use (&$resolved): int {
                            $resolved[] = $user;
                            return $user === 'fixtur01' ? 1001 : 1002;
                        }
                    ));
                });
                $this->assertSame(['fixtur01', 'fixtur02'], $resolved);
            }
            $this->assertSame(0, $stringable->calls);
            $this->assertTrue(is_resource($stream));
        } finally {
            fclose($stream);
        }
    }

    /** Scalar inputs still use the existing string conversion and username policy. */
    public function testScalarEntriesRetainValidationOrderAndAdditionalUsers(): void
    {
        $entries = [null, false, true, 0, 1, 1234, 1.5, '', 'Fixtur01', '../etc',
            "fixtur01\0", 'fixtur01', 'www-data', 'fixtur02', 'fixtur01'];
        $expected = $resolved = [];
        foreach ($entries as $entry) {
            $user = (string) $entry;
            if (\pmssResourceUserIsValid($user)) $expected[] = $user;
        }
        $additionalSeen = null;
        $result = \pmssResourceLogManagedUserUids(
            ['www-data'],
            static function (array $additional) use ($entries, &$additionalSeen): array {
                $additionalSeen = $additional;
                return $entries;
            },
            static function (string $user) use (&$resolved): int { $resolved[] = $user; return 1001; }
        );
        $this->assertSame(['www-data'], $additionalSeen);
        $this->assertSame($expected, $resolved);
        $this->assertSame(array_fill_keys($expected, 1001), $result);
    }

    /** Resolver output remains a separate boundary requiring a positive integer. */
    public function testResolverResultsRetainStrictPositiveIntegerFiltering(): void
    {
        foreach ([null, false, true, 0, -1, '1001', 1001.0, [], new \stdClass(), 1001, PHP_INT_MAX] as $uid) {
            $this->assertSame(is_int($uid) && $uid > 0 ? ['fixtur01' => $uid] : [],
                \pmssResourceLogManagedUserUids(
                    [],
                    static function (): array { return ['fixtur01']; },
                    static function () use ($uid) { return $uid; }
                ));
        }
    }
}
