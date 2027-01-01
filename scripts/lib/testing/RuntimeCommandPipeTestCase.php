<?php
/** Assemble and execute isolated command-pipe observations with successful mirror sinks. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/CaseRowsTestCase.php';
require_once __DIR__.'/TextContainerEvidenceTestTrait.php';

/** Format expected byte tails independently of draining; callers choose bytes and failure diagnostics. */
function pmssTestingCommandPipeExpected(string $stdout, string $stderr, int $limit, string $diagnostic = ''): array
{
    $stdout = $limit > 0 ? \substr($stdout, -$limit) : $stdout;
    $stderr = $limit > 0 ? \substr($stderr, -$limit) : $stderr;
    if ($diagnostic !== '') $stderr .= ($stderr !== '' ? "\n" : '').$diagnostic;
    return ['stdout' => $stdout, 'stderr' => $stderr, 'timed_out' => false];
}

abstract class RuntimeCommandPipeTestCase extends CaseRowsTestCase
{
    use TextContainerEvidenceTestTrait;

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
/** Mirrors retain full bytes despite tail limits; callers independently declare each borrowed stream's lifetime. */
function pipesStateMatches($mirrored, array $text, bool $mirror, array $open = [true, true]): bool {
    return $mirrored === ($mirror ? $text[1] : '') && $GLOBALS['mirroredError'] === ($mirror ? $text[2] : '')
        && is_resource($GLOBALS['pipes'][1]) === $open[0] && is_resource($GLOBALS['pipes'][2]) === $open[1];
}
PHP
            .\pmssTestingFunctionExport(__NAMESPACE__.'\\pmssTestingCommandPipeExpected', $namespace)
            .$shims.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/commandPipes.php', $namespace);
    }
}
