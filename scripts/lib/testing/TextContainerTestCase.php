<?php
/** Share text-container assertions and isolated observations after caller-owned setup. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/InputObservationTestCase.php';

abstract class TextContainerTestCase extends InputObservationTestCase
{
    /** Keep warning capture outside container creation, assertions, ownership checks and cleanup. */
    protected function pmssAssertTextContainersWithoutWarnings(string $text, callable $assertions): void
    {
        $this->pmssAssertNoPhpWarnings(function () use ($text, $assertions): void {
            $this->pmssAssertTextContainersUntouched($text, $assertions);
        });
    }

    /** Run caller assertions before checking conversion hooks, stream ownership and non-consumption. */
    protected function pmssAssertTextContainersUntouched(string $text, callable $assertions): void
    {
        require_once __DIR__.'/inputFixture.php';
        $this->assertSame([[true, 0], true, false, 0, 0, 0],
            \pmssTestingTextContainerCapture($text, static function ($containers, $stream) use ($assertions): array {
                $assertions($containers);
                return [is_resource($stream), ftell($stream)];
            }));
    }

    /** Keep scenarios, captured variable names and assertions local while sharing the callback and JSON envelope. */
    protected function pmssRunTextContainerFixture(string $setup, string $text, string $scenario,
        array $captures = [], string $message = 'conversion fault'): array
    {
        return $this->pmssRunInlinePhpJson($setup.$this->pmssTextContainerSource($text, $scenario, $captures, $message));
    }

    /** Collect callback-local rows and the caller's report without changing captures or container cleanup. */
    protected function pmssRunTextContainerRowsFixture(string $setup, string $text, string $scenario,
        array $captures = [], string $message = 'conversion fault', string $result = '$rows'): array
    {
        return $this->pmssRunInlinePhpJson($setup.self::pmssTextContainerRowsSource($text, $scenario, $captures, $message, $result));
    }

    /** Stateless assembly also serves other fixture bases; loaders, warning timing and fault messages stay local. */
    public static function pmssTextContainerSource(string $text, string $scenario,
        array $captures = [], string $message = 'conversion fault'): string
    {
        return 'echo json_encode('.self::pmssTextContainerCaptureSource(var_export($text, true), $scenario, $captures, $message).');';
    }

    /** Share row collection and JSON output while keeping report expressions in their callback scope. */
    public static function pmssTextContainerRowsSource(string $text, string $scenario,
        array $captures = [], string $message = 'conversion fault', string $result = '$rows'): string
    {
        return 'echo json_encode('.self::pmssTextContainerRowsCaptureSource(var_export($text, true), $scenario, $captures, $message, $result).');';
    }

    /** Return capture source for a caller-owned child expression, leaving assignment and JSON projection local. */
    public static function pmssTextContainerCaptureSource(string $textExpression, string $scenario,
        array $captures = [], string $message = 'conversion fault'): string
    {
        return '\\pmssTestingTextContainerCapture('.$textExpression
            .', static function ($containers, $stream)'.($captures === [] ? '' : ' use ('.implode(', ', $captures).')')
            .' {'."\n".$scenario."\n}, ".var_export($message, true).')';
    }

    /** Keep rows and report evaluation callback-local, before conversion/ownership checks and cleanup. */
    public static function pmssTextContainerRowsCaptureSource(string $textExpression, string $scenario,
        array $captures = [], string $message = 'conversion fault', string $result = '$rows'): string
    {
        return self::pmssTextContainerCaptureSource($textExpression,
            '    $rows = [];'."\n".$scenario."\n    return ".$result.';', $captures, $message);
    }
}
