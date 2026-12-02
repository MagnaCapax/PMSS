<?php
/** Render customer live-statistics capacity bars and SVG trends. */

if (!function_exists('pmssStatsLiveCell')) {
    /** Table cell: capacity-scaled node bar (you inside node), or a notice and values when unknown. */
    function pmssStatsLiveCell($node, $you, $unit, $capacity = 0) {
        $fmt = function ($v) use ($unit) { return number_format($v, $v < 10 ? 1 : 0, '.', '').$unit; };
        $max = $unit === '%' ? 100 : $capacity;
        $bar = $max > 0 ? '<div class="live-bar"><span class="live-node" style="width:'.($unit === '%' ? round($node) : round(min(100, $node / $max * 100), 2)).'%"><span class="live-you" style="width:'
            .round($node > 0 ? min(100, $you / $node * 100) : 0).'%"></span></span></div>' : '<div class="live-txt">Capacity not sampled yet</div>';
        return '<td>'.$bar.'<div class="live-txt"><span class="live-k-node">node '
            .$fmt($node).'</span> &middot; <span class="live-k-you">you '.$fmt($you).'</span></div></td>';
    }
}

if (!function_exists('pmssStatsLiveSvg')) {
    /** Two-line trend scaled to capacity; a notice without lines when capacity is unknown. */
    function pmssStatsLiveSvg(array $points, $max) {
        $n = count($points);
        $lines = '';
        foreach ($n < 2 || $max <= 0 ? array() : array('live-node', 'live-you') as $i => $class) {
            $c = array();
            foreach ($points as $x => $p) $c[] = round($x * 300 / ($n - 1), 1).','.round(38 - min(1, $p[$i] / $max) * 36, 1);
            $lines .= '<polyline class="'.$class.'" points="'.implode(' ', $c).'"/>';
        }
        return $max <= 0 ? '<div class="live-txt">Capacity not sampled yet</div>'
            : '<svg class="live-svg" viewBox="0 0 300 40" preserveAspectRatio="none" role="img">'.$lines.'</svg>';
    }
}
