<?php
/** Guard size observations in scripts/lib/runtime/values.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/runtime/values.php';

class RuntimeSizeInputSafetyTest extends TestCase
{
    public function testByteParserRejectsNulBeforeWhitespaceNormalizationInEveryMode(): void
    {
        foreach (["\0".'1024', "1024\0", "10\0".'24', " \t\0"."1024\r\n",
            "1024\0 \t\r\n", "1\0 KiB", "1 KiB\0", "\0"] as $raw) {
            foreach ([[false, false], [true, false], [false, true], [true, true]] as [$whole, $bare]) {
                $this->assertSame(null, \pmssParseSizeToBytes($raw, $whole, $bare));
            }
        }
    }

    public function testByteParserKeepsUnitsWhitespaceAndOptionPolicy(): void
    {
        foreach ([
            ['0', false, false, 0.0], ['00012', false, false, 12.0],
            [" \t1024\r\n", false, false, 1024.0], ['1.5 MiB', false, false, 1572864.0],
            ['2 kb', false, false, 2048.0], ['1 EiB', false, false, 1152921504606846976.0],
            ['1G', true, true, 1073741824.0], ['1Ki', false, true, 1024.0],
            ['1.5M', false, true, 1572864.0], ['1.5M', true, true, null],
            ['1Ki', false, false, null], ['', false, false, null],
            ['-1', false, false, null], ['1e3', false, false, null], ['bad', true, true, null],
        ] as [$raw, $whole, $bare, $expected]) {
            $this->assertSame($expected, \pmssParseSizeToBytes($raw, $whole, $bare));
        }
    }

    public function testMiBParserRejectsNulBeforeEitherNumericConversionPath(): void
    {
        // Cover both suffix parsing and the permissive numeric fallback before trim.
        foreach (['500M', '524288000', '5e8', '-1048576'] as $value) {
            foreach (["\0".$value, $value."\0", substr($value, 0, 1)."\0".substr($value, 1),
                " \t\0".$value."\r\n", $value."\0 \t\r\n", $value."\0suffix"] as $raw) {
                $this->assertSame(null, \pmssParseSizeToMiB($raw));
            }
        }
        $this->assertSame(null, \pmssParseSizeToMiB("\0"));
    }

    public function testMiBParserKeepsLegacySentinelsScalarsAndRounding(): void
    {
        foreach ([
            ['524288000', 500], [524288000, 500], [524288000.0, 500],
            ['500M', 500], ['1024K', 1], [" \t500M\r\n", 500], ['1g', 1024],
            ['0.5M', 1], ['524288', 1], ['524287', 0], ['000', 0], ['0M', 0],
            ['1e6', 1], ['-1048576', -1], [true, 0], [false, null], [null, null],
            ['', null], [' ', null], ['0', null], ['infinity', null],
            ['bad', null], ['1.2.3M', null], ['1MiB', null],
        ] as [$raw, $expected]) {
            $this->assertSame($expected, \pmssParseSizeToMiB($raw));
        }
    }
}
