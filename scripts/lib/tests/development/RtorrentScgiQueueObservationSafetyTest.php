<?php
/** Verify queue observation guards in scripts/lib/rtorrent/scgi/queue.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/rtorrent/scgi/queue.php';

class RtorrentScgiQueueObservationSafetyTest extends TestCase
{
    public function testNonStringRowsAreIgnoredWithoutRunningConversionHooks(): void
    {
        $path = '/fixture/scgi.socket';
        $valid = 'u_str LISTEN 1 2 '.$path.' 17 * 0';
        $rows = [null, false, true, 0, 17, 17.5, INF, NAN, [], [$valid], new \stdClass(),
            new class {
                public function __toString(): string { return 'u_str LISTEN 2 2 /fixture/scgi.socket 17 * 0'; }
            },
            new class {
                public function __toString(): string { throw new \RuntimeException('Unexpected conversion'); }
            },
        ];
        foreach ($rows as $row) {
            $this->assertSame(null, \rtorrentScgiSocketQueueSnapshotFromLines([$row], $path));
            // Invalid observations cannot hide a later valid listener.
            $this->assertSame(['recvQ' => 1, 'sendQ' => 2],
                \rtorrentScgiSocketQueueSnapshotFromLines([$row, $valid], $path));
        }
    }

    public function testOnlyTheLocalAddressColumnCanIdentifyTheListener(): void
    {
        $path = '/fixture/scgi.socket';
        $valid = 'u_str LISTEN 1 2 '.$path.' 17 * 0';
        foreach ([
            $path.' LISTEN 2 2 /fixture/other.socket 17 * 0',
            'u_str LISTEN 2 2 /fixture/other.socket '.$path.' * 0',
            'u_str LISTEN 2 2 /fixture/other.socket 17 '.$path.' 0',
            'u_str LISTEN 2 2 /fixture/other.socket 17 * '.$path,
            'u_str LISTEN 2 2 /fixture/other.socket 17 * 0 '.$path,
            'u_str LISTEN 2 2 '.$path.'.backup 17 * 0',
        ] as $row) {
            $this->assertSame(null, \rtorrentScgiSocketQueueSnapshotFromLines([$row], $path), $row);
            $this->assertSame(['recvQ' => 1, 'sendQ' => 2],
                \rtorrentScgiSocketQueueSnapshotFromLines([$row, $valid], $path), $row);
        }
    }

    public function testMalformedCounterFieldsCannotCertifySaturation(): void
    {
        foreach ([[], ['recvQ' => 1], ['sendQ' => 1]] as $snapshot) {
            $this->assertSame(false, \rtorrentScgiSocketQueueSaturated($snapshot));
        }
        // The decoder returns native integers; every other type is unavailable evidence.
        foreach ([null, false, true, -1, 1.0, 1.5, INF, NAN, '', '1', '01', '1tail',
            '+1', '-1', '1e2', PHP_INT_MAX.'0', "\0001", "1\0", [], [1], new \stdClass(),
        ] as $value) {
            foreach (['recvQ', 'sendQ'] as $field) {
                $snapshot = ['recvQ' => 1, 'sendQ' => 1];
                $snapshot[$field] = $value;
                $this->assertSame(false, \rtorrentScgiSocketQueueSaturated($snapshot), $field);
            }
        }
    }

    public function testDecodedCountersKeepZeroLeadingZerosBoundsAndSaturationThresholds(): void
    {
        $path = '/fixture/scgi.socket';
        $max = (string) PHP_INT_MAX;
        foreach ([
            ['0', '0', 0, 0, false], ['0', '1', 0, 1, false], ['1', '0', 1, 0, false],
            ['0001', '0001', 1, 1, true], ['0002', '0001', 2, 1, true], ['1', '2', 1, 2, false],
            [$max, $max, PHP_INT_MAX, PHP_INT_MAX, true],
            [(string) (PHP_INT_MAX - 1), $max, PHP_INT_MAX - 1, PHP_INT_MAX, false],
        ] as [$recvRaw, $sendRaw, $recvQ, $sendQ, $saturated]) {
            // Retain ordinary whitespace normalization and the first valid match.
            $row = " \tu_str LISTEN\t".$recvRaw.' '.$sendRaw.' '.$path." 17 * 0\r\n";
            $snapshot = \rtorrentScgiSocketQueueSnapshotFromLines([$row, 'u_str LISTEN 9 9 '.$path], $path);
            $this->assertSame(['recvQ' => $recvQ, 'sendQ' => $sendQ], $snapshot);
            $this->assertSame($saturated, \rtorrentScgiSocketQueueSaturated($snapshot));
        }
    }
}
