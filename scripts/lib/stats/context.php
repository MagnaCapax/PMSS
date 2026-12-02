<?php
/**
 * Context resolution for per-account terminal stats.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

function pmssStatsContextUserNormalize(string $user): string
{
    $user = trim($user);
    if ($user === '') return '';
    if (function_exists('pmssUsernameNormalizeIfValid')) {
        $normalized = pmssUsernameNormalizeIfValid($user);
        return is_string($normalized) ? $normalized : $user;
    }
    if (function_exists('pmssNormalizeUsername')) {
        $normalized = pmssNormalizeUsername($user);
        if (function_exists('pmssUsernameIsValid') && pmssUsernameIsValid($normalized)) return $normalized;
    }
    return $user;
}

function pmssStatsContextPathResolve($candidate, string $default, bool $directoryPath = false): string
{
    $path = (string) $candidate;
    // Reject control bytes before trimming can turn malformed input into a valid path.
    $path = preg_match('/[\r\n\0]/', $path) === 1 ? '' : trim($path);
    if ($path === '' || $path[0] !== '/') $path = $default;
    return $directoryPath ? pmssDirPathNormalize($path) : $path;
}

/**
 * Resolve the effective user, home, and local PMSS paths for stats reads.
 *
 * @param array<string, string> $overrides
 * @return array<string, string>
 */
function pmssStatsResolveContext(array $overrides = []): array
{
    $user = trim((string) ($overrides['user'] ?? getenv('PMSS_STATS_USER') ?: ''));
    if ($user === '' && function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
        $entry = @posix_getpwuid(posix_geteuid());
        if (is_array($entry) && isset($entry['name'])) $user = trim((string) $entry['name']);
    }
    if ($user === '') $user = trim((string) (getenv('USER') ?: get_current_user()));
    $user = pmssStatsContextUserNormalize($user);

    $defaultHome = function_exists('pmssUsernameIsValid') && pmssUsernameIsValid($user) ? '/home/'.$user : '/home';
    if (array_key_exists('home', $overrides)) {
        $homeCandidate = (string) $overrides['home'];
    } elseif (is_string($statsHome = getenv('PMSS_STATS_HOME')) && trim($statsHome) !== '') {
        $homeCandidate = $statsHome;
    } else {
        $statsUser = array_key_exists('user', $overrides) ? $overrides['user'] : getenv('PMSS_STATS_USER');
        $shellHome = getenv('HOME');
        $homeCandidate = is_string($statsUser) && trim($statsUser) !== ''
            ? $defaultHome
            : ((is_string($shellHome) && trim($shellHome) !== '') ? $shellHome : $defaultHome);
    }

    $home = pmssStatsContextPathResolve($homeCandidate, $defaultHome, true);
    // Build the returned record in contract order; discovery fills only its missing cgroup path.
    $context = ['user' => $user, 'home' => $home];
    foreach (['config_dir' => '/etc/seedbox/config', 'socket_path' => $home.'/.rtorrent.socket',
        'version_file' => '/etc/seedbox/config/version', 'cgroup_dir' => ''] as $key => $default) {
        $context[$key] = pmssStatsContextPathResolve(array_key_exists($key, $overrides) ? $overrides[$key] : getenv('PMSS_STATS_'.strtoupper($key)),
            $default, $key === 'config_dir' || $key === 'cgroup_dir');
    }
    if ($context['cgroup_dir'] === '') {
        foreach (pmssCgroupSelfEntries() as $entry) {
            foreach (['/sys/fs/cgroup'.$entry['path'], '/sys/fs/cgroup/unified'.$entry['path']] as $candidate) {
                if (is_dir($candidate)) {
                    $context['cgroup_dir'] = $candidate;
                    break 2;
                }
            }
        }
    }

    return $context;
}
