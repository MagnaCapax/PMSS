<?php
/**
 * qBittorrent configuration helpers.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/traffic.php';
require_once __DIR__.'/qbittorrentConfig.php';
require_once __DIR__.'/qbittorrentBuild.php';
require_once __DIR__.'/../lighttpd/userFileWrite.php';
require_once __DIR__.'/qbittorrentVersion.php';
require_once __DIR__.'/qbittorrentManagedConfig.php';
require_once __DIR__.'/credentialProcess.php';
require_once __DIR__.'/qbittorrentThrottle.php';

/**
 * Resolve the canonical qBittorrent config path for a user.
 */
function pmssQbittorrentConfigPath(string $username): string
{
    return pmssUserHomeFilePath($username, '.config/qBittorrent/qBittorrent.conf');
}

/**
 * Load, transform, and atomically rewrite a user's qBittorrent config.
 */
function pmssQbittorrentConfigMutate(string $username, callable $mutator, ?string $configFile = null): bool
{
    if ($configFile === null) {
        $configFile = pmssQbittorrentConfigPath($username);
    }
    $config = pmssReadRegularFileContents($configFile);
    if ($config === null) {
        return false;
    }

    $updatedConfig = $mutator($config);
    if (!is_string($updatedConfig) || $updatedConfig === $config) {
        return false;
    }

    $mode = @fileperms($configFile);

    return pmssReplaceUserFilePreservingMetadata($configFile, $updatedConfig,
        is_int($mode) ? ($mode & 0777) : 0600);
}

/**
 * Generate the qBittorrent PBKDF2 password hash format.
 */
function pmssQbittorrentPasswordHashGenerate(string $password): string
{
    $salt = random_bytes(16);
    $hash = hash_pbkdf2('sha512', $password, $salt, 100000, 64, true);

    return '@ByteArray(' . base64_encode($salt) . ':' . base64_encode($hash) . ')';
}

/**
 * Update the qBittorrent WebUI password hash inside the config file.
 */
function pmssQbittorrentApplyPassword(string $username, string $password, ?string $configFile = null): bool
{
    return pmssQbittorrentConfigMutate(
        $username,
        static function (string $config) use ($password): ?string {
            return pmssQbittorrentConfigUpsert(
                $config,
                'Preferences',
                'WebUI\\Password_PBKDF2',
                pmssQbittorrentPasswordHashGenerate($password)
            );
        },
        $configFile
    );
}

/**
 * Update qBittorrent config with a new WebUI password hash.
 */
function pmssUpdateQbittorrentPassword(string $username, string $password): bool
{
    return pmssQbittorrentApplyPassword($username, $password);
}

/** Write the user-owned config with the account's privileges. */
function pmssUpdateQbittorrentPasswordAsUser(string $username, string $password): bool
{
    require_once __DIR__.'/qbittorrentStoppedConfig.php';
    $identity = function_exists('posix_getpwnam') ? @posix_getpwnam($username) : false;
    if (!is_array($identity) || !function_exists('posix_geteuid')) {
        return false;
    }
    $home = dirname(dirname(dirname(pmssQbittorrentConfigPath($username))));
    if (posix_geteuid() === (int) $identity['uid']) {
        return pmssQbittorrentPasswordApplyStopped($username, $home, $password);
    }
    if (posix_geteuid() !== 0) {
        return false;
    }

    // Load the operator library before the child switches to the account identity.
    $code = 'require_once '.var_export(__DIR__.'/qbittorrentStoppedConfig.php', true).";\n".<<<'PHP'
$account = posix_getpwnam($argv[1]);
if (!is_array($account)
    || !posix_initgroups($argv[1], (int) $account['gid'])
    || !posix_setgid((int) $account['gid'])
    || !posix_setuid((int) $account['uid'])) exit(1);
$password = fgets(STDIN);
if (!is_string($password)) exit(1);
$password = preg_replace('/\r?\n$/', '', $password);
exit(is_string($password) && $password !== ''
    && pmssQbittorrentPasswordApplyStopped($argv[1], $argv[2], $password) ? 0 : 1);
PHP;
    $output = [];
    $command = pmssBuildCommand(PHP_BINARY, ['-r', $code, $username, $home]);
    $status = pmssCredentialProcessRun($command, $password, $output, false, 45);
    if ($status !== 0) error_log('PMSS qBittorrent: password synchronization failed; see the account notice.');
    return $status === 0;
}
