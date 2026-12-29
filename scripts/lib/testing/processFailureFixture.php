<?php
/** Assemble keyed process-failure traversals at child top level. @license GPL-3.0-only */

/** Caller imports caseFailures(); its resets and both fault families precede each scenario. */
function pmssTestingProcessFailuresSource(string $cases, string $scenario): string
{
    return 'foreach ('.$cases.' as $case => $phase) {'
        .'foreach (caseFailures($case, $phase) as $failure) {'
        ."\n".$scenario."\n}}\n";
}
