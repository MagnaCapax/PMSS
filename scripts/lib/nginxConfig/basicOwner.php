<?php
/**
 * Login names accepted on an account's nginx locations.
 *
 * nginx cannot decode Basic credentials, so the generator writes a regex that
 * matches the base64 form of "<name>:" at the start of the token. The match is
 * exact: a token matches only when its decoded text starts with that name and
 * the colon, whatever the password is.
 *
 * @license GPL-3.0-only
 */

require_once __DIR__.'/../lighttpd/agentWebLogin.php';

/** PCRE fragment matching the start of base64("<name>:<password>") for any password. */
function pmssNginxBasicNamePattern(string $name): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/';
    $prefix = $name.':';
    $whole = intdiv(strlen($prefix), 3) * 3;
    // Complete 3-byte groups encode to fixed characters.
    $pattern = base64_encode(substr($prefix, 0, $whole));
    $rest = substr($prefix, $whole);
    if ($rest !== '') {
        $first = ord($rest[0]);
        $pattern .= $alphabet[$first >> 2];
        if (strlen($rest) === 1) {
            // Low 2 bits fixed, next 4 bits come from the password (or padding).
            $offset = ($first & 3) << 4;
            $count = 16;
        } else {
            $second = ord($rest[1]);
            $pattern .= $alphabet[(($first & 3) << 4) | ($second >> 4)];
            $offset = ($second & 15) << 2;
            $count = 4;
        }
        // Inside a character class "+" and "/" are literal.
        return str_replace('+', '\\+', $pattern).'['.substr($alphabet, $offset, $count).']';
    }

    return str_replace('+', '\\+', $pattern);
}

/** Alternation of the login names allowed on the account's locations: the account and its agent login. */
function pmssNginxBasicOwnerPattern(string $user): string
{
    $names = [$user];
    $agent = pmssAgentWebLoginName($user);
    if ($agent !== '') {
        // Named always: the name is derived from the account name, and lighttpd still decides access.
        $names[] = $agent;
    }

    return '(?:'.implode('|', array_map('pmssNginxBasicNamePattern', $names)).')';
}
