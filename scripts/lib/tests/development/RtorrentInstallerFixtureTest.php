<?php
/** Provide hermetic legacy rTorrent installer observations and lock its disabled entrypoint. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/EntrypointFixtureTestCase.php';

trait RtorrentInstallerFixture
{
    // Coverage includes scripts/lib/update/apps/rtorrent/prerequisites.php,
    // scripts/lib/update/apps/rtorrent/xmlrpc.php and
    // scripts/lib/update/apps/rtorrent/activation.php through the original entrypoint.
    /** Inline the installer with all host effects intercepted, supporting the pre-split source too. */
    private function fixture(array $state = []): array
    {
        $path = 'scripts/lib/update/apps/rtorrent.php';
        $source = $this->pmssReadRepoFile($path);
        foreach (['prerequisites', 'xmlrpc', 'activation'] as $module) {
            $include = "require_once __DIR__.'/rtorrent/".$module.".php';";
            if (strpos($source, $include) !== false) {
                $source = str_replace($include, EntrypointFixtureTestCase::pmssEntrypointSource($this->pmssReadRepoFile(dirname($path).'/rtorrent/'.$module.'.php'), null), $source);
            }
        }
        $source = EntrypointFixtureTestCase::pmssEntrypointSource($source, '/^require_once .*;$/m');
        // The original include uses a global callback string; bind only that logger to the fixture.
        $source = str_replace("\$log = 'logmsg';", "\$log = __NAMESPACE__.'\\\\logmsg';", $source);
        if (isset($state['missingPin'])) {
            $source = str_replace('if (strpos($rtorrentVersion,',
                'unset($checksums['.var_export($state['missingPin'], true).']); if (strpos($rtorrentVersion,', $source);
        }
        return $this->pmssRunInlinePhpJson('namespace RtorrentInstallerFixture;require_once '.var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';'.<<<'PHP'
function event($kind, ...$args) {
    $GLOBALS['events'][] = array_merge([$kind], $args);
    if (($GLOBALS['state']['throwAt'] ?? '') === $kind.':'.($args[0] ?? '')) {
        throw new \RuntimeException('fixture fault');
    }
}
function pmssEnvFlagEnabled($key) { return $GLOBALS['state']['disabled'] ?? false; }
function pmssAppVersionProbeOutput($command) { event('version', $command); return $GLOBALS['state']['version'] ?? ''; }
function pmssDetectDistro() { event('distro'); return ['version' => $GLOBALS['state']['major'] ?? 12]; }
function file_get_contents($path) {
    event('read', $path);
    return $path === '/etc/debian_version' ? ($GLOBALS['state']['debian'] ?? '12.5') : ($GLOBALS['state']['template'] ?? 'raw template');
}
function aptCmd($arguments) { return 'apt-get '.$arguments; }
function runCommand($command) { event('command', $command); return $GLOBALS['state']['commandRc'] ?? 0; }
function shell_exec($command) { event('shell', $command); return $GLOBALS['state']['ssl'] ?? '3.0.0-1'; }
function exec($command, &$output, &$rc) {
    event('exec', $command);
    $rc = array_shift($GLOBALS['state']['prereqs']);
}
function file_exists($path) { event('exists', $path); return $GLOBALS['state']['exists'][$path] ?? true; }
function is_file($path) { event('is_file', $path); return $GLOBALS['state']['files'][$path] ?? true; }
function pmssBuildCommand($binary, $arguments) { return json_encode([$binary, $arguments]); }
function runStep($label, $command) { event('step', $label, $command); return $GLOBALS['state']['stepRc'] ?? 0; }
function pmssRunPinnedRemoteArchiveStep(...$args) {
    event('archive', ...$args);
    return ($GLOBALS['state']['archiveFailure'] ?? '') !== $args[0];
}
function logmsg($message) { event('log', $message); }
function pmssLogFormatTimestampedLine($reason, $format, $separator) { return 'STAMP'.$separator.$reason."\n"; }
function file_put_contents($path, $bytes, $flags = 0) { event('write', $path, $bytes, $flags); return $GLOBALS['state']['writeResult'] ?? strlen($bytes); }
function pmssRtorrentNormalizeLegacyTemplate($raw) { event('normalize', $raw); return 'normalized template'; }
function pmssAppVersionProbeSucceeded($command) { event('verify', $command); return $GLOBALS['state']['verified'] ?? true; }
function unlink($path) { event('unlink', $path); return $GLOBALS['state']['unlinkResult'] ?? true; }
PHP
            .'$GLOBALS["state"] = '.var_export($state + ['prereqs' => [0, 0]], true).'; $GLOBALS["events"] = [];'
            // Model include's implicit EOF result as well as explicit refusal returns.
            .'[[$returned, $error], $output] = \\pmssTestingStdoutCapture("pmssTestingOperationSnapshot", [static function () { return eval('.var_export('namespace RtorrentInstallerFixture;'.$source."\nreturn 1;", true).'); }]);'
            .'echo json_encode(["events" => $GLOBALS["events"], "output" => $output, "error" => $error, "returned" => $returned]);');
    }

    private function events(array $result, string $kind): array
    {
        return array_values(array_filter($result['events'], static function (array $event) use ($kind): bool {
            return $event[0] === $kind;
        }));
    }
}

class RtorrentInstallerFixtureTest extends TestCase
{
    use RtorrentInstallerFixture;

    public function testDisabledEntrypointHasNoHostEffectsOrOutput(): void
    {
        $this->assertSame(['events' => [], 'output' => '', 'error' => null, 'returned' => null], $this->fixture(['disabled' => true]));
    }
}
