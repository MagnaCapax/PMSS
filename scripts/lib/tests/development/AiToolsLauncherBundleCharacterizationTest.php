<?php
/** Lock standalone AI launcher assembly, partial-source refusal and provider parity. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../update/apps/aiToolsGemini.php';
require_once __DIR__.'/../../update/apps/aiToolsClaude.php';
require_once __DIR__.'/../../update/apps/templates/pmss-ai-launch.php';

class AiToolsLauncherBundleCharacterizationTest extends TestCase
{
    private const SOURCE = 'scripts/lib/update/apps/templates/pmss-ai-launch.php';
    private const PARTS = ['common', 'codex', 'claude', 'gemini', 'execution'];

    /** A copied source tree lives only in this test's private directory. */
    private function sourceFixture(): string
    {
        $root = $this->pmssMakeTempDir('pmss-ai-bundle-');
        mkdir($root.'/pmssAiLaunch');
        copy($this->pmssRepoPath(self::SOURCE), $root.'/launcher.php');
        foreach (self::PARTS as $part) {
            copy($this->pmssRepoPath(dirname(self::SOURCE).'/pmssAiLaunch/'.$part.'.php'), $root.'/pmssAiLaunch/'.$part.'.php');
        }
        return $root.'/launcher.php';
    }

    public function testArtifactLoadsAloneAndRetainsProviderDecisions(): void
    {
        $content = \pmssAiToolsLauncherRead($this->pmssRepoPath(self::SOURCE));
        $this->assertTrue(is_string($content));
        $path = $this->pmssMakeTempDir('pmss-ai-isolated-').'/launcher.php';
        file_put_contents($path, $content);
        $env = ['HOME' => '/fixture/home'];
        $state = ['uid' => 1000, 'keyFileValid' => true, 'key' => 'fixture-service-key',
            'endpoint' => 'https://credits.example/v1', 'configChoice' => false];
        $expected = [];
        foreach (['Codex', 'Claude', 'Gemini'] as $provider) {
            $function = 'pmssAi'.$provider.'Decision';
            foreach ([[], ['--model=own']] as $args) $expected[] = $function($args, $env, $state);
        }
        $script = '$out = [];'
            .'foreach (["Codex", "Claude", "Gemini"] as $provider) {'
            .'$function = "pmssAi".$provider."Decision"; foreach ([[], ["--model=own"]] as $args)'
            .'$out[] = $function($args, '.var_export($env, true).', '.var_export($state, true).'); }'
            .'echo json_encode(["decisions" => $out, "files" => get_included_files()]);';
        $ran = $this->pmssRunInlinePhpRequireJson($path, $script);
        $this->assertSame($expected, $ran['decisions']);
        // Loaded alone: the artifact pulled in no other file, however the decisions were reached.
        $this->assertSame([realpath($path)], $ran['files']);
    }

    public function testEveryPartParticipatesInConvergenceAndIncompleteSourcesRefuse(): void
    {
        $source = $this->sourceFixture();
        $expected = \pmssAiToolsLauncherRead($source);
        foreach (self::PARTS as $part) {
            $path = dirname($source).'/pmssAiLaunch/'.$part.'.php';
            $original = file_get_contents($path);
            file_put_contents($path, $original."\n// Changed source fixture.\n");
            $this->assertTrue($expected !== \pmssAiToolsLauncherRead($source), $part);
            unlink($path);
            $this->assertSame(false, \pmssAiToolsLauncherRead($source), $part.' missing');
            foreach (['', '<?php', 'not PHP', "<?php\r\n"] as $invalid) {
                file_put_contents($path, $invalid);
                $this->assertSame(false, \pmssAiToolsLauncherRead($source), $part.' malformed');
            }
            file_put_contents($path, $original);
            $this->assertSame($expected, \pmssAiToolsLauncherRead($source));
        }
        $this->assertSame(false, \pmssAiToolsLauncherRead($source.'.missing'));
    }

    public function testExistingSingleSourceFilesKeepTheirBytesAndReadFailures(): void
    {
        $path = $this->pmssMakeTempDir('pmss-ai-source-').'/source.php';
        foreach (['', 'launcher fixture', "<?php\nreturn [];\n"] as $bytes) {
            file_put_contents($path, $bytes);
            $this->assertSame($bytes, \pmssAiToolsLauncherRead($path));
        }
        unlink($path);
        mkdir($path);
        // Native directory-read behavior is intentionally retained for legacy callers.
        $this->assertSame(@file_get_contents($path), \pmssAiToolsLauncherRead($path));
    }

    public function testAllInstallersDetectChangesInsideEveryPart(): void
    {
        $source = $this->sourceFixture();
        $root = dirname($source);
        $launcher = $root.'/installed.php';
        $binary = $root.'/binary';
        $stub = $root.'/stub';
        $defaults = $root.'/defaults';
        file_put_contents($binary, 'fixture binary');
        chmod($binary, 0755);
        file_put_contents($launcher, \pmssAiToolsLauncherRead($source));
        file_put_contents($defaults, \pmssAiToolsGeminiDefaults());
        chmod($launcher, 0644);
        chmod($defaults, 0644);
        foreach (['codex', 'claude', 'gemini'] as $tool) {
            $buildStub = 'pmssAiTools'.ucfirst($tool).'Stub';
            file_put_contents($stub, $buildStub());
            chmod($stub, 0755);
            $needed = static function () use ($tool, $binary, $launcher, $stub, $source, $defaults): bool {
                if ($tool === 'codex') return \pmssAiToolsCodexInstallNeeded($binary, $launcher, $stub, $source, false);
                if ($tool === 'claude') return \pmssAiToolsClaudeInstallNeeded($launcher, $stub, $source, posix_geteuid(), posix_getegid());
                return \pmssAiToolsGeminiInstallNeeded($launcher, $stub, $source, $defaults, posix_geteuid(), posix_getegid());
            };
            $this->assertFalse($needed(), $tool);
            foreach (self::PARTS as $part) {
                $path = $root.'/pmssAiLaunch/'.$part.'.php';
                $original = file_get_contents($path);
                file_put_contents($path, $original."\n// Changed source fixture.\n");
                $this->assertTrue($needed(), $tool.' '.$part);
                file_put_contents($path, $original);
            }
        }
    }
}
