<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once dirname(__DIR__, 2).'/user/directories.php';

/** Characterize user/directoryAccount.php through the existing public helper. */
class DirectoryAccountCharacterizationTest extends FunctionObservationTestCase
{
    private function runFixture(array $options): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssObservationFunctionsFixture('DirectoryAccountFixture', ['pmssAccountDirectoryEnsure'], <<<'PHP'
function pmssPathTargetIsSafe(...$arguments) { return true; }
function pmssPathSegmentsAreSafe(...$arguments) { return true; }
function is_dir($path) { return true; }
function is_link($path) { return false; }
function file_exists($path) { return false; }
function clearstatcache(...$arguments) {}
function lstat($path) { return $GLOBALS['options']['existing'] ? ['mode' => 0700] : false; }
function pmssAccountPathRun($user, $home, $paths, $command) {
    if ($GLOBALS['options']['execute']) { exec($command, $output, $status); return $status === 0; }
    return observe([$user, $home, $paths, $command], $GLOBALS['options']['success'], 'run');
}
PHP
        ).'$GLOBALS["options"] = '.var_export($options + [
            'existing' => false, 'success' => true, 'path' => '/fixture/one/two', 'mode' => 0755, 'home' => '/fixture/', 'execute' => false,
        ], true).';'.<<<'PHP'
echo json_encode(operationObserve(__NAMESPACE__.'\\pmssAccountDirectoryEnsure',
    ['fixtur01', $GLOBALS['options']['home'], $GLOBALS['options']['path'], $GLOBALS['options']['mode'], 0751,
        static function ($message) { observe(['log', $message], null, 'log'); }]));
PHP);
    }

    public function testNestedPathIsCreatedParentBeforeLeafWithItsLogLines(): void
    {
        foreach ([false, true] as $existing) {
            $events = [['fixtur01', '/fixture', ['/fixture/one']]];
            if (!$existing) $events[] = ['log', '[WARN] Created directory: /fixture/one'];
            $events[] = ['fixtur01', '/fixture', ['/fixture/one/two']];
            $events[] = ['log', $existing ? '[WARN] Updated directory mode: /fixture/one/two' : '[WARN] Created directory: /fixture/one/two'];
            [$result, $seen] = $this->runFixture(compact('existing'));
            // The commands themselves run in UserDirectoriesEnsureTest; here the order of the paths and the log lines count.
            $seen = array_map(static function (array $event): array { return isset($event[3]) ? array_slice($event, 0, 3) : $event; }, $seen);
            $this->assertSame([true, $events], [$result, $seen]);
        }
    }

    public function testFailedParentCommandStopsBeforeLeafAndSuccessNotes(): void
    {
        $this->assertSame([false, [['fixtur01', '/fixture', ['/fixture/one'],
            "test ! -L '/fixture/one' && { test -d '/fixture/one' || mkdir -m 0751 -- '/fixture/one'; }"]]],
            $this->runFixture(['success' => false]));
    }

    /** The command handed to the account runner chmods a real home and refuses a home that has become a link. */
    public function testHomeModeIsAppliedToTheHomeAndNeverThroughALink(): void
    {
        $base = $this->pmssMakeTempDir('pmss-home-mode-', 0700);
        mkdir($base.'/home', 0700);
        mkdir($base.'/elsewhere', 0700);
        chmod($base.'/home', 0700);
        chmod($base.'/elsewhere', 0700);
        symlink($base.'/elsewhere', $base.'/linked');
        $this->assertSame([true, []], $this->runFixture(['path' => $base.'/home', 'home' => $base.'/home', 'execute' => true]));
        clearstatcache();
        $this->assertSame(0755, fileperms($base.'/home') & 0777);
        $this->assertSame([false, []], $this->runFixture(['path' => $base.'/linked', 'home' => $base.'/linked', 'execute' => true]));
        clearstatcache();
        $this->assertSame(0700, fileperms($base.'/elsewhere') & 0777, 'the target of the link keeps its mode');
    }

    public function testOutOfHomePathsAndInvalidModesNeverReachAccountExecution(): void
    {
        foreach (['/outside/leaf', '/fixture-other/leaf', 'relative'] as $path) {
            $this->assertSame([false, []], $this->runFixture(compact('path')));
        }
        foreach ([-1, 01000] as $mode) {
            $this->assertSame([false, []], $this->runFixture(compact('mode')));
        }
    }
}
