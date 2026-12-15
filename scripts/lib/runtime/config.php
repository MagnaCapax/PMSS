<?php
/** Ordered text/config transforms; loaded by environment.php. @license GPL-3.0-only */

/** Define literal defaults in order, preserving every existing value, including false and null. */
function pmssConstantDefaultsDefine(array $defaults): void { foreach ($defaults as $name => $value) if (!defined($name)) define($name, $value); }

function pmssNonEmptyStrings(array $values): array { return array_values(array_filter($values, 'strlen')); }

function pmssConfigLineTrimmed(string $line, array $commentPrefixes = ['#']): string
{
    $trimmed = trim($line);
    foreach ($commentPrefixes as $prefix) if ($prefix !== '' && strpos($trimmed, $prefix) === 0) return '';
    return $trimmed;
}

/** Yield trimmed, nonempty lines with source keys and caller-owned comment policy. */
function pmssConfigLines(array $lines, array $commentPrefixes = ['#']): \Generator
{
    foreach ($lines as $index => $line) {
        if (($trimmed = pmssConfigLineTrimmed((string) $line, $commentPrefixes)) !== '') {
            yield $index => $trimmed;
        }
    }
}

/** Split LF/CRLF text, retaining whitespace, comments, empty fields and lone CR bytes. */
function pmssTextLines(string $text, int $limit = -1): array
{
    $lines = preg_split('/\r?\n/', $text, $limit);
    // Failed splitting supplies no rows, just like the checked column splitter below.
    if (!is_array($lines)) return [];
    // Validate the entire observation before a generator can expose partial or converted rows.
    foreach ($lines as $line) if (!is_string($line)) return [];
    return $lines;
}

/** Split LF/CRLF text into filtered lines without losing source indices. */
function pmssConfigTextLines(string $text, array $commentPrefixes = ['#']): \Generator { return pmssConfigLines(pmssTextLines($text), $commentPrefixes); }
/** Parse LF/CRLF text through the same column and comment rules as array rows. */
function pmssConfigTextRows(string $text, int $minColumns = 0, array $commentPrefixes = ['#'], int $limit = -1): \Generator { return pmssConfigRows(pmssTextLines($text), $minColumns, $commentPrefixes, $limit); }

/** A positive split limit preserves the remaining text in the final column. */
function pmssConfigLineColumns(string $line, int $minColumns = 0, array $commentPrefixes = ['#'], int $limit = -1): array
{
    $trimmed = pmssConfigLineTrimmed($line, $commentPrefixes);
    if ($trimmed === '') return [];
    $columns = preg_split('/\s+/', $trimmed, $limit);
    if (!is_array($columns) || count($columns) < $minColumns) return [];
    // Native splits contain text only; malformed fields retain the split-failure result.
    foreach ($columns as $column) if (!is_string($column)) return [];
    return $columns;
}

/** Reject non-string or NUL-corrupted observations before trimming; comment markers remain data. */
function pmssObservedLineColumns($line, int $minColumns = 0, int $limit = -1): array
{
    return !is_string($line) || strpos($line, "\0") !== false
        ? [] : pmssConfigLineColumns($line, $minColumns, [], $limit);
}

/** Yield accepted column rows lazily, preserving source keys and caller-owned validation. */
function pmssConfigRows(array $lines, int $minColumns = 0, array $commentPrefixes = ['#'], int $limit = -1): \Generator
{
    foreach ($lines as $index => $line) {
        if (($columns = pmssConfigLineColumns((string) $line, $minColumns, $commentPrefixes, $limit)) !== []) {
            yield $index => $columns;
        }
    }
}

/** Yield raw name/value pairs split at the first equals sign, including duplicate names. */
function pmssConfigAssignments(iterable $lines): \Generator
{
    foreach ($lines as $line) {
        $pair = explode('=', $line, 2);
        if (count($pair) === 2) yield $pair[0] => $pair[1];
    }
}

function pmssConfigOptionsUpdatePlan(string $optionList, array $requiredOptions = [], array $removeOptions = [], bool $dropDefaultsOnly = false): array
{
    $options = pmssNonEmptyStrings(explode(',', $optionList));
    if ($dropDefaultsOnly && $options === ['defaults']) $options = [];
    $removed = [];
    foreach ($removeOptions as $removeOption) {
        $index = array_search($removeOption, $options, true);
        if ($index === false) continue;
        unset($options[$index]);
        $removed[] = $removeOption;
    }
    $added = array_values(array_diff($requiredOptions, $options));
    return ['options' => array_merge($options, $added), 'added' => $added, 'removed' => $removed];
}
