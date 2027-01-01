<?php
/** Verify query-container and matcher evidence in scripts/lib/update/dpkgRecovery.php without package commands. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/matcherFixture.php';

class DpkgRecoveryEvidenceSafetyTest extends InputObservationTestCase
{
    private const QUERY = ['query', "dpkg-query -W -f='\${db:Status-Abbrev} \${Package}\\n' 2>/dev/null"];
    private const CONFIGURE = ['step', 'Completing pending dpkg configuration',
        'dpkg --force-confdef --force-confold --configure -a'];

    public function testMalformedQueryContainersCannotAuthorizeReinstalls(): void
    {
        foreach (['null', 'false', 'true', '0', '1.5', "''", "'iUR fixtur01'", 'new \\stdClass()',
            "(object) ['row' => 'iUR fixtur01']"] as $output) {
            $setup = '$GLOBALS["output"] = '.$output.';';
            $this->assertSame([[], [self::QUERY]], $this->fixture($setup));
            // Failed observation must still reach ordinary pending configuration.
            $this->assertSame([null, [self::QUERY, self::CONFIGURE]], $this->fixture($setup, true));
        }
    }

    public function testOnlyNativeMatchSuccessCanAuthorizeReinstalls(): void
    {
        foreach ([null, false, true, 0, 2, -1, 1.0, '1', '0', [], [1]] as $match) {
            $setup = '$GLOBALS["match"] = '.var_export($match, true).';';
            $events = [self::QUERY, ['match', 'fixtur01']];
            $this->assertSame([[], $events], $this->fixture($setup));
            $this->assertSame([null, array_merge($events, [self::CONFIGURE])], $this->fixture($setup, true));
        }
    }

    public function testNativeMatchingRetainsOrderDuplicatesAndRowValidation(): void
    {
        $rows = ['iUR fixtur01', 'iHR fixtur02:amd64', 'iUR bad/name', 'ii  fixtur03',
            'iUR fixtur01', "iUR fixtur04\0", 'iUR fixtur05 extra'];
        $this->assertSame([['fixtur01', 'fixtur02:amd64', 'fixtur01'], [self::QUERY,
            ['match', 'fixtur01'], ['match', 'fixtur02:amd64'], ['match', 'bad/name'], ['match', 'fixtur01']]],
            $this->fixture('$GLOBALS["output"] = '.var_export($rows, true).';'));
        $this->assertSame([null, [self::QUERY, ['match', 'fixtur01'],
            ['step', 'Reinstalling packages dpkg marks reinstall-required', "apt-get install --reinstall -y 'fixtur01'"],
            self::CONFIGURE]], $this->fixture('', true));
        $this->assertSame([[], [self::QUERY]], $this->fixture('$GLOBALS["output"] = [];'));
    }

    public function testNonStringRowsRemainSkippedWithoutHidingValidNeighbours(): void
    {
        foreach ([null, false, true, 0, 1.5, [], ['iUR fixtur02']] as $row) {
            $rows = ['iUR fixtur01', $row, 'iHR fixtur03:amd64'];
            $this->assertSame([['fixtur01', 'fixtur03:amd64'], [self::QUERY,
                ['match', 'fixtur01'], ['match', 'fixtur03:amd64']]],
                $this->fixture('$GLOBALS["output"] = '.var_export($rows, true).';'));
        }
    }

    public function testProbeAndMatcherThrowablesRetainTheirIdentity(): void
    {
        foreach (['query', 'match'] as $phase) {
            foreach (['RuntimeException', 'Error'] as $class) {
                $setup = '$GLOBALS["fault"] = new \\'.$class.'("probe fault");'
                    .'$GLOBALS["faults"]["'.$phase.'"] = $GLOBALS["fault"];';
                $events = $phase === 'query' ? [self::QUERY] : [self::QUERY, ['match', 'fixtur01']];
                foreach ([false, true] as $recover) {
                    $this->assertSame(['fault', $events], $this->fixture($setup, $recover));
                }
            }
        }
    }

    /** Intercept every package command and promote warnings from malformed observations. */
    private function fixture(string $setup, bool $recover = false): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssObservationFixture('DpkgRecoveryEvidenceFixture',
            'scripts/lib/update/dpkgRecovery.php',
            \pmssTestingMatcherResultSource('array_key_exists(\'match\', $GLOBALS)', '$GLOBALS[\'match\']',
                'observe([\'match\', $subject], null, \'match\');').<<<'PHP'
function exec($command, &$output, &$rc) {
    observe(['query', $command], null, 'query');
    $output = $GLOBALS['output']; $rc = 0;
    return '';
}
function aptCmd($arguments) { return 'apt-get '.$arguments; }
function dpkgCmd($arguments) { return 'dpkg '.$arguments; }
function pmssSystemdRuntimeAvailable() { return false; }
function runStep($description, $command) { return observe(['step', $description, $command], 0, 'step'); }
PHP
            , ['observe'])
            .'$GLOBALS["events"] = []; $GLOBALS["output"] = ["iUR fixtur01"];'.$setup
            .'[$result, $fault] = pmssTestingOperationCapture(__NAMESPACE__."\\\\'.($recover ? 'pmssCompletePendingDpkg' : 'pmssDpkgReinstallRequiredPackages').'");'
            .'if ($fault !== null) { if ($fault !== ($GLOBALS["fault"] ?? null)) throw $fault; $result = "fault"; }'
            .'echo json_encode([$result, $GLOBALS["events"]]);');
    }
}
