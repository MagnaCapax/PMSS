<?php
/** Verify restart audit metadata refusals and cleanup without host filesystem operations. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class RestartUserLogMetadataSafetyTest extends TestCase
{
    /** Neither one corrupt identity nor two matching corrupt identities authorize appends. */
    public function testMalformedIdentityFieldsStopBeforeMutation(): void
    {
        $cases = [];
        foreach (['dev', 'ino'] as $key) {
            foreach ([null, false, true, '', '0', '1', 0.0, 1.0, 1.5, INF, -INF, NAN, [], [1]] as $value) {
                $bad = array_replace($this->metadata(), [$key => $value]);
                array_push($cases, [$bad, $this->metadata()], [$this->metadata(), $bad], [$bad, $bad]);
            }
        }
        $this->assertSame(array_fill(0, count($cases) * 2, $this->refused()), $this->observe($cases));
    }

    /** Failed reads and incomplete records cannot compare equal through absent identity fields. */
    public function testMissingSnapshotsAndFieldsKeepTheExistingFalseResult(): void
    {
        $cases = [];
        foreach ([false, null, [], ['mode' => 0100640], ['mode' => 0100640, 'dev' => 1],
            ['mode' => 0100640, 'ino' => 2]] as $bad) {
            array_push($cases, [$bad, $this->metadata()], [$this->metadata(), $bad], [$bad, $bad]);
        }
        $this->assertSame(array_fill(0, count($cases) * 2, $this->refused()), $this->observe($cases));
    }

    /** Bitwise type inspection requires a native mode; nonregular entries remain refused. */
    public function testMalformedAndNonregularModesStopBeforeMutation(): void
    {
        $cases = [];
        foreach ([null, false, true, '', (string) 0100640, (float) 0100640, 1.5, INF, NAN,
            [], [0100640], 0040755, 0010600, 0120777] as $mode) {
            $cases[] = [$this->metadata(), array_replace($this->metadata(), ['mode' => $mode])];
        }
        $missing = $this->metadata(); unset($missing['mode']);
        $cases[] = [$this->metadata(), $missing];
        $this->assertSame(array_fill(0, count($cases) * 2, $this->refused()), $this->observe($cases));
    }

    /** Native integer identities, including zero and signed extremes, retain exact bytes and order. */
    public function testNativeIdentitiesPreserveExistingAndCreatedLogWrites(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([PHP_INT_MIN, -1, 0, 1, PHP_INT_MAX] as $dev) foreach ([PHP_INT_MIN, -1, 0, 2, PHP_INT_MAX] as $ino) {
    $stat = ['mode' => 0100640, 'dev' => $dev, 'ino' => $ino];
    foreach ([false, true] as $created) $rows[] = auditObserve($stat, $stat, $created);
}
echo json_encode($rows);
PHP;
        $payload = "{\"outcome\":\"test\"}\n";
        $pair = [
            [true, ['open', 'fstat', 'lstat', 'lock', 'write', 'flush', 'close'], false, $payload],
            [true, ['open', 'fstat', 'lstat', 'chmod', 'chgrp', 'lock', 'write', 'flush', 'close'], false, $payload],
        ];
        $this->assertSame(array_merge(...array_fill(0, 25, $pair)), $this->pmssRunInlinePhpJson($script));
    }

    /** Native identity mismatches still refuse rather than repairing or writing a replaced target. */
    public function testDifferentNativeIdentitiesRemainRefused(): void
    {
        $cases = [];
        foreach (['dev', 'ino'] as $key) {
            foreach ([-7, -1, 0, PHP_INT_MAX] as $value) {
                $cases[] = [$this->metadata(), array_replace($this->metadata(), [$key => $value])];
            }
        }
        $this->assertSame(array_fill(0, count($cases) * 2, $this->refused()), $this->observe($cases));
    }

    /** Container observations cannot invoke conversion hooks or consume caller-owned streams. */
    public function testMetadataContainersAreNotConvertedOrConsumed(): void
    {
        $script = $this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('1', static function ($containers, $stream) {
    \fwrite($stream, 'metadata'); \rewind($stream);
    $rows = [];
    foreach ($containers as $value) foreach (['dev', 'ino', 'mode'] as $key) {
        $bad = ['mode' => 0100640, 'dev' => 1, 'ino' => 2]; $bad[$key] = $value;
        $rows[] = auditObserve($bad, $bad, true);
    }
    return [$rows, \ftell($stream)];
}));
PHP;
        $this->assertSame([[array_fill(0, 27, $this->refused()), 0], true, false, 0, 0, 0],
            $this->pmssRunInlinePhpJson($script));
    }

    private function metadata(): array { return ['mode' => 0100640, 'dev' => 1, 'ino' => 2]; }
    private function refused(): array { return [false, ['open', 'fstat', 'lstat', 'close'], false, '']; }

    /** Exercise both existing and newly created targets for each independent pair of observations. */
    private function observe(array $cases): array
    {
        $script = $this->fixture().'$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as [$opened, $linked]) foreach ([false, true] as $created) {
    $rows[] = auditObserve($opened, $linked, $created);
}
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }

    /** Intercept scripts/lib/user/restartLog.php; only fixture-owned memory handles are opened. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('RestartAuditMetadataFixture', ['observe', 'operationObserve'])
            .'require_once '.var_export(dirname(__DIR__, 2).'/runtime/filesystem.php', true).';'
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function pmssPathSegmentsAreSafe($path, $missing) { return true; }
function is_link($path) { return false; }
function is_dir($path) { return true; }
function is_file($path) { return true; }
function file_exists($path) { return !$GLOBALS['created']; }
function pmssFileOpenWithUmask(...$args) { observe('open'); return $GLOBALS['handle'] = \pmssTestingMemoryStreamCreate(); }
function clearstatcache(...$args) {}
function fstat($handle) { return observe('fstat', $GLOBALS['opened']); }
function lstat($path) { return observe('lstat', $GLOBALS['linked']); }
function chmod(...$args) { return observe('chmod', true); }
function chgrp(...$args) { return observe('chgrp', true); }
function flock(...$args) { return observe('lock', true); }
function fwrite($handle, $bytes) { return observe('write', \fwrite($handle, $bytes)); }
function fflush($handle) { return observe('flush', \fflush($handle)); }
function fclose($handle) { \rewind($handle); $GLOBALS['bytes'] = \stream_get_contents($handle); return observe('close', \fclose($handle)); }
function auditObserve($opened, $linked, $created) {
    $GLOBALS['opened'] = $opened; $GLOBALS['linked'] = $linked; $GLOBALS['created'] = $created;
    [$result, $events] = operationObserve(__NAMESPACE__.'\\pmssRestartUserLogWrite', [['outcome' => 'test'], '/fixture/restart.log']);
    return [$result, $events, is_resource($GLOBALS['handle']), $GLOBALS['bytes']];
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/user/restartLog.php', 'RestartAuditMetadataFixture');
    }
}
