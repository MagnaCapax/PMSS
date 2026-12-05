<?php
namespace PMSS\Tests\AccountPathRatchet;

require_once __DIR__.'/scan.php';

/** Use the working tree, including new untracked operator files, without entering symlinked directories. */
function repositoryFindings(string $root, bool $negativeControl = false): array
{
    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/scripts', \FilesystemIterator::SKIP_DOTS));
    $findings = [];
    foreach ($files as $entry) {
        $path = substr($entry->getPathname(), strlen($root) + 1);
        if ($entry->isLink() || !$entry->isFile() || !inScope($path)) continue;
        $source = file_get_contents($entry->getPathname());
        if ($source === false) throw new \RuntimeException('Cannot read operator source: '.$path);
        $findings = array_merge($findings, scan($source, $path));
    }
    if ($negativeControl) {
        $path = 'scripts/lib/tests/fixtures/accountPathBareChown.php';
        $source = file_get_contents($root.'/'.$path);
        if ($source === false) throw new \RuntimeException('Cannot read negative control');
        $findings = array_merge($findings, scan($source, $path));
    }
    usort($findings, static function (array $left, array $right): int {
        return [$left['file'], $left['line']] <=> [$right['file'], $right['line']];
    });
    return $findings;
}
