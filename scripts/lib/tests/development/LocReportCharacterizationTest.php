<?php
/** Characterize development/loc.sh accounting and advisory report output in a private fixture tree. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class LocReportCharacterizationTest extends TestCase
{
    public function testEveryCategoryExclusionsAndMissingTrackedFiles(): void
    {
        $files = ['scripts/report.php' => "<?php\nif (\$ready) { echo 1; }\n",
            'scripts/job.sh' => "#!/bin/bash\nif true; then\nfi\n", 'scripts/data.txt' => "a\nb\nc\n",
            'scripts/lib/tests/development/fixture.php' => "<?php\n// comment\n\n",
            'tests/fixture.sh' => "#!/bin/bash\n# comment\n\n", 'install.sh' => "#!/bin/bash\ntrue\n",
            'README.md' => "root docs\n", 'docs/adr/0000-fixture.md' => "adr\n\n",
            'docs/guide with spaces.md' => "docs\n", '.github/fixture.yml' => "automation\n",
            'etc/fixture.conf' => "etc\n", 'root.conf' => "root\n", 'scripts/missing.php' => null];
        foreach (['etc/skel/www/x.php', 'etc/skel/www-extra.php', 'var/www/x.sh', 'scripts/lib/devristo/x.php'] as $path) {
            $files[$path] = "excluded\nif if if\n";
        }
        $this->assertSame($this->report([2, 3, 3, 6, 2, 1, 2, 1, 1, 1, 1], 3, 1,
            [['scripts/job.sh', 2, 1, 50], ['tests/fixture.sh', 0, 0, 0], ['install.sh', 1, 0, 0]], 2, 1,
            [['scripts/report.php', 2, 1, 50], ['scripts/lib/tests/development/fixture.php', 1, 0, 0]]), $this->snapshot($files));
    }

    public function testEmptyManifestRetainsEmptyRankingRowsAndIgnoresUntrackedFiles(): void
    {
        $this->assertSame($this->report(array_fill(0, 11, 0), 0, 0, [], 0, 0, []), $this->snapshot([]));
    }

    public function testLanguageHeuristicsStillCountTokensInsideComments(): void
    {
        $files = ['scripts/tokens.sh' => "#!/bin/bash\n# if elif for while until case && ||\n\n"
            ."work() { if true; then :; elif false; then :; fi; for x in x; do :; done; while false; do :; done; until true; do :; done; case x in x) :;; esac; }\n",
            'scripts/tokens.php' => "<?php\n// if elseif for foreach while switch case && || function\n\n"
            ."if (\$x) { foreach (\$xs as \$x) {} }\n"];
        $this->assertSame($this->report([4, 4, 0, 0, 0, 0, 0, 0, 0, 0, 0], 1, 15,
            [['scripts/tokens.sh', 1, 15, 1500]], 1, 12, [['scripts/tokens.php', 2, 12, 600]]), $this->snapshot($files));
    }

    public function testLanguageRankingLimitsAndReverseLexicalTies(): void
    {
        $files = [];
        for ($i = 0; $i < 11; ++$i) $files[sprintf('scripts/file-%02d.sh', $i)] = "if true; then :; fi\n";
        for ($i = 0; $i < 12; ++$i) $files[sprintf('scripts/file-%02d.php', $i)] = "<?php if (true) {}\n";
        $bash = $php = [];
        for ($i = 10; $i >= 3; --$i) $bash[] = [sprintf('scripts/file-%02d.sh', $i), 1, 1, 100];
        for ($i = 11; $i >= 2; --$i) $php[] = [sprintf('scripts/file-%02d.php', $i), 1, 1, 100];
        $this->assertSame($this->report([12, 11, 0, 0, 0, 0, 0, 0, 0, 0, 0], 11, 11, $bash, 12, 12, $php), $this->snapshot($files));
    }

    public function testLanguageTokenBoundariesRemainDistinct(): void
    {
        $this->assertSame($this->report([2, 1, 0, 0, 0, 0, 0, 0, 0, 0, 0], 1, 0,
            [['scripts/boundary.sh', 1, 0, 0]], 1, 4, [['scripts/boundary.php', 1, 4, 400]]),
            $this->snapshot(['scripts/boundary.sh' => "label-if label-for label-while label-until label-case\n",
                'scripts/boundary.php' => "<?php\n// label-if label-for label-while label-case\n"]));
    }

    public function testUnterminatedContentKeepsWcLineCountAndZeroDensity(): void
    {
        $this->assertSame($this->report(array_fill(0, 11, 0), 1, 1, [['scripts/unterminated.sh', 0, 1, 0]], 0, 0, []),
            $this->snapshot(['scripts/unterminated.sh' => 'if true; then :; fi']));
    }

    /** Copy the actual reporter; only git discovery is replaced, and all tools read private files. */
    private function snapshot(array $files): string
    {
        $dir = $this->pmssMakeTempDir('pmss-loc fixture-', 0700);
        mkdir($dir.'/development/lib', 0755, true);
        mkdir($dir.'/bin', 0755);
        copy($this->pmssRepoPath('development/loc.sh'), $dir.'/development/loc.sh');
        foreach (['development/lib/locAccounting.sh', 'development/lib/locComplexity.sh'] as $relative) {
            $source = $this->pmssRepoPath($relative);
            // The same characterization can run against the original standalone reporter.
            if (is_file($source)) copy($source, $dir.'/'.$relative);
        }
        foreach ($files as $path => $content) {
            if ($content === null) continue;
            if (!is_dir(dirname($dir.'/'.$path))) mkdir(dirname($dir.'/'.$path), 0755, true);
            file_put_contents($dir.'/'.$path, $content);
        }
        file_put_contents($dir.'/untracked.php', "<?php if (true) {}\n");
        file_put_contents($dir.'/tracked', $files === [] ? '' : implode("\0", array_keys($files))."\0");
        file_put_contents($dir.'/bin/git', "#!/usr/bin/env bash\ncat ".escapeshellarg($dir.'/tracked')."\n");
        chmod($dir.'/bin/git', 0755);
        $result = $this->pmssExecArgvCommand(['bash', $dir.'/development/loc.sh'], ['PATH' => $dir.'/bin:'.getenv('PATH')]);
        $this->assertSame(0, $result['rc'], $result['output']);
        return $result['output'];
    }

    /** Expected display bytes are independent of the reporter's category and token registries. */
    private function report(array $counts, int $bashCount, int $bashComplexity, array $bashRows, int $phpCount, int $phpComplexity, array $phpRows): string
    {
        $text = "PMSS lines of code (excluding third-party trees)\n-------------------------------------------\n";
        foreach (['Scripts PHP', 'Scripts Bash', 'Scripts other', 'Tests', 'Top-level Bash', 'Root docs',
            'Docs ADR', 'Docs other', 'Automation', 'Config etc', 'Root config'] as $index => $label) {
            $text .= sprintf("%-20s %7d\n", $label.':', $counts[$index]);
        }
        $text .= "-------------------------------------------\n";
        foreach (['Accounted total:', 'Tracked total:'] as $label) $text .= sprintf("%-20s %7d\n", $label, array_sum($counts));
        foreach ([['Bash', '(Bash only)', '-------------------------------', $bashCount, $bashComplexity, $bashRows],
            ['PHP', '(PHP heuristic)', '-----------------------------------', $phpCount, $phpComplexity, $phpRows]] as $section) {
            [$language, $title, $underline, $count, $complexity, $rows] = $section;
            $text .= "\nAdvisory complexity {$title}\n{$underline}\n{$language} files analyzed: {$count}\nAggregate complexity: {$complexity}\n";
            if ($rows === []) $text .= sprintf("%-60s   /100loc\n", '');
            foreach ($rows as [$path, $code, $score, $density]) $text .= sprintf("%-60s code=%d complex=%d density=%d/100loc\n", $path, $code, $score, $density);
        }
        return $text."\nNote: Complexity sections are advisory only. Review top hotspots periodically and add TODOs for simplification/refactor when time permits.";
    }
}
