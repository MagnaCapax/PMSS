<?php
/** Render the customer statistics memory-pressure card through one ordered row layout. */

/** Display the existing pressure model without probing cgroupfs or changing its policy. */
function pmssStatsMemoryPressureRender(array $pressure): void
{
    echo '<div class="stats-block"><h6>Memory pressure</h6>';
    if (!$pressure['available']) {
        echo '<pre>Memory pressure data is unavailable for this account.</pre>';
    } else {
        $rows = array(
            'Memory usage:' => pmssCustomerHtmlAttr($pressure['usage_text']),
            'Memory pressure:' => '<span class="status '.strtolower($pressure['status']).'">'.pmssCustomerHtmlAttr($pressure['status']).'</span>',
        );
        if ($pressure['throttle_events'] !== null) $rows['Throttle events:'] = number_format((int) $pressure['throttle_events']);
        $rows['Pressure avg10:'] = 'some '.($pressure['pressure_some_avg10'] !== null ? number_format((float) $pressure['pressure_some_avg10'], 2, '.', '') : 'n/a')
            .' / full '.($pressure['pressure_full_avg10'] !== null ? number_format((float) $pressure['pressure_full_avg10'], 2, '.', '') : 'n/a');
        if ($pressure['memory_high'] !== null) $rows['Throttle threshold:'] = pmssCustomerHtmlAttr(pmssWebCgroupMemoryStatusFormatBytes($pressure['memory_high']));
        // Only values constructed above contain markup; model strings are escaped at insertion.
        foreach ($rows as $label => $value) {
            echo '<div class="info-line"><span class="label">'.$label.'</span><span class="value">'.$value.'</span></div>';
        }
        if ($pressure['message'] !== '') echo '<div class="memory-pressure-note">'.pmssCustomerHtmlAttr($pressure['message']).'</div>';
    }
    echo "</div>\n";
}
