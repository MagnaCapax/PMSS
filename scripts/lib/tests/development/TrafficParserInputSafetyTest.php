<?php
/** Verify NUL refusal in scripts/lib/traffic/collection.php without command or filesystem probes. */
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/traffic.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';

final class TrafficParserInputSafetyTest extends TestCase
{
    public function testRuleRejectsCorruptionBeforeColumnNormalization(): void
    {
        $rule = $this->rule('0.0.0.0/0');
        foreach (array_merge(iterator_to_array(\pmssTestingNulInsertions($rule)),
            [" \0".$rule."\t", $rule."\0 ignored", str_replace('0.0.0.0/0', "0.0.0.0/0\0", $rule), "\0"]) as $invalid) {
            $this->assertSame(null, \pmssTrafficParseOutputRule($invalid));
        }
    }

    public function testWholeCaptureRejectsCorruptionInsteadOfKeepingPartialCounters(): void
    {
        $usage = $this->listing();
        // Corruption in an otherwise ignored row invalidates the observation too.
        foreach (array_merge(iterator_to_array(\pmssTestingNulInsertions($usage)),
            ["ignored\0\n".$usage, $usage."\n MARK \0", str_replace("\n", "\0\n", $usage), "\0"]) as $invalid) {
            $this->assertSame(['traffic' => [], 'local' => [], 'unmatched' => 0],
                \pmssTrafficParseOutputUsage($invalid, ['192.0.2.0/24']));
        }
    }

    public function testValidRuleWhitespaceAndOwnerFieldsKeepTheirValues(): void
    {
        $rule = $this->rule('192.0.2.0/24');
        foreach ([$rule, ' '.$rule.' ', "\t".$rule."\r\n", str_replace(' ', "\t", $rule),
            $rule.' extra', str_replace('1001', '0001001', $rule)] as $valid) {
            $this->assertSame(['bytes' => 1048576, 'destination' => '192.0.2.0/24', 'uid' => 1001],
                \pmssTrafficParseOutputRule($valid));
        }
    }

    public function testValidListingsKeepHeaderTotalsBucketsAndDuplicateRules(): void
    {
        $usage = $this->listing();
        foreach ([$usage, "\n".$usage."\n", str_replace("\n", "\r\n", $usage),
            " \t".str_replace("\n", "\n \t", $usage)." \t", $usage."\nignored", $usage."\n MARK ignored"] as $valid) {
            $this->assertSame(['traffic' => [1001 => 1048576], 'local' => [1001 => 2097152], 'unmatched' => 77],
                \pmssTrafficParseOutputUsage($valid, ['192.0.2.0/24', '192.0.2.0/24', false]));
        }
    }

    public function testEmptyAndUnrecognizedTextKeepTheirExistingFallbacks(): void
    {
        foreach (['', ' ', "\t\r\n", 'unrecognized', ' MARK ignored'] as $text) {
            $this->assertSame(null, \pmssTrafficParseOutputRule($text));
            $this->assertSame(['traffic' => [], 'local' => [], 'unmatched' => 0],
                \pmssTrafficParseOutputUsage($text, []));
        }
    }

    /** Keep fixture traffic within documentation address space. */
    private function rule(string $destination): string
    {
        return '1 1048576 ACCEPT all -- * * 0.0.0.0/0 '.$destination.' owner UID match 1001';
    }

    /** Include both buckets and a repeated local rule to pin aggregation. */
    private function listing(): string
    {
        return "Chain OUTPUT (policy ACCEPT 5 packets, 77 bytes)\n"
            .$this->rule('192.0.2.0/24')."\n".$this->rule('0.0.0.0/0')."\n".$this->rule('192.0.2.0/24');
    }
}
