<?php
/** Report foreign TCP port holders without changing lighttpd recovery policy. @license GPL-3.0-only */

require_once __DIR__.'/../network/portProbe.php';
require_once __DIR__.'/../network/portHolder.php';
require_once __DIR__.'/watchdogErrorPage.php';

/** Refine only a stopped lighttpd's generic diagnosis using a kernel bind verdict. */
function pmssLighttpdWatchdogPortHolderDetail(string $user, string $portDir, bool $running, string $reason, array $ops = []): ?string
{
    if ($running || !in_array($reason, ['php', 'restarting'], true)) return null;
    $portRead = $ops['portRead'] ?? 'pmssReadRegularFileNetworkPort';
    $port = $portRead($portDir.'/lighttpd-'.$user);
    if (!is_int($port) || !pmssNetworkPortInRange($port, 1024)) return null;
    $accountRead = $ops['account'] ?? 'posix_getpwnam';
    $account = $accountRead($user);
    if (!is_array($account) || !is_int($account['uid'] ?? null) || $account['uid'] < 1) return null;
    $probe = $ops['probe'] ?? 'pmssNetworkPortBindIsAvailable';
    if ($probe($port) !== false) return null;
    $read = $ops['read'] ?? 'pmssNetworkPortSocketTableRead';
    $table = $read('tcp');
    if (!is_string($table)) return null;
    $owner = pmssNetworkPortForeignListenerUid($table, $port, $account['uid'], $held);
    // An own-UID IPv4 holder is conclusive: a tcp6 row must not replace it.
    if ($owner === null && !$held) {
        $table6 = $read('tcp6');
        if (is_string($table6)) $owner = pmssNetworkPortForeignListenerUid6($table6, $port, $account['uid']);
    }
    return $owner === null ? null : 'foreign_port_holder port='.$port.' uid='.$owner;
}

/** Preserve existing page/log behavior; only positive foreign-holder evidence adds console output. */
function pmssLighttpdWatchdogUnhealthyReport(
    string $user, string $portDir, bool $running, string $reason, string $webRoot, array $ops = []
): void {
    $detail = pmssLighttpdWatchdogPortHolderDetail($user, $portDir, $running, $reason, $ops);
    $page = $ops['page'] ?? 'pmssLighttpdWatchdogWriteErrorPage';
    $page($user, $detail === null ? $reason : 'foreign_port_holder', $webRoot);
    $message = 'lighttpd watchdog: '.($detail ?? $reason);
    $log = $ops['log'] ?? 'pmssUserLog';
    $log($user, $message);
    if ($detail !== null) {
        $output = $ops['output'] ?? static function (string $message): void { echo $message."\n"; };
        $output($message);
    }
}
