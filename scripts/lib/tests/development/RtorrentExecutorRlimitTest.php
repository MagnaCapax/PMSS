<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/** Verify the executor raises its soft open-file limit before the first client starts (#1358). */
final class RtorrentExecutorRlimitTest extends TestCase
{
    /** Extract the production rlimit block from the executor source. */
    private function block(): string
    {
        $source = $this->pmssReadRepoFile('etc/skel/.rtorrentExecute.php');
        $start = strpos($source, "if (function_exists('posix_getrlimit')");
        $end = $start === false ? false : strpos($source, "\n}\n", $start);
        $this->assertTrue($start !== false && $end !== false);
        $this->assertTrue($start < strpos($source, 'while (true)'), 'the raise must happen before the client loop');
        return substr($source, $start, $end - $start + 3);
    }

    /** Run the block in a namespace whose posix shims report the given limits; return [setrlimit calls, log lines]. */
    private function runBlock(array $limits): array
    {
        $shims = 'namespace PMSS\\ExecutorRlimitFixture; '
            .'$GLOBALS["calls"] = []; $GLOBALS["log"] = []; '
            .'function writeLog($message) { $GLOBALS["log"][] = $message; } '
            .'function posix_getrlimit() { return '.var_export($limits, true).'; } '
            .'function posix_setrlimit($resource, $soft, $hard) { $GLOBALS["calls"][] = [$resource, $soft, $hard]; return true; } '
            .$this->block()
            .'echo json_encode([$GLOBALS["calls"], $GLOBALS["log"]]);';
        return $this->pmssRunInlinePhpJson($shims);
    }

    public function testSoftLimitIsRaisedTowardTheCap(): void
    {
        [$calls, $log] = $this->runBlock(['soft openfiles' => 1024, 'hard openfiles' => 1048576]);
        $this->assertSame([[POSIX_RLIMIT_NOFILE, 65535, 1048576]], $calls);
        $this->assertSame(['raised open-file soft limit 1024 -> 65535'], $log);
    }

    public function testLowerHardLimitIsRespected(): void
    {
        [$calls, $log] = $this->runBlock(['soft openfiles' => 1024, 'hard openfiles' => 4096]);
        $this->assertSame([[POSIX_RLIMIT_NOFILE, 4096, 4096]], $calls);
        $this->assertSame(['raised open-file soft limit 1024 -> 4096'], $log);
    }

    public function testNoRaiseWhenSoftLimitAlreadySufficesOrIsUnlimited(): void
    {
        foreach ([['soft openfiles' => 65535, 'hard openfiles' => 1048576],
            ['soft openfiles' => 'unlimited', 'hard openfiles' => 'unlimited']] as $limits) {
            [$calls, $log] = $this->runBlock($limits);
            $this->assertSame([], $calls);
            $this->assertSame([], $log);
        }
    }
}
