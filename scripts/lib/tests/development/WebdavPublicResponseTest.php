<?php
/** Verify managed public-link listings without changing other WebDAV methods. */
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/testing/WebServerTestCase.php';
require_once __DIR__.'/webdavPublicFixture.php';

class WebdavPublicResponseTest extends WebServerTestCase
{
    use WebdavPublicFixture;

    public function testPropfindWithoutSlashReportsACollectionOnBookwormOrNewer(): void
    {
        $this->withPublicWebdav('scoped', function () {
            if (version_compare($this->webdavVersion, '1.4.69', '<')) {
                throw new SkipTest('lighttpd '.$this->webdavVersion.': slashless collection requires 1.4.69 or newer');
            }
            $rows = $this->publicListing('www/public', 0);
            $this->assertSame(1, count($rows));
            $this->assertSame([true], array_values($rows));
        });
    }

    public function testPropfindListsTheTargetAndLeavesParentAndPrefixListingsUnchanged(): void
    {
        $parents = [];
        foreach (['baseline', 'scoped'] as $mode) {
            $parents[$mode] = $this->withPublicWebdav($mode, function () use ($mode) {
                $root = '/webdav-fixtur01/';
                if ($mode === 'scoped') {
                    $rows = $this->publicListing('www/public/', 1);
                    $this->assertSame(false, $rows[$root.'www/public/file.txt']);
                    $this->assertSame(true, $rows[$root.'www/public/sub/']);
                }
                $www = $this->publicListing('www/', 1);
                $this->assertSame(false, $www[$root.'www/public'], 'Parent must still describe the link');
                $prefix = $this->publicListing('www/publicXYZ/', 1);
                $this->assertSame(false, $prefix[$root.'www/publicXYZ/source-only.txt']);
                $this->assertFalse(isset($prefix[$root.'www/publicXYZ/target-only.txt']), 'No alias prefix spillover');
                return [$this->publicListing('', 1), $www, $prefix];
            });
        }
        $this->assertSame($parents['baseline'], $parents['scoped']);
    }

    public function testMutationsMatchTheUnchangedConfigurationAndPreserveTargetFiles(): void
    {
        $results = [];
        foreach (['baseline', 'scoped'] as $mode) {
            $results[$mode] = $this->withPublicWebdav($mode, function () {
                $statuses = [];
                foreach ([['GET', 'www/public/file.txt', '200'], ['GET', 'data/control.txt', '200'],
                    ['PUT', 'www/public/upload.txt', '201'], ['PUT', 'www/blocked.txt', '403'],
                    ['COPY', 'www/public/file.txt', '201', 'data/copied.txt']] as $case) {
                    $statuses[] = $this->publicRequest($case[0], $case[1], 0, $case[3] ?? '')[0];
                    $this->assertSame($case[2], end($statuses), implode(' ', $case));
                }
                $this->assertSame("fixture\n", file_get_contents($this->webdavHome.'/data/copied.txt'));
                foreach (['plain', 'collision'] as $kind) {
                    if ($kind === 'collision') {
                        $this->pmssEnsureDir($this->webdavHome.'/.local/share/pmss/public/webdav-fixtur01/data');
                    }
                    $this->pmssWriteFile($this->webdavHome.'/.local/share/pmss/public/'.$kind.'.txt', $kind);
                    $statuses[] = $this->publicRequest('MOVE', 'www/public/'.$kind.'.txt', 0, 'data/'.$kind.'.txt')[0];
                    $this->assertSame('201', end($statuses), $kind.' MOVE');
                    $this->assertSame($kind, file_get_contents($this->webdavHome.'/data/'.$kind.'.txt'));
                    $this->assertFalse(file_exists($this->webdavHome.'/.local/share/pmss/public/'.$kind.'.txt'));
                    $this->assertFalse(file_exists($this->webdavHome.'/.local/share/pmss/public/webdav-fixtur01/data/'.$kind.'.txt'));
                }
                $statuses[] = $this->publicRequest('DELETE', 'www/public')[0];
                $this->assertSame("fixture\n", file_get_contents($this->webdavHome.'/.local/share/pmss/public/file.txt'),
                    'DELETE of the link must preserve target contents');
                $this->assertSame("fixture\n", file_get_contents($this->webdavHome.'/.local/share/pmss/public/sub/child.txt'));
                $this->assertSame('replacement', file_get_contents($this->webdavHome.'/.local/share/pmss/public/upload.txt'));
                $this->assertFalse(file_exists($this->webdavHome.'/www/blocked.txt'));
                return $statuses;
            });
        }
        $this->assertSame($results['baseline'], $results['scoped'], 'All non-PROPFIND statuses must stay unchanged');
    }

    public function testRemovingTheMethodConditionExposesTargetContentsToDelete(): void
    {
        $this->withPublicWebdav('all-methods', function () {
            $this->publicRequest('DELETE', 'www/public');
            clearstatcache();
            $this->assertFalse(file_exists($this->webdavHome.'/.local/share/pmss/public/file.txt'),
                'Fault control: the unscoped alias must fail the target-preservation assertion');
        });
    }
}
