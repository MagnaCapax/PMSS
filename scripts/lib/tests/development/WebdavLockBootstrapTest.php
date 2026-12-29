<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 3).'/util/userConfigLighttpd.php';

class WebdavLockBootstrapTest extends TestCase
{
    private const PROPERTIES_SCHEMA = 'CREATE TABLE properties ('
        .'  resource TEXT NOT NULL,  prop TEXT NOT NULL,  ns TEXT NOT NULL,  value TEXT NOT NULL,'
        .'  PRIMARY KEY(resource, prop, ns))';
    private const LOCKS_SCHEMA = 'CREATE TABLE locks ('
        .'  locktoken TEXT NOT NULL,  resource TEXT NOT NULL,  lockscope TEXT NOT NULL,'
        ."  locktype TEXT NOT NULL,  owner TEXT NOT NULL,  ownerinfo TEXT NOT NULL DEFAULT '',"
        .'  depth INT NOT NULL,  timeout TIMESTAMP NOT NULL,  PRIMARY KEY(locktoken))';

    private function pmssRequireSqlite(): void
    {
        if (trim((string) shell_exec('command -v sqlite3 2>/dev/null')) === '') {
            throw new SkipTest('sqlite3 CLI unavailable');
        }
    }

    /** Read and seed fixture databases with the CLI, keeping SQL on stdin as in production. */
    private function pmssSqliteRun(string $database, string $sql): string
    {
        $input = $this->pmssWriteFile($database.'.sql', $sql."\n");
        $result = $this->pmssExecShellCommand('sqlite3 -batch -bail -init /dev/null '
            .escapeshellarg($database).' < '.escapeshellarg($input));
        $this->assertSame(0, $result['rc'], $result['output']);
        return trim($result['output']);
    }

    public function testCreatesLockFileWithSafePerms(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-webdav-lock-', 0700);
        $userHome = dirname($this->pmssEnsureDir($dir.'/home/demouser/.lighttpd', 0700));
        $owner = $this->pmssCurrentOwner();

        \pmssEnsureWebdavLockDatabase($owner, $userHome);

        $lockFile = $userHome.'/.lighttpd/webdav.lock.db';
        $this->assertTrue(is_file($lockFile), 'expected lock file created');
        $this->assertEquals(0600, fileperms($lockFile) & 0777, 'expected 0600 lock perms');
        $this->assertSame(posix_geteuid(), fileowner($lockFile));
    }

    public function testFreshAccountGetsBothTablesWithLighttpdSchemaText(): void
    {
        $this->pmssRequireSqlite();
        $dir = $this->pmssMakeTempDir('pmss-webdav-lock-fresh-', 0700);
        $userHome = dirname($this->pmssEnsureDir($dir.'/home/demouser/.lighttpd', 0700));

        \pmssEnsureWebdavLockDatabase($this->pmssCurrentOwner(), $userHome);

        $this->assertSame(self::LOCKS_SCHEMA."\n".self::PROPERTIES_SCHEMA,
            $this->pmssSqliteRun($userHome.'/.lighttpd/webdav.lock.db', "SELECT sql FROM sqlite_master WHERE type='table' ORDER BY name;"));
    }

    public function testExistingPropertiesGainsLocksAndKeepsRow(): void
    {
        $this->pmssRequireSqlite();
        $dir = $this->pmssMakeTempDir('pmss-webdav-lock-partial-', 0700);
        $userHome = dirname($this->pmssEnsureDir($dir.'/home/demouser/.lighttpd', 0700));
        $lockFile = $userHome.'/.lighttpd/webdav.lock.db';
        $this->pmssSqliteRun($lockFile, self::PROPERTIES_SCHEMA."; INSERT INTO properties VALUES ('/item', 'title', 'DAV:', 'keep');");

        \pmssEnsureWebdavLockDatabase($this->pmssCurrentOwner(), $userHome);

        $this->assertSame(self::LOCKS_SCHEMA."\n".self::PROPERTIES_SCHEMA,
            $this->pmssSqliteRun($lockFile, "SELECT sql FROM sqlite_master WHERE type='table' ORDER BY name;"));
        $this->assertSame('/item|title|DAV:|keep', $this->pmssSqliteRun($lockFile, 'SELECT * FROM properties;'));
    }

    /** Debian 10's lighttpd 1.4.53 names no ownerinfo in its lock INSERT; 1.4.59 and later name it. Both must lock. */
    public function testLockInsertWorksWithAndWithoutOwnerinfo(): void
    {
        $this->pmssRequireSqlite();
        $dir = $this->pmssMakeTempDir('pmss-webdav-lock-insert-', 0700);
        $userHome = dirname($this->pmssEnsureDir($dir.'/home/demouser/.lighttpd', 0700));
        $lockFile = $userHome.'/.lighttpd/webdav.lock.db';
        \pmssEnsureWebdavLockDatabase($this->pmssCurrentOwner(), $userHome);

        $this->pmssSqliteRun($lockFile, "INSERT INTO locks (locktoken, resource, lockscope, locktype, owner, depth, timeout)"
            ." VALUES ('t1', '/a', 'exclusive', 'write', 'o', 0, CURRENT_TIME + 600);"
            ." INSERT INTO locks (locktoken, resource, lockscope, locktype, owner, ownerinfo, depth, timeout)"
            ." VALUES ('t2', '/b', 'exclusive', 'write', 'o', 'info', 0, CURRENT_TIME + 600);");

        $this->assertSame('2', $this->pmssSqliteRun($lockFile, 'SELECT COUNT(*) FROM locks;'));
    }

    public function testSecondCallLeavesDatabaseBytesIdentical(): void
    {
        $this->pmssRequireSqlite();
        $dir = $this->pmssMakeTempDir('pmss-webdav-lock-repeat-', 0700);
        $userHome = dirname($this->pmssEnsureDir($dir.'/home/demouser/.lighttpd', 0700));
        $lockFile = $userHome.'/.lighttpd/webdav.lock.db';
        \pmssEnsureWebdavLockDatabase($this->pmssCurrentOwner(), $userHome);
        $this->assertSame(self::LOCKS_SCHEMA, $this->pmssSqliteRun($lockFile, "SELECT sql FROM sqlite_master WHERE name='locks';"));
        $before = file_get_contents($lockFile);

        \pmssEnsureWebdavLockDatabase($this->pmssCurrentOwner(), $userHome);

        $this->assertSame($before, file_get_contents($lockFile));
    }

    public function testNonDatabaseIsPreservedAndCallReturns(): void
    {
        $this->pmssRequireSqlite();
        $dir = $this->pmssMakeTempDir('pmss-webdav-lock-invalid-', 0700);
        $userHome = dirname($this->pmssEnsureDir($dir.'/home/demouser/.lighttpd', 0700));
        $lockFile = $this->pmssWriteFile($userHome.'/.lighttpd/webdav.lock.db', "not a database\n", 0600);
        $before = file_get_contents($lockFile);

        $this->assertSame(null, \pmssEnsureWebdavLockDatabase($this->pmssCurrentOwner(), $userHome));

        $this->assertSame($before, file_get_contents($lockFile));
    }

    public function testHardLinkedLockRemainsEmpty(): void
    {
        $this->pmssRequireSqlite();
        $dir = $this->pmssMakeTempDir('pmss-webdav-lock-hardlink-', 0700);
        $userHome = dirname($this->pmssEnsureDir($dir.'/home/demouser/.lighttpd', 0700));
        $target = $this->pmssWriteFile($dir.'/target', '', 0600);
        $this->assertTrue(link($target, $userHome.'/.lighttpd/webdav.lock.db'));

        \pmssEnsureWebdavLockDatabase($this->pmssCurrentOwner(), $userHome);

        $this->assertSame('', file_get_contents($target));
    }

    public function testExistingLinkedLockLeavesDestinationUntouched(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-webdav-lock-link-', 0700);
        $userHome = dirname($this->pmssEnsureDir($dir.'/home/demouser/.lighttpd', 0700));
        $target = $this->pmssWriteFile($dir.'/target', 'keep');
        $lockFile = $userHome.'/.lighttpd/webdav.lock.db';
        $this->assertTrue(symlink($target, $lockFile));

        \pmssEnsureWebdavLockDatabase('demouser', $userHome);

        $this->assertSame('keep', (string) file_get_contents($target));
        $this->assertTrue(is_link($lockFile));
    }

    public function testFixesLockFilePermissions(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-webdav-lock-perms-', 0700);
        $userHome = $dir.'/home/demouser';

        $lockFile = $this->pmssWriteFile($userHome.'/.lighttpd/webdav.lock.db', '', 0700);
        chmod($lockFile, 0644);

        // The real current account: the permission change must work the same whoever runs the suite.
        \pmssEnsureWebdavLockDatabase($this->pmssCurrentOwner(), $userHome);

        $this->assertEquals(0600, fileperms($lockFile) & 0777, 'expected perms tightened');
    }

    public function testSkipsWhenLighttpdDirMissing(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-webdav-lock-skip-', 0700);
        $userHome = $this->pmssEnsureDir($dir.'/home/demouser', 0700);

        \pmssEnsureWebdavLockDatabase('demouser', $userHome);

        $lockFile = $userHome.'/.lighttpd/webdav.lock.db';
        $this->assertTrue(!file_exists($lockFile), 'expected no lock file when .lighttpd missing');
    }
}
