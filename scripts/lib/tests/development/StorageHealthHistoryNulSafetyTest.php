<?php
/** Verify NUL-corrupted storage-history fields cannot replace usable records. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';

class StorageHealthHistoryNulSafetyTest extends InputObservationTestCase
{
    /** Corrupt identity fields cannot publish new keys, including the RAID array fallback. */
    public function testNulIdentityCannotEnterHistory(): void
    {
        $this->assertSame([], $this->runRows(<<<'PHP'
foreach ([['kind' => 'smart', 'device' => '/fixture/device'], ['kind' => 'raid', 'array' => 'md0']] as $first) {
    $key = $first['kind'].'::'.($first['device'] ?? $first['array']);
    foreach ($first as $field => $text) foreach (\pmssTestingNulInsertions($text) as $value) {
        $GLOBALS['entries'] = [$first, array_replace($first, [$field => $value])];
        [$history, $events] = operationObserve(__NAMESPACE__.'\\pmssStorageHealthReadLastEntries', ['/fixture/history.jsonl']);
        if ($history !== [$key => $first] || $events !== [['read', '/fixture/history.jsonl']]) $rows[] = $field;
    }
}
PHP));
    }

    /** Validate decoded strings: JSON permits escaped NULs even in otherwise usable rows. */
    public function testNulMetadataRetainsPriorHistoryAndContinuesTraversal(): void
    {
        $this->assertSame([], $this->runRows(<<<'PHP'
$first = ['kind' => 'smart', 'device' => '/fixture/device'];
$later = ['kind' => 'raid', 'array' => 'md0'];
foreach (['timestamp', 'severity', 'kname', 'size', 'model', 'array', 'level', 'state', 'detail', 'operation', 'message'] as $field) {
    foreach (\pmssTestingNulInsertions('fixture') as $value) {
        $bad = $first + [$field => $value];
        // Round-trip through JSON so this exercises the actual persisted representation.
        $GLOBALS['entries'] = json_decode(json_encode([$first, $bad,
            array_replace($bad, ['device' => '/fixture/other']), $later]), true);
        if (pmssStorageHealthReadLastEntries('/fixture/history.jsonl') !== [
            'smart::/fixture/device' => $first, 'raid::md0' => $later]) $rows[] = $field;
    }
}
PHP));
    }

    /** Consumed flags and metric text reject leading, embedded and trailing corruption. */
    public function testNulNestedFieldsCannotReplaceHistory(): void
    {
        $this->assertSame([], $this->runRows(<<<'PHP'
foreach (['smart' => ['flags', 'health'], 'nvme' => ['flags'],
    'fs' => ['flags', 'free_bytes', 'free_percent', 'inode_free_percent']] as $kind => $fields) {
    $first = ['kind' => $kind, 'device' => '/fixture/device'];
    foreach ($fields as $field) foreach (\pmssTestingNulInsertions('10') as $value) {
        $bad = $first + ($field === 'flags' ? ['flags' => ['kept', $value]] : ['metrics' => [$field => $value]]);
        $GLOBALS['entries'] = [$first, $bad, array_replace($bad, ['device' => '/fixture/other'])];
        if (pmssStorageHealthReadLastEntries('/fixture/history.jsonl') !== [$kind.'::/fixture/device' => $first]) $rows[] = [$kind, $field];
        // A later intact row still replaces history, even with an older timestamp.
        $last = $first + ['timestamp' => '2024-01-01', 'flags' => ['kept']];
        $GLOBALS['entries'][] = $last;
        if (pmssStorageHealthReadLastEntries('/fixture/history.jsonl') !== [$kind.'::/fixture/device' => $last]) $rows[] = 'recovery';
    }
}
PHP));
    }

    /** Scalar conversions, null defaults, whitespace and encounter order remain intact. */
    public function testNulFreeScalarsRetainExactRecords(): void
    {
        $this->assertSame([], $this->runRows(<<<'PHP'
foreach ([null, '', false, true, 0, 42, 1.5, 'fixture', " \tfixture\r\n", 'väylä'] as $value) {
    foreach (['smart', 'nvme', 'fs'] as $kind) {
        $first = ['kind' => $kind, 'device' => '/fixture/device'];
        $last = $first + ['timestamp' => $value, 'model' => $value, 'flags' => [$value],
            'metrics' => ['health' => $value, 'free_percent' => $value, 'inode_free_percent' => $value]];
        $GLOBALS['entries'] = [$first, $last];
        if (pmssStorageHealthReadLastEntries('/fixture/history.jsonl') !== [$kind.'::/fixture/device' => $last]) $rows[] = $kind;
    }
}
foreach ([false, true, 0, 42, 1.5, '', 'fixture'] as $value) {
    $entry = ['kind' => $value, 'device' => $value];
    $GLOBALS['entries'] = [$entry];
    if (pmssStorageHealthReadLastEntries('/fixture/history.jsonl') !== [(string) $value.'::'.(string) $value => $entry]) $rows[] = 'identity';
}
PHP));
    }

    /** Unconsumed extension data and ignored containers keep their existing opaque handling. */
    public function testNulExtensionFieldsRemainOpaque(): void
    {
        $this->assertSame([], $this->runRows(<<<'PHP'
foreach (['smart', 'nvme', 'fs', 'raid', 'unknown'] as $kind) {
    $entry = ['kind' => $kind, 'device' => '/fixture/device', 'extension' => "kept\0text",
        'metrics' => ['extension' => "kept\0metric"]];
    if ($kind !== 'smart') $entry['metrics']['health'] = "kept\0health";
    if ($kind !== 'fs') $entry['metrics']['free_percent'] = "kept\0percent";
    // Non-array flags have always been ignored; RAID flags remain unconsumed here.
    $entry['flags'] = in_array($kind, ['raid', 'unknown'], true) ? ["kept\0flag"] : "ignored\0flags";
    $GLOBALS['entries'] = [$entry];
    if (pmssStorageHealthReadLastEntries('/fixture/history.jsonl') !== [$kind.'::/fixture/device' => $entry]) $rows[] = $kind;
}
PHP));
    }

    /** Execute scripts/lib/storageHealth/common.php with in-memory JSONL traversal and no host probes. */
    private function runRows(string $body): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssInputObservationFixture('StorageHistoryNulFixture',
            'scripts/lib/storageHealth/common.php', \PMSS\Testing\ProcessFixture\jsonLineEntriesSource())
            .FunctionObservationTestCase::pmssObservationRowsSource($body));
    }
}
