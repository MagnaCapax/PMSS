<?php
/** Characterize scripts/lib/traffic/collection.php through the legacy traffic.php include. */
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/traffic.php';

final class TrafficCollectionCharacterizationTest extends TestCase
{
    public function testCollectionPreservesCommandsBytesAndFailurePrecedence(): void
    {
        foreach ([
            [[], 4, 0, null, ['Failed to list iptables OUTPUT counters before reset (rc=4).']],
            [[], 0, 0, null, ['iptables OUTPUT counter listing returned no usable rows; counters were not reset.']],
            [['only MARK rule'], 0, 0, null, ['iptables OUTPUT counter listing returned no usable rows; counters were not reset.']],
            [[' ', ''], 0, 0, null, ['iptables OUTPUT counter listing returned no usable rows; counters were not reset.']],
            [['header', ' MARK removed', 'row', ''], 0, 0, "header\nrow\n", []],
            [['header', 0, false, 'row'], 0, 3, "header\n0\n\nrow", ['Failed to zero iptables OUTPUT counters after collection (rc=3).']],
            [['header', null, true, 1.5, 'row'], 0, 0, "header\n\n1\n1.5\nrow", []],
        ] as [$rows, $listRc, $resetRc, $expected, $warnings]) {
            $commands = $messages = [];
            $result = \pmssTrafficCollectOutputUsage(
                static function (string $command, array &$output, int &$rc) use ($rows, $listRc, $resetRc, &$commands): void {
                    $commands[] = $command;
                    $output = count($commands) === 1 ? $rows : ['reset output is ignored'];
                    $rc = count($commands) === 1 ? $listRc : $resetRc;
                },
                static function (string $message) use (&$messages): void { $messages[] = $message; }
            );
            $this->assertSame([$expected, $warnings], [$result, $messages]);
            $this->assertSame($expected === null ? ['/sbin/iptables -nvx -L OUTPUT']
                : ['/sbin/iptables -nvx -L OUTPUT', '/sbin/iptables -Z OUTPUT'], $commands);
        }
    }

    public function testCorruptCapturesCannotAuthorizeCounterReset(): void
    {
        $object = new class {
            public function __toString(): string { throw new \RuntimeException('Corrupt rows must not be coerced'); }
        };
        foreach ([
            ["\0header"], ["header\0"], ["hea\0der"], ['header', "\0"],
            ['header', " MARK corrupt\0"], ['header', []], ['header', ['row']],
            ['header', $object], ['header', new \stdClass()], null, false, 'header',
        ] as $rows) {
            foreach ([0, 4] as $listRc) {
                $commands = $messages = [];
                $result = \pmssTrafficCollectOutputUsage(
                    // Leave the reference untyped to simulate a malformed capture container too.
                    static function (string $command, &$output, int &$rc) use ($rows, $listRc, &$commands): void {
                        $commands[] = $command;
                        $output = $rows;
                        $rc = $listRc;
                    },
                    static function (string $message) use (&$messages): void { $messages[] = $message; }
                );
                $this->assertSame(null, $result);
                $this->assertSame(['/sbin/iptables -nvx -L OUTPUT'], $commands);
                $this->assertSame([$listRc === 0
                    ? 'iptables OUTPUT counter listing returned no usable rows; counters were not reset.'
                    : 'Failed to list iptables OUTPUT counters before reset (rc=4).'], $messages);
            }
        }
    }

    public function testAcquisitionFaultsPropagateWithoutFurtherCommands(): void
    {
        foreach ([1, 2] as $throwAt) {
            $commands = [];
            $fault = new \RuntimeException('fixture acquisition fault');
            try {
                \pmssTrafficCollectOutputUsage(static function (string $command, array &$output, int &$rc) use ($throwAt, $fault, &$commands): void {
                    $commands[] = $command;
                    if (count($commands) === $throwAt) throw $fault;
                    $output = ['header'];
                    $rc = 0;
                });
                $this->assertTrue(false, 'Expected acquisition fault');
            } catch (\RuntimeException $error) {
                $this->assertSame($fault, $error);
            }
            $this->assertSame($throwAt, count($commands));
        }
    }

    public function testRuleDecoderRetainsOwnerAndCounterGuards(): void
    {
        $rule = '1 1048576 ACCEPT all -- * * 0.0.0.0/0 192.0.2.0/24 owner UID match 1001';
        $this->assertSame(['bytes' => 1048576, 'destination' => '192.0.2.0/24', 'uid' => 1001], \pmssTrafficParseOutputRule($rule));
        foreach (['', 'short', str_replace('1048576', 'bad', $rule), str_replace('ACCEPT', 'MARK', $rule),
            str_replace('UID match', 'GID match', $rule), str_replace('1001', 'bad', $rule)] as $invalid) {
            $this->assertSame(null, \pmssTrafficParseOutputRule($invalid));
        }
        $external = str_replace('192.0.2.0/24', '0.0.0.0/0', $rule);
        $usage = "Chain OUTPUT (policy ACCEPT 5 packets, 77 bytes)\n".$rule."\n".$external."\n".$rule."\ninvalid";
        $this->assertSame(['traffic' => [1001 => 1048576], 'local' => [1001 => 2097152], 'unmatched' => 77],
            \pmssTrafficParseOutputUsage($usage, ['192.0.2.0/24', '192.0.2.0/24', false]));
    }
}
