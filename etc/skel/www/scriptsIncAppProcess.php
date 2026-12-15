<?php
/** AppProcess helpers. Loaded by scriptsInc.php; never require a part directly. */

if (!function_exists('pmssCustomerManagedAppDefinitions')) {
/** Return metadata for customer-managed app frontends copied into www/. */
 function pmssCustomerManagedAppDefinitions() { $definitions = array(
   'qBittorrent' => array('enable' => '../.qbittorrentEnable', 'endpoint' => 'qbittorrent.php', 'binaries' => array('/usr/bin/qbittorrent-nox', '/usr/local/bin/qbittorrent-nox')),
   'Deluge'      => array('enable' => '../.delugeEnable',      'endpoint' => 'deluge.php',      'binaries' => array('/usr/bin/deluged', '/usr/local/bin/deluged', '/usr/bin/deluge-web', '/usr/local/bin/deluge-web')),
   'Transmission' => array('disable' => '.transmissionDisable', 'endpoint' => 'transmission.php',
       'binaries' => array(), 'url' => 'transmission/web/'),
   'rclone'      => array('enable' => '../.rcloneEnable',      'endpoint' => 'rclone.php',      'binaries' => array('/usr/bin/rclone')),
   'openclaw' => array('enable' => '../.openclaw/gateway.env', 'disable' => '.openclaw/pmss-stopped',
       'endpoint' => 'apps.php?managed=openclaw', 'binaries' => array(dirname(__DIR__).'/.local/share/openclaw/lib/node_modules/openclaw/openclaw.mjs'),
       'installable' => true, 'portMarker' => '.media-stack-port-openclaw', 'stateFile' => '.openclaw/check.state',
       'waitSeconds' => 180, 'url' => 'apps.php?managed=openclaw&action=open', 'log' => true,
       'statusHelperFile' => 'userOpenClaw.php', 'statusHelper' => 'pmssOpenClawStatusRead'),
  );
  foreach (require __DIR__.'/toggleAppCatalog.php' as $id => $row) {
   $definitions[$id] = array('enable' => '../'.$row['enable'], 'endpoint' => 'toggleApp.php?app='.$id, 'binaries' => $row['binaries']);
  }
  // A version picked in Configure runs from the account's store link: status, Open and Turn off must see it too.
  foreach (array('qBittorrent' => 'qbittorrent', 'Deluge' => 'deluge', 'Transmission' => 'transmission') as $name => $client) {
   $selected = pmssCustomerTorrentClientSelectedBinary($client);
   // Transmission has no system fallback and is visible only after an explicit store selection.
   if ($client === 'transmission' && $selected === null) unset($definitions[$name]);
   if ($selected !== null) $definitions[$name]['binaries'][] = $selected;
   // An own ~/bin build, or a build still running after the selection changed, must stay visible and stoppable.
   // Only an account that uses version selection (it has ~/bin/<client>) can run these builds through PMSS.
   if (isset($definitions[$name]) && is_dir(dirname(__DIR__).'/bin/'.$client)) {
    $leaf = array('qbittorrent' => 'qbittorrent-nox', 'deluge' => 'bin/deluged', 'transmission' => 'transmission-daemon')[$client];
    foreach (array('/home/.pmss/clients/'.$client, dirname(__DIR__).'/bin/'.$client) as $root) {
     $found = glob($root.'/*/'.$leaf);
     foreach (is_array($found) ? $found : array() as $binary) if (is_file($binary) && !is_link($binary)) $definitions[$name]['binaries'][] = $binary;
    }
   }
   if ($client !== 'deluge') continue;
   foreach ($definitions[$name]['binaries'] as $binary)
    if (basename($binary) === 'deluged' && strpos($binary, '/usr/') !== 0) $definitions[$name]['binaries'][] = dirname($binary).'/deluge-web';
  }
  return $definitions; }
}

if (!function_exists('pmssCustomerTorrentClientSelectedBinary')) {
/**
 * Return the store binary the account selected for $client in Configure, or null for the system build.
 * Only for matching this account's own processes: launches validate the selection in torrentClientsResolve.php,
 * which the healed welcome files cannot require.
 */
function pmssCustomerTorrentClientSelectedBinary(string $client): ?string {
 $names = array('qbittorrent' => 'qbittorrent-nox', 'rtorrent' => 'rtorrent', 'deluge' => 'bin/deluged',
     'transmission' => 'transmission-daemon');
 if (!isset($names[$client])) return null;
 $target = @readlink(dirname(__DIR__).'/bin/'.$client.'/default');
 $store = '/home/.pmss/clients/'.$client.'/';
 if (!is_string($target) || strpos($target, $store) !== 0 || strpos($target, '/..') !== false) return null;
 $binary = rtrim($target, '/').'/'.$names[$client];
 return is_file($binary) && !is_link($binary) ? $binary : null;
}
}

if (!function_exists('pmssCustomerRtorrentBinaries')) {
/** Return the rTorrent binaries this account may run: the system builds plus a Configure store selection. */
function pmssCustomerRtorrentBinaries(): array {
 $binaries = array('/usr/bin/rtorrent', '/usr/local/bin/rtorrent');
 $selected = pmssCustomerTorrentClientSelectedBinary('rtorrent');
 if ($selected !== null) $binaries[] = $selected;
 return $binaries;
}
}

if (!function_exists('pmssWelcomeServiceAvailable')) {
function pmssWelcomeServiceAvailable($scriptPath, array $binaryPaths) {
  if (!file_exists(explode('?', (string) $scriptPath, 2)[0])) return false;
  foreach ($binaryPaths as $binaryPath) if (file_exists((string) $binaryPath)) return true;
  return false;
 }
}

if (!function_exists('pmssCustomerNativePidsRead')) {
/** Select only this UID's processes executing one of the installed native binaries. */
function pmssCustomerNativePidsRead(array $binaries, string $procRoot = '/proc', $uid = null): array {
 $uid = $uid === null && function_exists('posix_geteuid') ? posix_geteuid() : $uid;
 if ($uid === null || !is_int($uid) || $uid < 1) return array();
 $mountNamespace = @readlink(rtrim($procRoot, '/').'/self/ns/mnt');
 if ($mountNamespace === false) return array();
 $allowed = array();
 $scripts = array();
 foreach ($binaries as $binary) {
  $resolved = realpath($binary);
  if ($resolved === false) continue;
  $allowed[$resolved] = true;
  $handle = @fopen($resolved, 'rb');
  if (!is_resource($handle)) continue;
  try {
   $first = fgets($handle, 160);
  } finally {
   // Header inspection owns the stream even when a read throws.
   fclose($handle);
  }
  if (is_string($first) && preg_match('/^#!\s*(\/\S+)/', $first, $match) === 1) {
   $interpreterPath = $match[1];
   if ($interpreterPath === '/usr/bin/env' && preg_match('/^#!\s*\/usr\/bin\/env\s+python3(?:\s|$)/', trim($first)) === 1) $interpreterPath = '/usr/bin/python3';
   $interpreter = realpath($interpreterPath);
   if ($interpreter !== false) $scripts[$resolved] = $interpreter;
  }
 }
 $pids = array();
 foreach (glob(rtrim($procRoot, '/').'/*', GLOB_ONLYDIR) ?: array() as $entry) {
  $pid = basename($entry);
  if (!ctype_digit($pid) || (int) $pid < 2) continue;
  $owner = @fileowner($entry);
  if ($owner !== $uid) continue;
  if (@readlink($entry.'/ns/mnt') !== $mountNamespace) continue;
  $exe = @readlink($entry.'/exe');
  if (is_string($exe)) $exe = preg_replace('/ \(deleted\)$/', '', $exe);
  if ($exe !== false && isset($allowed[$exe])) { $pids[] = (int) $pid; continue; }
  if ($exe === false || $scripts === array()) continue;
  $cmdline = @file_get_contents($entry.'/cmdline', false, null, 0, 4096);
  $args = is_string($cmdline) ? explode("\0", $cmdline) : array();
  $script = isset($args[1]) ? realpath($args[1]) : false;
  if ($script !== false && isset($scripts[$script]) && $scripts[$script] === $exe) { $pids[] = (int) $pid; continue; }
  // deluge-web rewrites its command line to its own name (setproctitle): only argv[0] is left, the rest is NUL.
  if (($args[0] ?? '') === '' || implode('', array_slice($args, 1)) !== '') continue;
  foreach ($scripts as $path => $interpreter) {
   if ($interpreter === $exe && basename($path) === $args[0]) { $pids[] = (int) $pid; break; }
  }
 }
 return $pids;
}
}

if (!function_exists('pmssCustomerNativeSignal')) {
/** Signal matched native processes without selecting same-named Docker guests. */
function pmssCustomerNativeSignal(array $binaries, int $signal, string $procRoot = '/proc', $uid = null, ?callable $sender = null): int {
 $count = 0;
 foreach (pmssCustomerNativePidsRead($binaries, $procRoot, $uid) as $pid) {
  if ($sender !== null ? $sender($pid, $signal) : (function_exists('posix_kill') && @posix_kill($pid, $signal))) $count++;
 }
 return $count;
}
}

if (!function_exists('pmssCustomerDelugeSystemCommand')) {
/** Keep the legacy Deluge start command shared by the toggle and Configure. */
function pmssCustomerDelugeSystemCommand(): string {
 return 'nohup deluged -l /home/$(whoami)/.delugeLog -L info >> /dev/null 2>&1 & nohup deluge-web -l /home/$(whoami)/.delugeWebLog -L info >> /dev/null 2>&1 &';
}
}

if (!function_exists('pmssCustomerAppsMediaIdsRead')) {
/** Return the seven installer-managed IDs, including the local Cloudplow install. */
function pmssCustomerAppsMediaIdsRead(): array
{
    return function_exists('pmssMediaStackPanelAppDefinitionsRead')
        ? array_merge(array_keys(pmssMediaStackPanelAppDefinitionsRead()), array('cloudplow')) : array();
}
}
if (!function_exists('pmssCustomerNativeWaitForExit')) {
/** Poll only for an empty native PID list; retain the final failed probe's pause. */
function pmssCustomerNativeWaitForExit(callable $pids, array $arguments, int $attempts, $pause = null): bool {
 $pause = $pause ?? static function (): void { usleep(100000); };
 for ($attempt = 0; $attempt < $attempts; $attempt++) {
  if ($pids(...$arguments) === array()) return true;
  $pause();
 }
 return false;
}
}
if (!function_exists('pmssCustomerNativeStop')) {
/** Give native frontends a brief graceful exit before a scoped force stop. */
function pmssCustomerNativeStop(array $binaries, array $ops = array()): void {
 $signal = $ops['signal'] ?? 'pmssCustomerNativeSignal';
 $pids = $ops['pids'] ?? 'pmssCustomerNativePidsRead';
 if ($signal($binaries, 15) === 0) return;
 if (pmssCustomerNativeWaitForExit($pids, array($binaries), 30, $ops['pause'] ?? null)) return;
 $signal($binaries, 9);
 // Do not hand the next start an exiting daemon's still-open config.
 pmssCustomerNativeWaitForExit($pids, array($binaries), 50, $ops['pause'] ?? null);
}
}
if (!function_exists('pmssCustomerTorrentClientToggleStart')) {
/** Hold the account switch lock while choosing the selected or unchanged system start. */
function pmssCustomerTorrentClientToggleStart(string $client, callable $systemStart, ?string $home = null,
    ?callable $selectedStart = null, array $ops = array()): bool {
 if (!in_array($client, array('qbittorrent', 'deluge'), true)) return false;
 $home = $home ?? dirname(__DIR__);
 // Billing heals this file ahead of nightly helpers: keep these functions here despite its size.
 if ($client === 'qbittorrent') {
  if (is_file(__DIR__.'/configureTorrentClients.php')) require_once __DIR__.'/configureTorrentClients.php';
 }
 // Mixed deliveries retain the previous toggle path until the complete start helper arrives.
 $protected = $client === 'qbittorrent' && function_exists('pmssQbittorrentFrontendStart')
  && function_exists('pmssQbittorrentFrontendStartRefused') && function_exists('pmssQbittorrentFrontendNotice')
  && function_exists('pmssQbittorrentFrontendRefusalClear') && function_exists('pmssConfigureFileWrite');
 $link = $home.'/bin/'.$client.'/default';
 $dir = $home.'/.config/pmss/torrentClients';
 // Match the watchdog: prepare the lock directory for a selection, and lock it whenever present.
 if (($protected || is_link($link)) && !is_dir($dir) && !@mkdir($dir, 0700, true))
  return $protected ? pmssQbittorrentFrontendStartRefused($home, 'qBittorrent start refused: the operation directory is unavailable.') : false;
 if (is_link($dir)) return $protected
  ? pmssQbittorrentFrontendStartRefused($home, 'qBittorrent start refused: the operation directory is a link.') : false;
 $lock = null;
 try {
  // Acquisition belongs to the same cleanup lifetime as the selected launch.
  if (is_dir($dir)) {
   $lock = @fopen($dir.'/'.$client.'.lock', 'ce');
   if (!is_resource($lock)) return $protected
    ? pmssQbittorrentFrontendStartRefused($home, 'qBittorrent start refused: the operation lock could not be opened.') : false;
   if (!@flock($lock, LOCK_EX | LOCK_NB)) {
    fclose($lock);
    if ($protected) pmssQbittorrentFrontendNotice($home, 'qBittorrent is busy with another operation; try again shortly.');
    return false;
   }
  }
  if ($protected && !pmssQbittorrentFrontendRefusalClear($home))
   return pmssQbittorrentFrontendStartRefused($home, 'qBittorrent start refused: the refusal marker could not be cleared.');
  // Recheck under the lock so a completed Configure switch determines this launch.
  if (is_link($link)) {
   if ($protected) pmssConfigureFileWrite($dir.'/qbittorrent.notice', '');
   $command = 'cd ~; php ~/www/torrentClientsResolve.php '.$client.' --launch'
       .($client === 'qbittorrent' ? ' --held' : ' both').' >/dev/null 2>&1';
   if ($selectedStart !== null) {
    $ok = $selectedStart($command) !== false;
    if (!$ok && $protected) pmssQbittorrentFrontendNotice($home, 'qBittorrent start refused: the selected launcher failed.');
    return $ok;
   }
   if ($protected) {
    $rc = 1;
    if (pmssFrontendFunctionAvailable('exec')) exec($command, $output, $rc);
    if ($rc !== 0 && trim((string) @file_get_contents($dir.'/qbittorrent.notice')) === '')
     pmssQbittorrentFrontendNotice($home, 'qBittorrent start refused: the selected launcher failed.');
    return $rc === 0;
   }
   pmssFrontendShellExec($command);
   return true;
 } elseif ($protected) {
   return pmssQbittorrentFrontendStart($home, $systemStart, $ops);
 } else { return $systemStart() !== false; }
 } finally {
  if (is_resource($lock)) {
   try { flock($lock, LOCK_UN); }
   finally { fclose($lock); }
  }
 }
}
}
