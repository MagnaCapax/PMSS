<?php
/** Verify malformed progress after committed bytes in runtime/filesystemStream.php and pmssSupport/localFilesystem.php. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/TextContainerTestCase.php';

final class RuntimeStreamWriteEvidenceSafetyTest extends InputObservationTestCase
{
    /** Even a physically complete buffer cannot turn unknown or impossible progress into success. */
    public function testMalformedProgressAfterCommittedBytesStopsWithoutRetryOrCleanup(): void
    {
        $this->assertWritersSame($this->expectedRows(18), <<<'PHP'
$values = [null, false, true, 0, -1, PHP_INT_MIN, PHP_INT_MAX, 0.0, 1.0, 1.5,
    INF, NAN, '', '0', '1', '3', 4, '4'];
PHP
            .$this->scenario().'echo json_encode($rows);');
    }

    /** Borrowed return values stay untouched even when the destination retires after committing bytes. */
    public function testContainerProgressAfterCommittedBytesPreservesBorrowedInputs(): void
    {
        $this->assertWritersSame([[$this->expectedRows(9), 0], true, false, 0, 0, 0],
            TextContainerTestCase::pmssTextContainerSource('1', <<<'PHP'
    \fwrite($stream, 'borrowed input'); \rewind($stream);
    $values = array_values($containers);
PHP
                .$this->scenario().'return [$rows, ftell($stream)];', ['$writer']));
    }

    /** Expected refusal, suffixes, physical bytes and ownership come from the three-byte request. */
    private function expectedRows(int $values): array
    {
        $rows = [];
        for ($index = 0; $index < $values; ++$index) foreach ([0, 1, 2] as $offset) {
            foreach ([false, true] as $retire) {
                $events = [];
                for ($step = 0; $step <= $offset; ++$step) $events[] = ['write', substr("a\0b", $step)];
                if ($retire) $events[] = 'retire';
                $bytes = substr("a\0b", 0, $offset + 1);
                array_push($rows, ...array_fill(0, 3, [
                    [false, true, $events, !$retire, $bytes, [99]],
                    [true, true, [['write', "R\0"], ['write', "\0"]], true,
                        ($retire ? '' : $bytes)."R\0", [99]],
                ]));
            }
        }
        return $rows;
    }

    /** Bad observations must stop before pending write, flush or close faults can replace refusal. */
    private function scenario(): string
    {
        return <<<'PHP'
$rows = [];
foreach ($values as $value) foreach ([0, 1, 2] as $offset) foreach ([false, true] as $retire)
foreach (\pmssTestingFaults('pending write boundary', true) as $pending) {
    $handle = \pmssTestingMemoryStreamCreate(); $recovery = null;
    $GLOBALS['faults'] = array_fill_keys(['write', 'flush', 'close'], $pending);
    $GLOBALS['results'] = array_merge(array_fill(0, $offset, 1), [$value, 99]);
    $GLOBALS['events'] = []; $GLOBALS['bytes'] = null;
    $GLOBALS['badAt'] = $offset + 1; $GLOBALS['retire'] = $retire;
    try {
        [$result, $caught] = \pmssTestingOperationCapture($writer, [$handle, "a\0b"]);
        $open = is_resource($handle);
        if ($open) { \rewind($handle); $GLOBALS['bytes'] = \stream_get_contents($handle); }
        $before = [$result, $caught === null, $GLOBALS['events'], $open, $GLOBALS['bytes'], $GLOBALS['results']];
        // Resume at the existing cursor, or use a fresh stream after retirement; cleanup faults stay armed.
        $recovery = $open ? $handle : \pmssTestingMemoryStreamCreate();
        $GLOBALS['events'] = []; $GLOBALS['results'] = [1, 1, 99];
        $GLOBALS['badAt'] = 3;
        [$again, $fault] = \pmssTestingOperationCapture($writer, [$recovery, "R\0"]);
        \rewind($recovery); $bytes = \stream_get_contents($recovery);
        $rows[] = [$before, [$again, $fault === null, $GLOBALS['events'], is_resource($recovery), $bytes, $GLOBALS['results']]];
    } finally {
        \pmssTestingStreamLeaksClose([$recovery]);
        \pmssTestingStreamLeaksClose([$handle]);
    }
}
PHP;
    }

    /** Each independently delivered writer must satisfy the same explicit expected observations. */
    private function assertWritersSame(array $expected, string $script): void
    {
        foreach (['pmss', 'pmssSupportLocal'] as $prefix) {
            $this->assertSame($expected, $this->pmssRunInlinePhpJson(
                $this->pmssInputObservationFixture('StreamWriteEvidenceFixture', $prefix === 'pmss'
                    ? 'scripts/lib/runtime/filesystemStream.php' : 'etc/skel/bin/pmssSupport/localFilesystem.php',
                    'require_once '.var_export(__DIR__.'/../../testing/processFailureFixture.php', true).';'.<<<'PHP'
function fwrite($handle, $payload) {
    $GLOBALS['events'][] = ['write', $payload];
    if (count($GLOBALS['events']) > $GLOBALS['badAt']) fault('write');
    // Commit one real byte before exposing bad progress; all storage is private memory.
    if (\fwrite($handle, substr($payload, 0, 1)) !== 1) throw new \RuntimeException('Fixture write failed');
    if (count($GLOBALS['events']) === $GLOBALS['badAt']) {
        \rewind($handle); $GLOBALS['bytes'] = \stream_get_contents($handle);
        if ($GLOBALS['retire']) {
            $GLOBALS['events'][] = 'retire';
            \fclose($handle);
        }
    }
    if ($GLOBALS['results'] === []) throw new \RuntimeException('Unexpected write retry');
    return array_shift($GLOBALS['results']);
}
// Surface any unsolicited flush or close separately from fixture-owned retirement and cleanup.
function fflush($handle) { observe('flush'); return \fflush($handle); }
function fclose($handle) { observe('close'); return \fclose($handle); }
PHP
                , ['observe', 'fault']).'$writer = '.var_export('StreamWriteEvidenceFixture\\'.$prefix.'StreamWriteAll', true).';'.$script), $prefix);
        }
    }
}
