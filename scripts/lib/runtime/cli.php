<?php
/**
 * CLI entrypoint helpers loaded by the shared runtime facade.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

function pmssPrepareCliEntrypoint(bool $rootRequired = false, array $argvAppend = []): void
{
    pmssRequireCli();
    if ($rootRequired) requireRoot();
    if (empty($argvAppend)) return;
    if (!isset($GLOBALS['argv']) || !is_array($GLOBALS['argv'])) $GLOBALS['argv'] = $_SERVER['argv'] ?? [];
    if (!isset($_SERVER['argv']) || !is_array($_SERVER['argv'])) $_SERVER['argv'] = $GLOBALS['argv'];
    foreach ($argvAppend as $arg) {
        $arg = (string) $arg;
        $GLOBALS['argv'][] = $arg;
        $_SERVER['argv'][] = $arg;
    }
}

/** Write one CLI diagnostic to stderr and return the caller's exit code. */
function pmssCliReturnWithStderr(string $message, int $exitCode = 1): int
{
    fwrite(STDERR, $message);
    return $exitCode;
}

/** Keep wrapper delegation inside the caller-provided script tree. */
function pmssCliEntrypointRelativePathIsSafe(string $relativePath): bool
{
    // A failed forbidden-byte scan cannot authorize script resolution or delegation.
    if ($relativePath === '' || $relativePath[0] === '/' || preg_match('/[\r\n\0\\\\]/', $relativePath) !== 0) {
        return false;
    }

    return pmssPathRelativeStringIsSafe($relativePath);
}

function pmssRequireCliEntrypointScript(string $baseDir, string $relativePath, bool $rootRequired = false, array $argvAppend = []): void
{
    pmssPrepareCliEntrypoint($rootRequired, $argvAppend);
    $scriptPath = pmssCliEntrypointScriptResolve($baseDir, $relativePath);
    // A shebang cannot be included before strict_types; execute that target as a script.
    $prefix = false;
    $handle = @fopen($scriptPath, 'rb');
    if (pmssStreamHandleIsOpen($handle)) {
        try {
            $prefix = @fread($handle, 2);
        } finally {
            // Prefix inspection owns this stream even when the read throws.
            // A read may retire it; a second close must not mask the original fault.
            if (pmssStreamHandleIsOpen($handle)) @fclose($handle);
        }
    }
    if ($prefix === '#!') {
        $argv = $_SERVER['argv'] ?? ($GLOBALS['argv'] ?? []);
        $argv = is_array($argv) ? $argv : [];
        $command = escapeshellarg('php').' '.escapeshellarg($scriptPath);
        for ($i = 1, $argc = count($argv); $i < $argc; $i++) {
            $command .= ' '.escapeshellarg((string) $argv[$i]);
        }
        $rc = 1;
        passthru($command, $rc);
        exit((int) $rc);
    }
    unset($prefix, $handle);

    require_once $scriptPath;
}

function pmssCliEntrypointScriptResolve(string $baseDir, string $relativePath): string
{
    if (!pmssCliEntrypointRelativePathIsSafe($relativePath)) {
        throw new RuntimeException('Unsafe CLI entrypoint relative path');
    }

    if ($baseDir === '' || pmssFilesystemPathHasNulByte($baseDir)) {
        throw new RuntimeException('Unsafe CLI entrypoint base directory');
    }

    $baseReal = realpath($baseDir);
    // Canonical observations must be usable text before probing or composing a child path.
    if (!is_string($baseReal) || $baseReal === '' || pmssFilesystemPathHasNulByte($baseReal)
        || $baseReal === DIRECTORY_SEPARATOR || is_dir($baseReal) !== true) {
        throw new RuntimeException('Unsafe CLI entrypoint base directory');
    }

    $scriptReal = realpath(rtrim($baseReal, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$relativePath);
    // Only native file evidence may transfer a resolved script to the wrapper.
    if (!is_string($scriptReal) || $scriptReal === '' || pmssFilesystemPathHasNulByte($scriptReal)
        || is_file($scriptReal) !== true) {
        throw new RuntimeException('Unable to resolve CLI entrypoint script');
    }

    // Symlinked path segments must not escape the wrapper-owned script tree.
    $basePrefix = rtrim($baseReal, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
    if (strpos($scriptReal, $basePrefix) !== 0) {
        throw new RuntimeException('Unsafe CLI entrypoint script path');
    }

    return $scriptReal;
}

function pmssRunCliEntrypoint(string $scriptPath, callable $main): void
{
    $invokedPath = $_SERVER['SCRIPT_FILENAME'] ?? null;
    // Malformed server metadata must not reach realpath() or invoke a CLI main.
    if (PHP_SAPI === 'cli' && is_string($invokedPath) && !pmssFilesystemPathHasNulByte($invokedPath)
        && realpath($invokedPath) === $scriptPath) exit((int) $main());
}

function pmssRunCliEntrypointWithArgv(string $scriptPath, callable $main): void
{
    pmssRunCliEntrypoint($scriptPath, static function () use ($main): int {
        $argv = $_SERVER['argv'] ?? ($GLOBALS['argv'] ?? []);
        return (int) $main(is_array($argv) ? $argv : []);
    });
}

function pmssRunCliProcessorEntrypoint(string $scriptPath, object $processor): void { pmssRunCliEntrypointWithArgv($scriptPath, static function (array $argv) use ($processor, $scriptPath): int { return (int) $processor->runCli($argv, (string) ($argv[0] ?? $scriptPath)); }); }
