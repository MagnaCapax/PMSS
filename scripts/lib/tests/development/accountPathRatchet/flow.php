<?php
namespace PMSS\Tests\AccountPathRatchet;

/** Sources are account homes and explicitly named account-writable trees, not just literal /home. */
function facts(array $expression, array $variables): array
{
    $text = implode('', array_column($expression, 'text'));
    $result = [
        'path' => preg_match('~(?:/home(?=/|[\'"]|$)|PMSS_HOME_DIR|pmssUserHomeFilePath\(|\$(?:(?:user|account)?home(?:dir(?:ectory)?|path|root)?|(?:user|account)(?:writable(?:dir(?:ectory)?|path|root)?|dir(?:ectory)?|path))\b|\[(?:[\'"])(?:dir|home|homeDir|homePath)(?:[\'"])\])~i', $text) === 1,
        'shell' => preg_match('~\b(?:chown|chgrp|chmod|rm|cp|mv|ln|tar|unzip|touch|mkdir|rmdir)(?:\s|[\'"]|\\\\[tnr])~', $text) === 1,
    ];
    foreach ($expression as $token) {
        $name = $token['id'] === T_VARIABLE ? $token['text'] : strtolower(ltrim($token['text'], '\\')).'()';
        if (!isset($variables[$name])) continue;
        foreach ($result as $key => $value) $result[$key] = $value || $variables[$name][$key];
    }
    return $result;
}

/** Union dataflow deliberately over-approximates branches and variable reuse within a file. */
function flow(array $tokens, array $calls): array
{
    $definitions = [];
    $scopes = scopes($tokens);
    foreach ($tokens as $i => $token) {
        if ($token['id'] === T_VARIABLE && in_array($tokens[$i + 1]['text'] ?? '', ['=', '.='], true)) {
            $definitions[$token['text']][] = expression($tokens, $i + 2);
        }
        if ($token['id'] === T_RETURN && preg_match('/^[a-z_][a-z0-9_]*$/iD', $scopes[$i])) {
            $definitions[strtolower($scopes[$i]).'()'][] = expression($tokens, $i + 1);
        }
        if ($token['id'] === T_FOREACH) {
            $header = array_slice($tokens, $i + 2, closing($tokens, $i + 1) - $i - 2);
            foreach ($header as $j => $entry) {
                if ($entry['id'] !== T_AS) continue;
                foreach (array_slice($header, $j + 1) as $target) {
                    if ($target['id'] === T_VARIABLE) $definitions[$target['text']][] = array_slice($header, 0, $j);
                }
            }
        }
    }
    // Same-file wrappers inherit taint at their formal parameters, even across several calls.
    $parameters = [];
    foreach ($tokens as $i => $token) {
        if ($token['id'] !== T_FUNCTION || ($tokens[$i + 1]['id'] ?? 0) !== T_STRING) continue;
        $parameters[strtolower($tokens[$i + 1]['text'])] = array_map(static function (array $arg): ?string {
            foreach ($arg as $entry) if ($entry['id'] === T_VARIABLE) return $entry['text'];
            return null;
        }, arguments(array_slice($tokens, $i + 3, closing($tokens, $i + 2) - $i - 3)));
    }
    foreach ($calls as $call) {
        foreach ($parameters[$call['name']] ?? [] as $index => $parameter) {
            if ($parameter !== null && isset($call['args'][$index])) $definitions[$parameter][] = $call['args'][$index];
        }
    }
    $variables = [];
    do {
        $before = $variables;
        foreach ($definitions as $name => $values) {
            $value = $variables[$name] ?? ['path' => false, 'shell' => false];
            foreach ($values as $rhs) {
                foreach (facts($rhs, $variables) as $kind => $tainted) $value[$kind] = $value[$kind] || $tainted;
            }
            $variables[$name] = $value;
        }
    } while ($before !== $variables);
    return [$variables, $definitions];
}

/** Only the whole command expression may drop authority; sibling/nested calls grant no exemption. */
function accountCommand(array $expression, array $definitions, array $seen = []): bool
{
    if (count($expression) === 1 && $expression[0]['id'] === T_VARIABLE) {
        $name = $expression[0]['text'];
        if (isset($seen[$name]) || empty($definitions[$name])) return false;
        $seen[$name] = true;
        foreach ($definitions[$name] as $rhs) if (!accountCommand($rhs, $definitions, $seen)) return false;
        return true;
    }
    $name = strtolower(ltrim($expression[0]['text'] ?? '', '\\'));
    return in_array($name, ['pmssbuildusershellcommand', 'pmssbuilduserserviceshellcommand'], true)
        && ($expression[1]['text'] ?? '') === '(' && closing($expression, 1) === count($expression) - 1;
}
