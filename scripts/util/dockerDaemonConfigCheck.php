#!/usr/bin/env php
<?php
/** Report Docker startup config refusals without changing account state. @license GPL-3.0-only */

require_once __DIR__.'/../lib/agentDiagnostics/dockerDaemonConfigReport.php';
require_once __DIR__.'/../lib/homeMount.php';
require_once __DIR__.'/../lib/user/selection.php';
require_once __DIR__.'/../lib/user/userConfigStore.php';

if (!pmssTestModeEnabled()) requireRoot();
pmssRequireHomeMounted('dockerDaemonConfigCheck');
$accounts = [];
$store = new UserConfigStore();
// Enumerate directly: constructing users would prune stale account records.
foreach (pmssManagedHomeUsersList() as $name) {
    $enabled = pmssUserDockerEnabled($name, $store);
    $accounts[] = ['name' => $name, 'enabled' => $enabled, 'account' => $enabled ? pmssUserAccountLookup($name) : null];
}
$hierarchy = pmssCgroupMode();
$now = time();
// One host snapshot; v1 intentionally has no daemon-age comparison.
$processes = $hierarchy === 'v2' ? pmssCommandCapture('ps -C dockerd -o uid=,etimes=', 10) : null;
$report = pmssDockerDaemonConfigReport($accounts, $hierarchy, $processes, $now);
echo pmssJsonEncodePretty($report), "\n";
if ($report['enumerated'] === 0) fwrite(STDERR, "No managed accounts: enumerated=0 docker_enabled=0 checked=0 unchecked=0\n");
exit($report['enumerated'] === 0 ? 1 : 0);
