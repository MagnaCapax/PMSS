<?php
namespace PMSS\Tests\AccountPathRatchet;

/** Tokenize without executing source; comments and whitespace never authorize an operation. */
function tokens(string $source): array
{
    $result = [];
    $line = 1;
    foreach (token_get_all($source) as $token) {
        $id = is_array($token) ? $token[0] : 0;
        $text = is_array($token) ? $token[1] : $token;
        if (!in_array($id, [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE, T_OPEN_TAG, T_CLOSE_TAG], true)) {
            $result[] = ['id' => $id, 'text' => $text, 'line' => $line];
        }
        $line += substr_count($text, "\n");
    }
    return $result;
}

/** Match delimiters, including interpolation braces, without interpreting strings. */
function closing(array $tokens, int $start): int
{
    $pairs = ['(' => ')', '[' => ']', '{' => '}', '${' => '}'];
    $stack = [$pairs[$tokens[$start]['text']] ?? '}'];
    for ($i = $start + 1, $count = count($tokens); $i < $count; ++$i) {
        $text = $tokens[$i]['text'];
        if (opens($tokens[$i])) $stack[] = $pairs[$text];
        elseif ($tokens[$i]['id'] === 0 && $text === end($stack)) {
            array_pop($stack);
            if ($stack === []) return $i;
        }
    }
    return count($tokens) - 1;
}

/** Punctuation inside encapsed string text must never change PHP argument nesting. */
function opens(array $token): bool
{
    return ($token['id'] === 0 && in_array($token['text'], ['(', '[', '{'], true))
        || in_array($token['id'], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true);
}

/** Split only at the requested nesting level, preserving nested call arguments. */
function arguments(array $tokens): array
{
    $parts = [[]];
    for ($i = 0, $count = count($tokens); $i < $count; ++$i) {
        $text = $tokens[$i]['text'];
        if ($tokens[$i]['id'] === 0 && $text === ',') $parts[] = [];
        else {
            $end = opens($tokens[$i]) ? closing($tokens, $i) : $i;
            $parts[count($parts) - 1] = array_merge($parts[count($parts) - 1], array_slice($tokens, $i, $end - $i + 1));
            $i = $end;
        }
    }
    return $parts;
}

/** Name lexical functions for baseline review; nested closures retain their enclosing function. */
function scopes(array $tokens): array
{
    $scopes = array_fill(0, count($tokens), '<global>');
    foreach ($tokens as $i => $token) {
        if ($token['id'] !== T_FUNCTION) continue;
        $cursor = $i + 1;
        if (($tokens[$cursor]['text'] ?? '') === '&') ++$cursor;
        $name = ($tokens[$cursor]['id'] ?? 0) === T_STRING ? $tokens[$cursor++]['text'] : '{closure}';
        while (isset($tokens[$cursor]) && $tokens[$cursor]['text'] !== '(') ++$cursor;
        $cursor = closing($tokens, $cursor) + 1;
        while (isset($tokens[$cursor]) && !in_array($tokens[$cursor]['text'], ['{', ';'], true)) ++$cursor;
        if (($tokens[$cursor]['text'] ?? '') !== '{') continue;
        $name = $scopes[$i] === '<global>' ? $name : $scopes[$i].'::'.$name;
        for ($end = closing($tokens, $cursor); $cursor <= $end; ++$cursor) $scopes[$cursor] = $name;
    }
    return $scopes;
}

/** Collect calls independently: an adjacent managed call cannot hide a bare nested mutation. */
function calls(array $tokens): array
{
    $calls = [];
    $backtickEnd = -1;
    foreach ($tokens as $i => $token) {
        if ($token['id'] === 0 && $token['text'] === '`' && $i > $backtickEnd) {
            for ($end = $i + 1; isset($tokens[$end]) && $tokens[$end]['text'] !== '`'; ++$end) {}
            $backtickEnd = $end;
            if (isset($tokens[$end])) $calls[] = ['name' => 'shell_exec', 'start' => $i, 'end' => $end,
                'method' => false, 'args' => [array_slice($tokens, $i + 1, $end - $i - 1)]];
        }
        $name = strtolower(ltrim($token['text'], '\\'));
        if (!preg_match('/^[a-z_][a-z0-9_\\\\]*$/D', $name)
            || ($tokens[$i + 1]['text'] ?? '') !== '('
            || in_array($tokens[$i - 1]['id'] ?? 0, [T_FUNCTION, T_NEW], true)
            || ($tokens[$i - 1]['text'] ?? '') === '&') continue;
        $end = closing($tokens, $i + 1);
        $calls[] = ['name' => $name, 'start' => $i, 'end' => $end,
            'method' => in_array($tokens[$i - 1]['text'] ?? '', ['->', '::'], true),
            'args' => arguments(array_slice($tokens, $i + 2, $end - $i - 2))];
    }
    return $calls;
}

/** Read an assignment RHS up to its enclosing expression boundary. */
function expression(array $tokens, int $start): array
{
    $result = [];
    for ($i = $start, $count = count($tokens); $i < $count; ++$i) {
        $text = $tokens[$i]['text'];
        if ($tokens[$i]['id'] === 0 && in_array($text, [';', ',', ')', ']', '}'], true)) break;
        $end = opens($tokens[$i]) ? closing($tokens, $i) : $i;
        $result = array_merge($result, array_slice($tokens, $i, $end - $i + 1));
        $i = $end;
    }
    return $result;
}
