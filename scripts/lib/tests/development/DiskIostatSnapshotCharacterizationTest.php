<?php
/** Characterize scripts/lib/diskIostat/snapshot.php publication bytes, gates and fault order. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class DiskIostatSnapshotCharacterizationTest extends TestCase
{
    private const PATHS = ['snapshot', 'history', 'raw-history'];
    private const SERIALIZED = 'a:3:{s:9:"diskAwait";s:2:"01";s:10:"cpuBusyPct";N;s:4:"time";i:123;}';

    /** Intercept every operation so neither successful publication nor failures touch disk. */
    private function observe(int $unsafe = -1, int $failed = -1, int $thrown = -1): array
    {
        $script = <<<'PHP'
namespace DiskIostatSnapshotFixture;
function date($format) { $GLOBALS['events'][] = ['date', $format]; return 'fixture-time'; }
function pmssPathTargetIsSafe($path, $directory, $missing) {
    $index = $GLOBALS['guards']++;
    $GLOBALS['events'][] = ['guard', $path, $directory, $missing];
    return $index !== $GLOBALS['unsafe'];
}
function pmssFileWriteComplete($path, $data, $flags) {
    $index = $GLOBALS['writes']++;
    $GLOBALS['events'][] = ['write', $path, $data, $flags];
    if ($index === $GLOBALS['thrown']) throw new \LogicException('fixture-write');
    return $index !== $GLOBALS['failed'];
}
function fwrite($stream, $message) { $GLOBALS['events'][] = ['stderr', $message]; return strlen($message); }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/diskIostat/snapshot.php', 'DiskIostatSnapshotFixture');
        $script .= '[$GLOBALS["unsafe"], $GLOBALS["failed"], $GLOBALS["thrown"]] = '.var_export([$unsafe, $failed, $thrown], true).';';
        $script .= <<<'PHP'
$GLOBALS['events'] = [];
$GLOBALS['guards'] = $GLOBALS['writes'] = 0;
try {
    $result = pmssDiskIostatWriteSnapshotFiles('snapshot', ['diskAwait' => '01', 'cpuBusyPct' => null, 'time' => 123],
        "raw\0\r\n", 'history', 'raw-history');
} catch (\LogicException $error) { $result = [get_class($error), $error->getMessage()]; }
echo json_encode([$result, $GLOBALS['events']]);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }

    /** Literal expected records freeze serialization, delimiters and overwrite/append policy. */
    private function writes(): array
    {
        return [['write', 'snapshot', self::SERIALIZED, 0],
            ['write', 'history', 'fixture-time || '.self::SERIALIZED."\n", FILE_APPEND],
            ['write', 'raw-history', "fixture-time || raw\0\r\n\n---\n", FILE_APPEND]];
    }

    private function guards(int $count = 3): array
    {
        return array_merge([['date', 'Y-m-d H:i:s']], array_map(static function (string $path): array {
            return ['guard', $path, false, true];
        }, array_slice(self::PATHS, 0, $count)));
    }

    public function testAllDestinationsAreCheckedBeforeTheFirstWrite(): void
    {
        $this->assertSame([true, array_merge($this->guards(), $this->writes())], $this->observe());
    }

    public function testUnsafeDestinationsNeverLeaveEarlierFilesPublished(): void
    {
        foreach ([0, 1, 2] as $index) {
            $this->assertSame([false, array_merge($this->guards($index + 1),
                [['stderr', "Unable to write iostat snapshot file: invalid path\n"]])], $this->observe($index));
        }
    }

    public function testFailedWritesStopAtTheirOwnDiagnostic(): void
    {
        foreach (self::PATHS as $index => $path) {
            $this->assertSame([false, array_merge($this->guards(), array_slice($this->writes(), 0, $index + 1),
                [['stderr', 'Unable to write iostat snapshot file: '.$path."\n"]])], $this->observe(-1, $index));
        }
    }

    public function testWriteThrowablesPropagateWithoutLaterWritesOrDiagnostics(): void
    {
        foreach ([0, 1, 2] as $index) {
            $this->assertSame([['LogicException', 'fixture-write'],
                array_merge($this->guards(), array_slice($this->writes(), 0, $index + 1))], $this->observe(-1, -1, $index));
        }
    }
}
