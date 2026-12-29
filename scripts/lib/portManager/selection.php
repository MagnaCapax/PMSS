<?php
/**
 * Service-port candidate selection and allocation policy. Loaded by portManager.php.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/../network/portProbe.php';

/** Confirm that a candidate can bind on loopback and every IPv4 interface. */
function pmssPortManagerPortIsAvailable(int $port): bool
{
    if (!pmssNetworkPortInRange($port, PMSS_PORT_MANAGER_MIN_PORT, PMSS_PORT_MANAGER_MAX_PORT)) {
        return false;
    }

    return pmssNetworkPortBindIsAvailable($port);
}

/**
 * Pick one free service port without risking an unbounded collision loop.
 *
 * @param array<int, bool> $used
 */
function pmssPortManagerSelectAvailablePort(array $used): ?int
{
    // A random order over the full range is also random over its unused subset.
    $ports = range(PMSS_PORT_MANAGER_MIN_PORT, PMSS_PORT_MANAGER_MAX_PORT);
    shuffle($ports);
    foreach ($ports as $port) {
        if (!isset($used[$port]) && pmssPortManagerPortIsAvailable($port)) return $port;
    }

    return null;
}

/** Scan and persist under the caller's lock; a current port is the replacement fallback. */
function pmssPortManagerCandidateAssign(array $context, ?int $preferredPort, ?int $currentPort, &$status): ?int
{
    $legacyDir = rtrim(pmssResolvePathFromEnv('PMSS_PORT_MANAGER_LEGACY_DIR', pmssPortManagerDefaultPath('legacy-rtorrent-ports', '/var/lib/pmss/ports')), '/');
    $used = pmssPortManagerUsedPorts($context['dir'], $legacyDir, $scanComplete);
    if (!$scanComplete) { $status = 'reservation_scan_failed'; return null; }
    // Replacement preferences were range-checked before locking; fresh allocations check here.
    $port = $preferredPort;
    if ($port === null || ($currentPort === null && !pmssNetworkPortInRange($port, PMSS_PORT_MANAGER_MIN_PORT, PMSS_PORT_MANAGER_MAX_PORT))
        || isset($used[$port]) || !pmssPortManagerPortIsAvailable($port)) {
        // Rejected replacement requests retain the current reservation without rewriting it.
        if ($currentPort !== null) return $currentPort;
        $port = pmssPortManagerSelectAvailablePort($used);
    }
    if ($port === null) { $status = 'port_range_exhausted'; return null; }
    if (!pmssPortManagerWriteAssignedPort($context['dir'], $context['file'], $port)) { $status = 'write_failed'; return null; }
    $status = 'assigned';
    return $port;
}

/**
 * Assign one managed service port, optionally adopting an existing safe port.
 *
 * @param string|null $status
 */
function pmssPortManagerAssignServicePort(string $user, string $service, ?int $preferredPort = null, &$status = null): ?int
{
    $status = 'invalid_request';
    if (!pmssValidateUsername($user) || !pmssPortManagerServiceNameIsValid($service)) {
        return null;
    }

    return pmssPortManagerAssignmentWithLock($user, $service, static function (?array $context, &$status) use ($preferredPort): ?int {
        if ($context === null) return null;
        if (!$context['present']) return pmssPortManagerCandidateAssign($context, $preferredPort, null, $status);
        $port = pmssPortManagerReadAssignedPort($context['file']);
        if ($port === null) { $status = 'invalid_existing_assignment'; return null; }
        $status = 'already_assigned';
        return $port;
    }, $status);
}

/** Honour an account preference only after validating a replacement under the shared lock. */
function pmssPortManagerRequestServicePort(string $user, string $service, ?int $preferredPort = null): ?int
{
    $assigned = pmssPortManagerAssignServicePort($user, $service, $preferredPort);
    if ($assigned === null || $preferredPort === null || $assigned === $preferredPort
        || !pmssNetworkPortInRange($preferredPort, PMSS_PORT_MANAGER_MIN_PORT, PMSS_PORT_MANAGER_MAX_PORT)) return $assigned;

    return pmssPortManagerAssignmentWithLock($user, $service, static function (?array $context, &$status) use ($preferredPort): ?int {
        if ($context === null || !$context['present']) return null;
        $assigned = pmssPortManagerReadAssignedPort($context['file']);
        if ($assigned === null || $assigned === $preferredPort) return $assigned;
        return pmssPortManagerCandidateAssign($context, $preferredPort, $assigned, $status);
    }, $status);
}
