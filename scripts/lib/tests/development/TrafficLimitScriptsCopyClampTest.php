<?php
namespace PMSS\Tests;

/**
 * The #945 clamp in the scripts copy of the traffic-limit display reader,
 * exercised on its own: the child process requires only
 * scripts/lib/user/trafficLimit.php, so the result cannot be masked by the
 * skeleton copy loading first (the load-order hole behind #1372). Assertions
 * are on the returned state, never on source text.
 */
class TrafficLimitScriptsCopyClampTest extends TestCase
{
    public function testBonusAboveBaseIsClampedInTheScriptsCopyAlone(): void
    {
        $state = $this->readStateInIsolation('10', '20');

        $this->assertEquals(10, $state['limitGiB']);
        $this->assertEquals(10, $state['bonusGiB']);
        $this->assertEquals(20, $state['effectiveLimitGiB']);
        $this->assertEquals(true, $state['limitKnown']);
    }

    public function testBonusBelowBasePassesThroughUnchanged(): void
    {
        $state = $this->readStateInIsolation('10', '5');

        $this->assertEquals(10, $state['limitGiB']);
        $this->assertEquals(5, $state['bonusGiB']);
        $this->assertEquals(15, $state['effectiveLimitGiB']);
    }

    public function testZeroBaseLeavesTheEffectiveLimitAtZero(): void
    {
        $state = $this->readStateInIsolation('0', '20');

        $this->assertEquals(0, $state['limitGiB']);
        // No clamp at a zero base (unchanged pre-#945 behavior): the bonus is
        // reported as read, and the effective limit still stays 0.
        $this->assertEquals(20, $state['bonusGiB']);
        $this->assertEquals(0, $state['effectiveLimitGiB']);
    }

    public function testMissingLimitFileReadsAsUnknownAndZero(): void
    {
        $state = $this->readStateInIsolation(null, '20');

        $this->assertEquals(0, $state['limitGiB']);
        $this->assertEquals(0, $state['effectiveLimitGiB']);
        $this->assertEquals(false, $state['limitKnown']);
    }

    /**
     * Write the two GiB files to a temp dir and read the state back from a
     * child process that loads nothing but the scripts copy. A null content
     * leaves that file absent.
     *
     * @return array{limitGiB:int,bonusGiB:int,effectiveLimitGiB:int,limitKnown:bool}
     */
    private function readStateInIsolation(?string $limitContents, ?string $bonusContents): array
    {
        $dir = sys_get_temp_dir().'/pmss-traffic-clamp-'.uniqid('', true);
        mkdir($dir);
        try {
            if ($limitContents !== null) {
                file_put_contents($dir.'/limit', $limitContents);
            }
            if ($bonusContents !== null) {
                file_put_contents($dir.'/bonus', $bonusContents);
            }
            $script = sprintf(
                <<<'PHP'
require_once %s;
echo json_encode(pmssTrafficLimitStateRead(%s, %s));
PHP,
                var_export($this->pmssRepoPath('scripts/lib/user/trafficLimit.php'), true),
                var_export($dir.'/limit', true),
                var_export($dir.'/bonus', true)
            );

            return $this->pmssRunInlinePhpJson($script);
        } finally {
            if (file_exists($dir.'/limit')) {
                unlink($dir.'/limit');
            }
            if (file_exists($dir.'/bonus')) {
                unlink($dir.'/bonus');
            }
            rmdir($dir);
        }
    }
}
