<?php
/** Verify managed backup stream ownership, retirement and original-fault preservation. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/outputFixture.php';

class ManagedPathBackupStreamSafetyTest extends InputObservationTestCase
{
    public function testInvalidAndRetiredStreamsCannotAuthorizeBackupOrReplacement(): void
    {
        $backup = '/fixture/managed.conf.pmss-backup-stamp';
        $openWarning = '[WARN] Unable to open fixture config for backup at /fixture/managed.conf';
        $copyWarning = '[WARN] Unable to create fixture config backup at '.$backup;
        $trace = ['open-source', 'match', 'open-target', 'stat', 'copy', 'close-target', 'close-source', 'chmod'];
        $scenarios = [['success', null, $trace, [], "before\n"]];
        foreach (['source', 'target'] as $role) {
            foreach (['null', 'false', 'true', 'zero', 'number', 'empty', 'text', 'array', 'object', 'context', 'closed'] as $kind) {
                $events = $role === 'source' ? ['open-source'] : ['open-source', 'match', 'open-target', 'close-source'];
                $scenarios[] = [$role.'-'.$kind, null, $events, [$role === 'source' ? $openWarning : $copyWarning], null];
            }
        }
        // Retirement must skip later I/O and closes while still retiring an exclusively acquired copy.
        foreach (['match-source', 'open-target-source', 'stat-source', 'stat-target', 'copy-source', 'copy-target', 'close-target-source'] as $retire) {
            [$phase, $role] = [substr($retire, 0, strrpos($retire, '-')), substr($retire, strrpos($retire, '-') + 1)];
            $events = array_slice($trace, 0, array_search($phase, $trace, true) + 1);
            $events[] = 'retire-'.$role;
            if ($phase !== 'match') {
                if ($role !== 'target' && $phase !== 'close-target') $events[] = 'close-target';
                if ($role !== 'source') $events[] = 'close-source';
                $events[] = 'unlink';
            }
            foreach ([null, \RuntimeException::class, \Error::class] as $fault) {
                // An open that throws never transfers its handle; cover retirement there without a throw.
                if ($phase === 'open-target' && $fault !== null) continue;
                $bytes = in_array($phase, ['copy', 'close-target'], true) ? "before\n" : null;
                $scenarios[] = [$retire, $fault, $events, $fault === null ? [$phase === 'match' ? $openWarning : $copyWarning] : [], $bytes];
            }
        }
        $cases = $expected = [];
        foreach (['backup', 'write'] as $operation) foreach ($scenarios as [$case, $fault, $events, $logs, $bytes]) {
            $cases[] = [$operation, $case, $fault];
            $success = $case === 'success';
            if ($operation === 'write') {
                if ($success) $events[] = 'write';
                elseif ($fault === null) $logs[] = '[WARN] Failed writing updated /fixture/managed.conf';
            }
            $result = $fault !== null ? null : ($operation === 'write' ? $success : ($success ? $backup : ''));
            $expected[] = [$result, true, 0, true, $events, $logs, $bytes];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson(
            $this->pmssObservationFixture('ManagedBackupStreamFixture', 'scripts/lib/update/managedPathBackup.php',
                'require_once '.var_export(dirname(__DIR__, 2).'/runtime/filesystemStream.php', true).';'.<<<'PHP'
function pmssManagedPathIsSafe($path, $label, $logger) { return true; }
function clearstatcache($all, $path) {}
function pmssRegularFilePathIsReadable($path) { return true; }
function pmssPathExistsOrLink($path) { return false; }
function file_exists($path) { return true; }
function lstat($path) { return ['dev' => 1, 'ino' => 2, 'mode' => 0100640]; }
function pmssFilesystemStatSameInode($entry, $opened) { return true; }
function retireAt($phase) {
    foreach (['source', 'target'] as $role) if ($GLOBALS['case'] === $phase.'-'.$role) {
        $GLOBALS['events'][] = 'retire-'.$role;
        \fclose($GLOBALS['handles'][$role]);
        if ($GLOBALS['failure'] !== null) throw $GLOBALS['failure'];
    }
}
function fopen($path, $mode) {
    $role = $mode === 'rbn' ? 'source' : 'target';
    $GLOBALS['events'][] = 'open-'.$role;
    $kind = strpos($GLOBALS['case'], $role.'-') === 0 ? substr($GLOBALS['case'], strlen($role) + 1) : 'live';
    if ($kind === 'context') return $GLOBALS['context'];
    if ($kind !== 'live' && $kind !== 'closed') {
        return ['null' => null, 'false' => false, 'true' => true, 'zero' => 0, 'number' => 1,
            'empty' => '', 'text' => 'invalid', 'array' => [], 'object' => new \stdClass()][$kind];
    }
    $handle = $GLOBALS['handles'][$role] = \pmssTestingMemoryStreamCreate($role === 'source' ? "before\n" : '');
    if ($kind === 'closed') \fclose($handle);
    retireAt('open-'.$role);
    return $handle;
}
function pmssLockFileHandleMatchesPath($handle, $path, $entry, &$opened) {
    $GLOBALS['events'][] = 'match'; retireAt('match'); $opened = lstat($path); return true;
}
function fstat($handle) {
    $GLOBALS['events'][] = 'stat'; retireAt('stat'); return ['size' => 7, 'mode' => 0100640];
}
function stream_copy_to_stream($source, $target) {
    $GLOBALS['events'][] = 'copy';
    $copied = \stream_copy_to_stream($source, $target);
    \rewind($target); $GLOBALS['bytes'] = \stream_get_contents($target);
    retireAt('copy'); return $copied;
}
function fclose($handle) {
    $role = $handle === ($GLOBALS['handles']['target'] ?? null) ? 'target' : 'source';
    $GLOBALS['events'][] = 'close-'.$role;
    $closed = \fclose($handle); retireAt('close-'.$role); return $closed;
}
function chmod($path, $mode) { $GLOBALS['events'][] = 'chmod'; return true; }
function unlink($path) { $GLOBALS['events'][] = 'unlink'; return true; }
function date($format) { return 'stamp'; }
function pmssWriteManagedPathFile(...$args) { $GLOBALS['events'][] = 'write'; return true; }
PHP
            , ['warningsThrow']).\pmssTestingCaseRowsSource($cases, <<<'PHP'
    [$operation, $case, $fault] = $case;
    $GLOBALS['failure'] = $fault === null ? null : new $fault('retired');
    $GLOBALS['handles'] = []; $GLOBALS['events'] = []; $GLOBALS['bytes'] = null; $logs = [];
    $GLOBALS['context'] = \stream_context_create();
    $logger = static function ($line) use (&$logs) { $logs[] = $line; };
    $args = $operation === 'backup' ? ['/fixture/managed.conf', 'fixture config', $logger, 'stamp']
        : ['/fixture/managed.conf', ['after'], 'fixture config', $logger];
    [$result, $caught, $live] = \pmssTestingStreamOperationCapture(__NAMESPACE__.'\\'.($operation === 'backup'
        ? 'pmssCreateManagedPathBackup' : 'pmssWriteManagedPathFileWithBackup'), $GLOBALS['handles'], $args);
    $rows[] = [$result, $caught === $GLOBALS['failure'], $live, is_resource($GLOBALS['context']),
        $GLOBALS['events'], $logs, $GLOBALS['bytes']];
PHP)));
    }
}
