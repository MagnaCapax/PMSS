<?php
declare(strict_types=1);

namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';

final class CliWrapperCharacterizationTest extends LibraryFixtureTestCase
{
    public function testEntrypointIgnoresMalformedScriptFilename(): void
    {
        $runtime = $this->pmssRepoPath('scripts/lib/runtime.php');
        require_once $runtime;
        $original = $_SERVER['SCRIPT_FILENAME'] ?? null;
        $present = array_key_exists('SCRIPT_FILENAME', $_SERVER);
        $called = [];
        try {
            foreach ([null, false, [], "bad\0path", "\0", ''] as $invalid) {
                $_SERVER['SCRIPT_FILENAME'] = $invalid;
                $this->pmssAssertNoPhpWarnings(function () use (&$called): void {
                    \pmssRunCliEntrypoint(__FILE__, self::pmssMakeCallbacks(['entrypoint' => 0], $called)['entrypoint']);
                });
                $this->assertSame([], $called);
            }
        } finally {
            if ($present) $_SERVER['SCRIPT_FILENAME'] = $original;
            else unset($_SERVER['SCRIPT_FILENAME']);
        }
    }

    public function testDelegationPreservesArgumentsStreamsAndNonzeroExit(): void
    {
        $root = $this->pmssMakeTempDir('pmss-cli-wrapper-');
        $runtime = var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true);
        $args = ['', 'plain', 'two words', "quote'\"", '$(false); *', "line\nbreak"];
        foreach (['', "#!/usr/bin/env php\n"] as $shebang) {
            // Both include and subprocess delegation must preserve the CLI contract.
            $this->pmssWriteFile($root."/target ' quoted.php", $shebang."<?php declare(strict_types=1);\n"
                .'echo json_encode(array_slice($_SERVER["argv"], 1)); fwrite(STDERR, "child stderr\n"); exit(23);');
            $wrapper = $this->pmssWriteFile($root.'/wrapper.php', "<?php require_once {$runtime};\n"
                .'pmssRequireCliEntrypointScript(__DIR__, '.var_export("target ' quoted.php", true).', false, ["--appended"]); echo "unexpected return";');
            $command = $this->pmssBuildArgvCommand(array_merge([PHP_BINARY, $wrapper], $args));
            ['result' => $result, 'stderrPath' => $stderrPath] = $this->pmssExecShellCommandWithTempStderr($command);
            $this->assertSame(23, $result['rc']);
            $this->assertSame(array_merge($args, ['--appended']), $this->pmssDecodeJsonArray($result['output']));
            $this->assertSame("child stderr\n", file_get_contents($stderrPath));
        }
    }

    public function testPrefixInspectionClosesStreamBeforeDelegatingOrRethrowing(): void
    {
        $root = $this->pmssMakeTempDir('pmss-cli-prefix-');
        $this->pmssWriteFile($root.'/target.php', '<?php $GLOBALS["prefixEvents"][] = "target";');
        $runtime = var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true);
        // Inject only the prefix I/O; resolution and target inclusion use real fixture files.
        $script = $this->pmssLibraryFixture('CliPrefixFixture', 'scripts/lib/runtime/cli.php',
            ' require_once '.var_export(dirname(__DIR__, 2).'/testing/filesystem.php', true).';'.<<<'PHP'
use function pmssTestingOperationCapture;
function fopen($path, $mode) {
    $GLOBALS['prefixEvents'][] = ['open', basename($path), $mode];
    return $GLOBALS['prefixHandle'] = $GLOBALS['prefixCase'] === 'open-failure' ? false : \tmpfile();
}
function fread($handle, $length) {
    $GLOBALS['prefixEvents'][] = ['read', $length];
    if ($GLOBALS['prefixRetired']) \fclose($handle);
    if ($GLOBALS['prefixFailure'] !== null) throw $GLOBALS['prefixFailure'];
    return ['ordinary' => '<?', 'empty' => '', 'short' => '<', 'read-failure' => false][$GLOBALS['prefixCase']];
}
function fclose($handle) {
    $GLOBALS['prefixEvents'][] = 'close';
    return \fclose($handle);
}
PHP
            ."require {$runtime};").'$root = '.var_export($root, true).';';
        foreach (['ordinary', 'empty', 'short', 'read-failure', 'open-failure', 'exception', 'error'] as $case)
        foreach ([false, true] as $retired) {
            $events = [['open', 'target.php', 'rb']];
            if ($case !== 'open-failure') {
                $events[] = ['read', 2];
                if (!$retired) $events[] = 'close';
            }
            if ($case !== 'exception' && $case !== 'error') $events[] = 'target';
            $this->assertSame([$events, false, true], $this->pmssRunInlinePhpJson(
                $script.'$GLOBALS["prefixCase"] = '.var_export($case, true).';'
                    .'$GLOBALS["prefixRetired"] = '.var_export($retired, true).';'.<<<'PHP'
$GLOBALS['prefixEvents'] = [];
$GLOBALS['prefixFailure'] = $GLOBALS['prefixCase'] === 'exception' ? new \RuntimeException('prefix read failed')
    : ($GLOBALS['prefixCase'] === 'error' ? new \Error('prefix read failed') : null);
[, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\pmssRequireCliEntrypointScript',
    [$root, 'target.php']);
echo json_encode([$GLOBALS['prefixEvents'], is_resource($GLOBALS['prefixHandle']),
    $caught === $GLOBALS['prefixFailure']]);
PHP), $case);
        }
    }

    /** The thin entry points run their util script: the same output and exit status as calling it directly. */
    public function testThinWrappersDelegateDirectlyToUtilScripts(): void
    {
        // Arguments that make each util answer without changing anything: its help, its usage line, its read-only checks.
        foreach (['userResourcesList' => ['--help'], 'userDocker' => [], 'systemTest' => ['--json']] as $script => $arguments) {
            $wrapper = $this->pmssRunRepoPhpScriptCommand('scripts/'.$script.'.php', $arguments, [], '2>&1');
            $util = $this->pmssRunRepoPhpScriptCommand('scripts/util/'.$script.'.php', $arguments, [], '2>&1');
            $this->assertSame($util['rc'], $wrapper['rc'], $script);
            $this->assertTrue($wrapper['output'] !== '', $script.' printed nothing');
            if ($script === 'systemTest') {
                // The readings can move between two runs; the checks that are made cannot.
                $names = static function (array $run): array { return array_column((array) (json_decode($run['output'], true)['checks'] ?? []), 'name'); };
                $this->assertTrue($names($wrapper) !== [], $script.' reported no checks');
                $this->assertSame($names($util), $names($wrapper), $script);
            } else {
                $this->assertSame($util['output'], $wrapper['output'], $script);
            }
        }
    }

    /** Including an entry point script, as a test or another script does, runs none of its main: only the file named on the command line runs. */
    public function testCliEntrypointsUseSharedRuntimeHelpers(): void
    {
        foreach (['scripts/showResources.php', 'scripts/showTraffic.php', 'scripts/cron/scheduledConfigBackup.php', 'scripts/util/dockerInstallLsio.php',
            'scripts/util/portManager.php', 'scripts/util/userConfigCgroup.php', 'scripts/util/userConfigLighttpd.php', 'scripts/cron/checkDirectories.php',
            'scripts/cron/rtorrentPortReservationsReconcile.php'] as $script) {
            $included = $this->pmssExecInlinePhp('require '.var_export($this->pmssRepoPath($script), true).'; echo "included";', $this->pmssTestModeEnv());
            $this->assertSame([0, 'included'], [$included['rc'], $included['output']], $script);
        }
    }

    /** The old checkInstances name runs the rTorrent watchdog inside its own process, with the caller's arguments and the watchdog's exit status. */
    public function testLegacyCheckInstancesWrapperDelegatesInProcess(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-check-instances-');
        $wrapper = $this->pmssWriteFile($dir.'/checkInstances.php', $this->pmssReadRepoFile('scripts/cron/checkInstances.php'));
        $missing = $this->pmssExecShellCommand($this->pmssBuildArgvCommand([PHP_BINARY, $wrapper]));
        $this->assertSame(1, $missing['rc']);
        $this->assertStringContainsString('missing; cannot run rTorrent watchdog', $missing['output']);

        $this->pmssWriteFile($dir.'/checkRtorrent.php', "<?php echo getmypid().' '.json_encode(array_slice(\$_SERVER['argv'], 1)); exit(7);\n");
        $process = proc_open('exec '.$this->pmssBuildArgvCommand([PHP_BINARY, $wrapper, '--debug', 'two words']), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertTrue(is_resource($process));
        $pid = proc_get_status($process)['pid'];
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(7, proc_close($process));
        $this->assertSame($pid.' ["--debug","two words"]', $output, 'the watchdog ran in the wrapper\'s own process');
    }
}
