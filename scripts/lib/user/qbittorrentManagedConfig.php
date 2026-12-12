<?php
/** PMSS-managed qBittorrent settings and changed-key reporting. */

/**
 * Return the PMSS-managed qBittorrent keys and their enforced values.
 *
 * Keep this list intentionally small: only settings that materially affect
 * shared-host safety or the reverse-proxy contract belong here.
 *
 * @return array<int, array{section:string,key:string,value:string}>
 */
function pmssQbittorrentManagedConfigEntries(string $compatFamily = ''): array
{
    $entries = [
        ['section' => 'BitTorrent', 'key' => 'Session\\AsyncIOThreadsCount', 'value' => '4'],
        ['section' => 'BitTorrent', 'key' => 'Session\\DiskCacheSize', 'value' => '128'],
        ['section' => 'BitTorrent', 'key' => 'Session\\DiskCacheTTL', 'value' => '120'],
        ['section' => 'BitTorrent', 'key' => 'Session\\MaxConnections', 'value' => '300'],
        ['section' => 'BitTorrent', 'key' => 'Session\\MaxConnectionsPerTorrent', 'value' => '75'],
        ['section' => 'BitTorrent', 'key' => 'Session\\Preallocation', 'value' => 'true'],
        ['section' => 'Preferences', 'key' => 'Bittorrent\\MaxConnecs', 'value' => '300'],
        ['section' => 'Preferences', 'key' => 'Bittorrent\\MaxConnecsPerTorrent', 'value' => '75'],
        ['section' => 'Preferences', 'key' => 'Downloads\\DiskWriteCacheSize', 'value' => '128'],
        ['section' => 'Preferences', 'key' => 'Downloads\\DiskWriteCacheTTL', 'value' => '120'],
        ['section' => 'Preferences', 'key' => 'Downloads\\PreAllocation', 'value' => 'true'],
        ['section' => 'Preferences', 'key' => 'WebUI\\CSRFProtection', 'value' => 'true'],
        ['section' => 'Preferences', 'key' => 'WebUI\\ClickjackingProtection', 'value' => 'true'],
        // Keep off until per-user WebUI\ServerDomains contains customer WebUI hostnames and a live test host verifies WebUI load; blind enabling risks fleet-wide 403s.
        ['section' => 'Preferences', 'key' => 'WebUI\\HostHeaderValidation', 'value' => 'false'],
    ];
    $diskIoType = pmssQbittorrentDiskIoType($compatFamily);
    if ($diskIoType !== null) {
        $entries[] = ['section' => 'BitTorrent', 'key' => 'Session\\DiskIOType', 'value' => $diskIoType];
    }
    // Reconciled with the running daemon by checkQbittorrentInstances.php (ADR 0102).
    $entries[] = ['section' => 'Preferences', 'key' => 'WebUI\\LocalHostAuth', 'value' => 'true'];
    $entries[] = ['section' => 'Preferences', 'key' => 'WebUI\\AuthSubnetWhitelistEnabled', 'value' => 'false'];
    return $entries;
}

/**
 * Refresh the PMSS-managed subset; report key names only after a successful write.
 * Callers own stopped-client checks so the watchdog can write after SIGKILL.
 */
function pmssQbittorrentApplyManagedConfig(string $username, ?string $configFile = null, array &$changedKeys = []): bool
{
    $changedKeys = [];
    $written = pmssQbittorrentConfigMutate(
        $username,
        static function (string $config) use ($username, &$changedKeys): ?string {
            $updatedConfig = $config;
            $family = pmssQbittorrentCompatFamily($username);
            if ($family === 'lt1.2') {
                $updatedConfig = pmssQbittorrentDiskIoTypeRemove($updatedConfig);
                if (!is_string($updatedConfig)) return null;
            }
            foreach (pmssQbittorrentManagedConfigEntries($family) as $entry) {
                $updatedConfig = pmssQbittorrentConfigUpsert($updatedConfig, $entry['section'], $entry['key'], $entry['value']);
                if (!is_string($updatedConfig)) {
                    return null;
                }
            }

            $updatedConfig = pmssQbittorrentIpv4ListenFill($updatedConfig);
            if (!is_string($updatedConfig)) return null;
            // Compare the complete maps to include removals, listen fill and migrated WebUI copies.
            $before = pmssQbittorrentConfigValues($config);
            $after = pmssQbittorrentConfigValues($updatedConfig);
            foreach ($before + $after as $section => $values) {
                foreach (array_keys($values + ($after[$section] ?? [])) as $key) {
                    if (($before[$section][$key] ?? null) !== ($after[$section][$key] ?? null)) {
                        $changedKeys[] = $section.'/'.$key;
                    }
                }
            }
            return $updatedConfig;
        },
        $configFile
    );
    if (!$written) $changedKeys = [];
    return $written;
}
