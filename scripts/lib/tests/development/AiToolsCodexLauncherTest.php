<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/AiToolsLauncherTestCase.php';

class AiToolsCodexLauncherTest extends AiToolsLauncherTestCase
{
    protected const TOOL = 'codex';

    public function testPrecedenceTable(): void
    {
        $env = ['HOME' => '/tmp/pmss-test-home'];
        $state = $this->launcherState(['authExists' => false]);
        $cases = array_merge($this->launcherPassthroughCases(), [
            'key symlink' => [[], ['keyFileValid' => false], []],
            'key nonregular' => [[], ['keyFileValid' => false], []],
            'key other owner' => [[], ['keyFileValid' => false], []],
            'key whitespace' => [[], ['key' => 'with space'], []],
            'endpoint http' => [[], ['endpoint' => 'http://virsilipas.mcx.fi/v1'], []],
            'endpoint query' => [[], ['endpoint' => 'https://virsilipas.mcx.fi/v1?key=x'], []],
            'endpoint quote' => [[], ['endpoint' => 'https://bad".example/v1'], []],
            'auth' => [[], ['authExists' => true], []],
            'own key' => [['OPENAI_API_KEY' => 'own'], [], []],
            'own key zero' => [['OPENAI_API_KEY' => '0'], [], []],
            'own base' => [['OPENAI_BASE_URL' => 'https://own.example'], [], []],
            'cli provider' => [[], [], ['-c', 'model_provider="own"']],
            'cli provider table' => [[], [], ['--config', 'model_providers.own={}']],
            'cli model' => [[], [], ['--config=model = "own"']],
            'cli profile' => [[], [], ['-p', 'own']],
            'cli long profile' => [[], [], ['--profile=own']],
            'cli oss' => [[], [], ['--oss']],
            'cli model short' => [[], [], ['-m', 'own']],
            'cli model long' => [[], [], ['--model=own']],
            'login' => [[], [], ['login']],
            'logout' => [[], [], ['logout']],
            'completion' => [[], [], ['completion']],
            'help' => [[], [], ['help']],
        ]);
        $this->assertLauncherPassthroughCases($cases, $state, $env);
        $result = \pmssAiCodexDecision(['exec', 'hello'], $env, $state);
        $this->assertTrue($result['notice']);
        $this->assertSame('private-test-key', $result['env']['VIRSILIPAS_API_KEY']);
        $this->assertStringNotContainsString('private-test-key', implode(' ', $result['argv']));
        $this->assertStringContainsString('wire_api="chat"', implode(' ', $result['argv']));
        $this->assertSame(['exec', 'hello'], array_slice($result['argv'], -2));
    }

    public function testConfigOnlyTopLevelChoicesWin(): void
    {
        $this->assertFalse(\pmssAiCodexHasTopLevelChoice("# model=other\n[profiles.x]\nmodel=other\n"));
        $this->assertTrue(\pmssAiCodexHasTopLevelChoice("# comment\n model_provider = 'own'\n[profiles.x]\n"));
        $this->assertTrue(\pmssAiCodexHasTopLevelChoice("profile='own'\n"));
        $this->assertTrue(\pmssAiCodexHasTopLevelChoice("model = 'own'\n"));
    }

    public function testKeyFileStateChecksAndNoHomeWrite(): void
    {
        $env = ['HOME' => $this->tempDir];
        $keyFile = $this->tempDir.'/.virsilipasKey';
        $this->assertFalse(\pmssAiCodexState($env)['keyFileValid']);
        symlink($this->tempDir.'/missing', $keyFile);
        $this->assertFalse(\pmssAiCodexState($env)['keyFileValid']);
        unlink($keyFile);
        mkdir($keyFile);
        $this->assertFalse(\pmssAiCodexState($env)['keyFileValid']);
        rmdir($keyFile);
        $this->pmssWriteFile($keyFile, "endpoint=https://virsilipas.mcx.fi/v1\nkey=private-test-key\n");
        chmod($keyFile, 0600);
        $this->assertTrue(\pmssAiCodexState($env)['keyFileValid']);
        $this->pmssWriteFile($this->tempDir.'/.codex/auth.json', '{}', 0777);
        $this->assertTrue(\pmssAiCodexState($env)['authExists']);
        // The key file counts only when the launching account owns it: run the check as uid 4242 with the file owned by 4242, then by 4243.
        $owners = $this->pmssRunInlinePhpJson('namespace AiKeyOwnerFixture; function posix_geteuid() { return 4242; } function fileowner($file) { return $GLOBALS["owner"]; }'
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/update/apps/templates/pmssAiLaunch/common.php', 'AiKeyOwnerFixture')
            .'$rows = []; foreach ([4242, 4243] as $GLOBALS["owner"]) $rows[] = pmssAiAccountKeyState(["HOME" => '.var_export($this->tempDir, true).'])["keyFileValid"]; echo json_encode($rows);');
        $this->assertSame([true, false], $owners, 'a key file owned by another account is not used');
    }

    public function testOldLayoutConvergesAndStubContent(): void
    {
        $binary = $this->tempDir.'/codex-rust-v0.93.0';
        $launcher = $this->tempDir.'/pmss-ai-launch.php';
        $stub = $this->tempDir.'/codex';
        $source = __DIR__.'/../../update/apps/templates/pmss-ai-launch.php';
        $this->pmssWriteFile($stub, 'old binary');
        $this->assertTrue(\pmssAiToolsCodexInstallNeeded($binary, $launcher, $stub, $source, false));
        $this->pmssWriteExecutableFile($binary, 'pinned binary fixture');
        $uid = posix_geteuid();
        $gid = posix_getegid();
        $this->assertTrue(\pmssAiToolsCodexAtomicWrite($launcher,
            \pmssAiToolsLauncherRead($source), 0644, $uid, $gid));
        $this->assertTrue(\pmssAiToolsCodexAtomicWrite($stub, \pmssAiToolsCodexStub(), 0755, $uid, $gid));
        $expectedStub = "#!/bin/sh\nif [ -x /usr/bin/php ] && [ -r /opt/pmss/ai-tools/pmss-ai-launch.php ]; then\n"
            ."    exec /usr/bin/php /opt/pmss/ai-tools/pmss-ai-launch.php codex \"\$@\"\n"
            ."fi\nexec /opt/pmss/ai-tools/codex/codex-".\PMSS_AI_CODEX_TAG." \"\$@\"\n";
        $this->assertSame($expectedStub, file_get_contents($stub));
        $this->assertSame(0644, fileperms($launcher) & 0777);
        $this->assertSame(0755, fileperms($stub) & 0777);
        $this->assertSame(0755, fileperms($binary) & 0777);
        $this->assertSame($uid, fileowner($launcher));
        $this->assertSame($uid, fileowner($binary));
        $this->assertSame($gid, filegroup($stub));
        $this->assertInstalledAsRootWithMode0755();
        $this->assertFalse(\pmssAiToolsCodexInstallNeeded($binary, $launcher, $stub, $source, false));
        $this->assertTrue(\pmssAiToolsCodexInstallNeeded($binary, $launcher, $stub, $source, true));
        $this->pmssWriteFile($launcher, 'stale');
        $this->assertTrue(\pmssAiToolsCodexInstallNeeded($binary, $launcher, $stub, $source, false));
    }

    public function testPinnedTagHasVerifiedChatSupport(): void
    {
        $this->assertTrue(in_array(\PMSS_AI_CODEX_TAG, \PMSS_AI_CODEX_CHAT_TAGS, true));
    }

    public function testStubFallsBackToPinnedBinary(): void
    {
        $this->assertStringContainsString(
            'exec /opt/pmss/ai-tools/codex/codex-'.\PMSS_AI_CODEX_TAG.' "$@"',
            \pmssAiToolsCodexStub()
        );
    }

    /** The installer runs as root and installs the binary root-owned and read-only for everyone else; the commands are recorded, not run. */
    private function assertInstalledAsRootWithMode0755(): void
    {
        $stubs = <<<'PHP'
$GLOBALS['steps'] = [];
function pmssAiToolsCodexInstallNeeded() { return true; }
function runStep($label, $command) { $GLOBALS['steps'][$label] = $command; return 0; }
function pmssPinnedRemoteArtifactTempFileUse($label, $url, $hash, $use) { return $use('/fixture/archive.tar.gz'); }
function pmssCreatePrivateTempDir($prefix) { return '/fixture/download'; }
function tempnam($directory, $prefix) { return $directory.'/.pmss-codex-fixture'; }
function rename($from, $to) { return true; }
function pmssAiToolsFilesPublish() {}
function php_uname($mode) { return '6.1'; }
function unlink($path) { return true; }
function rmdir($path) { return true; }
PHP;
        $script = 'namespace CodexInstallFixture; require_once '.var_export($this->pmssRepoPath('scripts/lib/update/apps/aiToolsCodex.php'), true).'; require_once '.var_export($this->pmssRepoPath('scripts/lib/runtime/commandShell.php'), true).';'
            .$stubs.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/update/apps/aiTools/codexInstall.php', 'CodexInstallFixture')
            .'pmssAiToolsCodexInstall(true, false, true, function ($message) {}); echo json_encode($GLOBALS["steps"]);';
        $run = $this->pmssExecInlinePhp($script);
        $this->assertSame(0, $run['rc'], $run['output']);
        $steps = $this->pmssDecodeJsonArray($run['output']);
        $this->assertSame(1, preg_match("/^'?install'? '-o' 'root' '-g' 'root' '-m' '0755' '[^']+' '[^']+'\$/", $steps['Installing Codex CLI binary'] ?? ''), implode("\n", $steps));
    }
}
