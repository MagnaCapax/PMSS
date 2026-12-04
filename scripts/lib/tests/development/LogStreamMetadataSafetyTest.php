<?php
/** Verify native log stream identities before console mirroring can be suppressed. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class LogStreamMetadataSafetyTest extends TestCase
{
    public function testMalformedFieldsCannotSuppressEitherConsoleStream(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$handle = \fopen('php://memory', 'w+');
$object = \pmssTestingStringableValue('', new \RuntimeException('unexpected metadata conversion'));
$results = [];
try {
    // Matching corrupt observations are the critical case: strict equality alone accepts them.
    foreach (['STDOUT', 'STDERR'] as $stream) {
        foreach (\pmssTestingFieldMutations($valid, ['dev', 'ino'],
            [null, '', '0', '1', '2', '-1', (string) PHP_INT_MAX, false, true,
                0.0, 1.0, 2.0, -1.0, INF, -INF, NAN, [], [1], $object, $handle]) as [, $invalid]) {
            foreach ([[$invalid, $valid], [$valid, $invalid], [$invalid, $invalid]] as $pair) {
                [$GLOBALS['open'], $GLOBALS['file']] = $pair;
                $GLOBALS['events'] = [];
                $results[] = [pmssLogStreamIsFile($stream, '/fixture/log'), $GLOBALS['events']];
            }
        }
    }
} finally {
    \fclose($handle);
}
echo json_encode($results);
PHP;
        $this->assertSame(array_fill(0, 240, [false, ['stream', '/fixture/log']]),
            $this->pmssRunInlinePhpJson($script));
    }

    public function testNativeIntegerIdentitiesRetainMatchingAndZeroInodePolicy(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$results = [];
foreach (['STDOUT', 'STDERR'] as $stream) {
    foreach ([[$valid, $valid], [['dev' => 0, 'ino' => 2], ['dev' => 0, 'ino' => 2]],
        [['dev' => -1, 'ino' => -2], ['dev' => -1, 'ino' => -2]],
        [['dev' => PHP_INT_MIN, 'ino' => PHP_INT_MAX], ['dev' => PHP_INT_MIN, 'ino' => PHP_INT_MAX]],
        [['dev' => PHP_INT_MAX, 'ino' => PHP_INT_MIN], ['dev' => PHP_INT_MAX, 'ino' => PHP_INT_MIN]],
        [$valid, ['dev' => 3, 'ino' => 2]], [$valid, ['dev' => 1, 'ino' => 3]],
        [['dev' => 1, 'ino' => 0], ['dev' => 1, 'ino' => 0]]] as $pair) {
        [$GLOBALS['open'], $GLOBALS['file']] = $pair;
        $GLOBALS['events'] = [];
        $results[] = [pmssLogStreamIsFile($stream, '/fixture/log'), $GLOBALS['events']];
    }
}
echo json_encode($results);
PHP;
        $expected = [];
        foreach ([true, true, true, true, true, false, false, false] as $result) {
            $expected[] = [$result, ['stream', '/fixture/log']];
        }
        $this->assertSame(array_merge($expected, $expected), $this->pmssRunInlinePhpJson($script));
    }

    /** Intercept scripts/lib/log/append.php metadata without probing or modifying real files. */
    private function fixtureScript(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('LogStreamMetadataFixture', ['observe']).<<<'PHP'
function fstat($handle) { return observe('stream', $GLOBALS['open']); }
function stat($path) { return observe($path, $GLOBALS['file']); }
PHP;
        $script .= 'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';';
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/log.php',
            'LogStreamMetadataFixture', ['log/append.php']);
        return $script.<<<'PHP'
set_error_handler(static function ($severity, $message) { throw new \ErrorException($message, 0, $severity); });
$valid = ['dev' => 1, 'ino' => 2];
PHP;
    }
}
