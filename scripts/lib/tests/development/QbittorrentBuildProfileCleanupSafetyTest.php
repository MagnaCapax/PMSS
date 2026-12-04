<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once dirname(__DIR__, 2).'/user/qbittorrentBuildProbe.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/qbittorrentBuildProbe.php';

/** Inner profile cleanup faults never enumerate or remove real filesystem entries. */
class QbittorrentBuildProfileCleanupSafetyTest extends TestCase
{
    public function testBothProfilesAttemptRootRemovalAfterTraversalAndEntryFaults(): void
    {
        $cleaners = ['pmssQbittorrentBuildProbeClean', 'pmssQbittorrentFrontendBuildProbeClean'];
        $normal = ['directory-open', 'iterator-open', 'walk', 'path:link', 'link:link', 'unlink:link',
            'path:file', 'link:file', 'type:file', 'unlink:file', 'path:directory', 'link:directory',
            'type:directory', 'rmdir:directory', 'walk-end', 'rmdir:profile'];
        $cases = [['success', null], ['empty', null]];
        foreach (['unlink:link', 'unlink:file', 'rmdir:directory', 'rmdir:profile'] as $stage) {
            $cases[] = ['false', $stage];
        }
        foreach ($normal as $stage) {
            $cases[] = ['throw', $stage];
            if ($stage !== 'rmdir:profile') $cases[] = ['combined', $stage];
        }
        $script = \PMSS\Testing\ProcessFixture\source('BuildProfileCleanupFixture', ['caseStart']).<<<'PHP'
class UnexpectedValueException extends \UnexpectedValueException {}
class FilesystemIterator { const SKIP_DOTS = 4096; }
function observe($stage, $result = true) { return \PMSS\Testing\ProcessFixture\observe($stage, $GLOBALS['falseStage'] === $stage ? false : $result); }
class RecursiveDirectoryIterator {
    public function __construct($path, $flags) {
        $GLOBALS['directory'] = [$path, $flags];
        observe('directory-open');
    }
}
class Entry {
    private $name;
    public function __construct($name) { $this->name = $name; }
    public function getPathname() { return observe('path:'.$this->name, '/fixture/profile/'.$this->name); }
}
class RecursiveIteratorIterator implements \IteratorAggregate {
    const CHILD_FIRST = 2;
    public function __construct($directory, $flags) {
        $GLOBALS['order'] = $flags;
        observe('iterator-open');
    }
    public function getIterator(): \Traversable {
        observe('walk');
        foreach ($GLOBALS['entries'] as $name) yield new Entry($name);
        observe('walk-end');
    }
}
function is_link($path) { return observe('link:'.basename($path), basename($path) === 'link'); }
function is_dir($path) { return observe('type:'.basename($path), basename($path) === 'directory'); }
function unlink($path) { $GLOBALS['removed'][] = $path; return observe('unlink:'.basename($path)); }
function rmdir($path) { $GLOBALS['removed'][] = $path; return observe('rmdir:'.basename($path)); }
PHP;
        $script .= \pmssTestingFunctionExports($cleaners, 'BuildProfileCleanupFixture');
        $script .= '[$cleaners, $cases] = '.var_export([$cleaners, $cases], true).';';
        $script .= <<<'PHP'
$rows = [];
foreach ($cleaners as $cleaner) {
    foreach ($cases as [$mode, $stage])
    foreach (in_array($mode, ['throw', 'combined'], true) ? [\RuntimeException::class, \Error::class, UnexpectedValueException::class] : [null] as $kind) {
        caseStart($stage === null ? [] : [$stage => 'fixture fault'], $kind);
        $GLOBALS['removed'] = [];
        $GLOBALS['directory'] = $GLOBALS['order'] = null;
        $GLOBALS['entries'] = $mode === 'empty' ? [] : ['link', 'file', 'directory'];
        $GLOBALS['falseStage'] = $mode === 'false' ? $stage : null;
        // The existing unreadable-directory exception is swallowed only in the traversal body.
        $expectedFault = $kind === UnexpectedValueException::class && $stage !== 'rmdir:profile'
            ? null : ($GLOBALS['faults'][$stage] ?? null);
        if ($mode === 'combined') {
            $expectedFault = $GLOBALS['faults']['rmdir:profile'] = new \Error('root cleanup fault');
        }
        [$result, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\'.$cleaner, ['/fixture/profile']);
        $rows[] = [$caught === $expectedFault, $result,
            $GLOBALS['events'], $GLOBALS['removed'], $GLOBALS['directory'], $GLOBALS['order']];
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($cases as [$mode, $stage]) {
            $events = $normal;
            if ($mode === 'empty') $events = ['directory-open', 'iterator-open', 'walk', 'walk-end', 'rmdir:profile'];
            if (in_array($mode, ['throw', 'combined'], true)) {
                $events = array_slice($normal, 0, array_search($stage, $normal, true) + 1);
                if ($stage !== 'rmdir:profile') $events[] = 'rmdir:profile';
            }
            $expectedRemoved = [];
            foreach ($events as $event) {
                if (strpos($event, 'unlink:') === 0 || strpos($event, 'rmdir:') === 0) {
                    $name = substr($event, strpos($event, ':') + 1);
                    $expectedRemoved[] = '/fixture/profile'.($name === 'profile' ? '' : '/'.$name);
                }
            }
            array_push($expected, ...array_fill(0, in_array($mode, ['throw', 'combined'], true) ? 3 : 1,
                [true, null, $events, $expectedRemoved, ['/fixture/profile', \FilesystemIterator::SKIP_DOTS],
                    $stage === 'directory-open' ? null : \RecursiveIteratorIterator::CHILD_FIRST]));
        }
        $this->assertSame(array_merge($expected, $expected), $this->pmssRunInlinePhpJson($script));
    }
}
