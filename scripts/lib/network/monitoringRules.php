<?php
/** Render egress accounting and loopback owner policy without host effects. @license GPL-3.0-only */

/** Accept only numeric Linux UIDs before interpolating owner matches. */
function networkMonitoringOwnerUid($value): ?int
{
    if (!is_int($value) && !is_string($value)) return null;
    $uid = pmssUnsignedDecimalIntParse((string) $value);
    return $uid !== null && $uid <= 4294967294 ? $uid : null;
}

/** Render egress accounting and owner rules for registered loopback WebUI ports. */
function networkMonitoringRulesRender(array $userUids, array $localnets, array $webUiPorts = []): string
{
    $lastLocalNet = $localnets ? end($localnets) : '';
    $ownerRules = '';
    foreach ($userUids as $user => $value) {
        $uid = networkMonitoringOwnerUid($value);
        if ($uid === null || !is_array($webUiPorts[$user] ?? null)) continue;
        $seenPorts = [];
        foreach ($webUiPorts[$user] as $value) {
            $port = pmssNetworkPortParseDigits($value, 1024);
            if ($port === null || isset($seenPorts[$port])) continue;
            $seenPorts[$port] = true;
            // Loopback service ports accept connections only from the owning account and root.
            $ownerRules .= "/sbin/iptables -A OUTPUT -o lo -p tcp --syn --dport {$port} -m owner ! --uid-owner {$uid} -m owner ! --uid-owner 0 -j REJECT --reject-with tcp-reset\n";
        }
    }
    $rules = "/sbin/iptables -A OUTPUT -d 127.0.0.0/8 -j ACCEPT\n";
    foreach ($userUids as $thisUid) {
        foreach ($localnets as $thisLocalNet) {
            $rules .= "/sbin/iptables -A OUTPUT -d {$thisLocalNet} -m owner --uid-owner {$thisUid} -j ACCEPT\n";
        }
        if ($lastLocalNet !== '') {
            $rules .= "/sbin/iptables -A OUTPUT ! -d {$lastLocalNet} -m owner --uid-owner {$thisUid} -j MARK --set-mark {$thisUid}\n";
        }
        $rules .= "/sbin/iptables -A OUTPUT -m owner --uid-owner {$thisUid} -j ACCEPT\n";
    }
    foreach ($localnets as $thisLocalNet) {
        $rules .= "/sbin/iptables -A OUTPUT -d {$thisLocalNet} -j ACCEPT\n";
    }
    return $ownerRules.$rules;
}
