<?php
/** Execute isolated case-row fixtures with input and text-container observations. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/TextContainerTestCase.php';
require_once __DIR__.'/outputFixture.php';

abstract class CaseRowsTestCase extends TextContainerTestCase
{
    /** Keep cases in child top-level scope, preserving shim globals and strict JSON/exit checks. */
    protected function pmssRunCaseRowsFixture(string $setup, array $cases, string $scenario): array
    {
        return $this->pmssRunInlinePhpJson($setup.\pmssTestingCaseRowsSource($cases, $scenario));
    }
}
