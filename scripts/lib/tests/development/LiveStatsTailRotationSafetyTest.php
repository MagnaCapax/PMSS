<?php
/** Verify live-statistics tails use the opened inode after isolated log rotation. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class LiveStatsTailRotationSafetyTest extends TestCase
{
    public function testRotatedPathsCannotSupplyTheOpenedLogsSeekOffset(): void
    {
        // Rotate after real verified acquisition, before the tail reader measures its file.
        $script = <<<'PHP'
namespace LiveStatsTailRotationFixture;
function pmssRegularFileOpenVerified($path) {
    $handle = \pmssRegularFileOpenVerified($path);
    if ($handle === false) throw new \RuntimeException('fixture open failed');
    $GLOBALS['stream'] = $handle;
    if (!\rename($path, $path.'.rotated')) throw new \RuntimeException('fixture rotation failed');
    if ($GLOBALS['replacement'] !== null) \file_put_contents($path, $GLOBALS['replacement']);
    \clearstatcache(true, $path);
    return $handle;
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/liveStats.php', 'LiveStatsTailRotationFixture');
        $script .= <<<'PHP'
[$path, $GLOBALS['replacement']] = json_decode(getenv('PMSS_TEST_TAIL_ROTATION'), true);
$result = pmssLiveStatsLastLine($path);
echo json_encode([$result, is_resource($GLOBALS['stream'])]);
PHP;
        // A missing, empty, shorter or longer replacement must not move the old inode's tail.
        foreach ([null, '', "replacement\n", str_repeat("replacement\n", 1000)] as $replacement) {
            $path = $this->pmssMakeTempDir('pmss-tail-rotation-').'/log';
            $this->pmssWriteFile($path, str_repeat("old\n", 600)."latest\n");
            $this->assertSame(['latest', false], $this->pmssRunInlinePhpJson($script, [
                'PMSS_TEST_TAIL_ROTATION' => json_encode([$path, $replacement]),
            ]));
        }
    }
}
