#!/usr/bin/env php
<?php
/**
 * Keep unwanted system services off and recover enabled required services.
 *
 * Policy list: pmssSeedboxSystemServiceSpecs().
 * See scripts/lib/update/services/systemd.php for the current list.
 * This is a drift guard against package manager actions and manual starts.
 * Also re-checks account-isolation host state between updates.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/../lib/update/services/systemd.php';
require_once __DIR__.'/../lib/update/services/systemd/recovery.php';
require_once __DIR__.'/../lib/update/systemPrep/isolationRecheck.php';

if (!pmssTestModeEnabled()) {
    requireRoot();
}

pmssIsolationStateRecheck();

// One guard run at a time (ADR 0049). While the manager is slow every systemctl call below can
// wait, and a run per minute would stack up and keep it saturated. The stream is held to the end
// of the run. The re-check above stays outside the lock: it needs no systemctl and must still run.
$systemdServicesGuardLock = pmssCronLockAcquire('systemdServicesGuard');

if (!pmssSystemdRuntimeAvailable()) {
    exit(0);
}

foreach (pmssSeedboxSystemServiceSpecs() as $unit => $label) {
    if (!pmssSystemdUnitExists($unit)) {
        continue;
    }

    $active = pmssSystemdUnitState('is-active', $unit);
    $enabled = pmssSystemdUnitState('is-enabled', $unit);

    if (($active !== 'active' && $active !== 'activating') && $enabled === 'masked') {
        continue;
    }

    pmssStopDisableMaskSystemdUnit($unit, $label, true);
}

pmssRecoverRequiredSystemdServices();
