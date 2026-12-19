<?php
/** Verify capture and PATH evidence in scripts/lib/runtime/commandEnvironment.php without shell execution. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once __DIR__.'/../../testing/TextContainerTestCase.php';
require_once __DIR__.'/../../testing/matcherFixture.php';

final class RuntimeCommandInvocationCaptureSafetyTest extends LibraryFixtureTestCase
{
    /** A native success status cannot replace absent, incomplete or non-text capture data. */
    public function testMalformedCapturesLeaveTheOriginalCommandIntact(): void
    {
        $this->assertSame([[], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson(
            $this->fixture().TextContainerTestCase::pmssTextContainerSource('A=1 ', <<<'PHP'
    $invalid = array_merge([null, false, true, 0, 1, 0.0, INF, NAN, ''], $containers);
    $cases = [[], 'text', 'A=1 ', [1 => 'A=1 '], [2 => 'dpkg --configure -a']];
    foreach ($invalid as $value) {
        $cases[] = $value;
        $cases[] = [1 => $value, 2 => 'dpkg --configure -a'];
        $cases[] = [1 => 'A=1 ', 2 => $value];
    }
    $failures = [];
    $GLOBALS['replaceCaptures'] = true;
    foreach ($cases as $key => $captures) {
        $GLOBALS['captures'] = $captures;
        if (pmssCommandBashInvocation('A=1 dpkg --configure -a') !== expected('A=1 dpkg --configure -a')
            || !is_resource($stream) || ftell($stream) !== 0) $failures[] = $key;
    }
    return $failures;
PHP)));
    }

    /** Invalid environment observations must reach neither the matcher nor shell quoting. */
    public function testMalformedPathObservationsAreNeitherConvertedNorConsumed(): void
    {
        $this->assertSame([[], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson(
            $this->fixture().TextContainerTestCase::pmssTextContainerSource('/fixture/bin', <<<'PHP'
    $failures = [];
    foreach (array_merge([null, true, 0, 1, -1, 0.0, 1.5, INF, NAN], $containers) as $key => $path) {
        $GLOBALS['path'] = $path;
        $GLOBALS['pathMatches'] = 0;
        if (pmssCommandBashInvocation('printf ok') !== expected('printf ok', '')
            || pmssCommandBashInvocation('apt-get update') !== expected('exec apt-get update')
            || $GLOBALS['pathMatches'] !== 0 || !is_resource($stream) || ftell($stream) !== 0) $failures[] = $key;
    }
    return $failures;
PHP)));
    }

    public function testNativeCapturesAndPathStringsRetainExactInvocationBytes(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([false, '', '0', '/fixture/bin', '/fixture/with space', "/fixture/quote'bin"] as $path) {
    $prefix = $path === false || $path === '' ? '' : 'PATH='.escapeshellarg($path).' ';
    foreach (['A=1 dpkg --configure -a' => 'A=1 exec dpkg --configure -a',
        ' A=1 B=0 apt-get update' => ' A=1 B=0 exec apt-get update',
        'A=1 apt-get update | cat' => 'A=1 apt-get update | cat',
        'apt-get update' => 'exec apt-get update', 'PATH=/existing apt-get update' => 'PATH=/existing exec apt-get update'] as $command => $body) {
        $exports = (strpos($command, 'PATH=') === false ? $prefix : '').environment();
        if (pmssCommandBashInvocation($command) !== expected($body, $exports)) $rows[] = [$path, $command];
    }
    if (pmssCommandBashInvocation('printf ok') !== expected('printf ok', rtrim($prefix))) $rows[] = $path;
}
PHP)));
    }

    public function testEnvironmentFaultsRetainIdentityBeforeLockDiscovery(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([new \RuntimeException('environment fault'), new \Error('environment fault')] as $fault) {
    $GLOBALS['locks'] = 0;
    [$value, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\pmssCommandBashInvocation', ['apt-get update']);
    if ($value !== null || $caught !== $fault || $GLOBALS['locks'] !== 0) $rows[] = get_class($fault);
}
PHP)));
    }

    /** Only observation seams are intercepted; parsing and quoting use native PHP. */
    private function fixture(): string
    {
        return $this->pmssLibraryFixture('InvocationCaptureFixture', 'scripts/lib/runtime/commandEnvironment.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'
            .\pmssTestingMatcherCaptureSource('$GLOBALS[\'replaceCaptures\'] && strpos($pattern, \'A-Za-z_\') !== false',
                'if (strpos($pattern, \'PATH=\') !== false) ++$GLOBALS[\'pathMatches\'];').<<<'PHP'
$GLOBALS['replaceCaptures'] = false;
$GLOBALS['path'] = false;
$GLOBALS['fault'] = null;
$GLOBALS['pathMatches'] = $GLOBALS['locks'] = 0;
function getenv($key) { if ($GLOBALS['fault'] !== null) throw $GLOBALS['fault']; return $GLOBALS['path']; }
function pmssLockChildClosePrefix() { ++$GLOBALS['locks']; return 'close-fds; '; }
function environment() {
    return 'DEBIAN_FRONTEND=noninteractive APT_LISTCHANGES_FRONTEND=none UCF_FORCE_CONFDEF=1 UCF_FORCE_CONFOLD=1 NEEDRESTART_MODE=a';
}
function expected($body, $exports = null) {
    $exports = $exports ?? environment();
    return '/bin/bash -lc '.escapeshellarg('close-fds; '.($exports === '' ? '' : 'export '.$exports.'; ').$body);
}
PHP);
    }
}
