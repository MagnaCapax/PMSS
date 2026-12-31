<?php
/** Share isolated observation failures and text-container ownership/conversion assertions. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/FunctionObservationTestCase.php';
require_once __DIR__.'/TextContainerTestCase.php';
require_once __DIR__.'/booleanFixture.php';

trait TextContainerEvidenceTestTrait
{
    /** Keep scenarios, initializers and report expressions at child top level, with strict JSON/exit checks. */
    protected function pmssRunObservationRowsFixture(string $setup, string $scenario,
        string $arguments = '$rows', string $initial = '$rows = [];'): array
    {
        return $this->pmssRunInlinePhpJson($setup.\pmssTestingJsonReportSource($scenario, $arguments, $initial));
    }

    /** Require the caller's predicate before non-consumption, ownership and conversion-hook checks. */
    protected function pmssAssertTextContainerPredicate(string $setup, string $text, string $scenario,
        string $predicate = 'true'): void
    {
        $this->assertSame([true, true, false, 0, 0, 0], $this->pmssRunInlinePhpJson(
            $setup.TextContainerTestCase::pmssTextContainerSource($text,
                $scenario."\n    return ".$predicate.' && ftell($stream) === 0;')));
    }

    /** Keep ordinary evidence scenarios at child top level and require an empty failure report. */
    protected function pmssAssertObservationEvidence(string $setup, string $scenario): void
    {
        $this->assertSame([], $this->pmssRunObservationRowsFixture($setup, $scenario));
    }

    /** Keep explicit case counts and child expressions local; require exact identity for every injected fault. */
    protected function pmssAssertFaultIdentity(string $setup, int $count, array $messages,
        string $operation, string $arguments): void
    {
        $this->assertSame(array_fill(0, $count, true), $this->pmssRunInlinePhpJson(
            $setup.'echo json_encode(array_column(operationFaultArgumentRows('
            .var_export($messages, true).', '.$operation.', '.$arguments.'), 1));'));
    }

    /** Require empty callback-local rows; callers retain environment overrides and optional position checks. */
    protected function pmssAssertTextContainerEvidence(string $setup, string $text, string $scenario,
        bool $reportPosition = true, array $environment = []): void
    {
        $this->assertSame([$reportPosition ? [[], 0] : [], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson(
            $setup.TextContainerTestCase::pmssTextContainerRowsSource($text, $scenario,
                [], 'conversion fault', $reportPosition ? '[$rows, ftell($stream)]' : '$rows'), $environment));
    }
}
