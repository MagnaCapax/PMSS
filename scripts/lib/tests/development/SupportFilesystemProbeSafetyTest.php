<?php
/** Verify support-local filesystem probe guards and runtime parity without host filesystem I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../runtime/filesystem.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once dirname(__DIR__, 4).'/etc/skel/bin/pmssSupport/localFilesystem.php';

final class SupportFilesystemProbeSafetyTest extends TestCase
{
    /** Every probe requires a native boolean before any later operation is attempted. */
    public function testMalformedObservationsStopAtTheFailingBoundary(): void
    {
        $script = $this->fixture().<<<'PHP'
$context = \stream_context_create();
$text = \pmssTestingStringableValue('1', new \Error('unexpected conversion'));
$values = [null, 0, 1, -1, 0.0, 1.0, INF, -INF, NAN, '', '0', '1', 'false', [], [true], new \stdClass(), $context, $text];
foreach ($values as $value) {
    check('DirEnsureExists', ['dir1' => $value], false, ['dir1']);
    check('DirEnsureExists', ['dir1' => false, 'mkdir' => $value], false, ['dir1', 'mkdir']);
    check('DirEnsureExists', ['dir1' => false, 'mkdir' => false, 'dir2' => $value], false, ['dir1', 'mkdir', 'dir2']);
    check('RegularFilePathIsReadable', ['file' => $value], false, ['file']);
    check('RegularFilePathIsReadable', ['link' => $value], false, ['file', 'link']);
    check('LockFilePathIsSafe', ['link' => $value], false, ['link']);
    check('LockFilePathIsSafe', ['exists' => $value], false, ['link', 'exists']);
    check('LockFilePathIsSafe', ['file' => $value], false, ['link', 'exists', 'file']);
}
echo json_encode([$GLOBALS['failures'], is_resource($context), $text->calls]);
PHP;
        $this->assertSame([[], true, 0], $this->pmssRunInlinePhpJson($script));
    }

    /** Native outcomes keep exact paths, creation modes, race recovery and short-circuit order. */
    public function testNativeBooleansPreserveResultsAndIoArguments(): void
    {
        $script = $this->fixture().<<<'PHP'
foreach ([false, true] as $first) foreach ([false, true] as $created) foreach ([false, true] as $last) {
    foreach ([0700, 0750, 0755, 0777] as $mode) {
        $phases = $first ? ['dir1'] : ($created ? ['dir1', 'mkdir'] : ['dir1', 'mkdir', 'dir2']);
        check('DirEnsureExists', ['dir1' => $first, 'mkdir' => $created, 'dir2' => $last],
            $first || $created || $last, $phases, ' relative directory/ ', $mode);
    }
}
foreach ([false, true] as $file) foreach ([false, true] as $link) foreach ([false, true] as $exists) {
    check('RegularFilePathIsReadable', compact('file', 'link', 'exists'), $file && !$link,
        $file ? ['file', 'link'] : ['file'], ' relative target/ ');
    $phases = $link ? ['link'] : ($exists ? ['link', 'exists', 'file'] : ['link', 'exists']);
    check('LockFilePathIsSafe', compact('file', 'link', 'exists'), !$link && (!$exists || $file),
        $phases, ' relative target/ ');
}
echo json_encode($GLOBALS['failures']);
PHP;
        $this->assertSame([], $this->pmssRunInlinePhpJson($script));
    }

    /** Invalid raw paths must not probe or mutate even with favorable observations. */
    public function testEmptyAndNulPathsRefuseBeforeIo(): void
    {
        $script = $this->fixture().<<<'PHP'
foreach (['', "\0", "\0/fixture", "/fixture\0", "/fix\0ture"] as $path) {
    foreach (['DirEnsureExists', 'RegularFilePathIsReadable', 'LockFilePathIsSafe'] as $suffix) {
        check($suffix, [], false, [], $path);
    }
}
echo json_encode($GLOBALS['failures']);
PHP;
        $this->assertSame([], $this->pmssRunInlinePhpJson($script));
    }

    /** Fault objects propagate unchanged and prevent later probes or mutations. */
    public function testProbeAndCreationFaultsRetainIdentity(): void
    {
        $script = $this->fixture().<<<'PHP'
$failures = [];
foreach (['pmss', 'pmssSupportLocal'] as $prefix) {
    foreach (['DirEnsureExists' => ['dir1', 'mkdir', 'dir2'], 'RegularFilePathIsReadable' => ['file', 'link'],
        'LockFilePathIsSafe' => ['link', 'exists', 'file']] as $suffix => $phases) {
        foreach ($phases as $index => $phase) foreach ([\RuntimeException::class, \Error::class] as $type) {
            $failure = new $type($phase); $GLOBALS['faults'] = [$phase => $failure];
            $GLOBALS['probes'] = ['dir1' => false, 'mkdir' => false, 'dir2' => true, 'file' => true, 'link' => false, 'exists' => true];
            $GLOBALS['dirs'] = 0;
            [[$result, $caught], $events] = operationObserve('pmssTestingOperationCapture',
                [__NAMESPACE__.'\\'.$prefix.$suffix, ['/fixture/target']]);
            if ($result !== null || $caught !== $failure || count($events) !== $index + 1) $failures[] = [$prefix, $suffix, $phase];
        }
    }
}
echo json_encode($failures);
PHP;
        $this->assertSame([], $this->pmssRunInlinePhpJson($script));
    }

    /** Export both independently delivered copies beside fully intercepted filesystem primitives. */
    private function fixture(): string
    {
        $namespace = 'SupportFilesystemProbeFixture';
        $script = \PMSS\Testing\ProcessFixture\source($namespace, ['observe', 'operationObserve'])
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
$GLOBALS['failures'] = [];
function probe($phase, $path) { return observe([$phase, $path], $GLOBALS['probes'][$phase], $phase); }
function is_dir($path) { return probe('dir'.++$GLOBALS['dirs'], $path); }
function mkdir($path, $mode, $recursive) { return observe(['mkdir', $path, $mode, $recursive], $GLOBALS['probes']['mkdir'], 'mkdir'); }
function is_file($path) { return probe('file', $path); }
function is_link($path) { return probe('link', $path); }
function file_exists($path) { return probe('exists', $path); }
function check($suffix, array $probes, $expected, array $phases, $path = '/fixture/target', $mode = 0755) {
    foreach (['pmss', 'pmssSupportLocal'] as $prefix) {
        $GLOBALS['probes'] = array_replace(['dir1' => true, 'mkdir' => true, 'file' => true, 'link' => false, 'exists' => true], $probes);
        $GLOBALS['dirs'] = 0;
        $actual = operationObserve(__NAMESPACE__.'\\'.$prefix.$suffix, $suffix === 'DirEnsureExists' ? [$path, $mode] : [$path]);
        $events = array_map(static function ($phase) use ($path, $mode) {
            return $phase === 'mkdir' ? [$phase, $path, $mode, true] : [$phase, $path];
        }, $phases);
        if ($actual !== [$expected, $events]) $GLOBALS['failures'][] = [$prefix, $suffix, $actual, $events];
    }
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        foreach (['pmss', 'pmssSupportLocal'] as $prefix) {
            foreach (['FilesystemPathHasNulByte', 'DirEnsureExists', 'RegularFilePathIsReadable', 'LockFilePathIsSafe'] as $suffix) {
                $script .= \pmssTestingFunctionExport($prefix.$suffix, $namespace);
            }
        }
        return $script;
    }
}
