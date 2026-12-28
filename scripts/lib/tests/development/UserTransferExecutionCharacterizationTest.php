<?php
/** Characterize transfer execution ordering, shared hold state and scratch path boundaries. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once dirname(__DIR__, 2).'/userTransfer.php';

class UserTransferExecutionCharacterizationTest extends LibraryFixtureTestCase
{
    public function testExecutionPreservesFailurePrefixesAndCleanupState(): void
    {
        $results = $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('TransferExecutionFixture', 'scripts/lib/userTransfer/execution.php',
            ' require_once '.var_export(dirname(__DIR__, 2).'/userTransfer.php', true).';'.<<<'PHP'
class RuntimeException extends \RuntimeException {}
class UserConfigStore {}
function runStep($label, $command) {
    $GLOBALS['steps'][] = $label;
    return $GLOBALS['failures'][$label] ?? 0;
}
function logMessage($message) { $GLOBALS['logs'][] = $message; }
function time() { return 1700000000; }
function pmssUserTransferParseIdentity($raw) { return ['rsync' => '3.2.7', 'pikkumies' => 'abc123']; }
function pmssUserTransferReceiverConfig(...$args) { return ['uid' => 1001, 'gid' => 1001]; }
function pmssUserTransferSenderFiltersXattrs($version) { return true; }
function pmssUserTransferBuildNamespaceProbe($cfg) { return 'namespace'; }
function pmssUserTransferNamespaceRsyncAvailable($local, $remote) { return $local === 0 && $remote === 0; }
function pmssUserTransferWriteFile($path, $contents, $mode) { $GLOBALS['writes'][] = [$path, $contents, $mode]; }
function pmssUserTransferScratchPayloads(...$args) {
    return array_fill_keys(['expect', 'authProbe', 'identityProbe', 'namespaceProbe', 'mainScript'], 'payload');
}
function pmssUserTransferAssertSourceNotOlder(...$args) { $GLOBALS['steps'][] = 'newest'; }
function pmssUserTransferSetAsidePikkumiesCheckout($cfg, $head) { $GLOBALS['steps'][] = 'pikkumies:'.$head; }
function pmssUserTransferRecordStart(...$args) {}
function pmssUserTransferRestoreUntouched(...$args) {}
function pmssUserTransferRunPasses($label, ...$args) {
    $GLOBALS['passes'][] = [$label, $args];
    return runStep($label, '');
}
function pmssUserTransferRunsHandOver($cfg) { return !isset($cfg['into']); }
function pmssUserTransferBuildEternalSourceCommand($cfg, $until) { return 'hold:'.$until; }
function pmssUserTransferTargetEternalHold($user, $until) { return runStep('target hold', (string) $until); }
function pmssUserTransferDockerHandover(...$args) { return runStep('docker', ''); }
function pmssUserTransferBuildEternalSourceOffCommand($cfg) { return 'off'; }
function pmssUserTransferRecordCompletion(...$args) {
    runStep('record', '');
    if (isset($GLOBALS['failures']['record'])) throw new RuntimeException('record failed', 1);
}
PHP).FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([[], ['Validating remote SSH authentication' => 255], ['Reading source ownership ranges' => 255],
    ['Holding source Eternals' => 1], ['target hold' => 1], ['docker' => 1], ['Pulling home data' => 23],
    ['Pulling volatile data' => 12], ['Keeping source Eternals off after transfer' => 255], ['record' => 1],
    ['Probing target account user namespace' => 1], ['recovery' => 1], ['printPassword' => 1]] as $failures) {
    $GLOBALS['failures'] = $failures;
    $GLOBALS['steps'] = $GLOBALS['writes'] = $GLOBALS['logs'] = $GLOBALS['passes'] = [];
    $cfg = ['localUser' => 'fixtur01', 'remoteUser' => 'fixtur02', 'printPassword' => false,
        'mainPasses' => 7, 'finalPasses' => 3, 'sleepMin' => 11, 'sleepMax' => 29];
    if (isset($failures['recovery'])) $cfg['into'] = 'old-copy';
    $cfg['printPassword'] = isset($failures['printPassword']);
    $paths = array_combine(['expect', 'authProbe', 'identityProbe', 'namespaceProbe', 'mainScript',
        'finalScript', 'sourceHoldScript', 'sourceReleaseScript'],
        ['/expect', '/auth', '/identity', '/namespace', '/main', '/final', '/hold', '/release']);
    $sourceHeld = $targetHeld = false;
    $rc = $error = null;
    try { $rc = pmssUserTransferExecute($cfg, '/fixture/home', $paths, 'fixture-secret', new UserConfigStore(), $sourceHeld, $targetHeld); }
    catch (RuntimeException $e) { $error = $e->getMessage(); }
    $rows[] = [$rc, $error, $sourceHeld, $targetHeld, $GLOBALS['steps'], $GLOBALS['writes'],
        $GLOBALS['passes'], $GLOBALS['logs'], $cfg];
}
PHP));
        $steps = ['Validating remote SSH authentication', 'Reading source ownership ranges',
            'Probing target account user namespace', 'Probing source account user namespace', 'newest', 'pikkumies:abc123',
            'Pulling home data', 'Holding source Eternals', 'target hold', 'Pulling volatile data',
            'docker', 'Keeping source Eternals off after transfer', 'record'];
        foreach ([[0, null, true, true, 13], [1, null, false, false, 1],
            [null, 'Source ownership probe failed', false, false, 2],
            [null, 'Could not hold source Eternals before final transfer', true, false, 8],
            [null, 'Could not hold target Eternals before final transfer', true, true, 9],
            [1, null, true, true, 11], [1, null, true, true, 11], [1, null, true, true, 11],
            [1, null, true, true, 12], [null, 'record failed', true, true, 13],
            [0, null, true, true, 13], [0, null, false, false, 10], [0, null, true, true, 13]] as $i => $expected) {
            $this->assertSame(array_slice($expected, 0, 4), array_slice($results[$i], 0, 4), 'case '.$i);
            $ordered = $i === 11 ? array_values(array_diff($steps, [$steps[7], $steps[8], $steps[11]])) : $steps;
            $this->assertSame(array_slice($ordered, 0, $expected[4]), $results[$i][4], 'case '.$i);
            if ($i !== 12) $this->assertStringNotContainsString('fixture-secret', implode("\n", $results[$i][7]));
        }
        $this->assertSame(['[WARN] Remote password: fixture-secret', '[OK] User transfer complete'], $results[12][7]);
        $this->assertSame([['/namespace', 'namespace', 0700], ['/main', 'payload', 0700],
            ['/hold', 'hold:1700021600', 0700], ['/release', 'off', 0700]], $results[0][5]);
        $this->assertSame([['Pulling home data', ['/expect', '/main', 7, 11, 29]],
            ['Pulling volatile data', ['/expect', '/final', 3, 11, 29]]], $results[0][6]);
        $this->assertSame(['uid' => 1001, 'gid' => 1001], $results[0][8]['receiver']);
        $this->assertSame(false, $results[10][8]['namespaceRsync']);
    }

    public function testScratchNormalizationRetainsLexicalRefusalsAndContainment(): void
    {
        foreach (['' => null, 'relative' => null, '/' => '/', '/.' => '/', '/a//./b/' => '/a/b',
            '/a/../b' => null, '/..' => null, "/a\0" => null, '/a/.../0' => '/a/.../0'] as $path => $expected) {
            $this->assertSame($expected, \pmssUserTransferScratchPathNormalize($path));
        }
        foreach ([['/a', '/a', true], ['/a/b', '/a', true], ['/ab', '/a', false],
            ['/a', '/', false], ['/a/../b', '/a', false], ['/a', 'relative', false]] as [$path, $root, $expected]) {
            $this->assertSame($expected, \pmssUserTransferScratchPathIsInsideRoot($path, $root));
        }
    }
}
