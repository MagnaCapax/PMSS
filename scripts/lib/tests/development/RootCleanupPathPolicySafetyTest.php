<?php
/** Verify root-cleanup deletion path evidence without filesystem access or removals. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/inputFixture.php';

class RootCleanupPathPolicySafetyTest extends InputObservationTestCase
{
    public function testMalformedSelectorsStopBeforeFilesystemProbes(): void
    {
        foreach (['pmssSafeRootCleanupIsDeletableFile', 'pmssSafeRootCleanupIsDistUpgradeTmp'] as $operation) {
            foreach (array_merge([''], iterator_to_array(\pmssTestingNulInsertions('/var/log/fixture.log.1')),
                iterator_to_array(\pmssTestingNulInsertions('/var/tmp/mkinitramfs_fixture'))) as $path) {
                $this->assertSame([false, []], $this->fixture($operation, $path, '/var/log/fixture.log.1'));
            }
        }
    }

    public function testPureWhitelistRejectsNulBytesAtEveryPosition(): void
    {
        foreach (['/var/log/fixture.log.1', '/var/cache/apt/archives/fixture.deb',
            '/var/lib/apt/lists/partial/fixture', '/var/log/atop/atop_fixture'] as $path) {
            foreach (\pmssTestingNulInsertions($path) as $corrupt) {
                $this->assertSame([false, []], $this->fixture('pmssSafeRootCleanupPathIsWhitelisted', $corrupt));
            }
            $this->assertSame([true, []], $this->fixture('pmssSafeRootCleanupPathIsWhitelisted', $path));
        }
    }

    public function testMalformedResolvedPathsNeverReachFileClassification(): void
    {
        foreach ([null, false, true, 0, 1, 1.5, [], ['path'], '', "\0", "/var/log/fixture.log.1\0",
            "/var/tmp/mkinitramfs_fixture\0"] as $resolved) {
            foreach (['pmssSafeRootCleanupIsDeletableFile', 'pmssSafeRootCleanupIsDistUpgradeTmp'] as $operation) {
                $this->assertSame([false, [['resolve', 'fixture']]], $this->fixture($operation, 'fixture', $resolved));
            }
        }
    }

    public function testResolutionCannotConvertObjectsIntoDeletionEvidence(): void
    {
        foreach (['pmssSafeRootCleanupIsDeletableFile', 'pmssSafeRootCleanupIsDistUpgradeTmp'] as $operation) {
            foreach (['new \\stdClass()', '\\pmssTestingStringableValue("/var/log/fixture.log.1")',
                '\\pmssTestingStringableValue("/var/tmp/mkinitramfs_fixture", new \\Error("conversion"))'] as $value) {
                $this->assertSame([false, [['resolve', 'fixture']]],
                    $this->fixture($operation, 'fixture', null, true, '$GLOBALS["resolved"] = '.$value.';'));
            }
        }
    }

    public function testOnlyNativeRegularFileSuccessReachesTheWhitelist(): void
    {
        foreach ([null, false, 0, 1, '1', 'true', [], [true]] as $regular) {
            $this->assertSame([false, [['resolve', 'fixture'], ['file', '/var/log/fixture.log.1']]],
                $this->fixture('pmssSafeRootCleanupIsDeletableFile', 'fixture', '/var/log/fixture.log.1', $regular));
        }
    }

    public function testValidResolutionKeepsExistingWhitelistAndScratchDecisions(): void
    {
        foreach ([
            ['/var/log/fixture.log.1', true, false], ['/var/log/syslog', false, false],
            ['/var/log/atop/atop_fixture', true, false], ['/etc/fixture.log.1', false, false],
            ['/var/cache/apt/archives/fixture.deb', true, false],
            ['/var/tmp/mkinitramfs_fixture', false, true], ['/var/tmp/fixture', false, false],
        ] as [$resolved, $fileAllowed, $scratchAllowed]) {
            foreach (['fixture', './fixture', '/var/log/fixture.log.1'] as $path) {
                $this->assertSame([$fileAllowed, [['resolve', $path], ['file', $resolved]]],
                    $this->fixture('pmssSafeRootCleanupIsDeletableFile', $path, $resolved));
                $this->assertSame([$scratchAllowed, [['resolve', $path]]],
                    $this->fixture('pmssSafeRootCleanupIsDistUpgradeTmp', $path, $resolved));
            }
        }
    }

    public function testProbeFaultsKeepTheirIdentity(): void
    {
        foreach (['RuntimeException', 'Error'] as $kind) {
            foreach (['resolve', 'file'] as $phase) {
                $events = [['resolve', 'fixture']];
                if ($phase === 'file') $events[] = ['file', '/var/log/fixture.log.1'];
                $this->assertSame(['fault', $events], $this->fixture('pmssSafeRootCleanupIsDeletableFile',
                    'fixture', '/var/log/fixture.log.1', true,
                    '$GLOBALS["fault"] = new \\'.$kind.'("probe");'
                    .'$GLOBALS["faults"]["'.$phase.'"] = $GLOBALS["fault"];'));
                if ($phase === 'resolve') {
                    $this->assertSame(['fault', $events], $this->fixture('pmssSafeRootCleanupIsDistUpgradeTmp',
                        'fixture', '/var/tmp/mkinitramfs_fixture', true,
                        '$GLOBALS["fault"] = new \\'.$kind.'("probe");'
                        .'$GLOBALS["faults"]["resolve"] = $GLOBALS["fault"];'));
                }
            }
        }
    }

    /** Run scripts/lib/rootCleanup/policy.php with every filesystem probe intercepted. */
    private function fixture(string $operation, string $path, $resolved = false, $regular = true, string $setup = ''): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssInputObservationFixture('RootCleanupPathPolicyFixture',
            'scripts/lib/rootCleanup/policy.php', <<<'PHP'
function realpath($path) { return observe(['resolve', $path], $GLOBALS['resolved'], 'resolve'); }
function is_file($path) { return observe(['file', $path], $GLOBALS['regular'], 'file'); }
PHP
            , ['observe', 'operationObserve'])
            .'$GLOBALS["resolved"] = '.var_export($resolved, true).';'
            .'$GLOBALS["regular"] = '.var_export($regular, true).'; $GLOBALS["events"] = [];'.$setup
            .'[$result, $fault] = pmssTestingOperationCapture(__NAMESPACE__."\\\\'.$operation.'", ['.var_export($path, true).']);'
            .'if ($fault !== null) { if ($fault !== ($GLOBALS["fault"] ?? null)) throw $fault; $result = "fault"; }'
            .'echo json_encode([$result, $GLOBALS["events"]]);');
    }
}
