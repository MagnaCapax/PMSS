<?php
/**
 * Per-user update step: media-stack browser UIs move to the account path.
 *
 * The move runs the installer's --move-app-paths as the account itself, so root never
 * edits account-owned app configs. Root's shell opens the root-owned installer and feeds
 * it on stdin to bash running as the account: the account needs no read access to the
 * installer and root opens nothing in the account's home. The installer changes only
 * base URLs that still hold the value PMSS wrote and does nothing when the routes
 * already use the account path.
 *
 * @license GPL-3.0-only
 */

require_once dirname(__DIR__).'/runtime/commands.php';
require_once dirname(__DIR__, 2).'/user/log.php';

const PMSS_MEDIA_STACK_INSTALLER_PATH = '/etc/skel/install-media-stack.sh';

/**
 * Run $command as $user with an empty environment, in a session of its own (no controlling
 * terminal) and without a pty, so stdin reaches the command unchanged.
 */
function pmssUserMediaStackPathsAsUser(string $user, string $command): string
{
    return 'env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin setsid -w runuser -u '.escapeshellarg($user).' -- '.$command;
}

/** The installer's path move for one account; $asUser wraps the account-side command. */
function pmssUserMediaStackPathsMoveCommand(string $user, string $installer, callable $asUser): string
{
    $script = 'cd -- "$HOME" || exit 1; exec /bin/bash -s -- --move-app-paths';

    return 'timeout --kill-after=10s 300s '.$asUser($user, '/bin/bash -c '.escapeshellarg($script))
        .' < '.escapeshellarg($installer);
}

/**
 * Move the account's media-stack app pages when it has PMSS media-stack routes.
 * Returns 'none' (no media-stack routes), 'ok' or 'failed'; a failure is logged and never aborts
 * the account's update, and the caller leaves the account due for the next update.
 */
function pmssUserMediaStackPathsConverge(string $user, string $home = '', ?callable $run = null, string $installer = PMSS_MEDIA_STACK_INSTALLER_PATH, ?callable $asUser = null): string
{
    $home = $home !== '' ? rtrim($home, '/') : '/home/'.$user;
    $routes = $home.'/.lighttpd/custom.d/media-stack.conf';
    if (is_link($routes) || !is_file($routes)) {
        return 'none';
    }
    if (!is_file($installer) || is_link($installer)) {
        pmssUserLog($user, '[WARN] media-stack app path move skipped: installer '.$installer.' is missing');
        return 'failed';
    }

    $run = $run ?? 'runUserStep';
    $command = pmssUserMediaStackPathsMoveCommand($user, $installer, $asUser ?? 'pmssUserMediaStackPathsAsUser');
    $rc = (int) $run($user, 'Moving media-stack app pages to the account path', $command);
    pmssUserLog($user, $rc === 0 ? 'media-stack app paths checked' : sprintf('[WARN] media-stack app path move failed (rc=%d)', $rc));

    return $rc === 0 ? 'ok' : 'failed';
}
