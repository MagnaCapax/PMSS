<?php
/** Render the customer statistics server report from local uptime, memory and pressure observations. */

/** Build the server resource text block from bounded local reads. */
function pmssStatsServerResourceTextBuild(): string
{
    $uptimeResult = pmssInfoShellExec('uptime', 'Uptime');
    $text = $uptimeResult['error'] !== null
        ? $uptimeResult['error']."\n\n"
        : trim((string) $uptimeResult['output'])."\n\n";
    $text .= "Memory usage:\n";

    $meminfo = pmssCustomerFileRead('/proc/meminfo', true);
    if (!$meminfo || preg_match_all('/(\w+):\s+(\d+)/', $meminfo, $m) < 1) {
        return $text."Failed to read /proc/meminfo\n";
    }

    $info = array_combine($m[1], $m[2]);
    foreach (array('MemTotal' => 'Memory total:    ', 'MemAvailable' => 'Memory available:', 'SwapTotal' => 'Swap total:      ', 'SwapFree' => 'Swap free:       ') as $key => $label) {
        $text .= sprintf("%s %6s MiB\n", $label, round(($info[$key] ?? 0) / 1024, 0));
    }

    $psi = pmssCustomerFileRead('/proc/pressure/memory', true);
    if ($psi && preg_match('/some avg10=([0-9.]+) avg60=([0-9.]+) avg300=([0-9.]+)/', $psi, $m) === 1) {
        foreach (array('some' => $m, 'full' => preg_match('/full avg10=([0-9.]+) avg60=([0-9.]+) avg300=([0-9.]+)/', $psi, $f) === 1 ? $f : null) as $kind => $values) {
            if ($values !== null) $text .= sprintf("Memory pressure (%s):  %s / %s / %s\n", $kind, $values[1], $values[2], $values[3]);
        }
    } else {
        $text .= "Memory pressure: unavailable\n";
    }

    return $text;
}
