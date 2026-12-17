<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../user/virsilipasKey.php';

class SetVirsilipasKeyTest extends TestCase
{
    private const KEY = 'vsk-abcdefghijklmnop0123';
    private const NEW_KEY = 'vsk-qrstuvwxyzABCDEF4567';

    public function testKeyShape(): void
    {
        $this->assertTrue(\pmssVirsilipasKeyIsValid(self::KEY));
        foreach (['', 'vsk-short', 'sk-abcdefghijklmnop0123', self::KEY."\n", self::KEY.' x', self::KEY.';id',
            'vsk-'.str_repeat('a', 129)] as $bad) {
            $this->assertFalse(\pmssVirsilipasKeyIsValid($bad), json_encode($bad));
        }
    }

    public function testCreateWritesOwnerOnlyFileAndRepeatIsEqual(): void
    {
        $home = $this->pmssMakeTempDir('pmss-vkey-', 0700);
        $this->assertSame('written', \pmssVirsilipasKeyApply($home, self::KEY, true));
        $path = $home.'/.virsilipasKey';
        $this->assertSame("endpoint=https://virsilipas.mcx.fi/v1\nkey=".self::KEY."\n", file_get_contents($path));
        $this->assertSame(0600, fileperms($path) & 0777);
        $this->assertSame('equal', \pmssVirsilipasKeyApply($home, self::KEY, true));
        $this->assertSame([], glob($home.'/.virsilipasKey.*') ?: [], 'no temp file left behind');
    }

    public function testUpdateOnlyNeverCreatesButReplacesOurs(): void
    {
        $home = $this->pmssMakeTempDir('pmss-vkey-', 0700);
        $this->assertSame('no-file', \pmssVirsilipasKeyApply($home, self::KEY, false));
        $this->assertFalse(file_exists($home.'/.virsilipasKey'), 'a deleted file stays deleted');
        \pmssVirsilipasKeyApply($home, self::KEY, true);
        $this->assertSame('written', \pmssVirsilipasKeyApply($home, self::NEW_KEY, false));
        $this->assertStringContainsString('key='.self::NEW_KEY."\n", file_get_contents($home.'/.virsilipasKey'));
    }

    public function testCustomerOwnEndpointIsKept(): void
    {
        $home = $this->pmssMakeTempDir('pmss-vkey-', 0700);
        $own = "endpoint=https://example.org/v1\nkey=sk-their-own\n";
        file_put_contents($home.'/.virsilipasKey', $own);
        foreach ([true, false] as $create) {
            $this->assertSame('kept-own-endpoint', \pmssVirsilipasKeyApply($home, self::KEY, $create));
        }
        $this->assertSame($own, file_get_contents($home.'/.virsilipasKey'));
    }

    public function testHandMadeFileOfOursIsReplaced(): void
    {
        $home = $this->pmssMakeTempDir('pmss-vkey-', 0700);
        file_put_contents($home.'/.virsilipasKey', 'key='.self::KEY."\r\n");
        $this->assertSame('written', \pmssVirsilipasKeyApply($home, self::NEW_KEY, false));
        file_put_contents($home.'/.virsilipasKey', "endpoint=https://virsilipas.mcx.fi/v1/\nkey=".self::KEY."\n");
        $this->assertSame('written', \pmssVirsilipasKeyApply($home, self::NEW_KEY, false));
    }

    public function testSymlinkAndDirectoryAreLeftAlone(): void
    {
        $home = $this->pmssMakeTempDir('pmss-vkey-', 0700);
        $target = $home.'/target';
        file_put_contents($target, 'untouched');
        symlink($target, $home.'/.virsilipasKey');
        $this->assertSame('symlink', \pmssVirsilipasKeyApply($home, self::KEY, true));
        $this->assertSame('untouched', file_get_contents($target));
        unlink($home.'/.virsilipasKey');
        mkdir($home.'/.virsilipasKey');
        $this->assertSame('not-regular', \pmssVirsilipasKeyApply($home, self::KEY, true));
    }

    public function testCliNeverPrintsTheKey(): void
    {
        $script = __DIR__.'/../../../util/setVirsilipasKey.php';
        $root = function_exists('posix_geteuid') && posix_geteuid() === 0;
        $this->assertFalse(function_exists('posix_getpwnam') && posix_getpwnam('fixtur01') !== false, 'the fixture account must not exist');
        // The write itself needs root and a real account, so the reachable paths are run: every one reports a result word, never the key.
        $cases = [
            [['--create', 'fixtur01', self::KEY], $root ? 'no-user' : 'not-root', $root ? 3 : 6],
            [['--update-only', 'fixtur01', self::KEY], $root ? 'no-user' : 'not-root', $root ? 3 : 6],
            [['--create', 'fixtur01', 'vsk-short'], 'invalid-key', 4],
            [['--create', 'fixtur01', self::KEY.';id'], 'invalid-key', 4],
            [['--create', 'Fixtur 01', self::KEY], 'invalid-user', 2],
        ];
        foreach ($cases as [$arguments, $word, $exit]) {
            $result = $this->pmssExecArgvCommand(array_merge([PHP_BINARY, $script, '--jsonl'], $arguments));
            $this->assertSame($exit, $result['rc'], $word);
            $this->assertSame($word, (json_decode(trim($result['output']), true) ?: [])['result'] ?? null);
            $this->assertStringNotContainsString(substr((string) end($arguments), 0, 12), $result['output'], $word);
        }
        $this->assertSame(1, $this->pmssExecArgvCommand([PHP_BINARY, $script, '--jsonl', '--create'])['rc']);
    }
}
