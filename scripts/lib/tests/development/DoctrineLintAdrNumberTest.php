<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/**
 * doctrine-lint.sh refuses two docs/adr files that share a number. Parallel sessions each pick "the next
 * number" and collide; the lint is the backstop that stops the duplicate from landing (AGENTS.md, ADR Usage).
 */
class DoctrineLintAdrNumberTest extends TestCase
{
    /** Write one ADR that passes every other doctrine-lint ADR check, so only the number can fail a run. */
    private function writeAdr(string $root, string $file): void
    {
        $dir = $root.'/docs/adr';
        $this->assertTrue(is_dir($dir) || mkdir($dir, 0755, true), 'fixture docs/adr must exist');
        $body = '# ADR '.substr($file, 0, 4).": Example record the lint accepts\n\nDate: 2026-12-02\nCategory: architecture\n\n"
            ."## Context\nFixture.\n\n## Decision\nFixture.\n\n## Consequences\nFixture.\n";
        file_put_contents($dir.'/'.$file, $body);
    }

    /**
     * Run doctrine-lint.sh against a fixture root holding the named files under docs/adr.
     *
     * @return array{rc:int, output:string, lines:array<int, string>}
     */
    private function lintAdrs(array $files): array
    {
        $root = $this->pmssMakeTempDir('pmss-adr-number-');
        foreach ($files as $file) {
            $this->writeAdr($root, $file);
        }
        return $this->pmssExecArgvCommand(['bash', $this->pmssRepoPath('scripts/testing/doctrine-lint.sh')], ['ROOT_DIR' => $root]);
    }

    public function testUniqueNumbersWithGapsPass(): void
    {
        $run = $this->lintAdrs(['0355-first-example.md', '0356-second-example.md', '0358-third-example.md']);
        $this->assertSame(0, $run['rc'], 'unique numbers must pass: '.$run['output']);
        $this->assertStringNotContainsString('duplicate ADR number', $run['output']);
    }

    public function testTwoFilesSharingANumberFailAndAreNamed(): void
    {
        $run = $this->lintAdrs(['0355-other-example.md', '0356-first-example.md', '0356-second-example.md']);
        $this->assertTrue($run['rc'] !== 0, 'a shared number must fail the lint');
        $this->assertStringContainsAllStrings(
            ['duplicate ADR number 0356', '0356-first-example.md', '0356-second-example.md'],
            $run['output']
        );
        $this->assertStringNotContainsString('duplicate ADR number 0355', $run['output']);
    }

    public function testEveryDuplicatedNumberIsReported(): void
    {
        $run = $this->lintAdrs(['0010-a-example.md', '0010-b-example.md', '0011-a-example.md', '0011-b-example.md', '0011-c-example.md', '0012-a-example.md']);
        $this->assertTrue($run['rc'] !== 0, 'duplicates must fail the lint');
        $this->assertStringContainsAllStrings(['duplicate ADR number 0010', 'duplicate ADR number 0011', '0011-c-example.md'], $run['output']);
        $this->assertStringNotContainsString('duplicate ADR number 0012', $run['output']);
    }

    public function testSameSlugUnderDifferentNumbersIsNotADuplicate(): void
    {
        $run = $this->lintAdrs(['0355-same-slug-example.md', '0356-same-slug-example.md']);
        $this->assertSame(0, $run['rc'], 'only the number is the identity: '.$run['output']);
    }

    public function testFilesThatAreNotNumberedAdrRecordsAreNotCounted(): void
    {
        $root = $this->pmssMakeTempDir('pmss-adr-number-');
        $this->writeAdr($root, '0356-first-example.md');
        foreach (['0356-notes-example.txt', 'notes-0356-example.md', '356-short-example.md'] as $other) {
            file_put_contents($root.'/docs/adr/'.$other, "not an ADR record\n");
        }
        $run = $this->pmssExecArgvCommand(['bash', $this->pmssRepoPath('scripts/testing/doctrine-lint.sh')], ['ROOT_DIR' => $root]);
        $this->assertSame(0, $run['rc'], 'non-ADR names must not collide: '.$run['output']);
    }

    public function testMissingAdrDirectoryPasses(): void
    {
        $root = $this->pmssMakeTempDir('pmss-adr-number-');
        $run = $this->pmssExecArgvCommand(['bash', $this->pmssRepoPath('scripts/testing/doctrine-lint.sh')], ['ROOT_DIR' => $root]);
        $this->assertSame(0, $run['rc'], 'no docs/adr is not a duplicate: '.$run['output']);
    }
}
