<?php
/** Verify representable decimal observations in scripts/lib/traffic/collection.php without I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/traffic.php';

final class TrafficParserIntegerSafetyTest extends TestCase
{
    public function testOversizedRuleFieldsCannotBecomeSaturatedCountersOrAccountKeys(): void
    {
        foreach ($this->oversizedDecimals() as $value) {
            foreach ([[$value, '1001'], ['7', $value], [$value, $value]] as [$bytes, $uid]) {
                $this->assertSame(null, \pmssTrafficParseOutputRule($this->rule($bytes, $uid)));
                // Invalid fields cannot create an account key in either destination bucket.
                foreach (['0.0.0.0/0', '192.0.2.0/24'] as $destination) {
                    $this->assertSame(['traffic' => [], 'local' => [], 'unmatched' => 0],
                        \pmssTrafficParseOutputUsage($this->rule($bytes, $uid, $destination), ['192.0.2.0/24']));
                }
            }
        }
    }

    public function testRepresentableRuleFieldsRetainZeroLeadingZeroesLimitsAndFieldOrder(): void
    {
        foreach (['0', '000', '1', '0001001', (string) (PHP_INT_MAX - 1),
            (string) PHP_INT_MAX, '000'.(string) PHP_INT_MAX] as $value) {
            $this->assertSame(['bytes' => (int) $value, 'destination' => '0.0.0.0/0', 'uid' => (int) $value],
                \pmssTrafficParseOutputRule($this->rule($value, $value)));
        }
    }

    public function testNondigitRuleFieldsRemainInvalid(): void
    {
        foreach (['-1', '+1', '1.0', '1e3', '1suffix', '0x10', ''] as $value) {
            $this->assertSame(null, \pmssTrafficParseOutputRule($this->rule($value, '1001')));
            $this->assertSame(null, \pmssTrafficParseOutputRule($this->rule('7', $value)));
        }
    }

    public function testOversizedHeadersKeepTheExistingUnrecognizedHeaderFallback(): void
    {
        foreach ($this->oversizedDecimals() as $value) {
            $this->assertSame(['traffic' => [], 'local' => [], 'unmatched' => 0],
                \pmssTrafficParseOutputUsage($this->header($value), []));
            // A malformed duplicate must not replace an earlier usable header or neighboring rules.
            $usage = $this->header('77')."\n".$this->rule('7', '1001')."\n".$this->header($value);
            $this->assertSame(['traffic' => [1001 => 7], 'local' => [], 'unmatched' => 77],
                \pmssTrafficParseOutputUsage($usage, []));
        }
    }

    public function testRepresentableHeadersKeepTheirValuesAndLastUsableHeaderPrecedence(): void
    {
        foreach (['0', '000', '1', '00077', (string) (PHP_INT_MAX - 1),
            (string) PHP_INT_MAX, '000'.(string) PHP_INT_MAX] as $value) {
            $this->assertSame(['traffic' => [], 'local' => [], 'unmatched' => (int) $value],
                \pmssTrafficParseOutputUsage($this->header('42')."\n".$this->header($value), []));
        }
    }

    public function testMalformedNeighborsDoNotChangeValidBucketSelectionOrAggregation(): void
    {
        $oversized = (string) PHP_INT_MAX.'0';
        $usage = implode("\n", [$this->header('00077'), $this->rule('5', '0001001'),
            $this->rule($oversized, '1001'), $this->rule('7', $oversized), $this->rule('7', '1001'),
            $this->rule('11', '1001', '192.0.2.0/24'), $this->rule('13', '1001', '192.0.2.0/24'),
            $this->rule('17', '1001', '198.51.100.0/24')]);
        $this->assertSame(['traffic' => [1001 => 12], 'local' => [1001 => 24], 'unmatched' => 77],
            \pmssTrafficParseOutputUsage($usage, ['192.0.2.0/24', '192.0.2.0/24', false]));
    }

    /** Derive the first unrepresentable positive integer without overflowing an integer or float. */
    private function oversizedDecimals(): array
    {
        $aboveMaximum = substr((string) PHP_INT_MIN, 1);
        return [$aboveMaximum, '000'.$aboveMaximum, (string) PHP_INT_MAX.'0',
            '1'.str_repeat('0', strlen((string) PHP_INT_MAX)), str_repeat('9', 400)];
    }

    /** Keep raw byte and UID tokens independent so each narrowing boundary is exercised. */
    private function rule(string $bytes, string $uid, string $destination = '0.0.0.0/0'): string
    {
        return '1 '.$bytes.' ACCEPT all -- * * 0.0.0.0/0 '.$destination.' owner UID match '.$uid;
    }

    /** Preserve the actual iptables header grammar while varying only the byte observation. */
    private function header(string $bytes): string
    {
        return 'Chain OUTPUT (policy ACCEPT 5 packets, '.$bytes.' bytes)';
    }
}
