<?php
/** Join customer live-statistics slots and derive window summaries and trend series. */

if (!function_exists('pmssStatsLiveRows')) {
    /** Node samples of the last $window seconds joined with this user's sample of the same slot. */
    function pmssStatsLiveRows(array $node, array $mine, $now, $window) {
        $byTime = array();
        foreach ($mine as $u) {
            if (is_array($u) && isset($u['t'])) $byTime[(int) $u['t']] = $u;
        }
        $rows = array();
        foreach ($node as $n) {
            if (!is_array($n) || !isset($n['t'], $n['dt'], $n['ct'], $n['cb'], $n['mu'], $n['mt'], $n['tx'], $n['rx']) || $n['t'] <= $now - $window || $n['t'] > $now) continue;
            $rows[] = array('node' => $n, 'user' => isset($byTime[(int) $n['t']]) ? $byTime[(int) $n['t']] : array());
        }
        return $rows;
    }
}

if (!function_exists('pmssStatsLiveSummary')) {
    /** Average CPU/RAM percent and network Mbit/s for node and user; null without rows. */
    function pmssStatsLiveSummary(array $rows) {
        if ($rows === array()) return null;
        $s = array_fill_keys(array('ct', 'cb', 'cu', 'dt', 'rn', 'ru', 'tx', 'rx', 'utx', 'urx'), 0.0);
        foreach ($rows as $r) {
            $n = $r['node'];
            $u = $r['user'] + array('cpu' => 0, 'mem' => 0, 'tx' => 0, 'rx' => 0);
            $mt = max(1.0, (float) $n['mt']);
            $s['ct'] += $n['ct']; $s['cb'] += $n['cb']; $s['cu'] += $u['cpu']; $s['dt'] += $n['dt'];
            $s['rn'] += $n['mu'] / $mt; $s['ru'] += $u['mem'] / $mt;
            $s['tx'] += $n['tx']; $s['rx'] += $n['rx']; $s['utx'] += $u['tx']; $s['urx'] += $u['rx'];
        }
        $c = count($rows); $ct = max(1.0, $s['ct']); $dt = max(1.0, $s['dt']);
        return array('cpu_node' => min(100.0, $s['cb'] / $ct * 100), 'cpu_you' => min(100.0, $s['cu'] / $ct * 100),
            'ram_node' => min(100.0, $s['rn'] / $c * 100), 'ram_you' => min(100.0, $s['ru'] / $c * 100),
            'tx_node' => $s['tx'] * 8 / $dt / 1e6, 'tx_you' => $s['utx'] * 8 / $dt / 1e6,
            'rx_node' => $s['rx'] * 8 / $dt / 1e6, 'rx_you' => $s['urx'] * 8 / $dt / 1e6);
    }
}

if (!function_exists('pmssStatsLiveSeries')) {
    /** Rows averaged into at most $points buckets of [node, you] per metric. */
    function pmssStatsLiveSeries(array $rows, $points) {
        $out = array('cpu' => array(), 'ram' => array(), 'tx' => array(), 'rx' => array());
        foreach ($rows === array() ? array() : array_chunk($rows, max(1, (int) ceil(count($rows) / $points))) as $chunk) {
            $s = pmssStatsLiveSummary($chunk);
            foreach ($out as $k => $unused) $out[$k][] = array($s[$k.'_node'], $s[$k.'_you']);
        }
        return $out;
    }
}
