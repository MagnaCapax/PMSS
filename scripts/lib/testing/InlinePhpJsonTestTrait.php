<?php
/** Decode isolated PHP array reports with caller-selected exit and payload policies. @license GPL-3.0-only */
namespace PMSS\Tests;

trait InlinePhpJsonTestTrait
{
    /** Decode the final line without requiring exit zero; retain bounded diagnostics and optional event evidence. */
    protected function pmssDecodeFinalJsonArray(array $run, string $failure, ?string $nonemptyField = null, int $outputLimit = 1200): array
    {
        $result = json_decode((string) end($run['lines']), true);
        $this->assertTrue(is_array($result) && ($nonemptyField === null || $result[$nonemptyField] !== []),
            $failure.str_replace("\n", ' // ', substr($run['output'], 0, $outputLimit)));
        return $result;
    }

    /** Keep stderr out of JSON while retaining its tracked-file lifetime and exit-failure diagnostics. */
    protected function pmssExecInlinePhpJsonWithTempStderr(string $script, array $environment = [], string $stderrPrefix = 'pmss-stderr-'): array
    {
        $run = $this->pmssExecInlinePhpWithTempStderr($script, $environment, $stderrPrefix);
        $this->assertSame(0, $run['result']['rc'], $this->pmssReadFileOrEmpty($run['stderrPath']));
        return $this->pmssDecodeJsonArray($run['result']['output']);
    }

    /** Require exit zero before decoding either the whole output or its final marked payload. */
    protected function pmssExecInlinePhpJson(string $script, array $environment = [], string $stderrRedirect = '2>&1', string $marker = ''): array
    {
        $result = $this->pmssExecInlinePhp($script, $environment, $stderrRedirect);
        $this->assertSame(0, $result['rc'], $result['output']);
        return $marker === '' ? $this->pmssDecodeJsonArray($result['output'])
            : $this->pmssDecodeMarkedJsonArray($result['output'], $marker);
    }

    /** Keep final-marker selection and full-output diagnostics independent of the caller's exit policy. */
    protected function pmssDecodeMarkedJsonArray(string $output, string $marker = '@@'): array
    {
        return $this->pmssDecodeJsonArray(substr($output, (int) strrpos($output, $marker) + strlen($marker)), $output);
    }
}
