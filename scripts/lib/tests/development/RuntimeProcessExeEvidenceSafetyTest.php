<?php
/** Verify deleted-executable ownership and link evidence without host process access. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';

final class RuntimeProcessExeEvidenceSafetyTest extends LibraryFixtureTestCase
{
    /** Intercept the default readers so both ownership snapshots exercise the production closure. */
    private function fixtureScript(): string
    {
        return $this->pmssLibraryFixture('RuntimeProcessExeEvidenceFixture', 'scripts/lib/runtime/processExe.php', <<<'PHP'
function clearstatcache($realpath, $path) { $GLOBALS['events'][] = ['clear', $realpath, $path]; }
function stat($path) { $GLOBALS['events'][] = ['stat', $path]; return array_shift($GLOBALS['stats']); }
function readlink($path) { $GLOBALS['events'][] = ['link', $path]; return $GLOBALS['links'][$path] ?? false; }
function observe($stats, $links) {
    $GLOBALS['events'] = [];
    $GLOBALS['stats'] = $stats;
    $GLOBALS['links'] = $links;
    $result = pmssProcessExeDeleted(4242, 0, '/usr/bin/php-cgi');
    return [$result, $GLOBALS['events']];
}
$links = ['/proc/4242/exe' => '/usr/bin/php-cgi8.2 (deleted)',
    '/proc/4242/ns/mnt' => 'mnt:[123]', '/proc/self/ns/mnt' => 'mnt:[123]'];
$ownerEvents = [['clear', true, '/proc/4242'], ['stat', '/proc/4242']];
$linkEvents = [['link', '/proc/4242/exe'], ['link', '/proc/4242/ns/mnt'], ['link', '/proc/self/ns/mnt']];
PHP);
    }

    public function testMalformedOwnerSnapshotsCannotBecomeRootAtEitherCheckpoint(): void
    {
        $this->assertSame(array_fill(0, 40, true), $this->pmssRunInlinePhpJson($this->fixtureScript().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
$snapshots = [false, null, [], ['uid' => null]];
foreach ([false, true, '', '0', '0suffix', "0\0", 0.0, 0.5, -1, [], [0], new \stdClass(),
    new class { public function __toString() { throw new \RuntimeException('Unexpected UID conversion'); } },
    INF, -INF, NAN] as $uid) $snapshots[] = ['uid' => $uid];
foreach ($snapshots as $snapshot) {
    $rows[] = observe([$snapshot], $links) === [false, $ownerEvents];
    $rows[] = observe([['uid' => 0], $snapshot], $links) ===
        [false, array_merge($ownerEvents, $linkEvents, $ownerEvents)];
}
PHP)));
    }

    public function testCorruptExecutableLinksStopBeforeNamespaceReads(): void
    {
        $this->assertSame(array_fill(0, 7, true), $this->pmssRunInlinePhpJson($this->fixtureScript().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (["\0/usr/bin/php-cgi8.2 (deleted)", "/usr/bin/php-cgi\08.2 (deleted)",
    "/usr/bin/php-cgi8.2\0 (deleted)", "/usr/bin/php-cgi8.2 (deleted)\0", '', false, []] as $exe) {
    $caseLinks = $links;
    $caseLinks['/proc/4242/exe'] = $exe;
    $rows[] = observe([['uid' => 0]], $caseLinks) ===
        [false, array_merge($ownerEvents, [['link', '/proc/4242/exe']])];
}
PHP)));
    }

    public function testMatchingCorruptNamespacesCannotAuthorizeDrift(): void
    {
        $this->assertSame(array_fill(0, 21, true), $this->pmssRunInlinePhpJson($this->fixtureScript().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (["\0mnt:[123]", "mnt:\0[123]", "mnt:[123]\0", '', false, [], new \stdClass()] as $namespace) {
    // Corruption in either reader, including identical bad text in both, is inconclusive.
    foreach ([[$namespace, 'mnt:[123]'], ['mnt:[123]', $namespace], [$namespace, $namespace]] as [$process, $host]) {
        $caseLinks = $links;
        $caseLinks['/proc/4242/ns/mnt'] = $process;
        $caseLinks['/proc/self/ns/mnt'] = $host;
        $rows[] = observe([['uid' => 0]], $caseLinks) === [false, array_merge($ownerEvents, $linkEvents)];
    }
}
PHP)));
    }

    public function testNativeOwnershipAndValidLinksPreserveReadOrderAndUidRecheck(): void
    {
        $this->assertSame(array_fill(0, 15, true), $this->pmssRunInlinePhpJson($this->fixtureScript().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([0, 1, 1008, PHP_INT_MAX, 42] as $uid) {
    foreach ([$uid, $uid === 0 ? 1 : 0, null] as $finalUid) {
        $GLOBALS['events'] = [];
        $GLOBALS['links'] = $links;
        $GLOBALS['stats'] = [['uid' => $uid], ['uid' => $finalUid]];
        $rows[] = [pmssProcessExeDeleted(4242, $uid, '/usr/bin/php-cgi'), $GLOBALS['events']] ===
            [$uid === $finalUid, array_merge($ownerEvents, $linkEvents, $ownerEvents)];
    }
}
PHP)));
    }
}
