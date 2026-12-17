<?php
namespace PMSS\Tests;

/** Runs a whole root script in a child with every project function it calls recorded instead of executed. */
trait RecordedScriptTrait
{
    /**
     * Run a repository script with its calls to project functions (everything that is not part of PHP itself) replaced by stubs,
     * so nothing on the machine is touched, and return what $result (a PHP expression) holds when the script ends.
     *
     * @param string[] $keep    functions that must run as written
     * @param array    $answers function name => value its stub returns (null for the rest)
     * @param string   $stubs   namespace-level function declarations that replace the generated stub for that function
     * @param string   $prelude PHP run before the script, in the global scope
     */
    protected function pmssRunScriptRecorded(string $relativePath, string $prelude, string $stubs, array $answers, array $keep, string $result)
    {
        $path = $this->pmssRepoPath($relativePath);
        $source = str_replace(['__DIR__', 'declare(strict_types=1);'], [var_export(dirname($path), true), ''], (string) file_get_contents($path));
        $script = <<<'PHP'
$source = substr(SOURCE, strpos(SOURCE, '<?php') + 5);
$declared = [];
$calls = [];
$tokens = array_values(array_filter(token_get_all('<?php '.$source), static function ($token): bool { return !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true); }));
foreach ($tokens as $i => $token) {
    if (!is_array($token) || $token[0] !== T_STRING) continue;
    $previous = $tokens[$i - 1] ?? null;
    if (is_array($previous) && $previous[0] === T_FUNCTION) { $declared[$token[1]] = true; continue; }
    if (($tokens[$i + 1] ?? null) === '(' && !(is_array($previous) && in_array($previous[0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW], true))) $calls[$token[1]] = true;
}
PRELUDE
$explicit = EXPLICIT;
$answers = ANSWERS;
$stubs = 'namespace RecordedScriptFixture;'.$explicit;
foreach (array_keys($calls) as $name) {
    if (isset($declared[$name]) || function_exists($name) || in_array($name, KEEP, true) || stripos($explicit, 'function '.$name.'(') !== false) continue;
    $stubs .= 'function '.$name.'(...$a) { return '.(array_key_exists($name, $answers) ? var_export($answers[$name], true) : 'null').'; }';
}
register_shutdown_function(static function () { echo "\n@@".json_encode(RESULT); });
eval($stubs);
eval('namespace RecordedScriptFixture;'.$source);
PHP;
        $script = strtr($script, ['SOURCE' => var_export($source, true), 'PRELUDE' => $prelude, 'EXPLICIT' => var_export($stubs, true),
            'ANSWERS' => var_export($answers, true), 'KEEP' => var_export($keep, true), 'RESULT' => $result]);
        $output = $this->pmssExecInlinePhp($script)['output'];
        $this->assertTrue(strpos($output, '@@') !== false, $output);
        return json_decode(substr($output, (int) strrpos($output, '@@') + 2), true);
    }
}
