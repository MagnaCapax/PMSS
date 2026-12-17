<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/accountPathRatchet/repository.php';

/** Keep account-path operations on the established user or managed-file paths. */
final class AccountPathOperationStaticTest extends TestCase
{
    /**
     * ADRs 0092/0121: pmssAccountPathRun() drops to account authority; pmssWriteUserFile(),
     * pmssReplaceAccountFile() and pmssRootStageFileWrite() publish through managed boundaries.
     * pmssInodeSafeRewriteRegularFile() uses lstat/fstat identity; immutableClear.pl uses O_NOFOLLOW.
     */
    public function testNewRootAccountPathOperationsHaveNoUnreviewedOccurrences(): void
    {
        $root = dirname(__DIR__, 4);
        $baseline = AccountPathRatchet\baseline((string) file_get_contents(__DIR__.'/accountPathOperations.baseline.tsv'));
        $findings = AccountPathRatchet\repositoryFindings($root);
        $new = AccountPathRatchet\unreviewed($findings, $baseline);
        $locations = array_map(static function (array $finding): string {
            return $finding['file'].':'.$finding['line'].' '.$finding['function'].' '.$finding['operation'];
        }, $new);
        $this->assertSame([], $new, "New root-run account-path operations need a safe helper:\n".implode("\n", $locations));
    }

    /**
     * The scan above reads PHP calls. This rule covers what it does not: a shell file that works on an account path as root, and
     * PHP that includes a file from an account's home, which would run the account's code as root. Neither has an exception.
     */
    public function testShellFilesAndAccountHomeIncludesUseManagedBoundaries(): void
    {
        $offenders = [];
        foreach (['scripts/cron', 'scripts/lib', 'scripts/util'] as $directory) {
            foreach ($this->pmssRepoFiles($directory, '/\.(?:php|sh)$/') as $path => $entry) {
                if (preg_match('~/(?:tests|testing|devristo|vendor)/~', $path)) continue;
                foreach ($this->scanFile($entry->getPathname()) as $line => $operation) $offenders[] = $path.':'.$line.' '.$operation;
            }
        }
        $this->assertSame([], $offenders, "Account path operations need a managed boundary:\n".implode("\n", $offenders));
    }

    /** The rule finds both kinds in a file and leaves comments, managed calls and paths outside an account alone. */
    public function testShellAndIncludeRuleFindsWhatItIsFor(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-account-path-rule-');
        $shell = $this->pmssWriteFile($dir.'/fixture.sh', "#!/bin/sh\n# chown root /home/\$user/commented\nchown root:root /home/\$user/file\nchown root /etc/fixture\n");
        $php = $this->pmssWriteFile($dir.'/fixture.php', "<?php\n// include \$home.'/commented.php';\ninclude \$home.'/extra.php';\nrequire_once __DIR__.'/own.php';\n");
        $this->assertSame([3 => 'chown root:root /home/$user/file'], $this->scanFile($shell));
        $this->assertSame([3 => "include \$home.'/extra.php';"], $this->scanFile($php));
    }

    public function testDetectorRecognizesDirectOperationsAndManagedPaths(): void
    {
        $cases = [
            "chown('/home/'.\$user.'/file', 'root');" => true,
            "file_put_contents(\$homeDir.'/file', 'value');" => true,
            "exec('lighttpd -t -f '.\$home.'/config');" => true,
            "exec(pmssBuildUserShellCommand(\$user, 'lighttpd -t -f '.\$home.'/config'));" => false,
            "pmssWriteUserFile(\$homeDir.'/file', 'value', \$user, 0640);" => false,
            "pmssAccountPathRun(\$user, \$homeDir, [\$homeDir.'/bin'], 'mkdir -- '.escapeshellarg(\$homeDir.'/bin'));" => false,
            "include \$home.'/extra.php';" => true,
            "chown root:root /home/\$user/file" => true,
            "runStep('mode', 'find /home/\$user -not -type l -exec chmod 750 {} +');" => false,
        ];
        foreach ($cases as $source => $expected) {
            $this->assertSame($expected, $this->operationOnLine($source), $source);
        }
    }

    /** @return array<int,string> */
    private function scanFile(string $path): array
    {
        $source = (string) file_get_contents($path);
        $shell = substr($path, -4) !== '.php';
        if (!$shell) {
            // Drop comments while retaining line numbers for the failure report.
            $result = '';
            foreach (token_get_all($source) as $token) {
                if (!is_array($token)) {
                    $result .= $token;
                } elseif ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    $result .= str_repeat("\n", substr_count($token[1], "\n"));
                } else {
                    $result .= $token[1];
                }
            }
            $source = $result;
        }
        $findings = [];
        foreach (explode("\n", $source) as $index => $line) {
            if (preg_match('/^\s*(?:#|\/\/)/', $line)) continue;
            if ($shell ? $this->operationOnLine($line) : $this->includesAccountFile($line)) {
                $findings[$index + 1] = trim($line);
            }
        }
        return $findings;
    }

    private function operationOnLine(string $line): bool
    {
        if (preg_match('/pmss(?:AccountPathRun|BuildUser(?:Service)?ShellCommand|WriteUserFile|ReplaceUserFile)/', $line)) return false;
        if (preg_match('/\bfind\b.*-not -type l.*(?:-exec chown -h|-exec chmod)/', $line)
            || preg_match('/\bfind\b.*-type f -links 1.*-exec (?:chmod|chown -h)/', $line)) return false;
        if (preg_match('/\b(?:chown|chmod|chgrp|cp|mv|rm|touch|mkdir|lighttpd)\s+/', $line)
            && $this->hasAccountPath($line)
            && !preg_match('/\b(?:runStep|runProvisionStep|runUserStep|pmssRun)\s*\(/', $line)) return true;
        if (preg_match('/\b(?:runStep|runProvisionStep|runUserStep|pmssRun)\s*\(/', $line)
            && preg_match('/\b(?:chown|chmod|chgrp|cp|mv|rm|find|lighttpd)\b/', $line)
            && $this->hasAccountPath($line)) return true;
        if ($this->includesAccountFile($line)) return true;
        if (!preg_match('/\b(chown|chmod|chgrp|file_put_contents|fopen|copy|rename|unlink|touch|mkdir|exec|shell_exec|system|popen|proc_open|passthru)\s*\(([^;]*)/', $line, $call)) return false;
        $firstArg = explode(',', $call[2], 2)[0];
        return $this->hasAccountPath($firstArg)
            || (in_array($call[1], ['exec', 'shell_exec', 'system', 'popen', 'proc_open', 'passthru'], true)
                && preg_match('/\$(?:user|username|thisUser)\b/', $firstArg) === 1);
    }

    private function includesAccountFile(string $line): bool
    {
        return preg_match('/(?<!\$)\b(?:include|require)(?:_once)?\s+([^;]+);/', $line, $included) === 1 && $this->hasAccountPath($included[1]);
    }

    private function hasAccountPath(string $text): bool
    {
        return preg_match('~(?:/home/|\$home(?:Dir)?\b|\$userHome\b)~', $text) === 1;
    }
}
