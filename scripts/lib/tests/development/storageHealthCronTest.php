<?php
namespace PMSS\Tests;

class StorageHealthCronTest extends TestCase
{
    public function testStartedCronWrapperAppendsSnapshotsQuietly(): void
    {
        // The entrypoint only asks for effective uid 0, so a user namespace that maps the caller to root runs it unprivileged.
        $prefix = [];
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            $prefix = ['/usr/bin/unshare', '--user', '--map-root-user'];
            if (!is_executable('/usr/bin/unshare') || $this->pmssExecShellCommand($this->pmssBuildArgvCommand(array_merge($prefix, ['true'])))['rc'] !== 0) {
                throw new SkipTest('needs root or unprivileged user namespaces (unshare --user --map-root-user)');
            }
        }

        // /dev/null is readable without opening a real disk; all probes are stubs.
        $bin = $this->pmssMakeLineOutputStub('lsblk', ['null disk 1 Fixture PMSSSERIAL 1T'], 'pmss-storage-cron-bin-');
        $this->pmssWriteExecutableFiles($bin, [
            'smartctl' => "#!/bin/sh\nprintf '%s\\n' 'SMART overall-health self-assessment test result: PASSED'\n",
            'mdadm' => "#!/bin/sh\nexit 1\n",
        ]);
        $jsonPath = $this->pmssMakeTempPath('pmss-storage-cron-', '.jsonl');

        // Start the wrapper itself: requiring it or calling main masks the guard bug.
        foreach ([['--json', $jsonPath], ['--json='.$jsonPath]] as $index => $arguments) {
            $result = $this->pmssExecShellCommand(
                $this->pmssBuildArgvCommand(array_merge($prefix, [PHP_BINARY, $this->pmssRepoPath('scripts/cron/storageHealthSnapshot.php')], $arguments)), ['PATH' => $bin], '2>&1'
            );
            $this->assertSame(0, $result['rc'], $result['output']);
            $this->assertSame('', $result['output'], 'cron must add --quiet and print nothing, got: '.substr($result['output'], 0, 600));
            $this->assertTrue(is_file($jsonPath), 'cron must create the JSONL snapshot');

            $smartEntries = [];
            foreach (file($jsonPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $entry = $this->pmssDecodeJsonArray($line);
                if (($entry['kind'] ?? '') === 'smart') $smartEntries[] = $entry;
            }
            // Repeated invocations append exactly once and preserve the parsed probe.
            $this->assertSame($index + 1, count($smartEntries));
            $this->assertSame('/dev/null', $smartEntries[$index]['device']);
            $this->assertSame('PASSED', $smartEntries[$index]['metrics']['health']);
        }
    }

    public function testCronAndLogrotatePoliciesCoverStorageHealthSnapshots(): void
    {
        // The schedule is shipped config; the log rotation stanza is checked where the rotation policy is run (PmssLogrotatePolicyTest).
        $this->pmssAssertRepoFileMatches('etc/seedbox/config/root.cron',
            '~^0 6,18 \* \* \*\s+root\s+/scripts/cron/storageHealthSnapshot\.php >> /var/log/pmss/storageHealthSnapshot\.log 2>&1$~m',
            'root.cron should schedule storageHealthSnapshot.php twice daily');
    }
}
