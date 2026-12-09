<?php
/** Verify NUL refusal in scripts/lib/traffic/collection.php without command or filesystem probes. */
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/traffic.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';

final class TrafficParserInputSafetyTest extends TestCase
{
    public function testRuleRejectsCorruptionBeforeColumnNormalization(): void
    {
        $rule = self::GLOBAL_RULE;
        foreach (array_merge(iterator_to_array(\pmssTestingNulInsertions($rule)),
            [" \0".$rule."\t", $rule."\0 ignored", str_replace('0.0.0.0/0', "0.0.0.0/0\0", $rule), "\0"]) as $invalid) {
            $this->assertSame(null, \pmssTrafficParseOutputRule($invalid));
        }
    }

    public function testWholeCaptureRejectsCorruptionInsteadOfKeepingPartialCounters(): void
    {
        $usage = self::LISTING;
        // Corruption in an otherwise ignored row invalidates the observation too.
        foreach (array_merge(iterator_to_array(\pmssTestingNulInsertions($usage)),
            ["ignored\0\n".$usage, $usage."\n MARK \0", str_replace("\n", "\0\n", $usage), "\0"]) as $invalid) {
            $this->assertSame(['traffic' => [], 'local' => [], 'unmatched' => 0],
                \pmssTrafficParseOutputUsage($invalid, ['192.0.2.0/24']));
        }
    }

    public function testValidRuleWhitespaceAndOwnerFieldsKeepTheirValues(): void
    {
        $rule = self::LOCAL_RULE;
        foreach ([$rule, ' '.$rule.' ', "\t".$rule."\r\n", str_replace(' ', "\t", $rule),
            $rule.' extra', str_replace('1001', '0001001', $rule)] as $valid) {
            $this->assertSame(['bytes' => 1048576, 'destination' => '192.0.2.0/24', 'uid' => 1001],
                \pmssTrafficParseOutputRule($valid));
        }
    }

    public function testValidListingsKeepHeaderTotalsBucketsAndDuplicateRules(): void
    {
        $usage = self::LISTING;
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
    private const RULE_PREFIX = '1 1048576 ACCEPT all -- * * 0.0.0.0/0 ';
    private const GLOBAL_RULE = self::RULE_PREFIX.'0.0.0.0/0 owner UID match 1001';
    private const LOCAL_RULE = self::RULE_PREFIX.'192.0.2.0/24 owner UID match 1001';

    /** Include both buckets and a repeated local rule to pin aggregation. */
    private const LISTING = "Chain OUTPUT (policy ACCEPT 5 packets, 77 bytes)\n"
        .self::LOCAL_RULE."\n".self::GLOBAL_RULE."\n".self::LOCAL_RULE;
}
