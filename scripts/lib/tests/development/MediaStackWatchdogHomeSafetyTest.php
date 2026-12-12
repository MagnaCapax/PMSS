<?php
/** Verify media-watchdog home boundaries without account files or service operations. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/inputFixture.php';
require_once __DIR__.'/../../testing/processFixture.php';

final class MediaStackWatchdogHomeSafetyTest extends TestCase
{
    public function testMalformedHomesNeverReachFilesystemProbes(): void
    {
        foreach (['StatusPath' => '', 'AccountInstalled' => false, 'RunUser' => null] as $suffix => $fallback) {
            $cases = [];
            foreach (array_merge([''], iterator_to_array(\pmssTestingNulInsertions('/fixture/home'))) as $home) {
                $cases[] = [$suffix === 'RunUser' ? ['fixtur01', $home] : [$home], []];
            }
            $this->assertSame(array_fill(0, count($cases), [$fallback, [], true]), $this->observe($suffix, $cases));
        }
    }

    public function testStatusPathsRequireNativeDirectoryAndNonLinkEvidence(): void
    {
        $cases = $expected = [];
        foreach ([null, false, 0, 1, '1', [], true] as $directory) {
            foreach ([null, true, 0, 1, '', [], false] as $link) {
                $cases[] = [['/fixture/home/'], ['directory' => $directory, 'link' => $link]];
                $events = [['directory', '/fixture/home/']];
                if ($directory === true) $events[] = ['link', '/fixture/home/'];
                $path = '';
                if ($directory === true && $link === false) {
                    $path = '/fixture/home/.media-stack-status.json';
                    $events[] = ['target', $path, false, true];
                }
                $expected[] = [$path, $events, true];
            }
        }
        $this->assertSame($expected, $this->observe('StatusPath', $cases));
    }

    public function testOrdinaryStatusHomesKeepBytesAndUnsafeTargetFallback(): void
    {
        $cases = $expected = [];
        foreach (["/fixture/home's space", 'relative-home', '/', '/fixture/home//'] as $home) {
            foreach ([true, false] as $target) {
                $path = rtrim($home, '/').'/.media-stack-status.json';
                $cases[] = [[$home], ['target' => $target]];
                $expected[] = [$target ? $path : '', [['directory', $home], ['link', $home],
                    ['target', $path, false, true]], true];
            }
        }
        $this->assertSame($expected, $this->observe('StatusPath', $cases));
    }

    public function testMarkerDetectionKeepsNativeFilePrecedenceAndBoundedAliasFallback(): void
    {
        $cases = $expected = [];
        foreach ([true, false, null, 0, 1, '1', []] as $file) {
            foreach ([null, '', 'unrelated', "# PMSS Media stack aliases\n"] as $aliases) {
                $cases[] = [['/fixture/home/'], ['file' => $file, 'aliases' => $aliases]];
                $events = [['file', '/fixture/home//.config/jellyfin/config/network.xml']];
                if ($file !== true) $events[] = ['aliases', '/fixture/home//.bashrc.custom', null, 1048576];
                $expected[] = [$file === true || $aliases === "# PMSS Media stack aliases\n", $events, true];
            }
        }
        $this->assertSame($expected, $this->observe('AccountInstalled', $cases));
    }

    public function testRunUserRequiresNativeDirectoryEvidenceAndPreservesRootJoining(): void
    {
        $cases = $expected = [];
        foreach ([null, false, 0, 1, '1', [], true] as $directory) {
            $cases[] = [['fixtur01', '/fixture/homes//'], ['directory' => $directory]];
            $events = [['directory', '/fixture/homes/fixtur01']];
            if ($directory === true) $events = array_merge($events, [
                ['file', '/fixture/homes/fixtur01/.config/jellyfin/config/network.xml'],
                ['aliases', '/fixture/homes/fixtur01/.bashrc.custom', null, 1048576]]);
            $expected[] = [null, $events, true];
        }
        $cases[] = [['invalid/name', '/fixture/homes'], []];
        $expected[] = [null, [], true];
        $this->assertSame($expected, $this->observe('RunUser', $cases));
    }

    public function testProbeFaultsKeepIdentityWithoutLaterEffects(): void
    {
        foreach (['StatusPath' => ['directory', 'link', 'target'], 'AccountInstalled' => ['file', 'aliases'],
            'RunUser' => ['directory', 'file', 'aliases']] as $suffix => $phases) {
            $arguments = $suffix === 'RunUser' ? ['fixtur01', '/fixture/homes'] : ['/fixture/home'];
            foreach ($phases as $phase) {
                foreach ([\RuntimeException::class, \Error::class] as $kind) {
                    [$value, $events, $same] = $this->observe($suffix, [[$arguments, [], $phase, $kind]])[0];
                    $this->assertSame(null, $value);
                    $this->assertSame(true, $same);
                    $this->assertSame($phase, $events[count($events) - 1][0]);
                }
            }
        }
    }

    /** Load scripts/lib/mediaStackWatchdog.php with every reachable system boundary intercepted. */
    private function observe(string $suffix, array $cases): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('MediaStackWatchdogHomeFixture', ['observe', 'operationObserve']).<<<'PHP'
function is_dir($path) { return observe(['directory', $path], $GLOBALS['values']['directory'], 'directory'); }
function is_link($path) { return observe(['link', $path], $GLOBALS['values']['link'], 'link'); }
function is_file($path) { return observe(['file', $path], $GLOBALS['values']['file'], 'file'); }
function pmssPathTargetIsSafe($path, $directory, $missing) {
    return observe(['target', $path, $directory, $missing], $GLOBALS['values']['target'], 'target');
}
function pmssReadRegularFileContentsVerified($path, $uid, $limit) {
    return observe(['aliases', $path, $uid, $limit], $GLOBALS['values']['aliases'], 'aliases');
}
function pmssValidateUsername($user) { return $user === 'fixtur01'; }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/mediaStackWatchdog.php', 'MediaStackWatchdogHomeFixture');
        $script .= '$suffix = '.var_export($suffix, true).'; $cases = '.var_export($cases, true).';'.<<<'PHP'
set_error_handler(static function ($severity, $message) { throw new \RuntimeException($message); });
$rows = [];
foreach ($cases as $case) {
    [$arguments, $values] = $case;
    $kind = $case[3] ?? null;
    $fault = $kind === null ? null : new $kind('probe failure');
    $GLOBALS['faults'] = isset($case[2]) ? [$case[2] => $fault] : [];
    $GLOBALS['values'] = array_replace(['directory' => true, 'link' => false, 'file' => false,
        'target' => true, 'aliases' => null], $values);
    [[$value, $caught], $events] = operationObserve('pmssTestingOperationCapture',
        [__NAMESPACE__.'\\pmssMediaStackWatchdog'.$suffix, $arguments]);
    $rows[] = [$value, $events, $caught === $fault];
}
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }
}
