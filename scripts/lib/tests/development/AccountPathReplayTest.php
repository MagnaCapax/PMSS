<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/accountPathRatchet/replay.php';

/** Pure diff parsing/review cases: the suite never checks out code or launches the historical replay. */
final class AccountPathReplayTest extends TestCase
{
    public function testDiffSelectsOnlyAddedPostimageLines(): void
    {
        $cases = [
            '' => [],
            "--- a/file\n+++ b/file\n@@ -0,0 +1,2 @@\n+one\n+two" => [1, 2],
            "@@ -3,2 +3,0 @@\n-one\n-two" => [],
            "@@ -4 +4 @@\n-old\n+new" => [4],
            "@@ -2,2 +2,3 @@\n context\n-old\n+new\n+extra\n\\ No newline at end of file" => [3, 4],
            "@@ -4 +4 @@\n-a\n+b\n@@ -30 +30 @@\n-a\n+b" => [4, 30],
        ];
        foreach ($cases as $diff => $expected) $this->assertSame($expected, array_keys(AccountPathRatchet\addedLines($diff)));
    }

    public function testMultilineCallsFlagChangedArgumentsButNotUnchangedContext(): void
    {
        $findings = AccountPathRatchet\scan("<?php\nchown(\n    \$home.'/state',\n    0\n);\n", 'scripts/fixture.php');
        foreach ([[2, true], [3, true], [4, true], [5, true], [1, false], [6, false]] as [$line, $expected]) {
            $this->assertSame($expected ? $findings : [], AccountPathRatchet\onAddedLines($findings, [$line => true]));
        }
    }

    public function testClassificationsRequireExplicitReviewAndNonemptyReasons(): void
    {
        $finding = ['reviewKey' => 'review', 'commit' => str_repeat('a', 40), 'file' => 'scripts/fixture.php', 'line' => 3];
        $result = ['commitsScanned' => 104, 'commitsFlagged' => 1, 'filesScanned' => 12, 'findings' => [$finding]];
        foreach ([['true finding', 'Authority and path inspected', 0], ['false positive', 'Account identity confirmed', 0],
            ['unreviewed', 'Needs inspection', 1], ['false positive', '', 1], ['invented', 'Reason', 1]] as [$kind, $reason, $count]) {
            [$lines, $unreviewed] = AccountPathRatchet\report($result, ['review' => ['classification' => $kind, 'reason' => $reason]]);
            $this->assertSame($count, $unreviewed);
            $this->assertSame('Commits scanned: 104', $lines[0]);
            $this->assertSame('Commits flagged: 1', $lines[1]);
        }
        $this->assertSame(1, AccountPathRatchet\report($result, [])[1]);
        foreach (['invalid', ['classification' => 'false positive'],
            ['classification' => 'false positive', 'reason' => []]] as $review) {
            $this->assertSame(1, AccountPathRatchet\report($result, ['review' => $review])[1]);
        }
    }
}
