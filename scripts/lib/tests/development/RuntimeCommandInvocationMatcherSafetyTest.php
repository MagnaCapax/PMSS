<?php
/** Verify shell invocation matcher evidence in scripts/lib/runtime/commandEnvironment.php without launching commands. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

final class RuntimeCommandInvocationMatcherSafetyTest extends TestCase
{
    public function testUnknownSyntaxCannotAuthorizeExecOrPathRewrites(): void
    {
        $expected = [];
        foreach (['compound', 'assignment', 'path'] as $phase) {
            foreach (range(1, 13) as $unused) {
                $expected[] = $this->invocation($phase === 'path' ? 'exec apt-get update' : 'apt-get update');
                $expected[] = $this->invocation($phase === 'path' ? 'A=1 B=2 exec dpkg --configure -a' : 'A=1 B=2 dpkg --configure -a');
                if ($phase === 'path') $expected[] = $this->invocation('printf ok', '');
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (['compound', 'assignment', 'path'] as $phase) {
    // Keep populated assignment captures on refusal; neither truthiness nor captures establish success.
    foreach ([false, null, true, '0', '1', 0.0, 1.0, -1, 2, [], [0], new \stdClass(), 'unknown'] as $result) {
        $GLOBALS['results'] = [$phase => $result];
        $GLOBALS['path'] = $phase === 'path' ? '/fixture/bin' : false;
        $rows[] = pmssCommandBashInvocation('apt-get update');
        $rows[] = pmssCommandBashInvocation('A=1 B=2 dpkg --configure -a');
        if ($phase === 'path') $rows[] = pmssCommandBashInvocation('printf ok');
    }
}
echo json_encode($rows);
PHP));
    }

    public function testNativeMatchersRetainExactCommandAndExportBytes(): void
    {
        $bodies = ['exec apt-get update', 'A=1 B=2 exec dpkg --configure -a',
            'DEBIAN_FRONTEND=readline exec apt update', 'apt-get update | cat',
            'apt-get update; printf done', 'apt-get update && printf done',
            'apt-get update || printf failed'];
        $expected = array_map(function ($body) { return $this->invocation($body); }, $bodies);
        $expected[] = $this->invocation('printf ok', '');
        $expected[] = $this->invocation('exec apt-get update', "PATH='/fixture/bin' ".$this->aptEnvironment());
        $expected[] = $this->invocation('PATH=/existing exec apt-get update');
        $expected[] = $this->invocation('printf ok', "PATH='/fixture/bin'");
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (['apt-get update', 'A=1 B=2 dpkg --configure -a', 'DEBIAN_FRONTEND=readline apt update',
    'apt-get update | cat', 'apt-get update; printf done', 'apt-get update && printf done',
    'apt-get update || printf failed', 'printf ok'] as $command) $rows[] = pmssCommandBashInvocation($command);
$GLOBALS['path'] = '/fixture/bin';
foreach (['apt-get update', 'PATH=/existing apt-get update', 'printf ok'] as $command) {
    $rows[] = pmssCommandBashInvocation($command);
}
echo json_encode($rows);
PHP));
    }

    public function testAbsentPathAndCompoundCommandsRetainShortCircuitOrder(): void
    {
        $this->assertSame([['apt', 'compound', 'assignment', 'getenv', 'locks'],
            ['apt', 'compound', 'assignment', 'getenv', 'locks'],
            ['apt', 'compound', 'getenv', 'path', 'locks'], ['apt', 'getenv', 'path', 'locks']],
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach ([[false, 'apt-get update'], ['', 'apt-get update'],
    ['/fixture/bin', 'apt-get update | cat'], ['/fixture/bin', 'printf ok']] as [$path, $command]) {
    $GLOBALS['path'] = $path;
    $GLOBALS['events'] = [];
    pmssCommandBashInvocation($command);
    $rows[] = $GLOBALS['events'];
}
echo json_encode($rows);
PHP));
    }

    public function testMatcherThrowablesRetainIdentityAndStopLaterWork(): void
    {
        $expected = [];
        foreach (['apt', 'compound', 'assignment', 'path'] as $phase) {
            $events = array_slice(['apt', 'compound', 'assignment', 'getenv', 'path'], 0,
                $phase === 'path' ? 5 : array_search($phase, ['apt', 'compound', 'assignment'], true) + 1);
            foreach ([0, 1] as $unused) $expected[] = [null, true, $events];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
$GLOBALS['path'] = '/fixture/bin';
foreach (['apt', 'compound', 'assignment', 'path'] as $phase) {
    foreach (caseKinds([$phase => 'matcher fault']) as $kind) {
        [$value, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\pmssCommandBashInvocation', ['apt-get update']);
        $rows[] = [$value, $caught === $GLOBALS['faults'][$phase], $GLOBALS['events']];
    }
}
echo json_encode($rows);
PHP));
    }

    /** Expected exports are literal contract bytes, independent of production environment builders. */
    private function aptEnvironment(): string
    {
        return 'DEBIAN_FRONTEND=noninteractive APT_LISTCHANGES_FRONTEND=none UCF_FORCE_CONFDEF=1 UCF_FORCE_CONFOLD=1 NEEDRESTART_MODE=a';
    }

    private function invocation(string $body, ?string $exports = null): string
    {
        $exports = $exports ?? $this->aptEnvironment();
        return '/bin/bash -lc '.escapeshellarg('close-fds; '.($exports === '' ? '' : 'export '.$exports.'; ').$body);
    }

    /** Intercept observations in a child namespace; no environment changes or shell execution. */
    private function fixture(): string
    {
        return \PMSS\Testing\ProcessFixture\source('InvocationMatcherFixture', ['observe', 'caseKinds']).<<<'PHP'
$GLOBALS['results'] = [];
$GLOBALS['path'] = false;
function preg_match($pattern, $subject, &$matches = null) {
    $phase = strpos($pattern, 'PATH=') !== false ? 'path' : (strpos($pattern, 'A-Za-z_') !== false
        ? 'assignment' : (strpos($pattern, 'apt-get') !== false ? 'apt' : 'compound'));
    observe($phase);
    $native = \preg_match($pattern, $subject, $matches);
    return array_key_exists($phase, $GLOBALS['results']) ? $GLOBALS['results'][$phase] : $native;
}
function getenv($key) { observe('getenv'); return $GLOBALS['path']; }
function pmssLockChildClosePrefix() { observe('locks'); return 'close-fds; '; }
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/commandEnvironment.php', 'InvocationMatcherFixture');
    }
}
