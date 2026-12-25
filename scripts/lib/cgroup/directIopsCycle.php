<?php
/** Coordinate the direct cgroup-v1 IOPS cycle, allocation and account budgets. @license GPL-3.0-only */
declare(strict_types=1);

require_once __DIR__.'/directApply.php';
require_once __DIR__.'/policy.php';
require_once __DIR__.'/ioCeilingHistory.php';
require_once __DIR__.'/iopsCensus.php';
require_once __DIR__.'/dynamicIopsPolicy.php';
require_once __DIR__.'/../user/iopsLimit.php';
require_once __DIR__.'/readLimitStatus.php';
require_once __DIR__.'/directBandwidth.php';

const PMSS_IOPS_USERS_DIR = '/etc/seedbox/config/users';

/** Retain preflight, allocation, census, budget and write ordering for the cron. */
function pmssCgroupIopsCycle(bool $DRY_RUN, bool $CENSUS, bool $demandOnly = false): int
{
    if ($CENSUS) $demandOnly = false;
    // Slice privacy (ADR 0232) covers every hierarchy, so it runs before the v1-only check below ends the cycle on v2.
    if (!$CENSUS && !$demandOnly) pmssCgroupDirectSlicePrivacyCycle(PMSS_IOPS_USERS_DIR, $DRY_RUN);

    pmssCgroupDirectRequireRuntime('INFO: /sys/fs/cgroup/blkio absent (cgroup-v2 host); not applicable here');
    $policy = pmssCgroupPolicyLoad();
    $budgetKernelReady = pmssDynamicIopsKernelReady();
    $dynamicSettings = pmssDynamicIopsSettings($policy);
    $dynamicEnforce = $dynamicSettings === null ? ($policy['cgroup']['dynamicIops']['mode'] ?? null) !== 'off'
        : $dynamicSettings['mode'] === 'enforce';
    // Skip mount discovery and the config scan on hosts that cannot use the extra demand checks.
    if ($demandOnly && (!$budgetKernelReady || !$dynamicEnforce || $dynamicSettings === null)) return 0;
    // Serialize the baseline and throttle writes across reboot, scheduled and manual passes.
    if (!$CENSUS && !$DRY_RUN) $lock = pmssCronLockAcquire('cgroupIopsLimitApply');
    $homeDevice = pmssCgroupPolicyMountSourceResolve('/home');
    $majMin = $homeDevice !== '' ? pmssCgroupPolicyDeviceMajorMinorResolve($homeDevice) : null;
    if ($majMin === null) {
        return pmssCliReturnWithStderr("FATAL: unable to resolve /home major:minor\n", 2);
    }

    openlog('pmss-iops', LOG_PID, LOG_DAEMON);
    $total = 0; $written = 0; $skippedNoSlice = 0; $errors = 0;
    $userConfigs = [];
    foreach (pmssCgroupDirectUserConfigs(PMSS_IOPS_USERS_DIR, $errors) as [$configUser, $configPayload]) {
        $userConfigs[$configUser] = $configPayload;
    }

    $budgetBound = []; $appliedCaps = []; $observed = [];
    if ($demandOnly && $errors) {
        closelog();
        return 1;
    }
    $dynamicCaps = null;
    if ($dynamicEnforce) {
        $allocation = null;
        try {
            require_once __DIR__.'/dynamicIopsShadow.php';
            $users = [];
            foreach ($userConfigs as $user => $json) $users[$user] = ['source' => $json, 'weight' => pmssBfqUserWeight($json)];
            if ($demandOnly) {
                $dynamicCaps = pmssDynamicIopsDemandCaps($users, $policy, $dynamicSettings, $majMin, $DRY_RUN, $observed);
            } elseif (pmssDynamicIopsShadowCycle($users, $policy, $allocation, $DRY_RUN || $CENSUS, $errors === 0, $observed, $homeDevice, $majMin)) {
                $dynamicCaps = $allocation['read_caps'] ?? null;
            } else {
                $errors++;
                syslog(LOG_WARNING, 'dynamic-iops enforce allocation or log failed; keeping kernel read caps');
            }
        } catch (\Throwable $error) {
            $errors++;
            syslog(LOG_WARNING, 'dynamic-iops enforce cycle failed; keeping kernel read caps');
        }
        if ($dynamicCaps === null) {
            syslog(LOG_WARNING, 'dynamic-iops enforce read_action=keep-kernel fallback='.($allocation['fallback'] ?? 'cycle-failed'));
        }
    } else {
        // The full allocator already collects the legacy comparison. Only off needs it here.
        $hostReadIops = pmssIoCeilingPublishedReadIops(pmssResolvePathFromEnv('PMSS_IO_CEILING_STATE_PATH', PMSS_IO_CEILING_STATE_PATH_DEFAULT));
        $homeMdBacked = pmssCgroupPolicyHomeDeviceIsMdBacked($homeDevice);
        $homeClass = $homeMdBacked ? null : pmssCgroupPolicyHomeStorageClassResolve($homeDevice);
        $weightSum = pmssCgroupPolicyUserIoWeightSum($userConfigs, $policy);
        $derivationAllowed = !$homeMdBacked && pmssCgroupPolicyReadIopsDerivationAllowed(
            $hostReadIops, pmssCgroupPolicyReadIopsClassFloor($homeClass, $policy), count($userConfigs),
            static function (string $message): void { syslog(LOG_WARNING, $message); }
        );
    }

    if ($CENSUS) {
        fwrite(STDERR, "Census uses slice-local telemetry: child I/O may be missing; low P95 values do not prove rollout safety.\n");
        echo "user\tuid\tread_cap\twrite_cap\tread_p95_24h\tintervals\tblkio_children\n";
    }
    foreach ($userConfigs as $user => $json) {
        if ($demandOnly && !isset($dynamicCaps[$user])) continue;
        $readIops = $dynamicEnforce ? ($dynamicCaps[$user] ?? null) : pmssIopsParseSpec($json['IOReadIOPS'] ?? null);
        $writeIops = $demandOnly ? null : pmssIopsParseSpec($json['IOWriteIOPS'] ?? null);
        if (!$dynamicEnforce && $readIops === null) {
            $readIops = pmssCgroupPolicyDerivedReadIopsCap(
                $json,
                $policy,
                $hostReadIops,
                $weightSum,
                count($userConfigs),
                $homeClass,
                $derivationAllowed
            );
        }
        $budgetCap = pmssIopsBudgetHeldReadCap((string) $user, $budgetKernelReady);
        if ($budgetCap !== null) $readIops = $readIops === null ? $budgetCap : min($readIops, $budgetCap);
        // Stable accounts need no short-pass write, budget bookkeeping or status replacement.
        if ($demandOnly && $readIops === $observed['caps'][$user]) continue;
        if ($budgetCap !== null && $readIops === $budgetCap) $budgetBound[$user] = $budgetCap;
        if (isset($budgetBound[$user]) && !$DRY_RUN && !$CENSUS) pmssIopsBudgetCapRecordWrite((string) $user, $budgetCap);
        // A released hold takes back its cap even when no other cap replaces it; a cap the kernel no longer holds is left alone.
        $recordedCap = $budgetCap === null && !$CENSUS ? pmssIopsBudgetCapRecordRead((string) $user) : null;
        if ($recordedCap !== null) {
            $released = $readIops !== null;
            if (!$released && ($releaseUid = pmssCgroupDirectUserUidOrError($user, $errors)) !== null) {
                $released = pmssCgroupIopsReadClear($user, $releaseUid, $majMin, $DRY_RUN, $written, $errors, $recordedCap);
            }
            if ($released && !$DRY_RUN) pmssIntegerSettingFileRemove(pmssIopsBudgetCapRecordPath((string) $user));
        }
        // Off leaves no dynamic read cap behind: a slice without a configured or derived cap is cleared.
        if (!$dynamicEnforce && $readIops === null && !$CENSUS && $dynamicSettings !== null) {
            if (($clearUid = pmssCgroupDirectUserUidOrError($user, $errors)) !== null) {
                pmssCgroupIopsReadClear($user, $clearUid, $majMin, $DRY_RUN, $written, $errors);
            }
        }
        $bandwidthPlan = $CENSUS || $demandOnly ? [] : pmssCgroupBandwidthPlan($json, $policy, $majMin);
        if ($readIops === null && $writeIops === null && $bandwidthPlan === [] && !$CENSUS) {
            continue; // no caps configured or derived for this user
        }
        $total++;
        if (($uid = pmssCgroupDirectUserUidOrError($user, $errors)) === null) {
            continue;
        }
        $sliceDir = pmssCgroupDirectUserSliceDir($uid);
        if ($CENSUS) {
            pmssCgroupIopsCensusPrint($user, $uid, $readIops, $writeIops, $sliceDir);
            continue; // Census never reaches the throttle writer, even with --dry-run.
        }
        if (!is_dir($sliceDir)) {
            $skippedNoSlice++;
            continue;
        }
        pmssCgroupBandwidthApply($user, $uid, $bandwidthPlan, $DRY_RUN, $written, $errors);

        foreach (['read' => $readIops, 'write' => $writeIops] as $dir => $iops) {
            if ($iops === null) continue;
            $res = pmssIopsWriteThrottle(pmssCgroupDirectUserBlkioFilePath($uid, 'blkio.throttle.'.$dir.'_iops_device'), $majMin, $iops, $DRY_RUN);
            $source = $dir === 'read' && $budgetCap !== null && $iops === $budgetCap ? 'monthly-iops-budget'
                : ($dynamicEnforce && $dir === 'read' ? 'dynamic-iops' : 'cgroupIopsLimitApply.php');
            pmssCgroupThrottleResultLog($res, $user, $uid, $dir, 'iops', $majMin, $iops, $source, $DRY_RUN, $written, $errors);
            // Only confirmed read caps belong in the panel, including unchanged limits and binding budget caps.
            if ($dir === 'read' && !$DRY_RUN && $res['ok'] && ($dynamicCaps !== null || isset($budgetBound[$user]))) {
                $appliedCaps[$user] = $iops;
            }
        }
    }

    if ($CENSUS) { closelog(); return $errors > 0 ? 1 : 0; }
    if ($appliedCaps) pmssReadLimitStatusPublish($appliedCaps, $observed, time(), $budgetBound);
    return pmssCgroupDirectFinishCycle($DRY_RUN, $total, $written, $skippedNoSlice, $errors);
}
