<?php
/** Assemble keyed process-failure traversals and paired fault inputs. @license GPL-3.0-only */

/** Construct both fault families in order, optionally preceded by an ordinary run. */
function pmssTestingFaults(string $message, bool $optional = false): array
{
    return array_merge($optional ? [null] : [], [new \RuntimeException($message), new \Error($message)]);
}

/** Visit primary then pending faults; optional sets begin with null, and a null second message omits pending faults. */
function pmssTestingFaultPairs(string $first, ?string $second, bool $firstOptional = false, bool $secondOptional = true): \Generator
{
    foreach (pmssTestingFaults($first, $firstOptional) as $failure) {
        foreach ($second === null ? [null] : pmssTestingFaults($second, $secondOptional) as $pending) yield [$failure, $pending];
    }
}

/** Arm every boundary after the first strictly matching phase, preserving keys and fault identity. */
function pmssTestingPhasePendingFaults(array $phases, $phase, ?\Throwable $pending): array
{
    return array_fill_keys(array_slice($phases, array_search($phase, $phases, true) + 1), $pending);
}

/** Visit an ordered phase list or one selected phase, arming pending faults only at later phases. */
function pmssTestingPhaseFaults(array $phases, string $first, ?string $second, ?string $selectedPhase = null): \Generator
{
    foreach ($phases as $index => $phase) {
        if ($selectedPhase !== null && $phase !== $selectedPhase) continue;
        foreach (pmssTestingFaultPairs($first, $second) as [$failure, $pending])
            yield [$phase, $failure, [$phase => $failure] + array_fill_keys(array_slice($phases, $index + 1), $pending)];
    }
}

/** Caller imports caseFailures(); its resets and both fault families precede each scenario. */
function pmssTestingProcessFailuresSource(string $cases, string $scenario): string
{
    return 'foreach ('.$cases.' as $case => $phase) {'
        .'foreach (caseFailures($case, $phase) as $failure) {'
        ."\n".$scenario."\n}}\n";
}
