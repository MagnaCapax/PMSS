<?php
/**
 * User transfer helper (library).
 *
 * Provides the implementation behind `scripts/util/userTransfer.php`.
 * The CLI entry point stays thin while the reusable logic lives here so it can
 * be tested hermetically and kept readable.
 *
 * Notes:
 * - Password can be provided via env: PMSS_USER_TRANSFER_PASSWORD
 * - This script must be run as root
 *
 * @author Aleksi Ursin
 * @copyright NuCode 2015-2025 - All Rights reserved.
 * @since 31/03/2015
 * @version 2.0
 *
 * @license GPL-3.0-only
 **/

require_once __DIR__.'/userLifecycle.php';
require_once __DIR__.'/update/systemPrep/renderNodeAccess.php';
pmssRequireRelativeFiles(__DIR__, ['update/runtime/commands.php', 'userTransfer/cliParse.php', 'userTransfer/postSetup.php', 'userTransfer/transferRuntime.php', 'userTransfer/eternalHold.php', 'userTransfer/pikkumiesCheckout.php', 'userTransfer/execution.php']);
require_once __DIR__.'/userTransfer/repeatSafety.php';
require_once __DIR__.'/userTransfer/resumeRecord.php';
require_once __DIR__.'/userTransfer/resumeRestore.php';

/**
 * Entry point used by scripts/util/userTransfer.php.
 */
function pmssUserTransferMain(array $argv): int
{
    try {
        if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
            throw new RuntimeException('This script must be run as root', 1);
        }
        $cfg = pmssUserTransferParseCli($argv);
        $home = pmssUserTransferAssertSafeLocalHome($cfg['localUser']);
        $transferStore = new UserConfigStore();
        pmssUserTransferAssertNotRepeated($cfg, $transferStore);
        pmssUserTransferConfigureResume($cfg, $transferStore);

        // Validate options before even the best-effort log directory creation.
        is_dir('/var/log/pmss') || @mkdir('/var/log/pmss', 0755, true);

        if ($cfg['dryRun']) {
            putenv('PMSS_DRY_RUN=1');
        }

        // Disable command timeout for rsync operations — TB-scale transfers take hours.
        // See: GH #203 — userTransfer times out on large transfers
        putenv('PMSS_COMMAND_TIMEOUT=0');

        if ($cfg['suffixAppended']) {
            logMessage('[INFO] No dot in hostname, appending .pulsedmedia.com');
        }

        logMessage('[START] User transfer initialised');
        if (isset($cfg['resumeStarted'])) {
            logMessage('[INFO] '.($cfg['dryRun'] ? 'Would resume' : 'Resuming')
                .' the unfinished move started at '.$cfg['resumeStarted']);
        }
        if (!empty($cfg['force'])) {
            logMessage('[WARN] --force permits overwriting a completed transfer or a newer target home');
        }
        if (!empty($cfg['update'])) {
            // Never a resume here: an unfinished move refuses --update before this point (ADR 0412).
            logMessage('[INFO] --update: every pass keeps target files newer than the source and deletes nothing; '
                .'no services are handed over');
        }
        logMessage(sprintf('[INFO] Local user=%s Remote user=%s Host=%s', $cfg['localUser'], $cfg['remoteUser'], $cfg['hostname']));
        logMessage(sprintf(
            '[INFO] Main passes=%d Final passes=%d Sleep=%d..%d Verify threshold=%d%%',
            $cfg['mainPasses'],
            $cfg['finalPasses'],
            $cfg['sleepMin'],
            $cfg['sleepMax'],
            $cfg['verifyThreshold']
        ));

        // Dry runs should be fully non-interactive and avoid writing temp scripts.
        if ($cfg['dryRun']) {
            if (isset($cfg['into'])) {
                logMessage('[INFO] Recovery mode: destination /home/'.$cfg['localUser'].'/'.$cfg['into']
                    .'/, rsync adds --ignore-existing --compare-dest=/home/'.$cfg['localUser'].'/, post-transfer setup skipped');
            }
            $scratchPaths = pmssUserTransferScratchPaths('/root/pmss-userTransfer-<generated>');
            runStep('Validating remote SSH authentication', pmssBuildCommand($scratchPaths['expect'], [$scratchPaths['authProbe']]));
            pmssUserTransferRunPasses('Pulling home data', $scratchPaths['expect'], $scratchPaths['mainScript'], 1, 0, 0);
            pmssUserTransferRunPasses('Pulling volatile data', $scratchPaths['expect'], $scratchPaths['finalScript'], 1, 0, 0);
            if (!isset($cfg['into'])) {
                runStep('Normalising user permissions', pmssBuildCommand('php', [dirname(__DIR__).'/util/userPermissions.php', $cfg['localUser']]));
            }
            logMessage('[SKIP] Dry run complete');
            return 0;
        }

        // Transfers require an existing local account; converge its GPU group now.
        if (pmssUserGpuEnabled($cfg['localUser'], $transferStore)) {
            pmssEnsureIntelRenderGroupMember($cfg['localUser'], 'logMessage');
        }

        $password = pmssUserTransferResolvePassword();
        putenv('PMSS_USER_TRANSFER_PASSWORD='.$password);

        $scratch = pmssUserTransferCreateScratchRoot();
        $scratchPaths = pmssUserTransferScratchPaths($scratch);
        $sourceHeld = false;
        $targetHeld = false;
        $transferComplete = false;
        register_shutdown_function(static function () use ($scratchPaths, $scratch): void {
            pmssUserTransferScratchCleanup($scratch, $scratchPaths);
        });

        pmssUserTransferWriteFile($scratchPaths['expect'], pmssUserTransferBuildExpectWrapper()."\n", 0700);
        pmssUserTransferWriteFile($scratchPaths['authProbe'], pmssUserTransferBuildAuthProbe($cfg), 0700);
        pmssUserTransferWriteFile($scratchPaths['identityProbe'], pmssUserTransferBuildIdentityProbe($cfg), 0700);

        try {
            $rc = pmssUserTransferExecute($cfg, $home, $scratchPaths, $password, $transferStore, $sourceHeld, $targetHeld);
            $transferComplete = $rc === 0;
            return $rc;
        } finally {
            // Exactly one side may resume: source on failure, target on success.
            $eternalCleanup = pmssUserTransferEternalCleanupPlan($transferComplete, $sourceHeld, $targetHeld);
            if ($eternalCleanup['releaseSource']) {
                pmssUserTransferWriteFile($scratchPaths['sourceReleaseScript'], pmssUserTransferBuildEternalSourceCommand($cfg, null), 0700);
                runStep('Releasing source Eternals', pmssBuildCommand($scratchPaths['expect'], [$scratchPaths['sourceReleaseScript']]));
            }
            if ($eternalCleanup['holdTarget']) {
                // The preparation hold is short-lived; a partial copy must stay cold.
                runStep('Keeping incomplete target Eternals held',
                    pmssUserTransferTargetEternalCommand($cfg['localUser'], time() + 315360000));
            }
            if ($eternalCleanup['releaseTarget']) {
                runStep('Releasing target Eternals', pmssUserTransferTargetEternalCommand($cfg['localUser'], null));
                $binary = '/home/'.$cfg['localUser'].'/.mcxPikkumies/pikkumies/bin/pikkumies';
                if ($eternalCleanup['ensureTarget']) runStep('Resuming target Eternals', pmssBuildUserShellNoPamCommand($cfg['localUser'],
                    'if [ -x '.escapeshellarg($binary).' ]; then '.escapeshellarg($binary).' eternal ensure; fi'));
            }
            pmssUserTransferScratchCleanup($scratch, $scratchPaths);
            putenv('PMSS_USER_TRANSFER_PASSWORD');
        }
    } catch (RuntimeException $e) {
        $code = $e->getCode();
        if ($code === 0) {
            echo $e->getMessage();
            return 0;
        }
        return pmssCliReturnWithStderr($e->getMessage().PHP_EOL, is_int($code) && $code > 0 ? $code : 1);
    }
}
