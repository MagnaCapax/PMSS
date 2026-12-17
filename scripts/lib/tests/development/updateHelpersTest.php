<?php
namespace PMSS\Tests;

// Tests for functions in scripts/lib/update.php that are safe to exercise without root
require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../common/updateBootstrapShim.php';
require_once dirname(__DIR__, 2).'/motd/Generator.php';

class UpdateHelpersTest extends TestCase
{
    // Note: pmssJsonLogPath() caches the first observed value process-wide; avoid asserting dynamic changes here.

    public function testLoadRepoTemplateWithoutCustomLoggerStillUsesLogMessageFallback(): void
    {
        $configDir = $this->pmssMakeTempDir('pmss-update-logger-', 0700);

        $output = trim($this->pmssRunInlinePhp('function logMessage(string $message, array $context = array()): void { echo $message; } '
            .'putenv('.var_export('PMSS_CONFIG_DIR='.$configDir, true).'); '
            .'require '.var_export(dirname(__DIR__, 2).'/update/apt.php', true).'; '
            .'pmssLoadRepoTemplate("this-code-name-does-not-exist");', $this->pmssTestModeEnv()));

        $this->assertStringContainsString('Repository template missing:', $output);
    }

    public function testLoadRepoTemplateMissingLogsAndReturnsEmpty(): void
    {
        $logs = [];
        $data = \pmssLoadRepoTemplate('this-code-name-does-not-exist', $this->pmssMakeArrayLogger($logs));
        $this->assertEquals('', $data);
        $this->pmssAssertMessagesContain($logs, 'Repository template missing:');
    }

    public function testSafeWriteSourcesEmptyContentSkips(): void
    {
        $logs = [];
        $ok = \pmssSafeWriteSources('', 'UnitTest', $this->pmssMakeArrayLogger($logs));
        $this->assertTrue($ok === false);
        $this->pmssAssertMessagesContain($logs, 'Empty repository content');
    }

    public function testUpdateAptSourcesDebian9UnsupportedLogs(): void
    {
        $logs = [];
        \pmssUpdateAptSources('debian', 9, 'dead', $this->pmssDebianRepoTemplates(), $this->pmssMakeArrayLogger($logs));
        $this->pmssAssertMessagesContain($logs, 'Unsupported Debian version: 9');
    }

    public function testUpdateAptSourcesAlreadyCorrectNoChange(): void
    {
        // When current hash equals template hash, function should only log "already correct"
        $content = "deb https://example invalid\n";
        $hash = sha1($content);
        $logs = [];
        \pmssUpdateAptSources('debian', 12, $hash, $this->pmssDebianRepoTemplates([
            'bookworm' => $content,
        ]), $this->pmssMakeArrayLogger($logs));
        $this->pmssAssertMessagesContain($logs, 'already correct');
        // Important: No destructive call path is taken here
    }

    public function testUpdateAptSourcesTemplateMissing(): void
    {
        $logs = [];
        \pmssUpdateAptSources('debian', 11, 'hash', $this->pmssDebianRepoTemplates(), $this->pmssMakeArrayLogger($logs));
        $this->pmssAssertMessagesContain($logs, 'Bullseye template missing');
    }

    public function testUpdateAptSourcesDebian13AlreadyCorrect(): void
    {
        $content = "deb https://example-trixie invalid\n";
        $hash = sha1($content);
        $logs = [];
        \pmssUpdateAptSources('debian', 13, $hash, $this->pmssDebianRepoTemplates([
            'trixie' => $content,
        ]), $this->pmssMakeArrayLogger($logs));
        $this->pmssAssertMessagesContain($logs, 'Trixie');
    }

    public function testGetPmssVersionUnknownWhenMissing(): void
    {
        // A non-existent file should yield 'unknown'
        $this->assertEquals('unknown', \getPmssVersion('/this/file/does/not/exist'));
    }

    public function testGetPmssVersionFromCustomFile(): void
    {
        $f = $this->pmssWriteFile($this->pmssMakeTempFile('pmss'), "git/main:2024-01-01\n");
        $this->assertEquals('git/main:2024-01-01', \getPmssVersion($f));
    }

    public function testMotdGeneratorNoTemplateSafe(): void
    {
        // When the template is missing, the generator returns early and writes no MOTD (paths are private, never this host's /etc/motd).
        $dir = $this->pmssMakeTempDir('pmss-motd-', 0700);
        $this->pmssWithEnv(['PMSS_MOTD_TEMPLATE_PATH' => $dir.'/template.motd', 'PMSS_MOTD_OUTPUT_PATH' => $dir.'/motd'], function (): void {
            \Motd::motdGenerate();
        });
        $this->assertSame(['.', '..'], scandir($dir), 'Motd::motdGenerate() should write nothing without a template');
    }
}
