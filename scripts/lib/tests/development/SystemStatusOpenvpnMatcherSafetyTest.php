<?php
/** Verify scripts/lib/systemStatus.php property capture evidence without host or service probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/TextContainerTestCase.php';
require_once __DIR__.'/../../testing/matcherFixture.php';
require_once __DIR__.'/../../systemStatus.php';

class SystemStatusOpenvpnMatcherSafetyTest extends FunctionObservationTestCase
{
    private const PROPERTIES = ['ActiveState', 'SubState', 'LoadState', 'UnitFileState', 'NRestarts'];
    private const DETAIL = 'openvpn@openvpn inactive (dead), 0 automatic restarts; configured but not running, see journalctl -u openvpn@openvpn';

    public function testSuccessfulMatchesStillRequireTextCaptureRows(): void
    {
        $rows = $this->observe($this->pmssObservationRowsSource(<<<'PHP'
foreach ([null, false, 0, 1, 1.0, '', '12', [], [0 => 'match'], [1 => null],
    [1 => false], [1 => 0], [1 => 1.0], [1 => []], [1 => ['inactive']]] as $captures) {
    $GLOBALS['captureOverride'] = $captures;
    foreach ($properties as $target) $rows[] = [$target, collect($target)];
}
PHP)
        );
        foreach ($rows as [$target, $row]) $this->assertSame($this->unavailable($target), $row, $target);
    }

    public function testMalformedMatchStatusesCannotAuthorizePlausibleCaptures(): void
    {
        $rows = $this->observe($this->pmssObservationRowsSource(<<<'PHP'
foreach ([false, null, true, 0, -1, 2, 1.0, '1', '', [], [1], INF, NAN] as $evidence) {
    foreach ($properties as $target) $rows[] = [$target, collect($target, $evidence)];
}
PHP)
        );
        foreach ($rows as [$target, $row]) $this->assertSame($this->unavailable($target), $row, $target);
    }

    public function testContainersNeverConvertOrConsumeBorrowedStreams(): void
    {
        $this->assertSame([true, true, false, 0, 0, 0], $this->observe(TextContainerTestCase::pmssTextContainerSource('inactive', <<<'PHP'
    foreach ($containers as $value) {
        foreach ([$value, [1 => $value]] as $captures) {
            $GLOBALS['captureOverride'] = $captures;
            foreach ($properties as $target) {
                if (collect($target) !== collect($target, 0)) return false;
            }
        }
        unset($GLOBALS['captureOverride']);
        foreach ($properties as $target) if (collect($target, $value) !== collect($target, 0)) return false;
    }
    return is_resource($stream) && ftell($stream) === 0;
PHP, ['$properties'])
        ));
    }

    public function testNativeSuccessPreservesReportBytesAndZeroRestartCount(): void
    {
        $this->assertSame(array_fill(0, count(self::PROPERTIES), $this->unavailable('LoadState')), $this->observe(<<<'PHP'
echo json_encode(array_map(static function ($target) { return collect($target); }, $properties));
PHP
        ));
        // Empty native captures retain the same per-property fallback as unavailable captures.
        $rows = $this->observe(<<<'PHP'
$GLOBALS['captureOverride'] = [1 => ''];
echo json_encode(array_map(static function ($target) { return collect($target); }, $properties));
PHP
        );
        foreach (self::PROPERTIES as $index => $target) $this->assertSame($this->unavailable($target), $rows[$index]);
    }

    public function testMatcherThrowablesKeepTheirIdentityAtEveryProperty(): void
    {
        $this->assertSame(array_fill(0, 2 * count(self::PROPERTIES), true), $this->observe($this->pmssObservationRowsSource(<<<'PHP'
foreach ([new \RuntimeException('match fault'), new \Error('match fault')] as $fault) foreach ($properties as $target) {
    try { collect($target); $rows[] = false; }
    catch (\Throwable $caught) { $rows[] = $caught === $fault; }
}
PHP)
        ));
    }

    /** Preserve each property's established empty-value consequence and exact warning text. */
    private function unavailable(string $target): ?array
    {
        if ($target === 'ActiveState') return null;
        $detail = self::DETAIL;
        if ($target === 'SubState') $detail = str_replace('(dead)', '(unknown)', $detail);
        if ($target === 'NRestarts') $detail = str_replace(', 0 automatic restarts', '', $detail);
        return ['name' => 'OpenVPN service', 'status' => 'WARN', 'detail' => $detail];
    }

    /** Export the real strict functions beside a matcher shim; all acquisition stays in memory. */
    private function observe(string $script): array
    {
        $setup = 'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'
            .'$properties = '.var_export(self::PROPERTIES, true).';'
            .\pmssTestingMatcherNativeSource(<<<'PHP'
if ($pattern !== '/^'.$GLOBALS['target'].'=(\S*)$/m') return $result;
if (isset($GLOBALS['fault'])) throw $GLOBALS['fault'];
if (array_key_exists('captureOverride', $GLOBALS)) $matches = $GLOBALS['captureOverride'];
return $GLOBALS['evidence'];
PHP
            ).<<<'PHP'
warningsThrow();
function collect($target, $evidence = 1) {
    $GLOBALS['target'] = $target; $GLOBALS['evidence'] = $evidence;
    $commands = [];
    $row = pmssSystemStatusOpenvpnServiceCheck(static function (): bool { return true; },
        static function ($command) use (&$commands): string {
            $commands[] = $command;
            return "LoadState=loaded\nActiveState=inactive\nSubState=dead\nUnitFileState=enabled\nNRestarts=0\n";
        });
    if (count($commands) !== 1) throw new \RuntimeException('unexpected command count');
    return $row;
}
PHP;
        return $this->pmssRunInlinePhpJson($this->pmssObservationFunctionsFixture('OpenvpnMatcherFixture',
            ['pmssSystemStatusOpenvpnServiceCheck', 'pmssStatus', 'pmssFilesystemPathHasNulByte'], $setup, ['warningsThrow'], [], true).$script);
    }
}
