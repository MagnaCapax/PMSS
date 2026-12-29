<?php
/** Ordered transfer execution from authentication through durable completion. @license GPL-3.0-only */

/** A migration hands services over; an --update pull leaves the live account running (ADR 0412). */
function pmssUserTransferRunsHandOver(array $cfg): bool
{
    return empty($cfg['update']);
}

/** Caller owns credentials, scratch cleanup and the two hold flags, including on throwables. */
function pmssUserTransferExecute(array &$cfg, string $home, array $scratchPaths, string $password, UserConfigStore $transferStore, bool &$sourceHeld, bool &$targetHeld): int
{
    // Validate credentials first so a bad password does not burn dozens of rsync passes.
    $authRc = runStep('Validating remote SSH authentication', pmssBuildCommand($scratchPaths['expect'], [$scratchPaths['authProbe']]));
    if ($authRc !== 0) {
        logMessage(sprintf('[ERR] Aborting user transfer: remote authentication pre-flight failed (rc=%d)', $authRc));
        return 1;
    }

    if (runStep('Reading source ownership ranges', pmssBuildCommand($scratchPaths['expect'], [$scratchPaths['identityProbe']])) !== 0) {
        throw new RuntimeException('Source ownership probe failed', 1);
    }
    $source = pmssUserTransferParseIdentity((string) ($GLOBALS['PMSS_LAST_COMMAND_OUTPUT']['stdout'] ?? ''));
    $cfg['receiver'] = pmssUserTransferReceiverConfig($cfg['localUser'], $home, $source);
    $cfg['senderFiltersXattrs'] = pmssUserTransferSenderFiltersXattrs($source['rsync'] ?? null);
    if (!$cfg['senderFiltersXattrs']) {
        logMessage('[WARN] Source rsync '.$source['rsync'].' is older than 3.1.3 and cannot parse xattr filters; '
            .'transferring without extended attributes');
    }
    pmssUserTransferWriteFile($scratchPaths['namespaceProbe'], pmssUserTransferBuildNamespaceProbe($cfg), 0700);
    $localProbe = pmssBuildCommand('env', [
        '-u', 'PMSS_USER_TRANSFER_PASSWORD', 'setpriv', '--reuid='.$cfg['receiver']['uid'],
        '--regid='.$cfg['receiver']['gid'], '--clear-groups',
        'unshare', '--map-auto', '--map-root-user', 'true',
    ]);
    $localRc = runStep('Probing target account user namespace', $localProbe);
    $remoteRc = runStep('Probing source account user namespace', pmssBuildCommand($scratchPaths['expect'], [$scratchPaths['namespaceProbe']]));
    $cfg['namespaceRsync'] = pmssUserTransferNamespaceRsyncAvailable($localRc, $remoteRc);
    if (!$cfg['namespaceRsync']) {
        logMessage('[INFO] Transfer rsync user namespace unavailable; using the existing receiver mapping');
    }
    foreach (pmssUserTransferScratchPayloads($cfg, $scratchPaths) as $key => $contents) {
        if ($key !== 'expect' && $key !== 'authProbe' && $key !== 'identityProbe' && $key !== 'namespaceProbe') {
            pmssUserTransferWriteFile($scratchPaths[$key], $contents, 0700);
        }
    }

    pmssUserTransferAssertSourceNotOlder($cfg, $home, $scratchPaths);
    // Recorded after the age guard and before the first write into the home; a resume keeps the first start.
    pmssUserTransferRecordStart($cfg, $transferStore);
    // Rerun-safe by design: equal HEADs rename nothing, a moved source keeps one more folder (#1400).
    pmssUserTransferSetAsidePikkumiesCheckout($cfg, $source['pikkumies'] ?? null);
    pmssUserTransferRestoreUntouched($cfg, $home, $scratchPaths);
    $lastMainRc = pmssUserTransferRunPasses('Pulling home data', $scratchPaths['expect'], $scratchPaths['mainScript'], $cfg['mainPasses'], $cfg['sleepMin'], $cfg['sleepMax']);
    // An --update pull copies files into a live account; the hand-over of services (Eternals holds, Docker) belongs
    // to a migration only and must never pause, start or hold anything on the live account.
    $recovery = !pmssUserTransferRunsHandOver($cfg);
    if (!$recovery) {
        $holdUntil = time() + 21600;
        pmssUserTransferWriteFile($scratchPaths['sourceHoldScript'], pmssUserTransferBuildEternalSourceCommand($cfg, $holdUntil), 0700);
        $sourceHeld = true;
        if (runStep('Holding source Eternals', pmssBuildCommand($scratchPaths['expect'], [$scratchPaths['sourceHoldScript']])) !== 0) {
            throw new RuntimeException('Could not hold source Eternals before final transfer', 1);
        }
        $targetHeld = true;
        if (pmssUserTransferTargetEternalHold($cfg['localUser'], $holdUntil) !== 0) {
            throw new RuntimeException('Could not hold target Eternals before final transfer', 1);
        }
    }
    $lastFinalRc = pmssUserTransferRunPasses('Pulling volatile data', $scratchPaths['expect'], $scratchPaths['finalScript'], $cfg['finalPasses'], $cfg['sleepMin'], $cfg['sleepMax']);

    // Keep historical post-setup ordering: pass failures are reported after handover.
    if (pmssUserTransferDockerHandover($cfg, $home, $scratchPaths, $recovery) !== 0) return 1;

    if ($cfg['printPassword']) {
        logMessage('[WARN] Remote password: '.$password);
    }

    if (!pmssUserTransferRsyncRcTransferred($lastMainRc) || !pmssUserTransferRsyncRcTransferred($lastFinalRc)) {
        logMessage(sprintf('[WARN] User transfer finished with errors (main rc=%d, final rc=%d)', $lastMainRc, $lastFinalRc));
        return 1;
    }

    if (!$recovery) {
        pmssUserTransferWriteFile($scratchPaths['sourceReleaseScript'], pmssUserTransferBuildEternalSourceOffCommand($cfg), 0700);
        if (runStep('Keeping source Eternals off after transfer',
            pmssBuildCommand($scratchPaths['expect'], [$scratchPaths['sourceReleaseScript']])) !== 0) return 1;
    }

    // Caller marks success only after source retirement and durable completion both finish.
    pmssUserTransferRecordCompletion($cfg, $transferStore);
    logMessage('[OK] User transfer complete');
    return 0;
}
