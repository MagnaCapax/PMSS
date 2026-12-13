<?php
/** Shared matcher capture/status projection for hermetic fixtures, including errors after partial progress. @license GPL-3.0-only */

require_once __DIR__.'/inputFixture.php';

/** Project matcher evidence after native matching; plausible captures and malformed statuses stay independent. */
function pmssTestingMatcherEvidence($native, &$matches, string $captures, $status = 'native')
{
    if ($captures === 'empty') $matches = [];
    if ($captures === 'missing') $matches = null;
    return $status === 'native' ? $native : $status;
}
