<?php
/** Assemble top-level boolean checks and JSON reports for isolated fixtures. @license GPL-3.0-only */

/** Keep caller setup outside the envelope and scenario assignments visible to namespace shims. */
function pmssTestingBooleanChecksSource(string $scenario, string $accumulator = 'valid'): string
{
    return '$'.$accumulator.' = true;'."\n".$scenario."\n".'echo json_encode([$'.$accumulator.']);';
}
