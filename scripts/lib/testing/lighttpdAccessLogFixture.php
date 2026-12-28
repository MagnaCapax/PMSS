<?php
/** Shared memory-stream shims for access-log boundary fixtures. @license GPL-3.0-only */
namespace PMSS\Testing\LighttpdAccessLogFixture;

require_once __DIR__.'/processFixture.php';

/** Export real namespace-local shims; caller-owned overrides retain their fault and observation policies. */
function source(string $namespace, array $overrides = []): string
{
    $names = array_diff(['pmssUserFilePathIsSafe', 'pmssRegularFilePathIsReadable', 'lstat', 'fopen', 'flock',
        'pmssLockFileHandleMatchesPath', 'fseek', 'fgets', 'ftruncate', 'fflush', 'fclose', 'clearstatcache', 'filesize'], $overrides);
    return \PMSS\Testing\ProcessFixture\source($namespace, ['observe', 'operationObserve', 'operationCaptureObserve'])
        .\pmssTestingFunctionExports(array_map(static function ($name) { return __NAMESPACE__.'\\'.$name; }, $names), $namespace);
}

// Fixed eligibility isolates opened-inode metadata and mutations from host paths.
function pmssUserFilePathIsSafe($path) { return true; }
function pmssRegularFilePathIsReadable($path) { return true; }
function lstat($path) { return ['mode' => 0100600]; }

/** Seed the private stream with caller text or the common oversize log. */
function fopen($path, $mode)
{
    \PMSS\Testing\ProcessFixture\observe('open');
    return $GLOBALS['handle'] = \pmssTestingMemoryStreamCreate($GLOBALS['line'] ?? str_repeat('x', 128));
}

function flock($handle, $operation) { return \PMSS\Testing\ProcessFixture\observe('lock', true); }

/** Preserve reference-output metadata and identity observation order. */
function pmssLockFileHandleMatchesPath($handle, $path, $stat, &$opened)
{
    \PMSS\Testing\ProcessFixture\observe('identity');
    $opened = $GLOBALS['stat'] ?? ['size' => 128, 'nlink' => 1, 'mtime' => 1];
    return true;
}

// Native operations retain stream positions and bytes, after the shared fault boundary.
function fseek($handle, $offset) { \PMSS\Testing\ProcessFixture\observe('seek'); return \fseek($handle, $offset); }
function fgets($handle, $limit) { \PMSS\Testing\ProcessFixture\observe('read'); return \fgets($handle, $limit); }
function ftruncate($handle, $size) { \PMSS\Testing\ProcessFixture\observe('truncate'); return \ftruncate($handle, $size); }
function fflush($handle) { \PMSS\Testing\ProcessFixture\observe('flush'); return \fflush($handle); }

/** Observe surviving bytes before closure so skip cases still detect destructive work. */
function fclose($handle)
{
    \rewind($handle); $GLOBALS['contents'] = \stream_get_contents($handle);
    \PMSS\Testing\ProcessFixture\observe('close'); return \fclose($handle);
}

function clearstatcache(...$args) {}
function filesize($path) { return 0; }
