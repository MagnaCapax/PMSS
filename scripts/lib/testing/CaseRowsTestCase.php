<?php
/** Execute isolated case-row fixtures with input and text-container observations. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/TextContainerTestCase.php';
require_once __DIR__.'/FunctionObservationTestCase.php';
require_once __DIR__.'/outputFixture.php';

abstract class CaseRowsTestCase extends TextContainerTestCase
{
    /** Keep cases in child top-level scope, preserving shim globals and strict JSON/exit checks. */
    protected function pmssRunCaseRowsFixture(string $setup, array $cases, string $scenario): array
    {
        return $this->pmssRunInlinePhpJson($setup.\pmssTestingCaseRowsSource($cases, $scenario));
    }

    /** Keep caller-owned traversal and cleanup around exported cases in child top-level scope. */
    public static function pmssObservationCasesSource(array $cases, string $scenario): string
    {
        return '$cases = '.var_export($cases, true).';'.FunctionObservationTestCase::pmssObservationRowsSource($scenario);
    }

    /** Execute arbitrary case traversals with the same strict JSON and exit checks as ordinary rows. */
    protected function pmssRunObservationCasesFixture(string $setup, array $cases, string $scenario): array
    {
        return $this->pmssRunInlinePhpJson($setup.self::pmssObservationCasesSource($cases, $scenario));
    }
}
