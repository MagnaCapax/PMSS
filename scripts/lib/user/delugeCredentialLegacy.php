<?php
/** Retired Deluge credential recognition and template-password acquisition. @license GPL-3.0-only */

/** Read the legacy template default so provisioning can rotate away from it. */
function pmssDelugeTemplateLocalclientPassword(): string
{
    $templatePath = getenv('PMSS_DELUGE_AUTH_TEMPLATE_PATH');
    if (!is_string($templatePath) || trim($templatePath) === '') {
        $templatePath = '/etc/seedbox/config/template.deluge.auth';
    }

    $password = pmssDelugeAuthLocalclientPasswordRead($templatePath);
    return $password !== '##LOCALCLIENT_PASSWORD##' ? $password : '';
}

/** Match retired template values by digest, never by stored plaintext. */
function pmssDelugeLegacyLocalclientPassword(string $password): bool
{
    return hash_equals('d6ca4397ddd1d7b35e756e545ce4552baf64469f86db5723b5b335f9c88c1e97', hash('sha256', $password));
}

/** Identify the retired Web UI hash without storing it in plaintext. */
function pmssDelugeLegacyWebHash(string $hash): bool
{
    return hash_equals('bca610a7023647b092271916e97db7a519494d5f328a93545e0af5d5b62b55e4', hash('sha256', $hash));
}

/** Replace the retired shared salt while preserving account-specific salts. */
function pmssDelugeLegacySalt(string $salt): bool
{
    return hash_equals('6c2c241e0585805d6f2159ad2e62397d913a515c54cac1f218d8bedff3526961', hash('sha256', $salt));
}

/** Recognize the retired shared values without retaining them in source. */
function pmssDelugeLegacyCredentialPresent(string $username): bool
{
    $password = pmssDelugeAuthLocalclientPasswordRead(pmssDelugeAuthPath($username));
    $templatePassword = pmssDelugeTemplateLocalclientPassword();
    $web = pmssDelugeReadWebConf(pmssDelugeWebConfPath($username));
    $webHash = is_array($web) ? ($web['config']['pwd_sha1'] ?? '') : '';
    return $password === '' || $password === '##LOCALCLIENT_PASSWORD##'
        || ($templatePassword !== '' && hash_equals($templatePassword, $password))
        || pmssDelugeLegacyLocalclientPassword($password)
        || !is_string($webHash) || $webHash === '' || $webHash === '##PWD_SHA1##'
        || pmssDelugeLegacyWebHash($webHash);
}
