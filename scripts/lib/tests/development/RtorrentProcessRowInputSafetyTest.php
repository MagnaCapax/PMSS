<?php
/** Verify raw process-row guards in scripts/lib/rtorrent/processRows.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/rtorrent/processRows.php';

class RtorrentProcessRowInputSafetyTest extends TestCase
{
    public function testStateRowsRejectNulInEveryPositionBeforeWhitespaceNormalization(): void
    {
        foreach (['17 S', '17 Sl+ futex_wait_queue', " \t0017 D wait_io\r\n"] as $row) {
            // Include edges, identifiers, state flags, wait channels and surrounding whitespace.
            for ($offset = 0; $offset <= strlen($row); ++$offset) {
                $corrupt = substr($row, 0, $offset)."\0".substr($row, $offset);
                $this->assertSame(null, \rtorrentProcessStateFromPsLine($corrupt), 'offset '.$offset);
            }
        }
    }

    public function testExecutorRowsRejectMalformedValuesAndContinueToLaterMatches(): void
    {
        $valid = '17 php .rtorrentExecute.php';
        $empty = ['php' => [], 'screen' => [], 'all' => []];
        foreach ($this->malformedRows($valid) as $row) {
            $this->assertSame($empty, \rtorrentProcessExecutorPidsFromPsLines([$row]));
            $this->assertSame(['php' => [17], 'screen' => [], 'all' => [17]],
                \rtorrentProcessExecutorPidsFromPsLines([$row, $valid]));
        }
    }

    public function testStateListsKeepValidDStateWhenLaterRowsAreMalformed(): void
    {
        $valid = ['pid' => 17, 'stat' => 'D', 'wchan' => 'wait_io'];
        foreach ($this->malformedRows('17 S') as $row) {
            $this->assertSame([], \rtorrentProcessStatesFromPsLines([$row]));
            // A corrupt same-PID row must not replace previously observed uninterruptible I/O.
            $this->assertSame([17 => $valid], \rtorrentProcessStatesFromPsLines(['17 D wait_io', $row]));
            $this->assertSame([17 => $valid], \rtorrentProcessStatesFromPsLines([$row, '17 D wait_io']));
        }
    }

    public function testValidRowsKeepClassificationDuplicatesAndLastStatePrecedence(): void
    {
        $this->assertSame(['php' => [17, 9, 17], 'screen' => [11], 'all' => [17, 9, 11, 12, 17]],
            \rtorrentProcessExecutorPidsFromPsLines([
                " \t0017 PHP-CGI .rtorrentExecute.php extra\r\n", '9 .rtorrentexecute rtorrentExecute.php',
                '11 SCREEN rtorrentExecute.php', '12 bash rtorrentExecute.php',
                '17 php rtorrentExecute.php', '', '  ', '# heading', '19 php unrelated.php',
            ]));
        $this->assertSame([
            17 => ['pid' => 17, 'stat' => 'Sl+', 'wchan' => ''],
            9 => ['pid' => 9, 'stat' => 'D', 'wchan' => 'wait_io'],
            PHP_INT_MAX => ['pid' => PHP_INT_MAX, 'stat' => 'R', 'wchan' => '0'],
        ], \rtorrentProcessStatesFromPsLines([
            '17 D old_wait', " \t9 D wait_io\r\n", '0017 Sl+', PHP_INT_MAX.' R 0',
        ]));
        $this->assertSame(['pid' => 17, 'stat' => 'S', 'wchan' => ''],
            \rtorrentProcessStateFromPsLine(" \t0017 S\r\n"));
    }

    /** Supply malformed boundary values, including objects whose conversions must never run. */
    private function malformedRows(string $valid): array
    {
        $rows = [null, false, true, 0, 17, 17.5, INF, NAN, [], [$valid], new \stdClass(),
            new class($valid) {
                private $row;
                public function __construct(string $row) { $this->row = $row; }
                public function __toString(): string { return $this->row; }
            },
            new class {
                public function __toString(): string { throw new \RuntimeException('Unexpected conversion'); }
            },
        ];
        for ($offset = 0; $offset <= strlen($valid); ++$offset) {
            $rows[] = substr($valid, 0, $offset)."\0".substr($valid, $offset);
        }
        return $rows;
    }
}
