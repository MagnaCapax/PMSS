<?php
/** Shared matcher capture/status projection for hermetic fixtures, including errors after partial progress. @license GPL-3.0-only */

require_once __DIR__.'/inputFixture.php';

/** Declare a namespace-local matcher; callers retain its signature, native-call timing and fault scope. */
function pmssTestingMatcherSource(string $body, string $parameters = '', bool $all = false): string
{
    return 'function '.($all ? 'preg_match_all' : 'preg_match').'($pattern, $subject'.$parameters.") {\n".$body."\n}\n";
}

/** Override a two-argument matcher only when selected, preserving lazy native matching and prior observations. */
function pmssTestingMatcherResultSource(string $condition, string $result, string $before = ''): string
{
    return pmssTestingMatcherSource($before."\n".'return '.$condition.' ? '.$result.' : \\preg_match($pattern, $subject);');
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
    return pmssTestingMatcherSource($before."\n".'$result = \\'.($all ? 'preg_match_all' : 'preg_match')
        .'($pattern, $subject, $matches'.($all ? ', $flags' : '').');'."\n".$after,
        $all ? ', &$matches, $flags = 0' : ', &$matches = null', $all);
}

/** Project matcher evidence after native matching; plausible captures and malformed statuses stay independent. */
function pmssTestingMatcherEvidence($native, &$matches, string $captures, $status = 'native')
{
    if ($captures === 'empty') $matches = [];
    if ($captures === 'missing') $matches = null;
    return $status === 'native' ? $native : $status;
}
