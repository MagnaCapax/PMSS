<?php
/** Docker handover payloads and bounded container-set decoding. @license GPL-3.0-only */

require_once __DIR__.'/../user/dockerContainerIds.php';

/** Capture the same bounded container set that is stopped on the source. */
function pmssUserTransferBuildDockerQuiesce(array $cfg, string $localIdsPath): string
{
    $remote = 'R=/run/user/$(id -u); S=$R/docker.sock; '
        .'[ -S "$S" ] && command -v docker >/dev/null 2>&1 || exit 0; '
        .'ids=$(DOCKER_HOST=unix://$S docker ps -q --no-trunc | head -n 500) || exit 0; '
        .'[ -n "$ids" ] || exit 0; printf "\n"; printf "%s\n" "$ids"; '
        .'DOCKER_HOST=unix://$S docker stop -t 30 $ids >/dev/null';

    // The cap must not hide SSH/docker-stop failure behind head's successful exit.
    return pmssUserTransferBuildSshProbeScript($cfg, $remote, '', true)
        .' | head -c 65536 > '.escapeshellarg($localIdsPath)."\n"
        .'[ "${PIPESTATUS[*]}" = "0 0" ]'."\n";
}

/** Restart only a caller-validated set on the source account's daemon. */
function pmssUserTransferBuildDockerStartScript(array $cfg, array $ids): string
{
    if ($ids === [] || count($ids) > 500) {
        throw new RuntimeException('Invalid Docker container ID set');
    }
    if (!pmssUserDockerContainerIdsValid($ids)) throw new RuntimeException('Invalid Docker container ID');
    $remote = 'DOCKER_HOST=unix:///run/user/$(id -u)/docker.sock docker start '
        .pmssCommandArgvShellQuote($ids).' >/dev/null 2>&1';
    return pmssUserTransferBuildSshProbeScript($cfg, $remote, "\n", true);
}

/** Keep unique, exact Docker IDs in source order and within the source cap. */
function pmssUserTransferValidDockerIds(string $raw, int $max = 500): array
{
    if ($max < 1) return [];
    $ids = [];
    foreach (explode("\n", $raw) as $line) {
        if (!pmssUserDockerContainerIdValid($line) || isset($ids[$line])) {
            continue;
        }
        $ids[$line] = true;
        if (count($ids) >= $max) {
            break;
        }
    }
    return array_keys($ids);
}

/** Rsync's routine live-source partial results can still contain the store. */
function pmssUserTransferDockerRcTransferred(int $rc): bool
{
    return in_array($rc, [0, 23, 24], true);
}

/** Move the captured container set; return failure before post-setup or target starts. */
function pmssUserTransferDockerHandover(array $cfg, string $home, array $scratchPaths, bool $recovery): int
{
    $dockerIds = [];
    $dockerQuiesceRc = 0;
    if (!$recovery) {
        $dockerQuiesceRc = runStep('Quiescing source rootless Docker containers', pmssBuildCommand($scratchPaths['expect'], [$scratchPaths['dockerQuiesceScript']]));
        $dockerIds = pmssUserTransferValidDockerIds((string) @file_get_contents($scratchPaths['dockerIds']));
        if ($dockerQuiesceRc === 0) {
            logMessage(sprintf('[INFO] Docker hand-over: %d running container(s) stopped on source', count($dockerIds)));
        }
    }
    $dockerFinalRc = $dockerIds !== [] && $dockerQuiesceRc === 0
        ? pmssUserTransferRunPasses('Pulling volatile data (containers stopped)', $scratchPaths['expect'], $scratchPaths['finalScript'], 1, 0, 0) : 0;

    // Never promote a live or failed copy. A partial stop may need source recovery.
    if ($dockerQuiesceRc !== 0 || !pmssUserTransferDockerRcTransferred($dockerFinalRc)) {
        if ($dockerIds !== []) {
            pmssUserTransferWriteFile($scratchPaths['dockerStartScript'], pmssUserTransferBuildDockerStartScript($cfg, $dockerIds), 0700);
            runStep('Restarting source rootless Docker containers', pmssBuildCommand($scratchPaths['expect'], [$scratchPaths['dockerStartScript']]));
        }
        logMessage(sprintf('[ERR] Docker hand-over failed (quiesce rc=%d, final rc=%d); target containers not started', $dockerQuiesceRc, $dockerFinalRc));
        return 1;
    }

    pmssUserTransferPostSetup($cfg, $home, $scratchPaths);

    if ($dockerIds !== []) {
        $dockerUtility = dirname(__DIR__, 2).'/util/userDocker.php';
        if (runStep('Starting rootless Docker for '.$cfg['localUser'], pmssBuildCommand('php', [$dockerUtility, $cfg['localUser'], 'start'])) !== 0) {
            throw new RuntimeException('Target rootless Docker start failed', 1);
        }
        // runStep records its command; keep container IDs in private scratch.
        pmssUserTransferWriteFile($scratchPaths['dockerStartScript'], "#!/bin/bash\nset -e\n".pmssBuildCommand('php', array_merge([$dockerUtility, $cfg['localUser'], 'start-containers'], $dockerIds))."\n", 0700);
        if (runStep('Starting transferred containers', pmssBuildCommand($scratchPaths['dockerStartScript'])) !== 0) {
            throw new RuntimeException('Target Docker container start failed', 1);
        }
    }
    return 0;
}
