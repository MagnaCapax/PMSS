<?php
/** Assemble isolated input-observation fixtures with caller-owned shims and library selection. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/../tests/common/TestCase.php';
require_once __DIR__.'/processFixture.php';

abstract class InputObservationTestCase extends TestCase
{
    /** Preserve setup order: imports, input helpers, shims, warning promotion, then namespaced libraries. */
    protected function pmssInputObservationFixture(string $namespace, string $library, string $shims,
        array $functions = ['observe', 'operationObserve'], array $modules = []): string
    {
        return \PMSS\Testing\ProcessFixture\source($namespace, $functions)
            .'require_once '.var_export(__DIR__.'/inputFixture.php', true).';'
            .$shims."\n\\PMSS\\Testing\\ProcessFixture\\warningsThrow();"
            .$this->pmssInlinePhpLibraryInNamespace($library, $namespace, $modules);
    }
}
