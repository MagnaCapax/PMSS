<?php
/** Verify scripts/lib/runtime/filesystemStream.php and pmssSupport/localFilesystem.php against write retirement. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

final class RuntimeStreamWriteLifetimeSafetyTest extends TestCase
{
    /** Complete and partial writes must stop after retirement without claiming success or retrying. */
    public function testRetiredStreamsCannotCertifyCompletion(): void
    {
        $this->assertWrites([null]);
    }

    /** A write that retires then throws must preserve the exact exception or error. */
    public function testRetirementThrowablesPropagateUnchanged(): void
    {
        $this->assertWrites([\RuntimeException::class, \Error::class]);
    }

    /** Empty payloads remain successful without inspecting or consuming any supplied handle. */
    public function testEmptyPayloadsRetainNoIoSuccessForEveryHandleType(): void
    {
        $script = <<<'PHP'
$stream = \pmssTestingMemoryStreamCreate();
$closed = \pmssTestingMemoryStreamCreate(); \fclose($closed);
$context = \stream_context_create();
$GLOBALS['events'] = [];
$rows = [];
try {
    foreach ([null, false, 0, 'invalid', [], new \stdClass(), $context, $closed, $stream] as $handle) {
        $rows[] = $writer($handle, '');
    }
    echo json_encode([$rows, $GLOBALS['events'], is_resource($context), is_resource($stream)]);
} finally {
    \fclose($stream);
}
PHP;
        $this->assertSame([array_fill(0, 9, true), [], true, true], $this->observe($script));
    }

    /** Observe bytes and lifetime before caller cleanup; all writes use private memory streams. */
    private function assertWrites(array $types): void
    {
        $cases = [['0', 1], ['payload', 7], ['payload', 2], ["a\0b", 3], ["a\0b", 1], ["line\r\n", 2]];
        $script = '[$cases, $types] = '.var_export([$cases, $types], true).';'.<<<'PHP'
$rows = [];
foreach ($cases as [$payload, $chunk]) foreach ($types as $type) {
    // Include a later complete-write retirement after a successful partial prefix.
    foreach ([0, 1, (int) ceil(strlen($payload) / $chunk)] as $retireAt) {
        $handle = \pmssTestingMemoryStreamCreate();
        $GLOBALS['events'] = []; $GLOBALS['bytes'] = ''; $GLOBALS['chunk'] = $chunk;
        $GLOBALS['retireAt'] = $retireAt;
        $GLOBALS['failure'] = $type === null || $retireAt === 0 ? null : new $type('write retired');
        try {
            [$result, $caught] = \pmssTestingOperationCapture($writer, [$handle, $payload]);
            $open = is_resource($handle);
            if ($open) { \rewind($handle); $GLOBALS['bytes'] = \stream_get_contents($handle); }
            $rows[] = [$result, $caught === $GLOBALS['failure'], $open, $GLOBALS['events'], $GLOBALS['bytes']];
        } finally {
            if (is_resource($handle)) \fclose($handle);
        }
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($cases as [$payload, $chunk]) foreach ($types as $type) {
            $writes = (int) ceil(strlen($payload) / $chunk);
            foreach ([0, 1, $writes] as $retireAt) {
                $events = [];
                for ($index = 0; $index < ($retireAt ?: $writes); ++$index) {
                    $events[] = ['write', substr($payload, $index * $chunk)];
                }
                if ($retireAt !== 0) $events[] = 'close';
                $expected[] = [$retireAt === 0 ? true : ($type === null ? false : null),
                    true, $retireAt === 0, $events,
                    substr($payload, 0, ($retireAt ?: $writes) * $chunk)];
            }
        }
        $this->assertSame($expected, $this->observe($script));
    }

    /** Compare both independently delivered writers before checking their expected results. */
    private function observe(string $script): array
    {
        $runtime = $this->pmssRunInlinePhpJson($this->fixture('pmss').$script);
        $this->assertSame($runtime, $this->pmssRunInlinePhpJson($this->fixture('pmssSupportLocal').$script),
            'Customer-local write lifetime');
        return $runtime;
    }

    /** Intercept fwrite only; native stream probes expose stale-handle retries. */
    private function fixture(string $prefix): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('StreamWriteLifetimeFixture', ['warningsThrow']).<<<'PHP'
function fwrite($handle, $payload) {
    $GLOBALS['events'][] = ['write', $payload];
    $count = \fwrite($handle, substr($payload, 0, $GLOBALS['chunk']));
    if (count($GLOBALS['events']) === $GLOBALS['retireAt']) {
        \rewind($handle); $GLOBALS['bytes'] = \stream_get_contents($handle);
        \pmssTestingMemoryStreamClose($handle, $GLOBALS['events'], $GLOBALS['failure'], true, 'close');
    }
    return $count;
}
warningsThrow();
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace($prefix === 'pmss'
            ? 'scripts/lib/runtime/filesystemStream.php' : 'etc/skel/bin/pmssSupport/localFilesystem.php',
            'StreamWriteLifetimeFixture')
            .'$writer = '.var_export('StreamWriteLifetimeFixture\\'.$prefix.'StreamWriteAll', true).';';
    }
}
