<?php
/**
 * Shared filesystem helpers for hermetic PMSS test harnesses.
 *
 * @license GPL-3.0-only
 */

/** Export a real function into a child fixture, retaining caller-owned substitutions and declarations. */
function pmssTestingFunctionExport(string $name, string $namespace, array $replacements = [], bool $strict = false): string
{
    $function = new ReflectionFunction($name);
    $source = implode('', array_slice(file($function->getFileName()), $function->getStartLine() - 1,
        $function->getEndLine() - $function->getStartLine() + 1));
    return 'eval('.var_export(($strict ? 'declare(strict_types=1); ' : '').'namespace '.$namespace.'; '
        .str_replace(array_keys($replacements), array_values($replacements), $source), true).');';
}

/** Concatenate ordered function exports, retaining caller-owned substitutions and strict declarations. */
function pmssTestingFunctionExports(array $names, string $namespace, array $replacements = [], bool $strict = false): string
{
    $source = '';
    foreach ($names as $name) $source .= pmssTestingFunctionExport($name, $namespace, $replacements, $strict);
    return $source;
}

/** Create an independent memory stream, optionally seeded and rewound for a reader. */
function pmssTestingMemoryStreamCreate(string $content = '')
{
    $handle = \fopen('php://memory', 'w+');
    if ($content !== '') {
        \fwrite($handle, $content);
        \rewind($handle);
    }
    return $handle;
}

/** Record and close a fixture stream before reporting the selected fault or boolean result. */
function pmssTestingMemoryStreamClose($handle, array &$events, ?\Throwable $failure = null, bool $result = true, $event = ['close']): bool
{
    $events[] = $event;
    \fclose($handle);
    if ($failure !== null) throw $failure;
    return $result;
}

/** Capture a result and the actual throwable, leaving resource ownership with the caller. */
function pmssTestingOperationCapture(callable $operation, array $arguments = []): array
{
    try { return [$operation(...$arguments), null]; }
    catch (\Throwable $error) { return [null, $error]; }
}

/** Project captured faults into JSON-safe class/message records for characterization fixtures. */
function pmssTestingOperationSnapshot(callable $operation, array $arguments = []): array
{
    [$result, $error] = pmssTestingOperationCapture($operation, $arguments);
    return [$result, $error === null ? null : [get_class($error), $error->getMessage()]];
}

/** Capture an operation and its actual throwable, counting leaks before native fixture cleanup. */
function pmssTestingStreamOperationCapture(callable $operation, array &$handles, array $arguments = []): array
{
    [$result, $caught] = pmssTestingOperationCapture($operation, $arguments);
    return [$result, $caught, pmssTestingStreamLeaksClose($handles)];
}

/** Count live fixture streams before native cleanup, after caller-owned ownership observations. */
function pmssTestingStreamLeaksClose(array $handles): int
{
    // The registry may contain references populated by the operation, closed streams and false opens.
    $live = \array_filter($handles, 'is_resource');
    foreach ($live as $handle) \fclose($handle);
    return \count($live);
}

/** Ensure a fixture directory exists with the requested mode. */
function pmssTestingEnsureDirectory(string $path, int $mode = 0700): bool
{
    return is_dir($path) || @mkdir($path, $mode, true) || is_dir($path);
}

/** Remove a temporary tree created by tests without shelling out. */
function pmssTestingRemoveTree(string $path): void
{
    if (!file_exists($path) && !is_link($path)) {
        return;
    }

    if (is_file($path) || is_link($path)) {
        @unlink($path);
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        if ($item->isLink() || $item->isFile()) {
            @unlink($item->getPathname());
            continue;
        }
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        }
    }

    @rmdir($path);
}

/** Copy a fixture tree, preserving directories, regular files, and symlinks. */
function pmssTestingCopyTree(string $source, string $destination, int $dirMode = 0700): bool
{
    if (!is_dir($source)) {
        return false;
    }

    $sourceRoot = rtrim($source, '/');
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($sourceRoot, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        $sourcePath = $item->getPathname();
        $target = rtrim($destination, '/').'/'.substr($sourcePath, strlen($sourceRoot) + 1);
        if ($item->isLink()) {
            $linkTarget = readlink($sourcePath);
            if (
                !pmssTestingEnsureDirectory(dirname($target), $dirMode)
                || !is_string($linkTarget)
                || !@symlink($linkTarget, $target)
            ) {
                return false;
            }
            continue;
        }
        if ($item->isDir()) {
            if (!pmssTestingEnsureDirectory($target, $dirMode)) {
                return false;
            }
            continue;
        }
        if (!pmssTestingEnsureDirectory(dirname($target), $dirMode) || !@copy($sourcePath, $target)) {
            return false;
        }
    }

    return true;
}
