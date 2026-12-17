<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class UpdateAppInstallerContractsTest extends TestCase
{
    /** @return array<string,string> every installer source file under scripts/lib/update/apps, path => source */
    private function installerSources(): array
    {
        $sources = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->pmssRepoPath('scripts/lib/update/apps'), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (substr($file->getFilename(), -4) !== '.php') continue;
            $relative = substr($file->getPathname(), strlen($this->pmssRepoPath('')));
            $sources[$relative] = (string) file_get_contents($file->getPathname());
        }
        $this->assertTrue(count($sources) > 20, 'the installer scan found only '.count($sources).' files');
        return $sources;
    }

    /** Argument texts of every call to $function in $source, split at top-level commas. */
    private function callArguments(string $source, string $function): array
    {
        $tokens = token_get_all($source);
        $calls = [];
        foreach ($tokens as $index => $token) {
            if (!is_array($token) || $token[0] !== T_STRING || $token[1] !== $function) continue;
            $next = $index + 1;
            while (isset($tokens[$next]) && is_array($tokens[$next]) && $tokens[$next][0] === T_WHITESPACE) $next++;
            $previous = $index - 1;
            while ($previous > 0 && is_array($tokens[$previous]) && $tokens[$previous][0] === T_WHITESPACE) $previous--;
            if (($tokens[$next] ?? null) !== '(' || (is_array($tokens[$previous]) && $tokens[$previous][0] === T_FUNCTION)) continue;
            $depth = 0;
            $arguments = [''];
            for ($cursor = $next; $cursor < count($tokens); $cursor++) {
                $text = is_array($tokens[$cursor]) ? $tokens[$cursor][1] : $tokens[$cursor];
                if (in_array($text, ['(', '[', '{'], true)) {
                    if (++$depth === 1) continue;
                } elseif (in_array($text, [')', ']', '}'], true)) {
                    if (--$depth === 0) break;
                } elseif ($text === ',' && $depth === 1) {
                    $arguments[] = '';
                    continue;
                }
                $arguments[count($arguments) - 1] .= $text;
            }
            $calls[] = array_map('trim', $arguments);
        }
        return $calls;
    }

    /** Installer trust boundary: https only, every pinned download carries a SHA-256 pin, no download outside the helpers. */
    public function testInstallersKeepSourceContracts(): void
    {
        $sources = $this->installerSources();
        $pinnedCalls = ['pmssRunPinnedRemoteArchiveStep' => 2, 'pmssPinnedRemoteArtifactTempFileUse' => 2, 'pmssPinnedRemotePortableInstall' => 2, 'pmssInstallPinnedRemoteDebPackage' => 2];
        $problems = [];
        foreach ($sources as $path => $source) {
            $strings = '';
            foreach (token_get_all($source) as $token) {
                if (is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) $strings .= $token[1]."\n";
            }
            if (preg_match('~http://(?!localhost|127\.0\.0\.1)~i', $strings) === 1) $problems[] = $path.': a plain http:// address';
            foreach ($pinnedCalls as $function => $position) {
                foreach ($this->callArguments($source, $function) as $arguments) {
                    // Helper bodies pass their own parameter through; a call site names a pin variable or writes the hash.
                    if (strpos($path, 'remoteBinary') !== false) continue;
                    $pin = $arguments[$position] ?? '';
                    if (preg_match('/sha|checksum|[a-f0-9]{64}/i', $pin) !== 1) $problems[] = $path.': '.$function.' without a SHA-256 argument ('.$pin.')';
                    elseif (preg_match('/[a-f0-9]{64}/i', $source) !== 1 && preg_match('/\$[A-Za-z]*sha[A-Za-z0-9]*\s*=\s*[^;]*\[/i', $source) !== 1) $problems[] = $path.': no SHA-256 pin literal in the installer';
                }
            }
            // Downloads belong to the pinned helpers, never to an installer's own command line.
            if (strpos($path, 'remoteBinary') === false && preg_match('/pmssBuildCommand\(\s*\'(?:wget|curl)\'/', $source) === 1) {
                $problems[] = $path.': downloads outside the pinned helpers';
            }
        }
        $this->assertTrue($problems === [], implode(' | ', $problems));
    }
}
