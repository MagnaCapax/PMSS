<?php
/** Lock managed-file convergence results, diagnostics and I/O order without host writes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class ManagedPathRefreshCharacterizationTest extends TestCase
{
    public function testRefreshAndInstallOutcomeMatrix(): void
    {
        $script = \PMSS\Testing\ProcessFixture\source('ManagedRefreshFixture', ['observe', 'operationObserve']).<<<'PHP'
function record($event, $result) { return observe($event, $result, $event[0]); }
function pmssReadRegularFileContents($path) { return record(['read', $path], $GLOBALS['existing']); }
function pmssDirEnsureExists($path, $mode) { return record(['ensure', $path, $mode], $GLOBALS['case'] !== 'mkdir-failed'); }
function is_dir($path) { return record(['directory', $path], $GLOBALS['case'] !== 'unsafe-directory'); }
function is_link($path) { return record(['link', $path], $GLOBALS['case'] === 'symlink-parent'); }
function pmssUserFilePathIsSafe($path) { return record(['safe', $path], !in_array($GLOBALS['case'], ['unsafe-target', 'identical-unsafe'], true)); }
function pmssAtomicWriteFile($path, $bytes, $mode) { return record(['atomic', $path, $bytes, $mode], $GLOBALS['case'] !== 'write-failed'); }
function pmssWriteManagedFile($path, $bytes, $owner, $group, $mode) { return record(['owned', $path, $bytes, $owner, $group, $mode], true); }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/update/managedPath.php', 'ManagedRefreshFixture',
            ['managedPathWrite.php', 'managedPathRefresh.php']);
        $script .= <<<'PHP'
$rows = [];
$bytes = "value\0\n";
$options = ['skipMessage' => 'same', 'successMessage' => 'changed'];
foreach (['missing', 'changed', 'identical', 'empty', 'mkdir-failed', 'unsafe-directory', 'symlink-parent',
    'unsafe-target', 'write-failed', 'owned', 'null-options', 'quiet', 'install', 'install-identical',
    'install-override', 'identical-unsafe', 'identical-log-error', 'read-error', 'ensure-error', 'atomic-error', 'log-error'] as $case) {
    $GLOBALS['case'] = $case;
    $GLOBALS['existing'] = in_array($case, ['identical', 'install-identical', 'identical-unsafe', 'identical-log-error'], true) ? $bytes : ($case === 'missing' ? null : 'old');
    $GLOBALS['fault'] = $case === 'identical-log-error' ? 'log' : (substr($case, -6) === '-error' ? substr($case, 0, -6) : '');
    $GLOBALS['error'] = new \RuntimeException('fixture');
    $GLOBALS['faults'] = [$GLOBALS['fault'] => $GLOBALS['error']];
    $current = $options;
    if ($case === 'owned') $current += ['owner' => 123, 'group' => 456, 'mode' => '384', 'directoryMode' => '448'];
    if ($case === 'null-options') $current += ['owner' => null, 'group' => null, 'mode' => null, 'directoryMode' => null];
    if ($case === 'quiet') $current = ['successMessage' => ''];
    if ($case === 'empty') $GLOBALS['existing'] = $bytes = '';
    $logger = static function ($line) { record(['log', $line], null); };
    $ready = true;
    $install = strpos($case, 'install') === 0;
    if ($install) $current = $case === 'install-override' ? ['successMessage' => 'custom', 'mode' => 0600] : [];
    [[$value, $caught], $events] = operationObserve('pmssTestingOperationCapture',
        [__NAMESPACE__.'\\'.($install ? 'pmssInstallManagedPathFile' : 'pmssRefreshManagedPathFile'),
            ['/fixture/config', $bytes, 'fixture', $logger, $current, &$ready]]);
    $rows[$case] = [$value, $ready, $caught === null ? null : $caught === $GLOBALS['error'], $events];
    $bytes = "value\0\n";
}
echo json_encode($rows);
PHP;
        $rows = $this->pmssRunInlinePhpJson($script);
        $bytes = "value\0\n";
        $read = [['read', '/fixture/config']];
        $ensure = ['ensure', '/fixture', 0755];
        $safe = [['directory', '/fixture'], ['link', '/fixture'], ['safe', '/fixture/config']];
        $atomic = ['atomic', '/fixture/config', $bytes, 0644];
        $write = array_merge($read, [$ensure], $safe, [$atomic]);
        $changed = array_merge($write, [['log', 'changed']]);
        $expected = [
            'missing' => [true, true, null, $changed],
            'changed' => [true, true, null, $changed],
            'identical' => [false, true, null, array_merge($read, $safe, [['log', 'same']])],
            'empty' => [false, true, null, array_merge($read, $safe, [['log', 'same']])],
            'mkdir-failed' => [false, false, null, array_merge($read, [$ensure, ['log', '[WARN] Unable to create fixture directory: /fixture']])],
            'unsafe-directory' => [false, false, null, array_merge($read, [$ensure, $safe[0], ['log', '[WARN] Unsafe fixture directory: /fixture']])],
            'symlink-parent' => [false, false, null, array_merge($read, [$ensure], array_slice($safe, 0, 2), [['log', '[WARN] Unsafe fixture directory: /fixture']])],
            'unsafe-target' => [false, false, null, array_merge($read, [$ensure], $safe, [['log', '[WARN] Unsafe fixture target: /fixture/config']])],
            'write-failed' => [false, false, null, array_merge($write, [['log', '[WARN] Unable to write fixture at /fixture/config']])],
            'owned' => [true, true, null, array_merge($read, [['ensure', '/fixture', 0700]], $safe,
                [['owned', '/fixture/config', $bytes, '123', '456', 0600], ['log', 'changed']])],
            'null-options' => [true, true, null, $changed],
            'quiet' => [true, true, null, $write],
            'install' => [true, true, null, array_merge($write, [['log', 'Installed fixture at /fixture/config']])],
            'install-identical' => [false, true, null, array_merge($read, $safe, [['log', '[SKIP] fixture already present and up to date']])],
            'install-override' => [true, true, null, array_merge($read, [$ensure], $safe,
                [['atomic', '/fixture/config', $bytes, 0600], ['log', 'custom']])],
            'identical-unsafe' => [false, false, null, array_merge($read, $safe, [['log', '[WARN] Unsafe fixture target: /fixture/config']])],
            'identical-log-error' => [null, false, true, array_merge($read, $safe, [['log', 'same']])],
            'read-error' => [null, false, true, $read],
            'ensure-error' => [null, false, true, array_merge($read, [$ensure])],
            'atomic-error' => [null, false, true, $write],
            'log-error' => [null, false, true, $changed],
        ];
        $this->assertSame($expected, $rows);
    }
}
