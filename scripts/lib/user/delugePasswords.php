<?php
/** Deluge service-credential lifecycle; auth, legacy detection and WebUI writes stay separate.
 * @license GPL-3.0-only
 * @author PMSS Team
 */
require_once __DIR__.'/../runtime.php';
require_once __DIR__.'/credentialGenerate.php';
pmssRequireRelativeFiles(__DIR__, ['delugeManagedConfig.php', '../lighttpd/userConfigApply.php', '../lighttpd/userFileWrite.php',
    'delugeCredentialAuth.php', 'delugeCredentialLegacy.php', 'delugeCredentialWeb.php']);

/** Generate a high-entropy Deluge service password. */
function pmssDelugeServicePasswordGenerate(int $length = 24): string
{
    return pmssCredentialGenerate($length);
}

/** Retry a legacy credential once, then keep both Deluge services stopped. */
function pmssDelugeCredentialReadyForStart(string $username): bool
{
    foreach (['pmssEnsureDelugeServicePassword', 'pmssDelugeServicePasswordRotate'] as $prepare) {
        $prepare($username, false);
        if (!pmssDelugeLegacyCredentialPresent($username)) {
            return true;
        }
    }
    pmssLogStatus('WARN', 'Deluge start refused: account credential is unavailable or shared', 1);
    pmssLogJson(['event' => 'deluge_template_credential_refused', 'level' => 'WARN']);
    return false;
}

/** Generate and apply once, preserving each caller's failure diagnostic and return value. */
function pmssDelugeServicePasswordCreate(string $username, bool $logFailure, string $failureMessage, string $fallback): string
{
    $newPassword = pmssDelugeServicePasswordGenerate();
    if (pmssDelugeServicePasswordApply($username, $newPassword)) {
        return $newPassword;
    }
    if ($logFailure && function_exists('pmssLogStatus')) {
        pmssLogStatus('WARN', $failureMessage, 1);
    }
    return $fallback;
}

/** Ensure Deluge uses a per-user service credential (not the shared template token). */
function pmssEnsureDelugeServicePassword(string $username, bool $logFailure = true): string
{
    $authPath = pmssDelugeAuthPath($username);
    $currentPassword = pmssDelugeAuthLocalclientPasswordRead($authPath);
    $templatePassword = pmssDelugeTemplateLocalclientPassword();

    if ($currentPassword !== '' && $currentPassword !== $templatePassword
        && !pmssDelugeLegacyLocalclientPassword($currentPassword)) {
        if (!pmssDelugeWebPasswordWrite(pmssDelugeWebConfPath($username), $currentPassword, $username) && $logFailure && function_exists('pmssLogStatus')) {
            pmssLogStatus('WARN', 'Deluge Web UI password hash sync failed', 1);
        }
        return $currentPassword;
    }

    return pmssDelugeServicePasswordCreate($username, $logFailure, 'Deluge service credential sync failed', $currentPassword);
}

/** Rotate the Deluge service credential and keep daemon/web auth in sync. */
function pmssDelugeServicePasswordRotate(string $username, bool $logFailure = true): string
{
    return pmssDelugeServicePasswordCreate($username, $logFailure, 'Deluge service credential rotation failed', '');
}

// Deluge account-password sync intentionally omitted: Deluge daemon auth stores
// service passwords in plaintext (all versions <= 2.1.1). Reusing the account
// password here would expose it in a readable file under the user's home
// directory. Deluge service credentials are managed separately and mirrored
// into web.conf via pmssEnsureDelugeServicePassword()/pmssDelugeServicePasswordRotate().
