<?php
/** Account-side runtime selection and child execution. */

/** The npm CLIs start through /usr/bin/env node: run them on the runtime the updater installs (it keeps one). */
function pmssAiNodeRuntimePath(array $env, string $root = '/opt/pmss/ai-tools'): array
{
    $nodes = glob($root.'/node-v*-linux-x64/bin/node') ?: [];
    rsort($nodes, SORT_NATURAL);
    if ($nodes !== [] && is_executable($nodes[0])) {
        $path = $env['PATH'] ?? '';
        $env['PATH'] = dirname($nodes[0]).($path === '' ? '' : ':'.$path);
    }
    return $env;
}

/** Replace this process when possible; otherwise preserve all three streams. */
function pmssAiCodexExec(array $decision)
{
    $argv = $decision['argv'];
    $path = array_shift($argv);
    if (function_exists('pcntl_exec')) {
        @pcntl_exec($path, $argv, $decision['env']);
    }
    $command = implode(' ', array_map('escapeshellarg', array_merge([$path], $argv)));
    // Empty spec: the child inherits fds 0-2 as they are (passing STDOUT would seek a redirected file back).
    $process = @proc_open($command, [], $pipes, null, $decision['env']);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start Codex');
    }
    exit(proc_close($process));
}
