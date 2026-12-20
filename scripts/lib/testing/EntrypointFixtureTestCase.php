<?php
/** Prepare isolated entrypoint source while retaining caller-owned dependency policies. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/../tests/common/TestCase.php';

abstract class EntrypointFixtureTestCase extends TestCase
{
    /** Remove the PHP/shebang prefix and selected dependency lines before namespace injection. */
    public static function pmssEntrypointSource(string $source, string $includes = '/^require_once .*;\n/m'): string
    {
        return preg_replace($includes, '', substr($source, strpos($source, '<?php') + 5));
    }
}
