<?php
/** Assignment path guards, persistence and transactions shared by allocation and release. */

/** Guard assignment file reads/writes/removals against symlink and type tricks. */
function pmssPortManagerAssignmentPathIsSafe(string $portDir, string $portFile): bool
{
    $portDir = rtrim($portDir, '/');
    return $portDir !== '' && dirname($portFile) === $portDir
        && is_dir($portDir) && !is_link($portDir) && pmssLockFilePathIsSafe($portFile);
}

/**
 * Resolve one managed assignment target and classify unsafe existing files.
 *
 * @return array{dir:string,file:string,present:bool}|null
 */
function pmssPortManagerAssignmentContext(string $user, string $service, ?string &$status = null): ?array
{
    $status = 'ok';
    $portDir = pmssPortManagerReservationDir();
    if ($portDir === null) {
        $status = 'port_dir_unavailable';
        return null;
    }
    $portFile = $portDir.'/'.$service.'-'.$user;
    $present = pmssPathExistsOrLink($portFile);
    if ($present && !pmssPortManagerAssignmentPathIsSafe($portDir, $portFile)) {
        $status = 'unsafe_existing_assignment';
        return null;
    }
    return ['dir' => $portDir, 'file' => $portFile, 'present' => $present];
}

/** Persist one assignment through the shared symlink-safe port writer. */
function pmssPortManagerWriteAssignedPort(string $portDir, string $portFile, int $port): bool
{
    return pmssPortManagerAssignmentPathIsSafe($portDir, $portFile)
        && pmssNetworkPortFileWrite($portFile, $port, PMSS_PORT_MANAGER_MIN_PORT, PMSS_PORT_MANAGER_MAX_PORT, 0640)
        && pmssPortManagerAssignmentPathIsSafe($portDir, $portFile)
        && pmssPortManagerReadAssignedPort($portFile) === $port;
}

/** Preflight, lock, then re-read the assignment; callbacks retain outcome reporting policy. */
function pmssPortManagerAssignmentWithLock(string $user, string $service, callable $operation, &$status)
{
    if (pmssPortManagerAssignmentContext($user, $service, $status) === null) return null;
    $lockHandle = pmssLockFileAcquire(pmssRuntimeLockPath('pmss-portManager.lock'));
    if ($lockHandle === false) { $status = 'lock_failed'; return null; }
    try {
        // Always deliver the current context, including a failed recheck, under the lock.
        $context = pmssPortManagerAssignmentContext($user, $service, $status);
        return $operation($context, $status);
    } finally {
        pmssLockHandleRelease($lockHandle);
    }
}

/** Release the current locked assignment without interpreting its stored port bytes. */
function pmssPortManagerReleaseAssignment(array $context, &$status): bool
{
    if (!$context['present']) { $status = 'not_assigned'; return true; }
    if (!pmssPortManagerAssignmentPathIsSafe($context['dir'], $context['file'])) { $status = 'unsafe_assignment_path'; return false; }
    if (!@unlink($context['file'])) { $status = 'release_failed'; return false; }
    $status = 'released';
    return true;
}
