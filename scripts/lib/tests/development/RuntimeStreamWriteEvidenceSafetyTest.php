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
                $rows[] = [false, $events, !$retire, substr("a\0b", 0, $offset + 1), [99]];
            }
        }
        return $rows;
    }

    /** Every bad observation follows zero, one or two successful writes, with a sentinel detecting retries. */
    private function scenario(): string
    {
        return <<<'PHP'
$rows = [];
foreach ($values as $value) foreach ([0, 1, 2] as $offset) foreach ([false, true] as $retire) {
    $handle = \pmssTestingMemoryStreamCreate();
    $GLOBALS['results'] = array_merge(array_fill(0, $offset, 1), [$value, 99]);
    $GLOBALS['events'] = []; $GLOBALS['bytes'] = null;
    $GLOBALS['badAt'] = $offset + 1; $GLOBALS['retire'] = $retire;
    try {
        $result = $writer($handle, "a\0b");
        $open = is_resource($handle);
        if ($open) { \rewind($handle); $GLOBALS['bytes'] = \stream_get_contents($handle); }
        $rows[] = [$result, $GLOBALS['events'], $open, $GLOBALS['bytes'], $GLOBALS['results']];
    } finally {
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
                    ? 'scripts/lib/runtime/filesystemStream.php' : 'etc/skel/bin/pmssSupport/localFilesystem.php', <<<'PHP'
function fwrite($handle, $payload) {
    $GLOBALS['events'][] = ['write', $payload];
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
function fflush($handle) { $GLOBALS['events'][] = 'flush'; return \fflush($handle); }
function fclose($handle) { $GLOBALS['events'][] = 'close'; return \fclose($handle); }
PHP
                ).'$writer = '.var_export('StreamWriteEvidenceFixture\\'.$prefix.'StreamWriteAll', true).';'.$script), $prefix);
        }
    }
}
