<?php
/** Shared matcher capture/status projection for hermetic fixtures, including errors after partial progress. @license GPL-3.0-only */

require_once __DIR__.'/inputFixture.php';

/** Build a namespace-local matcher shim; caller code retains fault timing and capture selection. */
function pmssTestingMatcherCaptureSource(string $condition, string $before = '',
    string $capture = "\$GLOBALS['captures']", bool $all = false): string
{
    return str_replace(['@function@', '@parameters@', '@arguments@', '@before@', '@condition@', '@capture@'],
        [$all ? 'preg_match_all' : 'preg_match', $all ? ', $flags = 0' : ' = null',
            $all ? ', $flags' : '', $before, $condition, $capture], <<<'PHP'
function @function@($pattern, $subject, &$matches@parameters@) {
    @before@
    $result = \@function@($pattern, $subject, $matches@arguments@);
    if (@condition@) $matches = @capture@;
    return $result;
}
PHP
    );
}

/** Project matcher evidence after native matching; plausible captures and malformed statuses stay independent. */
function pmssTestingMatcherEvidence($native, &$matches, string $captures, $status = 'native')
{
    if ($captures === 'empty') $matches = [];
    if ($captures === 'missing') $matches = null;
    return $status === 'native' ? $native : $status;
}
