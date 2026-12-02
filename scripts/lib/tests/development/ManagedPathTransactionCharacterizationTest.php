<?php
/** Lock the managed-path facade and backup-before-write bytes, modes and outcomes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update/managedPath.php';

class ManagedPathTransactionCharacterizationTest extends TestCase
{
    public function testFacadeRetainsEveryPublicHelper(): void
    {
        foreach (['pmssManagedPathIsSafe', 'pmssWriteManagedPathFile', 'pmssWriteCompletedVersionMarker',
            'pmssRefreshManagedPathFile', 'pmssInstallManagedPathFile', 'pmssManagedPathBackupCandidate',
            'pmssCreateManagedPathBackup', 'pmssWriteManagedPathFileWithBackup', 'pmssRemoveManagedPathFile'] as $name) {
            $this->assertTrue(function_exists($name), $name);
        }
    }

    public function testBackupPublicationSnapshot(): void
    {
        $root = $this->pmssMakeTempDir('pmss-managed-transaction-');
        $rows = [];
        foreach (['fresh', 'empty', 'binary', 'silent', 'write-failed'] as $case) {
            $path = $root.'/'.$case.'.conf';
            $old = $case === 'empty' ? '' : "before\0\n";
            if ($case !== 'fresh') {
                $this->pmssWriteFile($path, $old);
                chmod($path, 0640);
            }
            $logs = [];
            $result = \pmssWriteManagedPathFileWithBackup($path, $case === 'empty' ? [] : ['after', 'value'],
                'fixture config', $this->pmssMakeArrayLogger($logs), $case !== 'silent', null, null,
                $case === 'write-failed' ? -1 : 0600);
            $backups = glob($path.'.pmss-backup-*') ?: [];
            $this->assertSame($case === 'fresh' ? 0 : 1, count($backups), $case);
            // Replace only the generated timestamp; retain the exact surrounding diagnostic.
            $backup = $backups[0] ?? null;
            $logs = array_map(static function (string $line) use ($path, $backup): string {
                $line = $backup === null ? $line : str_replace($backup, '<backup>', $line);
                return str_replace($path, '<path>', $line);
            }, $logs);
            clearstatcache(true, $path);
            $rows[$case] = [$result, file_get_contents($path), fileperms($path) & 0777,
                $backup === null ? null : file_get_contents($backup),
                $backup === null ? null : fileperms($backup) & 0777, $logs];
        }
        $success = ['[WARN] Wrote updated <path> (backup <backup>)'];
        $this->assertSame([
            'fresh' => [true, "after\nvalue\n", 0600, null, null, []],
            'empty' => [true, "\n", 0600, '', 0640, $success],
            'binary' => [true, "after\nvalue\n", 0600, "before\0\n", 0640, $success],
            'silent' => [true, "after\nvalue\n", 0600, "before\0\n", 0640, []],
            'write-failed' => [false, "before\0\n", 0640, "before\0\n", 0640, ['[WARN] Failed writing updated <path>']],
        ], $rows);
    }
}
