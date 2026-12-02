<?php
/** Ordered artifact checks and publication for system AI launchers. @license GPL-3.0-only */

/** Inline the launcher's literal source parts before comparing or publishing its single artifact. */
function pmssAiToolsLauncherRead(string $source)
{
    $content = @file_get_contents($source);
    if (!is_string($content)) return $content;
    preg_match_all("~^require_once __DIR__\\.'(/pmssAiLaunch/[a-z]+\\.php)';$~m", $content, $parts, PREG_SET_ORDER);
    foreach ($parts as $part) {
        $body = @file_get_contents(dirname($source).$part[1]);
        // A missing or malformed part must refuse publication, never install a partial launcher.
        if (!is_string($body) || strpos($body, "<?php\n") !== 0) return false;
        $content = str_replace($part[0], substr($body, 6), $content);
    }
    return $content;
}

/** Compare content and optional metadata; only Gemini refreshes the stat cache. */
function pmssAiToolsFilesDiffer(array $files, ?int $owner = null, ?int $group = null, bool $clearStat = false): bool
{
    foreach ($files as [$path, $expected, $mode]) {
        if ($clearStat) clearstatcache(true, $path);
        if (!is_string($expected) || is_link($path) || @file_get_contents($path) !== $expected
            || ($owner !== null && @fileowner($path) !== $owner)
            || ($group !== null && @filegroup($path) !== $group)
            || ($mode !== null && (@fileperms($path) & 0777) !== $mode)) return true;
    }
    return false;
}

/** Publish in caller order and stop at the first failure, retaining its exact diagnostic. */
function pmssAiToolsFilesPublish(array $files, ?callable $logger = null): void
{
    foreach ($files as [$path, $content, $mode, $failure]) {
        if (!is_string($content) || !pmssAiToolsCodexAtomicWrite($path, $content, $mode)) {
            ($logger ?: 'logmsg')('[WARN] '.$failure.'; keeping existing command');
            return;
        }
    }
}
