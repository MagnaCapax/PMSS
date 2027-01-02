<?php
/** Verify quota display deduplication and runtime refresh age without host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';

class QuotaSnapshotUnchangedTest extends InputObservationTestCase
{
    /** Intercept publication and metadata while executing the real snapshot facade. */
    private function writeObserve(array $scenario = []): array
    {
        $scenario += ['context' => true, 'previous' => 'Disk quotas: unchanged', 'content' => 'Disk quotas: unchanged',
            'metadata' => ['mode' => 0100640, 'gid' => 1020], 'euid' => 0, 'publish' => true,
            'stamp' => true, 'directory_ok' => true, 'directory' => ['uid' => 0, 'mode' => 0040755], 'mode' => 0640];
        return $this->pmssRunInlinePhpJson($this->pmssObservationLibraryFixture('QuotaUnchangedFixture', 'scripts/lib/quotaSnapshot.php', <<<'PHP'
function pmssRootStageContext($path) { return $GLOBALS['case']['context'] ? ['/home', '/home/fixtur01', 'fixtur01'] : null; }
function pmssResolvePathFromEnv($key, $default) { return $default; }
function posix_getgrnam($group) { return ['gid' => 1020]; }
function posix_geteuid() { return $GLOBALS['case']['euid']; }
function pmssReadRegularFileContentsVerified($path, $uid, $limit, &$metadata) {
    if ($uid !== 0 || $limit !== 4096) throw new \RuntimeException('Untrusted snapshot read');
    $metadata = $GLOBALS['case']['metadata']; return $GLOBALS['case']['previous'];
}
function pmssRootStageFileWrite($path, $content, $group, $mode) {
    return observe(['display', $path, $content, $group, $mode], $GLOBALS['case']['publish'], 'display');
}
function pmssEnsureSafeDir($path, $mode) { return $GLOBALS['case']['directory_ok']; }
function lstat($path) { return $GLOBALS['case']['directory']; }
function pmssWriteManagedFile($path, $content, $owner, $group, $mode) {
    return observe(['stamp', $path, $content, $owner, $group, $mode], $GLOBALS['case']['stamp'], 'stamp');
}
PHP
            )
            .'$GLOBALS["case"] = '.var_export($scenario, true).';'
            .'echo json_encode(operationObserve(__NAMESPACE__."\\\\pmssQuotaSnapshotWrite", '
            .'["/home/fixtur01/.quota", $GLOBALS["case"]["content"], $GLOBALS["case"]["mode"]]));');
    }

    public function testIdenticalSnapshotOnlyPublishesAccountReadableRuntimeDigest(): void
    {
        $this->assertSame([true, [['stamp', '/run/pmss-quota-refresh/fixtur01',
            hash('sha256', 'Disk quotas: unchanged')."\n", 'root', 'fixtur01', 0640]]], $this->writeObserve());
    }

    public function testChangedMissingUntrustedAndWrongMetadataSnapshotsStillPublish(): void
    {
        foreach ([['previous' => null], ['previous' => 'old'],
            ['metadata' => ['mode' => 0100600, 'gid' => 1020]],
            ['metadata' => ['mode' => 0100640, 'gid' => 1030]]] as $scenario) {
            $observed = $this->writeObserve($scenario);
            $this->assertSame(true, $observed[0]);
            $this->assertSame(['display', 'stamp'], array_column($observed[1], 0));
        }
    }

    public function testGraceSnapshotsKeepTheirDisplayMtimeAndInvalidHomesDoNothing(): void
    {
        // Rewritten for its mtime, and stamped like any other account's.
        $observed = $this->writeObserve(['content' => 'Disk quotas: 20G*', 'previous' => 'Disk quotas: 20G*']);
        $this->assertSame(['display', 'stamp'], array_column($observed[1], 0));
        $this->assertSame([false, []], $this->writeObserve(['context' => false]));
        foreach ([-1, 01000, 07777] as $mode) $this->assertSame([false, []], $this->writeObserve(['mode' => $mode]));
    }

    public function testStampFailuresFallBackToPublicationAndFailedPublicationsDoNotStamp(): void
    {
        foreach ([['directory_ok' => false], ['directory' => ['uid' => 1000, 'mode' => 0040755]],
            ['directory' => ['uid' => 0, 'mode' => 0040777]], ['euid' => 1000]] as $scenario) {
            $observed = $this->writeObserve($scenario);
            $this->assertSame(true, $observed[0]);
            $this->assertSame(['display'], array_column($observed[1], 0));
        }
        $observed = $this->writeObserve(['stamp' => false]);
        $this->assertSame(['stamp', 'display', 'stamp'], array_column($observed[1], 0));
        $this->assertSame([false, [['display', '/home/fixtur01/.quota', 'Disk quotas: unchanged', 'fixtur01', 0640]]],
            $this->writeObserve(['previous' => null, 'publish' => false]));
    }

    public function testStampFolderIsTraversableButNeverListable(): void
    {
        $source = $this->pmssReadRepoFile('scripts/lib/quotaSnapshot.php');
        $from = strpos($source, 'function pmssQuotaSnapshotRefreshStampWrite(');
        $function = substr($source, $from, strpos($source, "\n}\n", $from) + 3 - $from);
        $helpers = var_export($this->pmssRepoPath('scripts/lib/quotaSnapshot.php'), true);
        foreach ([false, true] as $exists) {
            $dir = $this->pmssMakeTempDir('pmss-quota-stamp-', 0700).'/pmss-quota-refresh';
            if ($exists) {
                mkdir($dir, 0755);
                chmod($dir, 0755);
            }
            // The real folder helper runs; the root check passes and no file is written.
            $this->pmssRunInlinePhpJson('namespace QuotaStampFixture; require_once '.$helpers.';'
                .'function posix_geteuid() { return 0; } function pmssWriteManagedFile(...$args) { return true; }'
                .$function.'echo json_encode([pmssQuotaSnapshotRefreshStampWrite('.var_export($dir.'/fixtur01', true).', "x", "fixtur01")]);');
            clearstatcache();
            $this->assertSame(0711, fileperms($dir) & 0777);
        }
    }

    public function testStatsLooksForTheStampWhereTheWriterPutsIt(): void
    {
        $source = $this->pmssReadRepoFile('etc/skel/www/statsHelpers.php');
        $seen = $this->pmssRunInlinePhpJson(<<<'PHP'
namespace QuotaPlaceFixture;
function filemtime($path) { return 100; }
function realpath($path) { return '/home/fixtur01'; }
function lstat($path) { $GLOBALS['seen'][] = $path; return false; }
PHP
            .substr($source, strpos($source, 'function pmssStatsQuotaRefreshTime(')).<<<'PHP'
pmssStatsQuotaRefreshTime('/home/fixtur01/.quota', 'snapshot');
echo json_encode($GLOBALS['seen']);
PHP);
        $written = $this->writeObserve();
        $this->assertSame([$written[1][0][1]], $seen);
    }

    public function testStatsAcceptsOnlyMatchingRootStampsAndNeverMovesTimeBackwards(): void
    {
        // Only the pure age helper joins the child namespace; no panel modules or real paths are loaded.
        $source = $this->pmssReadRepoFile('etc/skel/www/statsHelpers.php');
        $this->assertSame([100, 100, 100, 200, 100, 100, 100, 100, 100,
            100, 100, 100, 100, 100, 100, 100, 100, 100], $this->pmssRunInlinePhpJson(<<<'PHP'
namespace QuotaAgeFixture;
function filemtime($path) { return 100; }
function realpath($path) { return '/home/fixtur01'; }
function lstat($path) { return $GLOBALS['metadata']; }
function pmssCustomerFileRead($path) { return $GLOBALS['digest']; }
PHP
            .substr($source, strpos($source, 'function pmssStatsQuotaRefreshTime(')).FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([null, ['mode' => 0100640, 'uid' => 0, 'mtime' => 200],
    ['mode' => 0100640, 'uid' => 0, 'mtime' => 50], ['mode' => 0100640, 'uid' => 1000, 'mtime' => 200],
    ['mode' => 0120640, 'uid' => 0, 'mtime' => 200], ['mode' => 0100666, 'uid' => 0, 'mtime' => 200]] as $metadata) {
    foreach ([hash('sha256', 'snapshot')."\n", "mismatch\n", null] as $digest) {
        $rows[] = pmssStatsQuotaRefreshTime('/home/fixtur01/.quota', 'snapshot');
    }
}
PHP)));
    }
}
