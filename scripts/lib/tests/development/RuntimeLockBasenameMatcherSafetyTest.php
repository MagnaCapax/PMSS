<?php
/** Verify runtime lock basename scan failures stop before directory setup without host access. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/matcherFixture.php';

final class RuntimeLockBasenameMatcherSafetyTest extends InputObservationTestCase
{
    public function testMatcherFailureRefusesBeforeLockRootDiscovery(): void
    {
        $this->assertSame(array_fill(0, 6, [null, 'Unsafe runtime lock basename', ['match']]),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$GLOBALS['matchResult'] = false;
PHP
            ."\n".FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['job.lock', '/job.lock', ' spaced.lock ', "bad\nlock", "bad\rlock", "bad\0lock"] as $name) {
    $rows[] = lockPathObserve($name);
}
PHP)));
    }

    public function testOnlyNativeNoMatchCanAuthorizeDirectorySetup(): void
    {
        // Neither falsey failures nor truthy observations prove the absence of forbidden bytes.
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([false, null, true, '0', '1', 0.0, 1.0, -1, 1, 2, [], new \stdClass()] as $index => $result) {
    $GLOBALS['matchResult'] = $result;
    foreach (['job.lock', "bad\nlock", "bad\0lock"] as $name) {
        if (lockPathObserve($name) !== [null, 'Unsafe runtime lock basename', ['match']]) $rows[] = $index;
    }
}
PHP)));
    }

    public function testNativeNoMatchRetainsNormalizationAndAcceptedBytes(): void
    {
        $cases = ['job.lock', '/job.lock', '///job.lock', ' spaced.lock ', '.hidden',
            '0', '-job.lock', "tab\tlock", "quote'lock", 'back\\lock'];
        $expected = [];
        foreach ($cases as $name) $expected[] = ['/fixture/locks/'.ltrim($name, '/'), null, ['match', 'root']];
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture()
            .'$names = '.var_export($cases, true).';'.FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ($names as $name) $rows[] = lockPathObserve($name);
PHP)));
    }

    public function testInvalidNamesRetainTheirRejectionAndShortCircuitOrder(): void
    {
        // Lexically refused names never reach PCRE; control bytes reach it but never reach the root.
        $expected = array_merge(array_fill(0, 9, [null, 'Unsafe runtime lock basename', []]),
            array_fill(0, 6, [null, 'Unsafe runtime lock basename', ['match']]));
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['', '/', '////', '.', '..', '/..', '../job.lock', 'a/b', 'job.lock/',
    "\njob.lock", "job.lock\n", "\rjob.lock", "job.lock\r", "\0job.lock", "job.lock\0"] as $name) {
    $rows[] = lockPathObserve($name);
}
PHP)));
    }

    public function testObservationThrowablesRetainIdentityAndStopLaterProbes(): void
    {
        $expected = [[null, true, ['match']], [null, true, ['match']],
            [null, true, ['match', 'root']], [null, true, ['match', 'root']]];
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode(operationFaultRows(['match' => 'matcher fault', 'root' => 'root fault'],
    __NAMESPACE__.'\\pmssRuntimeLockPath', ['job.lock']));
PHP));
    }

    /** Intercept scripts/lib/runtime/locks.php matching and all lock-root filesystem observations. */
    private function fixture(): string
    {
        return $this->pmssObservationFixture('RuntimeLockBasenameMatcherFixture', 'scripts/lib/runtime/locks.php',
            \pmssTestingMatcherResultSource('array_key_exists(\'matchResult\', $GLOBALS)',
                '$GLOBALS[\'matchResult\']', 'observe(\'match\');').<<<'PHP'
class RuntimeException extends \RuntimeException {}
function pmssFilesystemPathHasNulByte($path) { return strpos($path, "\0") !== false; }
function getenv($name) { return observe('root', '/fixture/locks'); }
function is_link($path) { return false; }
function is_dir($path) { return true; }
function fileperms($path) { return 0040700; }
function mkdir($path, $mode, $recursive = false) { throw new \Error('unexpected directory creation'); }
function chmod($path, $mode) { throw new \Error('unexpected permission change'); }
function lockPathObserve($name) {
    [[$result, $caught], $events] = operationObserve('pmssTestingOperationCapture',
        [__NAMESPACE__.'\\pmssRuntimeLockPath', [$name]]);
    return [$result, $caught === null ? null : $caught->getMessage(), $events];
}
PHP
            , ['observe', 'operationObserve', 'operationFaultRows', 'warningsThrow']);
    }
}
