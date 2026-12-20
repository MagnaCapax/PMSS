<?php
/** Check CA bootstrap ordering, failure isolation and the store hook's test-mode guard. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

final class TorrentClientsCaBundleHookTest extends TestCase
{
    public function testBootstrapPrecedesCatalogAndContainsCaFailures(): void
    {
        $root = $this->pmssMakeTempDir('pmss-ca-hook-');
        $this->pmssWriteRelativeFile($root, 'torrentClients/caBundle.php', <<<'PHP'
<?php
function pmssTorrentClientsCaBundleEnsure() {
    $GLOBALS['events'][] = 'ca';
    $type = $GLOBALS['caError'];
    if ($type !== '') throw new $type('CA fixture failure');
}
PHP
        );
        $this->pmssWriteRelativeFile($root, 'torrentClients/catalog.php', <<<'PHP'
<?php
function pmssTorrentClientsCatalogLoad($path) {
    $GLOBALS['events'][] = 'catalog';
    if ($GLOBALS['catalogError']) throw new \RuntimeException('catalog fixture failure');
    return [];
}
PHP
        );
        foreach (['store', 'projection'] as $module) {
            $this->pmssWriteRelativeFile($root, 'torrentClients/'.$module.'.php', '<?php');
        }
        // The global entrypoint's catch must keep referring to PHP's native Throwable.
        $library = $this->pmssInlinePhpLibraryInNamespace('scripts/lib/update/apps/torrentClientStore.php',
            'CaHookFixture; use \\Throwable');
        foreach ([null, false, true] as $testMode) {
            foreach (['', 'RuntimeException', 'Error'] as $caError) {
                foreach ([false, true] as $catalogError) {
                    // Each child includes the real entrypoint once, using inert dependency files.
                    $setup = 'namespace CaHookFixture; $GLOBALS["root"] = '.var_export($root, true).';'
                        .'$GLOBALS["events"] = []; $GLOBALS["warnings"] = [];'
                        .'$GLOBALS["caError"] = '.var_export($caError, true).';'
                        .'$GLOBALS["catalogError"] = '.var_export($catalogError, true).';';
                    if ($testMode !== null) $setup .= 'define("PMSS_TEST_MODE", '.var_export($testMode, true).');';
                    $result = $this->pmssRunInlinePhpJson($setup.<<<'PHP'
function dirname($path, $levels = 1) { return $GLOBALS['root']; }
function error_log($message) { $GLOBALS['warnings'][] = $message; }
PHP
                        .$library.'echo json_encode([$GLOBALS["events"], $GLOBALS["warnings"]]);');
                    $this->assertSame($testMode === true ? [] : ['ca', 'catalog'], $result[0]);
                    $expected = $testMode === true ? [] : array_merge($caError === '' ? []
                        : ['[WARN] torrent client CA bundle setup skipped: CA fixture failure'],
                        [$catalogError ? '[WARN] torrent client store skipped: catalog fixture failure'
                            : '[WARN] torrent client catalog unavailable; skipping optional store']);
                    $this->assertSame($expected, $result[1]);
                }
            }
        }
    }
}
