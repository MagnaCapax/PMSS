<?php
/** Assemble isolated text-container observations after caller-owned setup. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/InputObservationTestCase.php';

abstract class TextContainerTestCase extends InputObservationTestCase
{
    /** Keep scenarios, captured variable names and assertions local while sharing the callback and JSON envelope. */
    protected function pmssRunTextContainerFixture(string $setup, string $text, string $scenario,
        array $captures = [], string $message = 'conversion fault'): array
    {
        return $this->pmssRunInlinePhpJson($setup.$this->pmssTextContainerSource($text, $scenario, $captures, $message));
    }

    /** Collect callback-local rows without changing captures, warning timing or container cleanup. */
    protected function pmssRunTextContainerRowsFixture(string $setup, string $text, string $scenario,
        array $captures = [], string $message = 'conversion fault'): array
    {
        return $this->pmssRunTextContainerFixture($setup, $text,
            '    $rows = [];'."\n".$scenario."\n    return \$rows;", $captures, $message);
    }

    /** Stateless assembly also serves other fixture bases; loaders, warning timing and fault messages stay local. */
    public static function pmssTextContainerSource(string $text, string $scenario,
        array $captures = [], string $message = 'conversion fault'): string
    {
        return 'echo json_encode(\\pmssTestingTextContainerCapture('.var_export($text, true)
            .', static function ($containers, $stream)'.($captures === [] ? '' : ' use ('.implode(', ', $captures).')')
            .' {'."\n".$scenario."\n}, ".var_export($message, true).'));';
    }
}
