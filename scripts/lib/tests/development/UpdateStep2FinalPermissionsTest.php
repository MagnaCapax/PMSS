<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/UpdateStep2FlowTrait.php';

class UpdateStep2FinalPermissionsTest extends TestCase
{
    use UpdateStep2FlowTrait;
    public function testPermissionHardeningFiltersModeMismatches(): void
    {
        // Run the hardening statements of update-step2.php on a fixture tree: root-only records are never widened.
        $source = $this->pmssUpdateStep2Source();
        $this->assertSame(1, preg_match("~\nrunStep\('Resetting /etc/seedbox directory permissions'.*?runStep\('Resetting /scripts permissions'[^\n]*\n~s", $source, $etc), 'etc and scripts statements found');
        $this->assertSame(1, preg_match("~\n    (// Quota state files reject chmod[^\n]*\n    \\\$prune = .*?\n    }\n)~s", $source, $home), 'home statements found');
        $root = $this->pmssMakeTempDir('pmss-hardening-');
        $dirs = ['etc/seedbox' => 0700, 'etc/seedbox/keys' => 0750, 'scripts' => 0700, 'scripts/lib' => 0755, 'home' => 0751,
            'home/fixtur01' => 0755, 'home/fixtur01/www' => 0755, 'home/lost+found' => 0755];
        $files = ['etc/seedbox/keys/private.key' => 0600, 'etc/seedbox/records.json' => 0640, 'etc/seedbox/template.conf' => 0664,
            'scripts/run.php' => 0755, 'scripts/lib/part.php' => 0644, 'home/fixtur01/www/index.html' => 0644, 'home/stray.txt' => 0644,
            'home/aquota.user' => 0644, 'outside.txt' => 0644];
        foreach (array_keys($dirs) as $path) $this->pmssEnsureDir($root.'/'.$path);
        foreach (array_keys($files) as $path) $this->pmssWriteFile($root.'/'.$path, 'x');
        symlink($root.'/outside.txt', $root.'/scripts/link');
        foreach (array_merge($files, $dirs) as $path => $mode) chmod($root.'/'.$path, $mode);
        $script = <<<'PHP'
function runStep($description, $command) {
    $command = preg_replace('~ /(etc/seedbox|scripts|home) ~', ' '.getenv('FIXTURE_ROOT').'/$1 ', $command, 1);
    exec($command.' 2>&1', $out, $rc);
    if ($rc !== 0) { echo 'FAILED: '.$command.' '.implode(' ', $out); exit(1); }
}
PHP;
        $script .= 'eval('.var_export($home[1], true).'); eval('.var_export($etc[0], true).');';
        $result = $this->pmssExecInlinePhp($script, ['FIXTURE_ROOT' => $root]);
        $this->assertSame(0, $result['rc'], $result['output']);

        clearstatcache();
        $actual = [];
        foreach (array_keys(array_merge($dirs, $files)) as $path) $actual[$path] = fileperms($root.'/'.$path) & 07777;
        $this->assertSame([
            'etc/seedbox' => 0755, 'etc/seedbox/keys' => 0755, 'scripts' => 0750, 'scripts/lib' => 0750, 'home' => 0751,
            'home/fixtur01' => 0700, 'home/fixtur01/www' => 0755, 'home/lost+found' => 0755,
            'etc/seedbox/keys/private.key' => 0600, 'etc/seedbox/records.json' => 0640, 'etc/seedbox/template.conf' => 0644,
            'scripts/run.php' => 0750, 'scripts/lib/part.php' => 0750, 'home/fixtur01/www/index.html' => 0644, 'home/stray.txt' => 0600,
            'home/aquota.user' => 0644, 'outside.txt' => 0644,
        ], $actual, 'Directories get traversal, files are only tightened, quota state is left alone, links are not followed');
    }
}
