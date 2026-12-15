<?php
/** Assemble isolated text-container observations after caller-owned setup. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/InputObservationTestCase.php';

abstract class TextContainerTestCase extends InputObservationTestCase
{
    /** Keep scenarios and assertions local while sharing the capture callback and JSON envelope. */
    protected function pmssRunTextContainerFixture(string $setup, string $text, string $scenario): array
    {
        return $this->pmssRunInlinePhpJson($setup
            .'echo json_encode(\\pmssTestingTextContainerCapture('.var_export($text, true)
            .', static function ($containers, $stream) {'."\n".$scenario."\n}));");
    }
}
