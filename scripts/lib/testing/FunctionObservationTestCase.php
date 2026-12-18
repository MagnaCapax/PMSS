<?php
/** Assemble reflected function observation fixtures with caller-owned setup. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/../tests/common/TestCase.php';
require_once __DIR__.'/processFixture.php';

abstract class FunctionObservationTestCase extends TestCase
{
    /** Stateless assembly serves other fixture bases while keeping child rows and shim globals at top level. */
    public static function pmssObservationRowsSource(string $scenario): string
    {
        return '$rows = [];'."\n".$scenario."\necho json_encode(\$rows);";
    }

    /** Preserve setup, substitutions and strict exports; an empty list omits observation imports. */
    protected function pmssObservationFunctionsFixture(string $namespace, array $names, string $shims,
        array $functions = ['observe', 'operationObserve'], array $replacements = [], bool $strict = false): string
    {
        return ($functions === [] ? 'namespace '.$namespace.';'
            : \PMSS\Testing\ProcessFixture\source($namespace, $functions)).$shims
            .\pmssTestingFunctionExports($names, $namespace, $replacements, $strict);
    }
}
