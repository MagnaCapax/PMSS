<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';
require_once dirname(__DIR__, 2).'/user/directories.php';

/** Lock directories.php, directoryManaged.php and directoryAccount.php without host mutations. */
class DirectoryConvergenceCharacterizationTest extends TestCase
{
    /** Export the actual implementation beside memory-only filesystem and account probes. */
    private function runFixture(array $options): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('DirectoryConvergenceFixture', ['observe', 'operationObserve']).<<<'PHP'
function function_exists($name) { return strpos($name, 'posix_') === 0 || \function_exists($name); }
function posix_geteuid() { return $GLOBALS['options']['root'] ? 0 : 99; }
function posix_getpwnam($name) { return observe(['user', $name], ['uid' => $GLOBALS['options']['wantedUid'] ?? 0, 'gid' => 41], 'user'); }
function posix_getgrnam($name) { return observe(['group', $name], ['gid' => 44], 'group'); }
function posix_getpwuid($uid) { return observe(['account', $uid], ['name' => 'fixtur01'], 'account'); }
function is_link($path) { return $path === ($GLOBALS['options']['link'] ?? null); }
function is_dir($path) { return $path === '/fixture' || $path === '/fixture/leaf'; }
function file_exists($path) { return is_dir($path); }
function lstat($path) {
    return observe(['stat', $path], ['uid' => $path === '/fixture' ? ($GLOBALS['options']['ancestorUid'] ?? 0) : 0, 'mode' => 0040755], 'stat');
}
function fileperms($path) { return observe(['mode', $path], $GLOBALS['options']['mode'], 'mode'); }
function fileowner($path) { return observe(['uid', $path], $GLOBALS['options']['uid'], 'uid'); }
function filegroup($path) { return observe(['gid', $path], $GLOBALS['options']['gid'], 'gid'); }
function clearstatcache($all, $path) { observe(['clear', $path], null, 'clear'); }
function chmod($path, $mode) { return observe(['chmod', $path, $mode], $GLOBALS['options']['chmod'], 'chmod'); }
function chown($path, $uid) { return observe(['chown', $path, $uid], $GLOBALS['options']['chown'], 'chown'); }
function chgrp($path, $gid) { return observe(['chgrp', $path, $gid], $GLOBALS['options']['chgrp'], 'chgrp'); }
function mkdir($path, $mode) { throw new \RuntimeException('unexpected creation'); }
function pmssAccountDirectoryEnsure(...$arguments) {
    return observe(['delegate', array_slice($arguments, 0, 5)], false, 'delegate');
}
PHP;
        // The same public-API trace can characterize the unsplit implementation on the testing VM.
        $script .= \pmssTestingFunctionExports(array_filter(['pmssEnsureDir', 'pmssDirectoryManagedEnsure'],
            'function_exists'), 'DirectoryConvergenceFixture');
        $script .= <<<'PHP'
$GLOBALS['options'] = json_decode(getenv('PMSS_TEST_DIRECTORY_OPTIONS'), true);
$GLOBALS['failure'] = $GLOBALS['options']['throwGroup'] === 'error' ? new \Error('group fault') : new \RuntimeException('group fault');
$GLOBALS['faults'] = ['chgrp' => empty($GLOBALS['options']['throwGroup']) ? null : $GLOBALS['failure']];
[[$result, $caught], $events] = operationObserve('pmssTestingOperationCapture', [__NAMESPACE__.'\\pmssEnsureDir',
    [$GLOBALS['options']['path'] ?? '/fixture/leaf', 0755, 'fixtur01', 'fixtur02',
        static function ($message) { observe(['log', $message], null, 'log'); }, 0751]]);
echo json_encode([$result, $events, $caught !== null && $caught === $GLOBALS['failure']]);
PHP;
        return $this->pmssRunInlinePhpJson($script, ['PMSS_TEST_DIRECTORY_OPTIONS' => json_encode($options + [
            'root' => true, 'mode' => 0700, 'uid' => 77, 'gid' => 88,
            'chmod' => true, 'chown' => true, 'chgrp' => true, 'throwGroup' => '',
        ])]);
    }

    public function testMetadataReadsAndRepairsKeepOrderAndOneOwnershipNote(): void
    {
        foreach ([false, true] as $chmod) {
            foreach ([false, true] as $chown) {
                foreach ([false, true] as $chgrp) {
                    $events = [['user', 'fixtur01'], ['group', 'fixtur02'], ['stat', '/fixture/leaf'],
                        ['stat', '/fixture'], ['stat', '/fixture'], ['stat', '/fixture/leaf'],
                        ['mode', '/fixture/leaf'], ['chmod', '/fixture/leaf', 0755]];
                    if ($chmod) array_push($events, ['clear', '/fixture/leaf'], ['log', '[WARN] Updated directory mode: /fixture/leaf']);
                    array_push($events, ['uid', '/fixture/leaf'], ['gid', '/fixture/leaf'],
                        ['chown', '/fixture/leaf', 0], ['chgrp', '/fixture/leaf', 44]);
                    if ($chown || $chgrp) $events[] = ['log', '[WARN] Updated directory ownership: /fixture/leaf'];
                    $this->assertSame([true, $events, false], $this->runFixture(compact('chmod', 'chown', 'chgrp')));
                }
            }
        }
    }

    public function testUnavailableAndConvergedMetadataRemainSilent(): void
    {
        foreach ([[false, false, false], [0755, 0, 44]] as [$mode, $uid, $gid]) {
            $this->assertSame([true, [['user', 'fixtur01'], ['group', 'fixtur02'],
                ['stat', '/fixture/leaf'], ['stat', '/fixture'], ['stat', '/fixture'],
                ['stat', '/fixture/leaf'], ['mode', '/fixture/leaf'], ['uid', '/fixture/leaf'], ['gid', '/fixture/leaf']], false],
                $this->runFixture(compact('mode', 'uid', 'gid')));
        }
    }

    public function testNonRootNeverAttemptsOwnershipChanges(): void
    {
        $this->assertSame([true, [['user', 'fixtur01'], ['group', 'fixtur02'], ['stat', '/fixture'],
            ['stat', '/fixture/leaf'], ['mode', '/fixture/leaf']], false], $this->runFixture(['root' => false, 'mode' => 0755]));
    }

    public function testForeignAncestorAndSymlinkRefusalsKeepTheAuthorityBoundary(): void
    {
        $this->assertSame([false, [['user', 'fixtur01'], ['group', 'fixtur02'],
            ['stat', '/fixture/leaf'], ['stat', '/fixture']], false], $this->runFixture(['ancestorUid' => 99]));
        $this->assertSame([false, [['log', '[WARN] Refusing to ensure symlinked dir: /fixture/leaf']], false],
            $this->runFixture(['link' => '/fixture/leaf']));
    }

    public function testMatchingAccountAncestorDelegatesBeforeManagedTraversal(): void
    {
        $this->assertSame([false, [['user', 'fixtur01'], ['group', 'fixtur02'], ['stat', '/fixture/leaf'],
            ['stat', '/fixture'], ['account', 99],
            ['delegate', ['fixtur01', '/fixture', '/fixture/leaf', 0755, 0751]]], false],
            $this->runFixture(['ancestorUid' => 99, 'wantedUid' => 99]));
    }

    public function testOwnershipThrowablesPropagateAfterThePriorRepairWithoutSuccessLog(): void
    {
        foreach (['exception', 'error'] as $throwGroup) {
            [$result, $events, $sameFailure] = $this->runFixture(['throwGroup' => $throwGroup, 'mode' => 0755]);
            $this->assertSame(null, $result);
            $this->assertTrue($sameFailure);
            $this->assertSame([['uid', '/fixture/leaf'], ['gid', '/fixture/leaf'],
                ['chown', '/fixture/leaf', 0], ['chgrp', '/fixture/leaf', 44]], array_slice($events, -4));
        }
    }
}
