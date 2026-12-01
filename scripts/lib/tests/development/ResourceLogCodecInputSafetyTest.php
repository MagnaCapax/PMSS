<?php
/** Verify resource-record input guards without filesystem or account operations. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/resources/logCodec.php';

class ResourceLogCodecInputSafetyTest extends TestCase
{
    /** Containers must never warn, invoke conversion hooks or consume caller-owned streams. */
    public function testNonScalarInputsFailWithoutConversion(): void
    {
        $stringable = new class {
            public $calls = 0;
            public function __toString(): string
            {
                ++$this->calls;
                throw new \RuntimeException('Unexpected resource-record conversion');
            }
        };
        $stream = fopen('php://memory', 'w+');
        fwrite($stream, '2026-01-02 03:04:05 1 2 3 4 5');
        rewind($stream);
        $closed = fopen('php://memory', 'w+');
        fclose($closed);
        try {
            foreach ([[], ['2026-01-02 03:04:05 1 2 3 4 5'], new \stdClass(), $stringable, $stream, $closed] as $input) {
                $this->pmssAssertNoPhpWarnings(function () use ($input): void {
                    $this->assertSame(false, \pmssResourceLogLineParse($input));
                });
            }
            $this->assertSame(0, $stringable->calls);
            $this->assertTrue(is_resource($stream));
            $this->assertSame(0, ftell($stream));
        } finally {
            fclose($stream);
        }
    }

    /** Reject corruption at every byte position, including trimmed ends and ignored fields. */
    public function testNulBytesCannotBeHiddenByNormalizationOrExtensions(): void
    {
        foreach (['1 2 3 4 5', '1 2 3 4 5 ignored', '1 2 3 4 5 6 7',
            '1 2 3 4 5 6 7 8 9', '1 2 3 4 5 6 7 8 9 ignored'] as $payload) {
            $line = "\t2026-01-02 03:04:05 ".$payload."\r\n";
            for ($offset = 0; $offset <= strlen($line); ++$offset) {
                $corrupt = substr($line, 0, $offset)."\0".substr($line, $offset);
                $this->pmssAssertNoPhpWarnings(function () use ($corrupt): void {
                    $this->assertSame(false, \pmssResourceLogLineParse($corrupt));
                });
            }
        }
    }

    /** Historical schemas retain their field order, float values and default operation counts. */
    public function testValidLayoutsKeepWhitespaceAndIgnoredExtensions(): void
    {
        $stamp = '2026-01-02 03:04:05';
        $legacy = ['timestamp' => strtotime($stamp), 'io_read' => 1.0, 'io_write' => 2.0,
            'io_read_ops' => 0.0, 'io_write_ops' => 0.0, 'cpu' => 3.0, 'memory' => 4.0, 'tasks' => 5.0];
        $current = array_replace($legacy, ['io_read_ops' => 3.0, 'io_write_ops' => 4.0,
            'cpu' => 5.0, 'memory' => 6.0, 'tasks' => 7.0]);
        foreach ([['0001 2 3 4 5', $legacy], ['0001 2 3 4 5 ignored', $legacy],
            ['0001 2 3 4 5 6 7', $current],
            ['0001 2 3 4 5 6 7 8 9', $current + ['memory_anon' => 8.0, 'memory_file' => 9.0]],
            ['0001 2 3 4 5 6 7 8 9 ignored', $current + ['memory_anon' => 8.0, 'memory_file' => 9.0]],
        ] as [$payload, $expected]) {
            foreach (['', ' ', "\t", "\r\n", "\x0B"] as $whitespace) {
                $this->assertSame($expected, \pmssResourceLogLineParse($whitespace.$stamp.' '.$payload.$whitespace));
            }
        }
    }

    /** Existing scalar conversion still reaches the ordinary invalid-record fallback. */
    public function testNonRecordScalarsRemainQuietParseFailures(): void
    {
        foreach ([null, false, true, 0, 1, -1, 1.5, INF, NAN, '', '0', 'invalid'] as $input) {
            $this->pmssAssertNoPhpWarnings(function () use ($input): void {
                $this->assertSame(false, \pmssResourceLogLineParse($input));
            });
        }
    }
}
