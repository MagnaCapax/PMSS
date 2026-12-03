<?php
/** Info-page resources: local snapshots only, with an old-block fallback during delivery. @license GPL-3.0-only */
require_once __DIR__.'/scriptsInc.php';

// Preflight every sibling: the heal may deliver stats.php before this complete group (ADR 0022).
if (function_exists('pmssWelcomeRequireLocalHelpers') && pmssWelcomeRequireLocalHelpers(['fileReadVerified.php', 'userTrafficLimit.php',
    'statsAccountResourcesState.php', 'statsAccountResourcesModel.php'])) {

/** Render escaped plain-text rows and optional billing information; inputs contain no markup. */
function pmssAccountResourcesHtmlBuild(array $rows, ?array $plan, int $billingId): string
{
    $html = '<div class="stats-block stats-resources-block"><h6>Your resources</h6>'
        .'<div class="stats-resources-scroll" tabindex="0" role="region" aria-label="Your resources"><table>'
        .'<thead><tr>';
    foreach (['Resource', 'Plan', 'Extras', 'Bonus', 'Total', 'Use'] as $label) {
        $html .= '<th scope="col">'.pmssCustomerHtmlAttr($label).'</th>';
    }
    $html .= '</tr></thead><tbody>';
    foreach ($rows as $row) {
        // Every model value is text; even labels and unrecognized status strings are escaped.
        // The status sits under the resource name, in the column that never scrolls off a phone screen.
        $html .= '<tr><th scope="row">'.pmssCustomerHtmlAttr($row['label']);
        foreach (array_filter(explode(' · ', (string) ($row['status'] ?? ''))) as $word) {
            $class = ['At limit' => 'bad', 'Near limit' => 'near', 'Bonus at maximum' => 'max', 'Maximum' => 'max'][$word] ?? '';
            $html .= '<span class="stats-resources-status '.pmssCustomerHtmlAttr($class).'">'.pmssCustomerHtmlAttr($word).'</span>';
        }
        $html .= '</th>';
        foreach (['plan', 'extra', 'bonus', 'total', 'use'] as $key) {
            $html .= '<td>'.pmssCustomerHtmlAttr($row[$key] ?? '—').'</td>';
        }
        $html .= '</tr>';
    }
    $html .= '</tbody></table></div><p class="stats-resources-note">Priority counts when the server is busy.</p>';
    if (isset($plan['price']) && ($plan['disk']['total'] ?? 0) > 0) {
        $price = $plan['price'];
        // Billing uses decimal TB, while quota and provisioning use binary GiB.
        $perTb = $price['cents'] / 100 / ($plan['disk']['total'] * 1073741824 / 1000000000000);
        $html .= '<p>'.pmssCustomerHtmlAttr('Your price: '.number_format($perTb, 2, '.', '').' '.$price['currency'].' per TB of storage per month.').'</p>';
    }
    $html .= '<p class="stats-resources-links">';
    if ($billingId > 0) {
        $html .= '<a href="'.pmssCustomerHtmlAttr('https://pulsedmedia.com/clients/upgrade.php?type=configoptions&id='.$billingId)
            .'" target="_blank" rel="noopener">Buy extras</a> ';
    }
    return $html.'<a href="https://wiki.pulsedmedia.com/index.php/Pulsed_Media_Free_Bonus_Disk_Policy" target="_blank" rel="noopener">How the bonus works</a></p></div>';
}

/** Echo the account's resource table using stats.php's already-collected memory pressure. */
function pmssAccountResourcesRender(array $memoryPressure): void
{
    $state = pmssAccountResourcesStateRead($memoryPressure);
    echo '<style>
.stats-resources-block { grid-column: 1 / -1; }
.stats-resources-scroll { overflow-x: auto; }
.stats-resources-block table { width: 100%; border-collapse: collapse; font-size: .9em; font-variant-numeric: tabular-nums; }
.stats-resources-block th, .stats-resources-block td { padding: 10px 8px; text-align: right; border-bottom: 1px solid #333; white-space: nowrap; }
.stats-resources-block th:first-child { text-align: left; }
.stats-resources-block thead { color: #b0bec5; background: #262626; }
.stats-resources-block .near { color: #ffb74d; }
.stats-resources-block .bad { color: #ef5350; }
.stats-resources-block .max { color: #81c784; }
.stats-resources-status { display: block; font-size: .85em; font-weight: 600; margin-top: 2px; }
.stats-resources-note { color: #b0bec5; font-size: .85em; }
.stats-resources-links { display: flex; flex-wrap: wrap; gap: 12px; }
.stats-resources-block a { color: #4fc3f7; }
@media (max-width: 480px) { .stats-resources-block { padding: 12px; } }
</style>';
    echo pmssAccountResourcesHtmlBuild(pmssAccountResourcesRowsBuild($state), $state['plan'], (int) ($state['config']['billingServiceId'] ?? 0));
}
}
