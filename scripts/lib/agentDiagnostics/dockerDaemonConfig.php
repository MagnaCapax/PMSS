<?php
/** Read-only account Docker config inspection using the startup converge decision. @license GPL-3.0-only */

require_once __DIR__.'/../user/rootlessDockerConfig.php';

/** Require a list of recognized driver entries ending with the exact cgroupfs entry. */
function pmssDockerDaemonConfigExecOptsValid($opts): bool
{
    if (!is_array($opts) || $opts === [] || array_values($opts) !== $opts) return false;
    foreach ($opts as $entry) {
        if ($entry !== 'native.cgroupdriver=cgroupfs' && $entry !== 'native.cgroupdriver=systemd') return false;
    }
    return end($opts) === 'native.cgroupdriver=cgroupfs';
}

/** Inspect one account without creating directories, resolving data-root or writing files. */
function pmssDockerDaemonConfigInspect(?array $account): array
{
    $result = ['reason' => '', 'exists' => null, 'mtime' => null];
    $home = $account['dir'] ?? '';
    $uid = $account['uid'] ?? null;
    if (!is_int($uid) || $uid < 0 || !is_string($home) || $home === '' || $home[0] !== '/'
        || pmssFilesystemPathHasNulByte($home)) {
        $result['reason'] = 'unchecked';
        return $result;
    }
    $home = rtrim($home, '/');
    foreach ([$home, $home.'/.config', $home.'/.config/docker'] as $directory) {
        clearstatcache(true, $directory);
        $stat = @lstat($directory);
        if ($stat === false) {
            if ($directory !== $home) break; // Missing config directories are harmless.
            $result['reason'] = 'unchecked';
            return $result;
        }
        if (($stat['mode'] & 0170000) !== 0040000) {
            $result['reason'] = 'config_dir_not_directory';
            return $result;
        }
        // The converge's account-side chmod cannot succeed on foreign-owned directories.
        if ($stat['uid'] !== $uid) {
            $result['reason'] = 'config_dir_foreign_owner';
            return $result;
        }
        if ($directory === $home && !is_readable($home)) {
            $result['reason'] = 'unchecked';
            return $result;
        }
    }
    $path = $home.'/.config/docker/daemon.json';
    if (!pmssUserRootlessDockerConfigTargetIsSafe($path)) {
        $result['reason'] = 'unsafe_config_file';
        return $result;
    }
    $result['exists'] = is_file($path);
    $metadata = null;
    $raw = $result['exists'] ? pmssReadRegularFileContentsVerified($path, $uid, 1048576, $metadata) : '';
    if ($raw === null) {
        $result['reason'] = 'unchecked';
        return $result;
    }
    $result['mtime'] = $metadata['mtime'] ?? null;
    $decision = ['reason' => ''];
    $data = [];
    // Malformed account options can warn inside the existing policy; never echo account data.
    $rewrite = @pmssUserRootlessDockerConfigDecision($raw, $result['exists'], PMSS_ROOTLESS_DOCKER_START_POLICY, $decision, $data);
    if ($decision['reason'] !== '') {
        $result['reason'] = $decision['reason'];
        return $result;
    }
    // An unchanged numeric-key object must not become a list through associative decoding.
    $opts = $rewrite ? ($data['exec-opts'] ?? null) : (json_decode($raw)->{'exec-opts'} ?? null);
    if (!pmssDockerDaemonConfigExecOptsValid($opts)) $result['reason'] = 'exec_opts_not_cgroupfs';
    return $result;
}
