<?php
/**
 * Three-way comparison of the PMSS user database, /home directories and /etc/passwd.
 *
 * One definition shared by util/checkUsers.php and util/accountIntegrity.php.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/../users.php';

/**
 * Compare three name lists. Key order is the output contract of checkUsers.php --json.
 *
 * @param array<int,string> $cacheUsers  names in the user database
 * @param array<int,string> $homeUsers   names of home directories
 * @param array<int,string> $passwdUsers names of passwd entries whose home is under /home
 * @return array<string,array<int,string>>
 */
function pmssUserConsistencyCompare(array $cacheUsers, array $homeUsers, array $passwdUsers): array
{
    return [
        'consistent'   => array_values(array_intersect($cacheUsers, $homeUsers, $passwdUsers)),
        'db_only'      => array_values(array_diff($cacheUsers, $homeUsers, $passwdUsers)),
        'home_only'    => array_values(array_diff($homeUsers, $cacheUsers)),
        'passwd_only'  => array_values(array_diff($passwdUsers, $cacheUsers, $homeUsers)),
        'db_users'     => $cacheUsers,
        'home_users'   => $homeUsers,
        'passwd_users' => $passwdUsers,
    ];
}

/** Read the live database, /home and /etc/passwd and compare them. */
function pmssUserConsistencyRead(): array
{
    $db = new users();
    return pmssUserConsistencyCompare(array_keys($db->getUsers()), users::listHomeDirectories(), users::listPasswdUsers());
}
