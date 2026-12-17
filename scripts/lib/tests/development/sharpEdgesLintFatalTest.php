<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class SharpEdgesLintFatalTest extends TestCase
{
    private function lint(string $root): array
    {
        return $this->pmssExecArgvCommand(['bash', $this->pmssRepoPath('scripts/testing/sharp-edges-lint.sh')], ['ROOT_DIR' => $root]);
    }

    /** The lint fails on every catastrophic deletion form, and passes a tree that has none. */
    public function testSharpEdgesLintIncludesFatalPatterns(): void
    {
        $abusive = ['rm -rf /', 'rm   -rf   /home', 'rm -rf /home/', 'rm -rf /home/*', 'rm -rf "/home/*"', 'rm -rf /home/$user',
            'rm -rf $user', 'rm -rf $HOME', 'rm -rf $HOME/data', 'rm -rf ~', 'rm -rf ~/data',
            'if [ "$x" = 1 ]; then rm -rf /home/$target; fi', 'danger() { rm -rf "/home"; }'];
        $root = $this->pmssMakeTempDir('pmss-sharp-lint-');
        foreach ($abusive as $i => $line) {
            $this->pmssWriteFile($root.'/abusive'.$i.'.txt', $line."\n");
        }
        $this->pmssWriteFile($root.'/clean.txt', "rm -rf /tmp/pmss-fixture-work\n");

        $result = $this->lint($root);

        $this->assertSame(1, $result['rc']);
        foreach ($abusive as $i => $line) {
            $this->assertStringContainsString('FATAL sharp edge: '.$root.'/abusive'.$i.'.txt', $result['output'], $line);
        }
        $this->assertStringNotContainsString('clean.txt', $result['output']);

        $clean = $this->pmssMakeTempDir('pmss-sharp-lint-');
        $this->pmssWriteFile($clean.'/clean.txt', "rm -rf /tmp/pmss-fixture-work\n");
        $this->assertSame(0, $this->lint($clean)['rc']);
    }
}
