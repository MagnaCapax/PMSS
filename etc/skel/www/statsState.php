<?php
/** Customer Info statistics: account state and base-resource collection. */
require_once __DIR__.'/statsCgroup.php';
require_once __DIR__.'/statsServer.php';

/**
 * Run a fail-soft shell command for the stats page.
 *
 * @return array{output:?string,error:?string}
 */
function pmssInfoShellExec($command, $label): array
{
    if (!pmssFrontendShellExecAvailable()) {
        return array('output' => null, 'error' => $label.' unavailable: shell_exec disabled');
    }

    return array('output' => pmssFrontendShellExec($command) ?? '', 'error' => null);
}

/**
 * Read one customer-visible serialized state file.
 *
 * @return array{data:?array,time:int|false|null,error:?string}
 */
function pmssStatsSerializedStateRead(string $path, string $invalidMessage): array
{
    if (!is_file($path) || is_link($path)) {
        return array('data' => null, 'time' => null, 'error' => null);
    }

    $time = @filemtime($path);
    $data = function_exists('pmssCustomerSerializedArrayFileRead')
        ? pmssCustomerSerializedArrayFileRead($path, 1048576) : null;
    return array('data' => $data, 'time' => $time, 'error' => $data === null ? $invalidMessage : null);
}

/**
 * Resolve the current account UID without depending on systemd status output.
 *
 * @return array{uid:?string,error:?string}
 */
function pmssStatsCurrentUidResolve(?callable $runner = null): array
{
    if ($runner === null && function_exists('posix_getuid')) {
        return array('uid' => (string) posix_getuid(), 'error' => null);
    }

    $uidResult = ($runner ?? 'pmssInfoShellExec')('/usr/bin/id -u', 'User ID');
    if ($uidResult['error'] !== null) {
        return array('uid' => null, 'error' => $uidResult['error']);
    }

    $uid = trim((string) $uidResult['output']);
    if ($uid === '' || !ctype_digit($uid)) {
        return array('uid' => null, 'error' => 'Error: Could not determine user ID.');
    }

    return array('uid' => $uid, 'error' => null);
}

/**
 * Build the base-resource text from cgroupfs plus a bounded user process list.
 *
 * @return array{uid:?string,text:string}
 */
function pmssStatsBaseResourcesBuild(?callable $runner = null, array $overrides = []): array
{
    $commandRunner = $runner ?? 'pmssInfoShellExec';
    $uidState = pmssStatsCurrentUidResolve($runner);
    if ($uidState['error'] !== null) {
        return array('uid' => null, 'text' => $uidState['error']."\n");
    }

    $uid = (string) $uidState['uid'];
    $cgroupDir = pmssStatsCgroupDirDetect($uid, $overrides);
    $counters = pmssStatsCgroupCountersRead($uid, $cgroupDir);
    $processResult = $commandRunner('ps -u '.escapeshellarg($uid).' --forest -o pid=,ppid=,stat=,comm=,args= 2>&1', 'User process list');
    $processText = $processResult['error'] !== null
        ? $processResult['error']
        : trim((string) $processResult['output']);
    // Keep counter order and units in one projection rather than four rendered rows.
    $lines = array(
        'User slice: user-'.$uid.'.slice',
        'Cgroup path: '.($cgroupDir !== '' ? $cgroupDir : 'unavailable'),
    );
    foreach (array('memory_current' => 'Memory current', 'memory_high' => 'Memory high', 'memory_max' => 'Memory max', 'tasks_current' => 'Tasks current') as $key => $label) {
        $lines[] = $label.': '.pmssStatsCgroupCounterText($counters[$key], $key !== 'tasks_current');
    }
    array_push($lines, '', 'Processes:', $processText === '' ? 'No user processes found.' : $processText);

    return array('uid' => $uid, 'text' => implode("\n", $lines));
}
