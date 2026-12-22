#!/usr/bin/env php
<?php
/**
 * Disable a user account and present a friendly suspended landing page.
 *
 * Locks the Unix account, sets an immediate expiry, and swaps the web root
 * to a suspended notice while preserving the original content under
 * /home/<user>/www-disabled. Also refreshes nginx user config so the UI
 * reflects the suspension immediately.
 *
 * @author    Aleksi Ursin <123067457+MagnaCapax@users.noreply.github.com>
 * @copyright 2010-2025 Magna Capax Finland Oy
 *
 * @license GPL-3.0-only
 */
require_once __DIR__.'/lib/userLifecycle.php';
require_once __DIR__.'/lib/homeMount.php';
require_once __DIR__.'/lib/runtime/stdoutHeartbeat.php';
require_once __DIR__.'/lib/user/directories.php';
require_once __DIR__.'/lib/lighttpd/userFileWrite.php';

pmssStdoutHeartbeatStartForStdout();

// Guard: PMSS requires /home to be a separately mounted filesystem. Suspending
// a user when /home is unavailable would fail or act on stale paths.
pmssRequireHomeMounted('suspend.php');

['username' => $username, 'homeDir' => $homeDir, 'activeRoot' => $activeRoot, 'disabledRoot' => $disabledRoot] = pmssUserLifecycleRequireUserRoots($argv, 'suspend.php', 'suspend');
// usermod and killall -u take any passwd name; a uid-0 alias or system uid must not reach them (ADR 0358).
pmssUserLifecycleRequireSignalSafe('suspend', $username);
pmssUserLifecycleContextLogHomeInfo('suspend', 'start', $username, $homeDir);

// Lock, expire and kill first, on every run, so these steps never depend on the web-root state read below
// and a refusal further down leaves the account already locked.
pmssUserLifecycleRunSteps('suspend', $username, array(
    array('lock_account', 'usermod -L '.escapeshellarg($username)),
    array('set_expiry', 'usermod --expiredate 1 '.escapeshellarg($username)),
    array('list_processes', 'ps aux|grep '.escapeshellarg($username)),
    array('kill_processes', 'killall -9 -u '.escapeshellarg($username)),
), false);

['activeRootExists' => $activeRootExists, 'disabledRootExists' => $disabledRootExists] = pmssUserLifecycleRequireWebRootState('suspend', $username, $homeDir, $activeRoot, $disabledRoot);

// Canonical suspended detection: only the presence of www-disabled matters for the web-root swap.
if ($disabledRootExists) {
    pmssUserLifecycleSetSuspendedState($username, true);
    pmssUserLifecycleContextLogStatusMessage('suspend', 'already_suspended', $username, 'SKIP', 'User already suspended');
    die("User already suspended\n");
}

// Best-effort archive of the original web root. We only create a placeholder
// landing page if the original content is safely moved aside.
if ($activeRootExists) {
    if (!pmssAccountPathRun($username, $homeDir, [$activeRoot],
        'mv -T -- '.escapeshellarg($activeRoot).' '.escapeshellarg($disabledRoot))) {
        pmssUserLifecycleContextLogStatusMessage(
            'suspend',
            'archive_web_root',
            $username,
            'ERR',
            'Failed to archive active web root; suspended marker was not created',
            array('active_root' => $activeRoot, 'disabled_root' => $disabledRoot)
        );
        fwrite(STDERR, "Error: failed to archive {$activeRoot}; suspension aborted\n");
        pmssSuspendExpireAndKill($username);
        exit(1);
    }
}

// The canonical suspended marker is www-disabled. Ensure it exists even when the
// user did not have a www/ directory at suspend time (rare legacy state).
if (!pmssPathExistsOrLink($disabledRoot)) {
    pmssEnsureUserHomeDir($username, $homeDir, 'www-disabled', 0755);
}

// Create placeholder landing only when we did not leave an existing www/ in place.
$landingCreated = false;
$landingMessage = '';
if (!is_dir($activeRoot)) {
    $landingCreated = pmssCreateSuspendedLanding($homeDir, $username);
    if (!$landingCreated) {
        $landingMessage = 'Suspended landing page could not be written';
    }
} else {
    $landingMessage = 'Existing www/ not replaced; please inspect manually';
}
// Account-side file work runs through runuser without PAM account checks, so it works on the expired
// account; expire again and kill anything left from those steps.
pmssSuspendExpireAndKill($username);

// Best-effort: mirror the suspension marker into the config store.
pmssUserLifecycleSyncSuspendedState($username, $disabledRoot);
pmssUserLifecycleRefreshManagedNginxConfig('suspend', $username, false);

pmssUserLifecycleContextLogStatusMessage(
    'suspend',
    'end',
    $username,
    $landingMessage === '' ? 'OK' : 'WARN',
    $landingMessage === '' ? 'User suspended' : $landingMessage,
    array(
        'home_dir' => $homeDir,
        'landing_created' => $landingCreated,
    )
);

/** Expire the account after account-side work and stop any new processes. */
function pmssSuspendExpireAndKill(string $username): void
{
    pmssUserLifecycleRunSteps('suspend', $username, array(
        array('set_expiry', 'usermod --expiredate 1 '.escapeshellarg($username)),
        array('kill_processes_after_expiry', 'killall -9 -u '.escapeshellarg($username)),
    ), false);
}

/**
 * Generate the suspended landing page content.
 *
 * @return bool True when both index.html files were written successfully.
 */
function pmssCreateSuspendedLanding(string $homeDir, string $username): bool
{
    $suspendRoot = $homeDir.'/www';
    $publicDir = $suspendRoot.'/public';

    if (!pmssEnsureUserHomeDir($username, $homeDir, 'www', 0755)) {
        echo "Failed to create {$suspendRoot}\n";
        return false;
    }
    if (!pmssEnsureUserHomeDir($username, $homeDir, 'www/public', 0755)) {
        echo "Failed to create {$publicDir}\n";
        return false;
    }

    $templatePath = '/etc/seedbox/config/template.suspended.notice.html';
    $template = @file_get_contents($templatePath);
    if ($template === false || trim($template) === '') {
        $html = pmssSuspendedFallbackHtml($username);
    } else {
        $html = str_replace(
            ['##USERNAME##', '##SUPPORT_URL##'],
            [htmlspecialchars($username, ENT_QUOTES, 'UTF-8'), 'https://pulsedmedia.com/contact/'],
            $template
        );
    }
    $rootResult = pmssReplaceAccountFile($username, $homeDir, $suspendRoot.'/index.html', $html, 0644, true);
    $publicResult = pmssReplaceAccountFile($username, $homeDir, $publicDir.'/index.html', $html, 0644, true);
    return $rootResult && $publicResult;
}

/**
 * Minimal inline fallback when template is unavailable.
 */
function pmssSuspendedFallbackHtml(string $username): string
{
    $safeUser = htmlspecialchars($username, ENT_QUOTES, 'UTF-8');
    return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <title>Account Suspended</title>
  <style>
    body { font-family: sans-serif; background: #111; color: #f4f4f4; text-align: center; padding: 3rem; }
    .card { max-width: 540px; margin: 0 auto; background: #1e1e1e; padding: 2.5rem; border-radius: 12px; box-shadow: 0 4px 12px rgba(0,0,0,0.4); }
    h1 { margin-bottom: 1rem; font-size: 2rem; }
    p { line-height: 1.6; }
    a { color: #8cc8ff; }
  </style>
</head>
<body>
  <div class="card">
    <h1>Account Suspended</h1>
    <p>The account <strong>{$safeUser}</strong> is temporarily unavailable.</p>
    <p>Please contact support if you believe this is a mistake.</p>
    <p><a href="https://pulsedmedia.com/contact/">pulsedmedia.com/contact/</a></p>
  </div>
</body>
</html>
HTML;
}
