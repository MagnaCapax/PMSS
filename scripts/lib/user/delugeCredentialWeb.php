<?php
/** Deluge WebUI credential hashing and web-before-auth synchronization with rollback. @license GPL-3.0-only */

/** Resolve the Deluge Web UI config path for a user. */
function pmssDelugeWebConfPath(string $username): string
{
    return dirname(pmssDelugeConfigPath($username)).'/web.conf';
}

/** Write the Web UI hash that corresponds to a Deluge service password. */
function pmssDelugeWebPasswordWrite(string $webConfPath, string $password, string $owner): bool
{
    if ($password === '' || !pmssUserFilePathIsSafe($webConfPath) || !pmssRegularFilePathIsReadable($webConfPath)) {
        return false;
    }

    $parsed = pmssDelugeReadWebConf($webConfPath);
    if (!is_array($parsed) || !is_array($parsed['meta'] ?? null) || !is_array($parsed['config'] ?? null)) {
        return false;
    }

    $config = $parsed['config'];
    $salt = $config['pwd_salt'] ?? '';
    if (!is_string($salt) || strlen($salt) !== 40 || !ctype_xdigit($salt)
        || pmssDelugeLegacySalt($salt)) {
        $salt = bin2hex(random_bytes(20));
    }

    $hash = sha1($salt.$password);
    if (($config['pwd_salt'] ?? '') === $salt && ($config['pwd_sha1'] ?? '') === $hash) {
        return true;
    }

    $config['pwd_salt'] = $salt;
    $config['pwd_sha1'] = $hash;
    pmssDelugeNormalizeEmptySessionsObject($config);

    return pmssDelugeWriteWebConf($webConfPath, $parsed['meta'], $config, $owner);
}

/** Apply one service password to web.conf then auth; restore web.conf if auth refuses it. */
function pmssDelugeServicePasswordApply(string $username, string $password): bool
{
    if ($password === '') {
        return false;
    }

    $authPath = pmssDelugeAuthPath($username);
    $webConfPath = pmssDelugeWebConfPath($username);
    if (!pmssUserFilePathIsSafe($authPath) || !pmssUserFilePathIsSafe($webConfPath)) {
        return false;
    }

    $originalWebConfig = pmssDelugeReadWebConf($webConfPath);
    if (!is_array($originalWebConfig) || !is_array($originalWebConfig['meta'] ?? null) || !is_array($originalWebConfig['config'] ?? null)) {
        return false;
    }

    if (!pmssDelugeWebPasswordWrite($webConfPath, $password, $username)) {
        return false;
    }

    if (pmssDelugeAuthWriteLocalclientPassword($authPath, $password, $username)) {
        return true;
    }

    pmssDelugeWriteWebConf($webConfPath, $originalWebConfig['meta'], $originalWebConfig['config'], $username);
    return false;
}
