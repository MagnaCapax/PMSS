<?php
/** Guard size observations in scripts/lib/runtime/values.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';
require_once dirname(__DIR__, 2).'/runtime/values.php';

class RuntimeSizeInputSafetyTest extends TestCase
{
    public function testMiBParserRejectsNonScalarsWithoutConversionOrConsumption(): void
    {
        $object = \pmssTestingStringableValue('1048576');
        $stream = fopen('php://memory', 'w+');
        $this->assertTrue(is_resource($stream));
        fwrite($stream, '1048576');
        rewind($stream);
        // Make otherwise recoverable array conversion warnings fail this boundary check too.
        set_error_handler(static function ($severity, $message, $file, $line): void {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            foreach ([[], [1048576], ['MemoryHigh' => '1M'], [[1048576]],
                new \stdClass(), $object, $stream, stream_context_create()] as $raw) {
                $this->assertSame(null, \pmssParseSizeToMiB($raw));
            }
            $this->assertSame(0, $object->calls);
            $this->assertSame(0, ftell($stream));
        } finally {
            restore_error_handler();
            fclose($stream);
        }
        $this->assertSame(null, \pmssParseSizeToMiB($stream));
    }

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

    /** Reject overflow in both decimal conversion and otherwise-finite unit multiplication. */
    public function testByteParserRejectsNonFiniteMagnitudesInEveryMode(): void
    {
        $overflow = str_repeat('9', 400);
        foreach ([$overflow, $overflow.' KiB', $overflow.'.5 MiB',
            str_repeat('9', 308).' KiB', '1'.str_repeat('0', 300).' EiB',
            " \t".$overflow."\r\n"] as $raw) {
            foreach ([[false, false], [true, false], [false, true], [true, true]] as [$whole, $bare]) {
                $this->assertSame(null, \pmssParseSizeToBytes($raw, $whole, $bare));
            }
        }
        // Decimal fractions and bare suffixes retain their existing option gates.
        $this->assertSame(null, \pmssParseSizeToBytes('1'.str_repeat('0', 300).'.5 EiB'));
        $this->assertSame(null, \pmssParseSizeToBytes(str_repeat('9', 308).'Ki', true, true));
    }

    /** Finite floats remain supported above integer limits and with long zero prefixes. */
    public function testByteParserRetainsLargeFiniteValuesWithoutAnIntegerCap(): void
    {
        foreach ([[false, false], [true, false], [false, true], [true, true]] as [$whole, $bare]) {
            foreach (['1'.str_repeat('0', 300), str_repeat('9', 308), str_repeat('0', 400).'1'] as $raw) {
                $this->assertSame((float) $raw, \pmssParseSizeToBytes($raw, $whole, $bare));
            }
            foreach (['1'.str_repeat('0', 290).' KiB', '1'.str_repeat('0', 280).' EiB'] as $raw) {
                $bytes = \pmssParseSizeToBytes($raw, $whole, $bare);
                $this->assertTrue($bytes !== null && is_finite($bytes) && $bytes > PHP_INT_MAX);
            }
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

    public function testMiBParserRejectsNonFiniteAndFiniteOverflowOnBothPaths(): void
    {
        foreach (['1e400', '-1e400', '1e40', '-1e40', str_repeat('9', 400),
            str_repeat('9', 400).'M', str_repeat('9', 30), str_repeat('9', 30).'G',
            INF, -INF, NAN] as $raw) {
            $this->assertSame(null, \pmssParseSizeToMiB($raw));
        }
    }

    public function testMiBParserChecksExactIntegerBoundsBeforeCasting(): void
    {
        $upper = -(float) PHP_INT_MIN;
        foreach ([$upper, $upper + 4096.0, -$upper - 4096.0] as $mib) {
            // Exact decimal strings avoid PHP's default float-to-string precision loss.
            $bytes = sprintf('%.0f', $mib * 1048576);
            foreach ([$bytes, $bytes.'e0'] as $raw) $this->assertSame(null, \pmssParseSizeToMiB($raw));
            if ($mib > 0) $this->assertSame(null, \pmssParseSizeToMiB(sprintf('%.0f', $mib).'M'));
        }
    }

    public function testMiBParserRetainsRepresentableLargeAndNegativeResults(): void
    {
        $upper = -(float) PHP_INT_MIN;
        foreach ([-$upper, -$upper + 4096.0, $upper - 4096.0] as $mib) {
            $bytes = sprintf('%.0f', $mib * 1048576);
            foreach ([$bytes, $bytes.'e0'] as $raw) $this->assertSame((int) $mib, \pmssParseSizeToMiB($raw));
            if ($mib > 0) $this->assertSame((int) $mib, \pmssParseSizeToMiB(sprintf('%.0f', $mib).'M'));
        }
        // Byte magnitudes above the integer range remain valid when their MiB result fits.
        $this->assertSame((int) ($upper / 1048576), \pmssParseSizeToMiB(sprintf('%.0f', $upper)));
    }
}
