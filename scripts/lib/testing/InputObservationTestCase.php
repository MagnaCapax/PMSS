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
        return $this->pmssObservationFixture($namespace, $library,
            'require_once '.var_export(__DIR__.'/inputFixture.php', true).';'.$shims, $functions, $modules);
    }

    /** Assemble observations without input helpers; imports and shims still precede warning promotion and libraries. */
    protected function pmssObservationFixture(string $namespace, string $library, string $shims,
        array $functions = ['observe', 'operationObserve'], array $modules = []): string
    {
        return $this->pmssObservationLibraryFixture($namespace, $library,
            $shims."\n\\PMSS\\Testing\\ProcessFixture\\warningsThrow();", $functions, $modules);
    }

    /** Assemble imports, caller-owned setup and libraries without changing the caller's warning policy. */
    protected function pmssObservationLibraryFixture(string $namespace, string $library, string $shims,
        array $functions = ['observe', 'operationObserve'], array $modules = []): string
    {
        return \PMSS\Testing\ProcessFixture\source($namespace, $functions)
            .$shims
            .$this->pmssInlinePhpLibraryInNamespace($library, $namespace, $modules);
    }
}
