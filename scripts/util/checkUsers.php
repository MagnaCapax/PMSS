#!/usr/bin/env php
<?php
/**
 * Compare PMSS user database entries against home directories and /etc/passwd.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/../lib/users.php';
require_once __DIR__.'/../lib/user/consistency.php';
require_once __DIR__.'/../lib/cli/optionParser.php';
require_once __DIR__.'/../lib/log.php';

if (($parsed = pmssParseCliTokensOrHelp(pmssCliArgv($argv ?? null), "Usage: checkUsers.php [--json]\n")) === null) exit(0);

$result = pmssUserConsistencyRead();

if (pmssCliOptionPresent($parsed, 'json')) {
    exit(pmssJsonEmitPayload($result, 'Failed to encode user consistency JSON.', JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

$dbOnly = $result['db_only'];
$homeOnly = $result['home_only'];
$passwdOnly = $result['passwd_only'];
$consistent = $result['consistent'];

echo "== User Dataset Comparison ==\n";

$sections = [
    ['', 'Users present in DB + /home + /etc/passwd:', $consistent],
    ["\n", 'Users only in JSON database (likely stale):', $dbOnly],
    ["\n", 'Users only in /home (missing from DB):', $homeOnly],
    ["\n", 'Users only in /etc/passwd (no home directory/DB entry):', $passwdOnly],
];

foreach ($sections as [$prefix, $label, $list]) {
    echo $prefix.$label."\n";
    echo empty($list) ? "  (none)\n" : "  - ".implode("\n  - ", $list)."\n";
}
