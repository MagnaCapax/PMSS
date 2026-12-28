<?php
/** Execute isolated PHP probes, requiring exit zero and a JSON array payload. @license GPL-3.0-only */
namespace PMSS\Tests;

trait InlinePhpJsonTestTrait
{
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
