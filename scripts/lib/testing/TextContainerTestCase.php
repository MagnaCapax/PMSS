<?php
/** Assemble isolated text-container observations after caller-owned setup. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/InputObservationTestCase.php';

abstract class TextContainerTestCase extends InputObservationTestCase
{
    /** Keep scenarios, captured variable names and assertions local while sharing the callback and JSON envelope. */
    protected function pmssRunTextContainerFixture(string $setup, string $text, string $scenario, array $captures = []): array
    {
        return $this->pmssRunInlinePhpJson($setup
            .'echo json_encode(\\pmssTestingTextContainerCapture('.var_export($text, true)
            .', static function ($containers, $stream)'.($captures === [] ? '' : ' use ('.implode(', ', $captures).')')
            .' {'."\n".$scenario."\n}));");
    }
}
