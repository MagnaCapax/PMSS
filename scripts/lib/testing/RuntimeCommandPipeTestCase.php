<?php
/** Assemble isolated command-pipe fixtures with successful mirror sinks. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/TextContainerTestCase.php';

abstract class RuntimeCommandPipeTestCase extends TextContainerTestCase
{
    /** Callers retain polling, clock and read shims, input matrices and independent expectations. */
    protected function pmssCommandPipeFixture(string $namespace, string $shims): string
    {
        return \PMSS\Testing\ProcessFixture\source($namespace, ['observe'])
            .'require_once '.var_export(__DIR__.'/inputFixture.php', true).';require_once '
            .var_export(__DIR__.'/outputFixture.php', true).';'.<<<'PHP'
function fwrite($stream, $chunk) { $GLOBALS['mirroredError'] .= $chunk; return strlen($chunk); }
function fflush($stream) { return true; }
/** Begin one memory-only drain case; callers retain fault state and survivor checks before cleanup. */
function pipesStart(): array {
    $GLOBALS['polls'] = 0; $GLOBALS['reads'] = []; $GLOBALS['mirroredError'] = '';
    return $GLOBALS['pipes'] = [1 => \pmssTestingMemoryStreamCreate(), 2 => \pmssTestingMemoryStreamCreate()];
}
/** Capture stdout around the drainer, retaining the caller's optional result/fault/event wrapper. */
function pipesDrainCapture(array $arguments, ?callable $capture = null): array {
    $operation = __NAMESPACE__.'\\pmssCommandOutputPipesDrain';
    return \pmssTestingStdoutCapture($capture ?? $operation, $capture === null ? $arguments : [$operation, $arguments]);
}
PHP
            .$shims.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/commandPipes.php', $namespace);
    }
}
