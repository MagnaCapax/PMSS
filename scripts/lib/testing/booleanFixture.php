<?php
/** Assemble top-level accumulator scenarios and JSON reports for isolated fixtures. @license GPL-3.0-only */

/** Keep initialization and report arguments in child scope, including caller-selected JSON flags. */
function pmssTestingJsonReportSource(string $scenario, string $arguments = '$rows', string $initial = '$rows = [];'): string
{
    return $initial."\n".$scenario."\n".'echo json_encode('.$arguments.');';
}

/** Keep caller setup outside the envelope and scenario assignments visible to namespace shims. */
function pmssTestingBooleanChecksSource(string $scenario, string $accumulator = 'valid'): string
{
    return pmssTestingJsonReportSource($scenario, '[$'.$accumulator.']', '$'.$accumulator.' = true;');
}
