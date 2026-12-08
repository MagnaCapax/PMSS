<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/inputFixture.php';
require_once dirname(__DIR__, 2).'/user/userProcHeldBlocks.php';

class UserProcHeldBlocksTest extends TestCase
{
    private function makeProcFixture(array $pids): string
    {
        $procRoot = $this->pmssMakeTempDir('pmss-held-proc-');
        foreach ($pids as $pid => $uid) {
            $this->pmssWriteFiles($procRoot.'/'.$pid, ['status' => "Uid:\t{$uid}\t{$uid}\t{$uid}\t{$uid}\n", 'fd/3' => ''], 0777);
        }
        return $procRoot;
    }

    private function statReader(array $stats): callable
    {
        return static function (string $path) use ($stats) {
            return $stats[basename(dirname(dirname($path))).'/'.basename($path)] ?? false;
        };
    }

    public function testAggregatesOnlyDeletedAccountBlocksAndDeduplicatesInodes(): void
    {
        $procRoot = $this->makeProcFixture([12345 => 1500, 12346 => 1500, 12347 => 1600]);
        $this->pmssWriteFiles($procRoot, ['12345/fd/4' => '', '12346/fd/4' => '', '12347/fd/4' => '']);
        $stats = [
            '12345/3' => ['dev' => 7, 'ino' => 10, 'nlink' => 0, 'uid' => 1500, 'blocks' => 8],
            '12345/4' => ['dev' => 7, 'ino' => 10, 'nlink' => 0, 'uid' => 1500, 'blocks' => 8],
            '12346/3' => ['dev' => 7, 'ino' => 11, 'nlink' => 1, 'uid' => 1500, 'blocks' => 16],
            '12346/4' => ['dev' => 8, 'ino' => 12, 'nlink' => 0, 'uid' => 1500, 'blocks' => 32],
            '12347/3' => ['dev' => 7, 'ino' => 13, 'nlink' => 0, 'uid' => 1600, 'blocks' => 64],
            '12347/4' => ['dev' => 7, 'ino' => 14, 'nlink' => 0, 'uid' => 1500, 'blocks' => 64],
        ];

        $this->assertSame(8, pmssUserProcHeldBlocks(1500, 7, $procRoot, $this->statReader($stats)));
    }

    public function testReturnsNullWhenNoAccountProcessExists(): void
    {
        $procRoot = $this->makeProcFixture([12345 => 1600]);
        $this->assertSame(null, pmssUserProcHeldBlocks(1500, 7, $procRoot, self::pmssMakeCallbacks(['stat' => []])['stat']));
    }

    public function testReturnsNullWhenDescriptorStatIsUnreadable(): void
    {
        $procRoot = $this->makeProcFixture([12345 => 1500]);
        $this->assertSame(null, pmssUserProcHeldBlocks(1500, 7, $procRoot, self::pmssMakeCallbacks(['stat' => false])['stat']));
    }

    public function testReturnsNullWhenDescriptorMetadataIsIncomplete(): void
    {
        $procRoot = $this->makeProcFixture([12345 => 1500]);
        $this->assertSame(null, pmssUserProcHeldBlocks(1500, 7, $procRoot,
            self::pmssMakeCallbacks(['stat' => ['dev' => 7, 'ino' => 10, 'nlink' => 0]])['stat']));
    }

    public function testReturnsNullForNonIntegerDescriptorMetadata(): void
    {
        $procRoot = $this->makeProcFixture([12345 => 1500]);
        $valid = ['dev' => 7, 'ino' => 10, 'nlink' => 0, 'uid' => 1500, 'blocks' => 8];
        foreach ($valid as $field => $value) {
            // Fractions can select the wrong owner/device or silently truncate usage.
            $invalid = [(float) $value, $value + 0.5, (string) $value, $value.'.5',
                '1e100', NAN, INF, -INF, null, false, [], ''];
            foreach (\pmssTestingFieldMutations($valid, [$field], $invalid) as $index => [, $stat]) {
                $this->assertSame(null, pmssUserProcHeldBlocks(1500, 7, $procRoot,
                    $this->statReader(['12345/3' => $stat])), $field.' case '.$index);
            }
        }
    }

    public function testMalformedMetadataCannotHideBehindInodeDeduplication(): void
    {
        $procRoot = $this->makeProcFixture([12345 => 1500, 12346 => 1500]);
        $this->pmssWriteFile($procRoot.'/12345/fd/4', '');
        $stat = ['dev' => 7, 'ino' => 10, 'nlink' => 0, 'uid' => 1500, 'blocks' => 8];
        // Corruption must be refused in either order, within one PID or across PIDs.
        foreach (['12345/3', '12345/4', '12346/3'] as $path) {
            foreach ([INF, -1, PHP_INT_MIN] as $blocks) {
                $stats = array_fill_keys(['12345/3', '12345/4', '12346/3'], $stat);
                $stats[$path]['blocks'] = $blocks;
                $this->assertSame(null, pmssUserProcHeldBlocks(1500, 7, $procRoot,
                    $this->statReader($stats)), $path.' blocks '.(string) $blocks);
            }
        }
    }

    public function testValidDuplicateCountersRemainExcludedFromTheSum(): void
    {
        $procRoot = $this->makeProcFixture([12345 => 1500]);
        $this->pmssWriteFile($procRoot.'/12345/fd/4', '');
        $stat = ['dev' => 7, 'ino' => 10, 'nlink' => 0, 'uid' => 1500, 'blocks' => 8];
        // A later valid counter never contributes twice, even if adding it would overflow.
        foreach ([0, 8, PHP_INT_MAX] as $blocks) {
            $stats = ['12345/3' => $stat, '12345/4' => array_replace($stat, ['blocks' => $blocks])];
            $this->assertSame(8, pmssUserProcHeldBlocks(1500, 7, $procRoot, $this->statReader($stats)));
        }
    }

    public function testReturnsNullWhenHeldBlockSumWouldOverflow(): void
    {
        $procRoot = $this->makeProcFixture([12345 => 1500]);
        $this->pmssWriteFile($procRoot.'/12345/fd/4', '');
        $stats = [
            '12345/3' => ['dev' => 7, 'ino' => 10, 'nlink' => 0, 'uid' => 1500, 'blocks' => PHP_INT_MAX],
            '12345/4' => ['dev' => 7, 'ino' => 11, 'nlink' => 0, 'uid' => 1500, 'blocks' => 1],
        ];

        $this->assertSame(null, pmssUserProcHeldBlocks(1500, 7, $procRoot, $this->statReader($stats)));
        $stats['12345/4']['blocks'] = 0;
        $this->assertSame(PHP_INT_MAX, pmssUserProcHeldBlocks(1500, 7, $procRoot, $this->statReader($stats)));
    }
}
