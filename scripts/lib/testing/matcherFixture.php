<?php
/** Shared matcher capture traps and status projection for hermetic fixtures. @license GPL-3.0-only */

require_once __DIR__.'/inputFixture.php';

/** Preserve array-like contents while throwing the caller's original fault on offset inspection. */
class PmssTestingOffsetTrap extends \ArrayObject
{
    private $failure;

    /** Subclasses retain their own conversion hooks; ordinary traps remain non-stringable. */
    public function __construct(\Throwable $failure, array $values = [])
    {
        parent::__construct($values);
        $this->failure = $failure;
    }

    /** Any attempted lookup must remain observable, regardless of key or stored contents. */
    public function offsetExists($key): bool { throw $this->failure; }
}

/** Load shared capture probes and declare a local matcher with caller-owned signature, timing and fault scope. */
function pmssTestingMatcherSource(string $body, string $parameters = '', bool $all = false): string
{
    return 'require_once '.var_export(__FILE__, true).';function '.($all ? 'preg_match_all' : 'preg_match').'($pattern, $subject'.$parameters.") {\n".$body."\n}\n";
}

/** Override a two-argument matcher only when selected, preserving lazy native matching and prior observations. */
function pmssTestingMatcherResultSource(string $condition, string $result, string $before = ''): string
{
    return pmssTestingMatcherSource($before."\n".'return '.$condition.' ? '.$result.' : \\preg_match($pattern, $subject);');
}

/** Load the projection helper and generate native captures before caller-selected status and capture overrides. */
function pmssTestingMatcherEvidenceSource(string $captures, string $status, string $before = '', bool $all = false): string
{
    return pmssTestingMatcherNativeSource('return \\pmssTestingMatcherEvidence($result, $matches, '.$captures.', '.$status.');', $before, $all);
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
