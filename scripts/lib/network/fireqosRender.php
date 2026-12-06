<?php
/** Pure FireQOS template projection and applied-cap comparison. @license GPL-3.0-only */
require_once dirname(__DIR__).'/runtime.php';

/** Render acquired inputs; every parent UID match must precede every leaf class. */
function networkFireqosConfigRender(string $template, array $networkConfig, array $userCaps, string $local): string
{
    $matches = $classes = '';
    foreach ($userCaps as $username => $user) {
        $match = "      match rawmark {$user['uid']}\n";
        $matches .= $match;
        $limit = $user['cap'] === null ? '' : ' ceil '.$user['cap'].'Mbit';
        $classes .= "    class {$username}{$limit}\n".$match;
    }
    // Keep token order: replacement text can itself contain a later token.
    $replacements = ['##INTERFACE' => $networkConfig['interface'] ?? 'eth0',
        '##SPEED' => $networkConfig['speed'] ?? 1000, '##LOCALNETWORK' => $local, '##USERMATCHES' => $matches.$classes];
    return str_replace(array_keys($replacements), array_values($replacements), $template);
}

/** Read the user leaf caps from one rendered users group; null means no group. */
function networkFireqosRenderedUserCaps(string $config): ?array
{
    // Check the whole observation before trimming or accepting an early users group.
    if (pmssFilesystemPathHasNulByte($config)) return null;
    $inside = false;
    $caps = [];
    foreach (pmssConfigTextLines($config, []) as $line) {
        if (!$inside) {
            $inside = preg_match('/^class group users\b/', $line) === 1;
            continue;
        }
        if ($line === 'class group end') {
            return $caps;
        }
        if (preg_match('/^class ([a-zA-Z0-9_-]+)(?: ceil ([0-9]+)Mbit)?$/', $line, $match)) {
            $cap = isset($match[2]) ? pmssUnsignedDecimalIntParse($match[2]) : null;
            // An unrepresentable rendered cap is not evidence of convergence.
            if (isset($match[2]) && $cap === null) return null;
            $caps[$match[1]] = $cap;
        }
    }
    return null;
}

/** Compare cap maps without treating account order as policy drift. */
function networkFireqosNeedsApply(array $desired, ?array $rendered): bool
{
    return $rendered === null || $desired != $rendered;
}

/** Describe desired accounts first, then removed accounts, retaining the unknown-state suffix. */
function networkFireqosCapChanges(array $desired, ?array $rendered): string
{
    $changes = [];
    foreach ($desired + ($rendered ?? []) as $user => $cap) {
        if (!array_key_exists($user, $desired)) $changes[] = $user.': removed';
        elseif ($rendered === null || !array_key_exists($user, $rendered)) $changes[] = $user.': added';
        elseif ($rendered[$user] !== $cap) $changes[] = $user.': '.($rendered[$user] ?? 'none').'->'.($cap ?? 'none');
    }
    if ($rendered === null) $changes[] = 'users group missing or unreadable';
    return implode(', ', $changes);
}
