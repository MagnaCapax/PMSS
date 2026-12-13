<?php
/** Assemble isolated command-pipe fixtures with successful mirror sinks. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/../tests/common/TestCase.php';
require_once __DIR__.'/processFixture.php';

abstract class RuntimeCommandPipeTestCase extends TestCase
{
    /** Callers retain polling, clock and read shims, input matrices and independent expectations. */
    protected function pmssCommandPipeFixture(string $namespace, string $shims): string
    {
        return \PMSS\Testing\ProcessFixture\source($namespace, ['observe'])
            .'require_once '.var_export(__DIR__.'/inputFixture.php', true).';require_once '
            .var_export(__DIR__.'/outputFixture.php', true).';'.<<<'PHP'
function fwrite($stream, $chunk) { $GLOBALS['mirroredError'] .= $chunk; return strlen($chunk); }
function fflush($stream) { return true; }
PHP
            .$shims.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/commandPipes.php', $namespace);
    }
}
