<?php
/** Assemble isolated libraries after caller-owned setup, preserving dependency and module order. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/../tests/common/TestCase.php';

abstract class LibraryFixtureTestCase extends TestCase
{
    /** Load one path or an ordered path list after caller-owned setup; only the first receives sibling modules. */
    protected function pmssLibraryFixture(string $namespace, $library, string $setup, array $modules = []): string
    {
        foreach ((array) $library as $index => $path) $setup .= $this->pmssInlinePhpLibraryInNamespace($path, $namespace, $index === 0 ? $modules : []);
        return 'namespace '.$namespace.';'.$setup;
    }
}
