<?php
/** Prepare isolated entrypoint source while retaining caller-owned dependency policies. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/LibraryFixtureTestCase.php';
require_once __DIR__.'/InlinePhpJsonTestTrait.php';

abstract class EntrypointFixtureTestCase extends LibraryFixtureTestCase
{
    use InlinePhpJsonTestTrait;

    /** Read in the child at the original evaluation point, retaining both reads and caller-owned dependencies. */
    protected function pmssEntrypointEvalSource(string $relativePath, string $namespace): string
    {
        $path = $this->pmssRepoPath($relativePath);
        $read = '\\file_get_contents('.var_export($path, true).')';
        return 'eval("namespace '.$namespace.';".str_replace("__DIR__", '.var_export(var_export(dirname($path), true), true)
            .', substr('.$read.', strpos('.$read.', "<?php") + 5)));';
    }

    /** Remove the PHP/shebang prefix; null retains dependencies, otherwise only matching lines are removed. */
    public static function pmssEntrypointSource(string $source, ?string $includes = '/^require_once .*;\n/m'): string
    {
        $source = substr($source, strpos($source, '<?php') + 5);
        return $includes === null ? $source : preg_replace($includes, '', $source);
    }

    /** Relocate __DIR__ by default; explicit maps retain caller-owned substitutions, dependencies and evaluation scope. */
    protected function pmssEntrypointFileSource(string $relativePath, ?array $replacements = null, ?string $includes = null): string
    {
        $replacements = $replacements ?? ['__DIR__' => var_export(dirname($this->pmssRepoPath($relativePath)), true)];
        return str_replace(array_keys($replacements), array_values($replacements),
            self::pmssEntrypointSource($this->pmssReadRepoFile($relativePath), $includes));
    }
}
