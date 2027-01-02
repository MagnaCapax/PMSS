<?php
/**
 * D-Bus / runtime system policy hardening for update-step2 system preparation.
 *
 * systemd exposes several cross-user disclosure channels on shared hosts:
 * the systemd1 bus interface, login1 session enumeration, the world-readable
 * runtime metadata below /run/systemd/{users,sessions,transient} and the
 * listing of logind's linger flags, which are named after accounts.
 * The artifact registry below keeps the protections in one ordered model
 * so rendering, installation, and orchestration cannot drift independently.
 *
 * Root remains unaffected by the D-Bus rules: vendor user="root" policies are
 * applied after the default context. The systemd1 destination and its signals
 * are denied as a whole: unit descriptions can carry account names and command
 * lines, and a bus policy cannot limit lookups to one's own units (ADR 0423).
 * Each account's own `systemctl --user` is not on this bus; its manager makes one
 * call (AttachProcessesToUnit) and hears one signal (Agent.Released) on it, and
 * both stay allowed.
 * login1 is destination-denied with only self-PID queries re-allowed.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/../managedPath.php';
require_once __DIR__.'/../runtime/processes.php';

/**
 * Return the complete ordered set of disclosure-hardening artifacts.
 *
 * Artifact content is generated solely from this registry. Keeping filenames,
 * labels, policy members, and tmpfiles paths together eliminates the former
 * per-channel basename/render/install function families.
 *
 * @return array<int, array<string, mixed>>
 */
function pmssSystemdDbusDisclosureArtifacts(): array
{
    $login1Allows = '';
    foreach (['GetSessionByPID', 'GetUserByPID'] as $member) {
        $login1Allows .= "                <allow send_destination=\"org.freedesktop.login1\"\n"
            ."                       send_interface=\"org.freedesktop.login1.Manager\"\n"
            ."                       send_member=\"".$member."\"/>\n";
    }

    $xmlHeader = '<?xml version="1.0"?>'."\n"
        .'<!DOCTYPE busconfig PUBLIC "-//freedesktop//DTD D-BUS Bus Configuration 1.0//EN"'."\n"
        .'        "https://www.freedesktop.org/standards/dbus/1.0/busconfig.dtd">'."\n";

    return [
        [
            'kind' => 'dbus',
            'basename' => '10-pmss-systemd1-restrict.conf',
            'label' => 'systemd1 D-Bus access policy',
            'content' => $xmlHeader
                .'<!-- PMSS-managed: close the system service manager to non-root callers (ADR 0423).'."\n"
                .'     Denies calls to it and its unit signals. Root is spared by its own stanza. An account\'s'."\n"
                .'     own user service manager keeps the two things it uses here: attaching its own'."\n"
                .'     processes to its scopes, and the cgroup release notice (legacy cgroup v1 only).'."\n"
                .'     Managed by scripts/lib/update/systemPrep/dbusPolicyHardening.php; edits are overwritten. -->'."\n"
                .'<busconfig>'."\n"
                .'        <policy context="default">'."\n"
                .'                <deny send_destination="org.freedesktop.systemd1"/>'."\n"
                .'                <allow send_destination="org.freedesktop.systemd1"'."\n"
                .'                       send_interface="org.freedesktop.systemd1.Manager"'."\n"
                .'                       send_member="AttachProcessesToUnit"/>'."\n"
                .'                <deny receive_sender="org.freedesktop.systemd1" receive_type="signal"/>'."\n"
                .'                <allow receive_sender="org.freedesktop.systemd1"'."\n"
                .'                       receive_interface="org.freedesktop.systemd1.Agent"'."\n"
                .'                       receive_member="Released" receive_type="signal"/>'."\n"
                .'        </policy>'."\n"
                .'</busconfig>'."\n",
        ],
        [
            'kind' => 'dbus',
            'basename' => '10-pmss-login1-restrict.conf',
            'label' => 'logind D-Bus enumeration policy',
            'content' => $xmlHeader
                .'<!-- PMSS-managed: restrict non-root logind access (privacy hardening).'."\n"
                .'     Denies the login1 destination for the default context (closes session/roster'."\n"
                .'     enumeration incl. the Introspect+Properties path bypass); self-PID lookups stay'."\n"
                .'     allowed; root is spared by its own stanza in the base policy.'."\n"
                .'     Managed by scripts/lib/update/systemPrep/dbusPolicyHardening.php; edits are overwritten. -->'."\n"
                .'<busconfig>'."\n"
                .'        <policy context="default">'."\n"
                .'                <deny send_destination="org.freedesktop.login1"/>'."\n"
                .$login1Allows
                .'        </policy>'."\n"
                .'</busconfig>'."\n",
        ],
        [
            'kind' => 'tmpfiles',
            'basename' => 'pmss-run-systemd-users.conf',
            'label' => '/run/systemd/users tmpfiles policy',
            'runtime_path' => '/run/systemd/users',
            'description' => 'Restricting /run/systemd/users directory mode',
            'content' => "# PMSS-managed: restrict the /run/systemd/users directory (UID->username map) to root.\n"
                ."# dbus-daemon (group messagebus) reads it to authenticate connections; systemd 241 keeps the\n"
                ."# 0750 mode, so without the ACL dbus, logind and SSH logins stall after a reboot.\n"
                ."# Managed by scripts/lib/update/systemPrep/dbusPolicyHardening.php; edits are overwritten.\n"
                ."d /run/systemd/users 0750 root root -\n"
                ."a+ /run/systemd/users - - - - group:messagebus:r-x\n",
        ],
        [
            'kind' => 'tmpfiles',
            'basename' => 'pmss-run-systemd-sessions.conf',
            'label' => '/run/systemd/sessions tmpfiles policy',
            'runtime_path' => '/run/systemd/sessions',
            'description' => 'Restricting /run/systemd/sessions directory mode',
            'content' => "# PMSS-managed: restrict the /run/systemd/sessions directory (per-session REMOTE_HOST/client IP) to root.\n"
                ."# Managed by scripts/lib/update/systemPrep/dbusPolicyHardening.php; edits are overwritten.\n"
                ."d /run/systemd/sessions 0750 root root -\n",
        ],
        [
            'kind' => 'tmpfiles',
            'basename' => 'pmss-run-systemd-transient.conf',
            'label' => '/run/systemd/transient tmpfiles policy',
            'runtime_path' => '/run/systemd/transient',
            'description' => 'Restricting /run/systemd/transient directory mode',
            'content' => "# PMSS-managed: restrict the /run/systemd/transient directory to root. It holds the unit files of session\n"
                ."# and run scopes, whose descriptions carry account names and command lines (ADR 0423).\n"
                ."# Managed by scripts/lib/update/systemPrep/dbusPolicyHardening.php; edits are overwritten.\n"
                ."d /run/systemd/transient 0750 root root -\n",
        ],
        [
            'kind' => 'tmpfiles',
            'basename' => 'pmss-linger-directory.conf',
            'label' => '/var/lib/systemd/linger tmpfiles policy',
            'runtime_path' => '/var/lib/systemd/linger',
            'description' => 'Restricting /var/lib/systemd/linger directory mode',
            'content' => "# PMSS-managed: linger flags are named after accounts: traversable, never listable (ADR 0118).\n"
                ."# Managed by scripts/lib/update/systemPrep/dbusPolicyHardening.php; edits are overwritten.\n"
                ."d /var/lib/systemd/linger 0751 root root -\n",
        ],
        [
            'kind' => 'logind',
            'basename' => '10-pmss-linger-directory-mode.conf',
            'label' => 'logind linger directory mode drop-in',
            'content' => "# PMSS-managed: logind resets the mode of its linger state directory on every start (ADR 0118).\n"
                ."# Managed by scripts/lib/update/systemPrep/dbusPolicyHardening.php; edits are overwritten.\n"
                ."[Service]\n"
                ."StateDirectoryMode=0751\n",
        ],
        [
            'kind' => 'logind',
            'basename' => '10-pmss-run-directory-mode.conf',
            'label' => 'logind runtime directory mode drop-in',
            // Only safe where the messagebus ACL on /run/systemd/users is proven.
            'needs_users_acl' => true,
            'content' => "# PMSS-managed: systemd 247+ logind resets its /run/systemd directories to 0755 on every start.\n"
                ."# Keep them 0750 (UID->username map, per-session client IPs). With 0750 and no messagebus ACL on\n"
                ."# /run/systemd/users logind itself cannot start, so the ACL is re-applied before every start.\n"
                ."# Managed by scripts/lib/update/systemPrep/dbusPolicyHardening.php; edits are overwritten.\n"
                ."[Service]\n"
                ."RuntimeDirectoryMode=0750\n"
                ."ExecStartPre=-/bin/systemd-tmpfiles --create /etc/tmpfiles.d/pmss-run-systemd-users.conf\n",
        ],
    ];
}

/**
 * Ensure all four systemd cross-user disclosure channels are hardened.
 *
 * Each artifact converges independently and degrades to a warning or skip, so
 * one unavailable policy location does not prevent the remaining protections.
 */
function pmssEnsureSystemdDbusDisclosureHardening(?callable $logger = null): void
{
    $log = $logger ?: 'logMessage';
    $logindArtifacts = [];
    foreach (pmssSystemdDbusDisclosureArtifacts() as $artifact) {
        if ($artifact['kind'] === 'logind') {
            $logindArtifacts[] = $artifact;
            continue;
        }
        if ($artifact['kind'] === 'dbus') {
            $dir = pmssResolvePathFromEnv('PMSS_DBUS_SYSTEM_POLICY_DIR', '/etc/dbus-1/system.d');
            $directoryFailure = '[WARN] Unable to create D-Bus system policy directory: '.$dir;
        } else {
            $dir = pmssResolvePathFromEnv('PMSS_TMPFILES_DIR', '/etc/tmpfiles.d');
            $directoryFailure = '[WARN] Unable to create tmpfiles.d directory: '.$dir;
        }

        $target = $dir.'/'.$artifact['basename'];
        if (!pmssInstallManagedPathFile($target, $artifact['content'], $artifact['label'], $log, [
            'directoryFailureMessage' => $directoryFailure,
        ])) {
            continue;
        }

        if ($artifact['kind'] === 'dbus') {
            if (!pmssSystemdActionSkip(pmssSystemdActionSkipReason('dbus.service', true, true), 'Reloading dbus for '.$artifact['label'])) {
                runStep('Reloading dbus to apply '.$artifact['label'], 'systemctl reload dbus');
            }
            continue;
        }

        if (function_exists('pmssTestModeEnabled') && pmssTestModeEnabled()) {
            pmssLogStatus('SKIP', 'Applying '.$artifact['label'].' (test mode)');
            continue;
        }

        // The tmpfiles files are installed here; pmssApplyRunSystemdDirectoryPolicy() applies them to the live directories.
    }
    $aclProven = pmssApplyRunSystemdDirectoryPolicy($log);
    $reload = [];
    foreach ($logindArtifacts as $artifact) {
        // The runtime drop-in keeps 0750 across logind starts, which only works where the messagebus ACL is proven on this host.
        if (!empty($artifact['needs_users_acl']) && !$aclProven) {
            $log('[WARN] Skipping '.$artifact['label'].': the messagebus ACL on /run/systemd/users is not proven on this host');
            continue;
        }
        $dir = pmssResolvePathFromEnv('PMSS_LOGIND_DROPIN_DIR', '/etc/systemd/system/systemd-logind.service.d');
        $target = $dir.'/'.$artifact['basename'];
        if (pmssInstallManagedPathFile($target, $artifact['content'], $artifact['label'], $log, [
            'directoryFailureMessage' => '[WARN] Unable to create logind drop-in directory: '.$dir,
        ])) {
            $reload[] = $artifact['label'];
        }
    }
    $labels = implode(' and ', $reload);
    if ($reload !== [] && !pmssSystemdActionSkip(pmssSystemdActionSkipReason(null, true, true), 'Reloading systemd for '.$labels)) {
        runStep('Reloading systemd to read '.$labels, 'systemctl daemon-reload');
    }
    if (!pmssSystemdActionSkip(pmssSystemdActionSkipReason('dbus.service', true, true), 'Checking the service manager bus rule')) {
        pmssSystemdManagerRuleCheck($log);
    }
}

/**
 * Ask the bus for the service manager as the account nobody. dbus skips a rule file it cannot parse and still
 * reports a successful reload, so only a call shows whether the rule is in effect. An answered call marks this
 * update run as failed (ADR 0423).
 */
function pmssSystemdManagerRuleCheck(
    callable $log,
    string $command = 'timeout --kill-after=5s 30s runuser -u nobody -- busctl --system get-property org.freedesktop.systemd1 /org/freedesktop/systemd1 org.freedesktop.systemd1.Manager Version'
): void {
    $output = [];
    $rc = 1;
    exec($command.' 2>&1', $output, $rc);
    if ($rc === 0) {
        $GLOBALS['PMSS_ACCESS_RULES_LOADED'] = false;
        $log('[ERROR] The service manager bus rule is not in effect: a call by nobody was answered (see journalctl -u dbus)');
    } elseif (stripos(implode("\n", $output), 'Access denied') === false) {
        $log('[WARN] Could not check the service manager bus rule (rc='.$rc.')');
    }
}

/**
 * Apply the installed tmpfiles policies to the live /run/systemd directories.
 *
 * logind resets the modes on every start, so the policy is re-asserted on every run. The users directory goes
 * first, because 0750 without the messagebus ACL stops logind from starting (GH mcxVainamoinen#1606, reproduced
 * on Debian 11): when the ACL is not there afterwards the mode is put back to 0755 and a warning is logged.
 * Returns true when the users directory is 0750 with the ACL on this host (or, in test and dry runs where nothing is applied,
 * when the users policy file is installed), which is the proof the logind drop-in needs.
 */
function pmssApplyRunSystemdDirectoryPolicy(callable $log): bool
{
    $dir = pmssResolvePathFromEnv('PMSS_TMPFILES_DIR', '/etc/tmpfiles.d');
    $usersPolicy = $dir.'/pmss-run-systemd-users.conf';
    if (pmssSystemdActionSkip(pmssSystemdActionSkipReason(null, true, true), 'Applying /run/systemd directory policy')) {
        return is_file($usersPolicy);
    }
    $proven = false;
    if (is_file($usersPolicy) && is_dir('/run/systemd/users')) {
        runStep('Applying /run/systemd/users policy', 'systemd-tmpfiles --create '.escapeshellarg($usersPolicy));
        $listing = (string) @shell_exec('ls -ld /run/systemd/users 2>/dev/null');
        if (preg_match('/^drwxr-x---(\\+)\\s/', $listing) === 1) {
            $proven = true;
        } else {
            @chmod('/run/systemd/users', 0755);
            $log('[WARN] /run/systemd/users is not 0750 with the messagebus ACL after the policy run: mode put back to 0755');
        }
    }
    foreach (['/run/systemd/sessions' => 'pmss-run-systemd-sessions.conf', '/run/systemd/transient' => 'pmss-run-systemd-transient.conf',
        '/var/lib/systemd/linger' => 'pmss-linger-directory.conf'] as $path => $basename) {
        if (is_file($dir.'/'.$basename) && is_dir($path)) {
            runStep('Applying '.$path.' policy', 'systemd-tmpfiles --create '.escapeshellarg($dir.'/'.$basename));
        }
    }
    return $proven;
}
