<?php
/**
 * Live stats block for the customer panel: node total versus your own share.
 *
 * Averages for 15 min / 1 h / 24 h plus a 24 h trend as inline SVG (no JavaScript,
 * no polling). Reads only the files written by root cron (liveStatsLog.php);
 * customers see the node total and their own numbers, never other accounts. ADR 0126.
 *
 * @license GPL-3.0-only
 * @author  PMSS Team
 */

if (!function_exists('pmssStatsLiveRingRead')) {
    /** Samples of a ring file; [] when absent, a symlink or malformed. */
    function pmssStatsLiveRingRead($path) {
        $d = is_link($path) || !is_file($path) ? null : json_decode((string) @file_get_contents($path), true);
        return is_array($d) && is_array($d['samples'] ?? null) ? $d['samples'] : array();
    }
}
require_once __DIR__.'/statsLiveModel.php';
require_once __DIR__.'/statsLiveVisual.php';
if (!function_exists('pmssStatsLiveRender')) {
    /** Print the block; a short notice until the first samples exist. */
    function pmssStatsLiveRender() {
        $account = function_exists('posix_getpwuid') ? posix_getpwuid(posix_geteuid()) : false;
        $node = pmssStatsLiveRingRead('/var/lib/pmss/public/node-live.json');
        $mine = is_array($account) ? pmssStatsLiveRingRead('/var/lib/pmss/live/'.$account['name'].'.json') : array();
        echo '<style>.live-table{width:100%;border-collapse:collapse;font-size:.9em}.live-table th{text-align:left;color:#81c784;font-weight:500;padding:6px 8px}'
            .'.live-table td{padding:6px 8px;vertical-align:top;min-width:130px}.live-bar{height:10px;background:#333;border-radius:5px;overflow:hidden}'
            .'.live-bar span{display:block;height:100%}.live-bar .live-node,.live-svg .live-node{background:#9fb8c8;stroke:#9fb8c8}.live-bar .live-you,.live-svg .live-you{background:#1e88e5;stroke:#1e88e5;stroke-width:2}'
            .'.live-txt{white-space:nowrap;margin-top:3px;color:#b0bec5;font-size:.85em}.live-svg{width:100%;height:40px}.live-svg polyline{fill:none;stroke-width:1.5}'
            .'.live-k-node{color:#9fb8c8}.live-k-you{color:#42a5f5;font-weight:600}</style>';
        echo '<div class="stats-block live-stats"><h6>Node load vs. your share</h6>';
        if ($node === array()) {
            echo '<pre>Live statistics are being collected. Check back in about 10 minutes.</pre></div>';
            return;
        }
        $latest = end($node);
        $now = (int) $latest['t'];
        $windows = array('15 min' => 900, '1 hour' => 3600, '24 hours' => 86400);
        $metrics = array('CPU' => array('cpu', '%'), 'RAM' => array('ram', '%'), 'Network out' => array('tx', ' Mbit/s'), 'Network in' => array('rx', ' Mbit/s'));
        $all = pmssStatsLiveRows($node, $mine, $now, 86400);
        $series = pmssStatsLiveSeries($all, 96);
        // Summaries depend on the window, not the metric being rendered.
        $summaries = array();
        foreach ($windows as $seconds) $summaries[] = pmssStatsLiveSummary(pmssStatsLiveRows($node, $mine, $now, $seconds));
        echo '<table class="live-table"><tr><th></th>';
        foreach ($windows as $label => $seconds) echo '<th>'.$label.'</th>';
        echo '<th>Last 24 h</th></tr>';
        foreach ($metrics as $name => $m) {
            // Use the latest sampled capacity for every window and the fixed trend scale.
            $max = $m[1] === '%' ? 100 : (float) ($latest[$m[0].'_capacity'] ?? 0);
            echo '<tr><th>'.$name.'</th>';
            foreach ($summaries as $s) {
                echo $s === null ? '<td>n/a</td>' : pmssStatsLiveCell($s[$m[0].'_node'], $s[$m[0].'_you'], $m[1], $max);
            }
            echo '<td>'.pmssStatsLiveSvg($series[$m[0]], $max).'</td></tr>';
        }
        echo '</table><div class="memory-pressure-note"><span class="live-k-node">&#9632; node</span> = whole server &nbsp; '
            .'<span class="live-k-you">&#9632; you</span> = your own usage. Thin lines show the node total and your own usage for each row over the last 24 hours. Averages of 5-minute samples; you only see the node total and your own numbers. Network bars and trends use the latest sampled capacity; a notice appears when capacity is unknown.</div></div>';
    }
}
