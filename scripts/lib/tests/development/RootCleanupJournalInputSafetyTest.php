<?php
/** Verify root-cleanup journal selectors reject corrupt machine IDs without host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class RootCleanupJournalInputSafetyTest extends TestCase
{
    /** Intercept scripts/lib/rootCleanup/collect.php machine-ID acquisition, preserving raw bytes. */
    private function fixture(array $inputs): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('RootCleanupJournalInputFixture', ['observe', 'operationObserve']).<<<'PHP'
function file_get_contents($path) { return observe(['read', $path], $GLOBALS['raw'], 'read'); }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/rootCleanup/collect.php',
            'RootCleanupJournalInputFixture');
        $script .= '$inputs = '.var_export($inputs, true).';'.<<<'PHP'
$rows = [];
foreach ($inputs as $raw) {
    $GLOBALS['raw'] = $raw;
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssSafeRootCleanupDefaultJournalDir');
}
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }

    /** Leading, embedded and trailing NULs cannot identify the default journal namespace. */
    public function testCorruptMachineIdsKeepTheUnknownNamespaceFallback(): void
    {
        $id = str_repeat('ab', 16);
        $inputs = ["\0".$id, $id."\0", " \0".$id."\n", $id."\0\n",
            substr($id, 0, 16)."\0".substr($id, 16), "\0", false, '', ' ',
            substr($id, 1), $id.'a', strtoupper($id), 'uninitialized', $id.'/fixture'];
        $this->assertSame(array_fill(0, count($inputs),
            ['/var/log/journal', [['read', '/etc/machine-id']]]), $this->fixture($inputs));
    }

    /** Valid IDs retain lowercase-hex validation, ordinary whitespace trimming and read count. */
    public function testValidMachineIdsKeepNamespaceSelection(): void
    {
        $ids = [str_repeat('ab', 16), str_repeat('0', 32), str_repeat('f', 32),
            '0123456789abcdef0123456789abcdef'];
        $inputs = []; $expected = [];
        foreach ($ids as $id) {
            foreach ([$id, $id."\n", " \t".$id."\r\n", "\v".$id."\t "] as $raw) {
                $inputs[] = $raw;
                $expected[] = ['/var/log/journal/'.$id, [['read', '/etc/machine-id']]];
            }
        }
        $this->assertSame($expected, $this->fixture($inputs));
    }
}
