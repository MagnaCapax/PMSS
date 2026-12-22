<?php
/** Execute isolated PHP probes, requiring exit zero and a JSON array payload. @license GPL-3.0-only */
namespace PMSS\Tests;

trait InlinePhpJsonTestTrait
{
    protected function pmssExecInlinePhpJson(string $script, array $environment = [], string $stderrRedirect = '2>&1'): array
    {
        $result = $this->pmssExecInlinePhp($script, $environment, $stderrRedirect);
        $this->assertSame(0, $result['rc'], $result['output']);
        return $this->pmssDecodeJsonArray($result['output']);
    }
}
