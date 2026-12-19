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
        return $this->pmssRunInlinePhpJson($setup.'echo json_encode('
            .self::pmssTextContainerRowsCaptureSource(var_export($text, true), $scenario, $captures, $message).');');
    }

    /** Stateless assembly also serves other fixture bases; loaders, warning timing and fault messages stay local. */
    public static function pmssTextContainerSource(string $text, string $scenario,
        array $captures = [], string $message = 'conversion fault'): string
    {
        return 'echo json_encode('.self::pmssTextContainerCaptureSource(var_export($text, true), $scenario, $captures, $message).');';
    }

    /** Return capture source for a caller-owned child expression, leaving assignment and JSON projection local. */
    public static function pmssTextContainerCaptureSource(string $textExpression, string $scenario,
        array $captures = [], string $message = 'conversion fault'): string
    {
        return '\\pmssTestingTextContainerCapture('.$textExpression
            .', static function ($containers, $stream)'.($captures === [] ? '' : ' use ('.implode(', ', $captures).')')
            .' {'."\n".$scenario."\n}, ".var_export($message, true).')';
    }

    /** Keep row collection callback-local while callers retain capture expressions and outer result assembly. */
    public static function pmssTextContainerRowsCaptureSource(string $textExpression, string $scenario,
        array $captures = [], string $message = 'conversion fault'): string
    {
        return self::pmssTextContainerCaptureSource($textExpression,
            '    $rows = [];'."\n".$scenario."\n    return \$rows;", $captures, $message);
    }
}
