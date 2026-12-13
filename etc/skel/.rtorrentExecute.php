#!/usr/bin/env php
<?php
/**
* PMSS: Start and supervise rTorrent
*
* Copyright (C) 2010-2024 Magna Capax Finland Oy
**/
require_once '.scriptsInc.php';

/** Raise the inherited soft open-file limit before rTorrent sizes its poll table. */
function pmssRtorrentExecutorOpenFileLimit(): void
{
  $limits = function_exists('posix_getrlimit') ? posix_getrlimit() : false;
  $soft = $limits['soft openfiles'] ?? 'unknown';
  $hard = $limits['hard openfiles'] ?? 'unknown';
  $result = 'unchanged';
  if (!function_exists('posix_getrlimit') || !function_exists('posix_setrlimit')) {
    $result = 'functions missing';
  } elseif ($soft === 'unknown' || $hard === 'unknown') {
    $result = 'read failed';
  } elseif ($soft !== 'unlimited') {
    $target = $hard === 'unlimited' ? 65535 : min((int) $hard, 65535);
    if ((int) $soft < $target) {
      // Preserve the hard limit, including infinity; never alter a running client.
      if (posix_setrlimit(POSIX_RLIMIT_NOFILE, $target, $hard === 'unlimited' ? POSIX_RLIMIT_INFINITY : (int) $hard)) {
        $soft = $target;
        $result = 'raised';
      } else {
        $result = 'setter failed';
      }
    }
  }
  writeLog('open-file limit '.$result.' (soft='.$soft.'; hard='.$hard.')');
}

// Remember this version before waiting for the first child to start.
$executorHash = @hash_file('sha256', __FILE__);

// Ensure we never run multiple executors for the same user. Multiple executors
// will spawn multiple rtorrent processes and corrupt the session directory.
$lockHandle = @fopen('.rtorrentExecute.lock', 'c');
if ($lockHandle === false) {
  writeLog('ERROR: failed to open .rtorrentExecute.lock (executor exiting)');
  exit(1);
}
if (!@flock($lockHandle, LOCK_EX | LOCK_NB)) {
  writeLog('executor already running; exiting');
  exit(0);
}

writeLog('executor started');
pmssRtorrentExecutorOpenFileLimit();
sleep((int) round(rand(2, 8))); // avoid flooding a bit.
$rtorrentFailedCommand = '';
$rtorrentFastExits = 0;

// Infinite loop: start rTorrent and restart when it exits.
while (true) {
  // Only hand over between children; unreadable probes are not proof of staleness.
  clearstatcache(true, __FILE__);
  $executorExe = @readlink('/proc/self/exe');
  $currentExecutorHash = @hash_file('sha256', __FILE__);
  if (($executorExe !== false && substr($executorExe, -10) === ' (deleted)') ||
      ($executorHash !== false && $currentExecutorHash !== false && $executorHash !== $currentExecutorHash)) {
    writeLog('executor stale; exiting for watchdog restart');
    break;
  }
  // Stop in Apps leaves .rtorrentDisable: stay stopped instead of relaunching until the watchdog's cleanup pass.
  if (file_exists('.rtorrentDisable')) {
    writeLog('rtorrent stopped in Apps (.rtorrentDisable); executor exiting');
    break;
  }

  file_put_contents('.rtorrentExecuteRun', (string) time());

  // Recheck the account selection after each exit; keep the system command on resolver failure.
  $rtorrentCommand = '/usr/local/bin/rtorrent';
  try {
    if (is_file(__DIR__.'/www/torrentClientsResolve.php')) {
      @include_once __DIR__.'/www/torrentClientsResolve.php';
      if (function_exists('pmssRtorrentExecutorCommand')) {
        $rtorrentCommand = pmssRtorrentExecutorCommand(__DIR__);
        if ($rtorrentCommand !== $rtorrentFailedCommand) $rtorrentFastExits = 0;
        $rtorrentCommand = pmssRtorrentExecutorFallbackCommand($rtorrentCommand, $rtorrentFailedCommand, $rtorrentFastExits);
      }
    }
  } catch (Throwable $error) {
    $rtorrentCommand = '/usr/local/bin/rtorrent';
  }

  // Clear process runtime of the session, otherwise ... issues.
  system('rm -rf ~/session/rtorrent.*');

  writeLog('starting rtorrent: '.$rtorrentCommand);
  $rtorrentRc = -1;
  $rtorrentSignal = null;
  $rtorrentStartedAt = microtime(true);
  // exec exposes rTorrent's wait status instead of a shell's encoded exit code.
  // Inherit fds 0-2 unchanged: keep the screen terminal and do not capture customer output.
  $rtorrentProcess = proc_open('exec '.$rtorrentCommand, [], $rtorrentPipes);
  if (is_resource($rtorrentProcess)) {
    try {
      do {
        $rtorrentStatus = proc_get_status($rtorrentProcess);
        if (!is_array($rtorrentStatus) || !$rtorrentStatus['running']) break;
        usleep(100000);
      } while (true);
    } finally {
      $rtorrentRc = proc_close($rtorrentProcess);
    }
    if (is_array($rtorrentStatus)) {
      $rtorrentSignal = $rtorrentStatus['signaled'] ? (int) $rtorrentStatus['termsig'] : 0;
      // PHP 7.3 consumes exitcode on the first terminal status read; proc_close may return -1.
      $rtorrentRc = $rtorrentSignal > 0 ? 128 + $rtorrentSignal : (int) $rtorrentStatus['exitcode'];
    }
  }
  // System fallback runs must not erase the failed selection's count.
  if ($rtorrentCommand !== '/usr/local/bin/rtorrent') {
    $rtorrentFastExits = pmssRtorrentExecutorFastExits($rtorrentCommand, $rtorrentFailedCommand,
      $rtorrentFastExits, microtime(true) - $rtorrentStartedAt);
    $rtorrentFailedCommand = $rtorrentCommand;
    if ($rtorrentFastExits === 3) writeLog('rTorrent store build exited in under 20 seconds three times; using /usr/local/bin/rtorrent until selection changes');
    // The panel names a fallback only when one happened; a build that ran long clears the record.
    if (function_exists('pmssRtorrentExecutorFallbackMark') && ($rtorrentFastExits === 3 || $rtorrentFastExits === 0))
      pmssRtorrentExecutorFallbackMark(__DIR__, $rtorrentFastExits === 3 ? $rtorrentCommand : null);
  }
  writeLog('rtorrent exited (rc='.$rtorrentRc.($rtorrentRc !== 0 ? '; signal='.($rtorrentSignal ?? 'unknown') : '').'); sleeping 5 seconds then restarting');
  sleep(5); // avoid overloading the server
}

// Let panel restart and the watchdog start a fresh executor under the same lock.
file_put_contents('.rtorrentExecuteRun', '0');
flock($lockHandle, LOCK_UN);
fclose($lockHandle);

