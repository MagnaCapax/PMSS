<?php
/** Assemble keyed process-failure traversals and paired fault inputs. @license GPL-3.0-only */

/** Visit primary faults before pending faults; null messages omit pending faults, optional primaries begin with null. */
function pmssTestingFaultPairs(string $first, ?string $second, bool $firstOptional = false): \Generator
{
    foreach ($firstOptional ? [null, \RuntimeException::class, \Error::class] : [\RuntimeException::class, \Error::class] as $kind) {
        $failure = $kind === null ? null : new $kind($first);
        foreach ($second === null ? [null] : [null, new \RuntimeException($second), new \Error($second)] as $pending) yield [$failure, $pending];
    }
}

/** Caller imports caseFailures(); its resets and both fault families precede each scenario. */
function pmssTestingProcessFailuresSource(string $cases, string $scenario): string
{
    return 'foreach ('.$cases.' as $case => $phase) {'
        .'foreach (caseFailures($case, $phase) as $failure) {'
        ."\n".$scenario."\n}}\n";
}
