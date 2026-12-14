<?php
/** Shared matcher capture/status projection for hermetic fixtures, including errors after partial progress. @license GPL-3.0-only */

require_once __DIR__.'/inputFixture.php';

/** Override a two-argument matcher only when selected, preserving lazy native matching and prior observations. */
function pmssTestingMatcherResultSource(string $condition, string $result, string $before = ''): string
{
    return str_replace(['@before@', '@condition@', '@result@'], [$before, $condition, $result], <<<'PHP'
function preg_match($pattern, $subject) {
    @before@
    return @condition@ ? @result@ : \preg_match($pattern, $subject);
}
PHP
    );
}

/** Load the projection helper and generate native captures before caller-selected status and capture overrides. */
function pmssTestingMatcherEvidenceSource(string $captures, string $status, string $before = '', bool $all = false): string
{
    return 'require_once '.var_export(__FILE__, true).';'
        .pmssTestingMatcherNativeSource('return \\pmssTestingMatcherEvidence($result, $matches, '.$captures.', '.$status.');', $before, $all);
}

/** Build a namespace-local matcher shim; caller code retains fault timing and capture selection. */
function pmssTestingMatcherCaptureSource(string $condition, string $before = '',
    string $capture = "\$GLOBALS['captures']", bool $all = false): string
{
    return pmssTestingMatcherNativeSource('if ('.$condition.') $matches = '.$capture.'; return $result;', $before, $all);
}

/** Share matcher declarations and native argument forwarding before caller-owned projection. */
function pmssTestingMatcherNativeSource(string $after, string $before = '', bool $all = false): string
{
    return str_replace(['@function@', '@parameters@', '@arguments@', '@before@', '@after@'],
        [$all ? 'preg_match_all' : 'preg_match', $all ? ', $flags = 0' : ' = null',
            $all ? ', $flags' : '', $before, $after], <<<'PHP'
function @function@($pattern, $subject, &$matches@parameters@) {
    @before@
    $result = \@function@($pattern, $subject, $matches@arguments@);
    @after@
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
