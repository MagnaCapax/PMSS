<?php
/** Verify execution evidence in scripts/lib/update/packageState.php without package commands. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/InputObservationTestCase.php';

class PackageStateExecutionSafetyTest extends InputObservationTestCase
{
    public function testFailedFieldExecutionsCannotPublishCapturedStatusOrVersions(): void
    {
        foreach (['pmssPackageStatus', 'pmssPackageVersion'] as $function) {
            foreach ([false, null, true, 0, 1, 1.5, [], ['plausible']] as $result) {
                $this->assertSame(['', 1], $this->fixture($function, [[['plausible'], 0, $result]]));
            }
            // String execution evidence never replaces the selected captured line.
            foreach (['', '0', 'different last line'] as $result) {
                $this->assertSame(['first', 1], $this->fixture($function, [[[' first ', 'ignored'], 0, $result]]));
            }
            foreach ([1, 2, 124, 127] as $rc) {
                $this->assertSame(['', 1], $this->fixture($function, [[['partial'], $rc, 'partial']]));
            }
            $this->assertSame(['', 1], $this->fixture($function, [[[], 0, '']]));
        }
    }

    public function testFailedInventoryExecutionsUsePolicyWithoutTrustingPartialNames(): void
    {
        foreach ([false, null, true, 0, 1, 1.5, [], ['fixtur01']] as $result) {
            foreach ([['fixtur01'], ['other-fixture']] as $names) {
                foreach ([['Candidate: 1.2', true], ['Candidate: (none)', false]] as [$policy, $expected]) {
                    // Both a partial match and partial absence must defer to policy.
                    $this->assertSame([[$expected, $expected], 2], $this->fixture('pmssPackageAvailable', [
                        [$names, 0, $result], [[$policy], 0, $policy],
                    ]));
                }
            }
        }
    }

    public function testFailedPolicyExecutionsCannotCertifyAvailabilityAndCacheRefusal(): void
    {
        foreach ([false, null, true, 0, 1, 1.5, [], ['Candidate: 1.2']] as $result) {
            foreach ([['Candidate: 1.2'], ['legacy policy output'], ['Candidate: (none)'], []] as $rows) {
                $this->assertSame([[false, false], 2], $this->fixture('pmssPackageAvailable', [
                    [[], 0, ''], [$rows, 0, $result],
                ]));
            }
        }
    }

    public function testSuccessfulQueriesRetainInventoryAndPolicySemantics(): void
    {
        foreach (['', '0', 'unrelated last line'] as $result) {
            foreach ([[[' FIXTUR01 '], true], [['other-fixture'], false]] as [$names, $expected]) {
                $this->assertSame([[$expected, $expected], 1], $this->fixture('pmssPackageAvailable', [
                    [$names, 0, $result],
                ]));
            }
            foreach ([['Candidate: 1.2', true], ['Candidate: (none)', false], ['legacy output', true]] as [$policy, $expected]) {
                $this->assertSame([[$expected, $expected], 2], $this->fixture('pmssPackageAvailable', [
                    [[], 0, ''], [[$policy], 0, $result],
                ]));
            }
        }
        foreach ([1, 2, 124, 127] as $rc) {
            $this->assertSame([[true, true], 2], $this->fixture('pmssPackageAvailable', [
                [['other-fixture'], $rc, 'other-fixture'], [['Candidate: 1.2'], 0, 'Candidate: 1.2'],
            ]));
            $this->assertSame([[false, false], 2], $this->fixture('pmssPackageAvailable', [
                [[], 0, ''], [['Candidate: 1.2'], $rc, 'Candidate: 1.2'],
            ]));
        }
    }

    public function testProbeExceptionsRetainTheirIdentity(): void
    {
        foreach (['pmssPackageStatus', 'pmssPackageVersion', 'pmssPackageAvailable'] as $function) {
            $this->assertSame(['probe fault', 1], $this->fixture($function, [], 1));
        }
        $this->assertSame(['probe fault', 2], $this->fixture('pmssPackageAvailable', [[[], 0, '']], 2));
    }

    public function testMissingExitStatusesCannotReuseSuccessfulProbeEvidence(): void
    {
        foreach (['pmssPackageStatus', 'pmssPackageVersion'] as $function) {
            $this->assertSame(['', 1], $this->fixture($function, [[['plausible'], null, 'plausible']]));
        }
        $this->assertSame([[true, true], 2], $this->fixture('pmssPackageAvailable', [
            [['other-fixture'], null, 'other-fixture'], [['Candidate: 1.2'], 0, 'Candidate: 1.2'],
        ]));
        // A successful empty inventory must not supply the next policy query's exit status.
        $this->assertSame([[false, false], 2], $this->fixture('pmssPackageAvailable', [
            [[], 0, ''], [['Candidate: 1.2'], null, 'Candidate: 1.2'],
        ]));
    }

    /** Fresh child caches and intercepted exec calls keep every scenario independent of host tools. */
    private function fixture(string $function, array $responses, int $throwAt = 0): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssObservationFixture('PackageStateExecutionFixture',
            'scripts/lib/update/packageState.php', <<<'PHP'
function exec($command, &$output, &$rc) {
    ++$GLOBALS['calls'];
    if ($GLOBALS['throwAt'] === $GLOBALS['calls']) throw $GLOBALS['fault'];
    if (!$GLOBALS['responses']) throw new \RuntimeException('unexpected package probe');
    [$output, $status, $result] = array_shift($GLOBALS['responses']);
    if ($status !== null) $rc = $status;
    return $result;
}
PHP
            , ['observe'])
            .'$GLOBALS["responses"] = '.var_export($responses, true).';'
            .'$GLOBALS["calls"] = 0; $GLOBALS["throwAt"] = '.$throwAt.';'
            .'$GLOBALS["fault"] = new \RuntimeException("probe fault");'
            .'try { $value = '.$function.'("fixtur01:amd64");'
            .($function === 'pmssPackageAvailable' ? '$value = [$value, '.$function.'("fixtur01:amd64")];' : '')
            .'} catch (\Throwable $fault) { if ($fault !== $GLOBALS["fault"]) throw $fault; $value = "probe fault"; }'
            .'echo json_encode([$value, $GLOBALS["calls"]]);');
    }
}
