<?php
/** Assemble reflected function observation fixtures with caller-owned setup. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/../tests/common/TestCase.php';
require_once __DIR__.'/processFixture.php';

abstract class FunctionObservationTestCase extends TestCase
{
    /** Preserve imports, setup and ordered exports, including caller-owned warning policy and substitutions. */
    protected function pmssObservationFunctionsFixture(string $namespace, array $names, string $shims,
        array $functions = ['observe', 'operationObserve'], array $replacements = []): string
    {
        return \PMSS\Testing\ProcessFixture\source($namespace, $functions).$shims
            .\pmssTestingFunctionExports($names, $namespace, $replacements);
    }
}
