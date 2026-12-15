<?php
/** Verify raw process-row guards in scripts/lib/rtorrent/processRows.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';
require_once dirname(__DIR__, 2).'/rtorrent/processRows.php';

class RtorrentProcessRowInputSafetyTest extends TestCase
{
    public function testStateRowsRejectNulInEveryPositionBeforeWhitespaceNormalization(): void
    {
        foreach (['17 S', '17 Sl+ futex_wait_queue', " \t0017 D wait_io\r\n"] as $row) {
            // Include edges, identifiers, state flags, wait channels and surrounding whitespace.
            foreach (\pmssTestingNulInsertions($row) as $offset => $corrupt) {
                $this->assertSame(null, \rtorrentProcessStateFromPsLine($corrupt), 'offset '.$offset);
            }
        }
    }

    public function testExecutorRowsRejectMalformedValuesAndContinueToLaterMatches(): void
    {
        $valid = '17 php .rtorrentExecute.php';
        $empty = ['php' => [], 'screen' => [], 'all' => []];
        foreach ($this->malformedRows($valid) as $row) {
            $this->assertSame([$empty, ['php' => [17], 'screen' => [], 'all' => [17]]], [
                \rtorrentProcessExecutorPidsFromPsLines([$row]), \rtorrentProcessExecutorPidsFromPsLines([$row, $valid])]);
        }
    }

    public function testExecutorRowsNeverCollectProcessesThatOnlyNameTheScript(): void
    {
        // The userTransfer main pass carries the file as an --exclude value; none of these runs the executor.
        $mentions = [
            '31 rsync rsync -aHAX --numeric-ids --exclude=/.rtorrentExecute.php --exclude=/www /srv/in/ /home/fixtur01/',
            '32 rsync rsync --exclude /.rtorrentExecute.php /srv/in/ /home/fixtur01/',
            '33 grep grep -r rtorrentExecute.php /home/fixtur01',
            '34 vim vim ./.rtorrentExecute.php',
            '35 sh /bin/sh -c cd ~; sleep 9;./.rtorrentExecute.php',
            '36 php php helper.php --exclude=/.rtorrentExecute.php',
            '37 php php ./.rtorrentExecute.php.bak',
            '38 screen screen -r rtorrentExecute.php-session',
            // The migration receiver's own launch shells carry the whole rsync command line, quoted excludes included.
            "41 unshare unshare -U bash -c sleep 0.02; exec rsync -aHAX --exclude='/.rtorrentExecute.php' /srv/in/ /home/fixtur01/",
            "42 bash bash -c sleep 0.02; exec rsync -aHAX --exclude='/.rtorrentExecute.php' /srv/in/ /home/fixtur01/",
        ];
        $executor = ['17 php ./.rtorrentExecute.php', '11 SCREEN -S rtorrent -fa -d -m ./.rtorrentExecute.php',
            '17 php /home/fixtur01/.rtorrentExecute.php'];
        $empty = ['php' => [], 'screen' => [], 'all' => []];
        $this->assertSame($empty, \rtorrentProcessExecutorPidsFromPsLines($mentions));
        // Between and around real executor rows, only those rows are collected, in encounter order.
        $this->assertSame(['php' => [17, 17], 'screen' => [11], 'all' => [17, 11, 17]],
            \rtorrentProcessExecutorPidsFromPsLines(array_merge(
                array_slice($mentions, 0, 4), [$executor[0]], array_slice($mentions, 4), [$executor[1], $executor[2]])));
    }

    public function testStateListsKeepValidDStateWhenLaterRowsAreMalformed(): void
    {
        $valid = ['pid' => 17, 'stat' => 'D', 'wchan' => 'wait_io'];
        foreach ($this->malformedRows('17 S') as $row) {
            // A corrupt same-PID row must not replace previously observed uninterruptible I/O.
            $this->assertSame([[], [17 => $valid], [17 => $valid]], [\rtorrentProcessStatesFromPsLines([$row]),
                \rtorrentProcessStatesFromPsLines(['17 D wait_io', $row]), \rtorrentProcessStatesFromPsLines([$row, '17 D wait_io'])]);
        }
    }

    public function testValidRowsKeepClassificationDuplicatesAndLastStatePrecedence(): void
    {
        // The bash row only names the script: it is never an executor process and never a signal target.
        $this->assertSame(['php' => [17, 9, 17], 'screen' => [11], 'all' => [17, 9, 11, 17]],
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
        return array_merge([null, false, true, 0, 17, 17.5, INF, NAN, [], [$valid], new \stdClass(),
            \pmssTestingStringableValue($valid),
            \pmssTestingStringableValue('', new \RuntimeException('Unexpected conversion')),
        ], iterator_to_array(\pmssTestingNulInsertions($valid)));
    }
}
