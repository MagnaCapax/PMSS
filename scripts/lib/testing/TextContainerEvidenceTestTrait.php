<?php
/** Share isolated text-container failure, position, ownership and conversion assertions. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/FunctionObservationTestCase.php';
require_once __DIR__.'/TextContainerTestCase.php';

trait TextContainerEvidenceTestTrait
{
    /** Scenarios append failed cases to callback-local rows; setup and warning policy remain caller-owned. */
    protected function pmssAssertTextContainerEvidence(string $setup, string $text, string $scenario): void
    {
        $this->assertSame([[[], 0], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson(
            $setup.TextContainerTestCase::pmssTextContainerRowsSource($text, $scenario,
                [], 'conversion fault', '[$rows, ftell($stream)]')));
    }
}
