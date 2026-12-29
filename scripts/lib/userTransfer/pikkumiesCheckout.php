<?php
/** A migration target's own Pikkumies checkout steps aside so the source's arrives whole (#1400). @license GPL-3.0-only */

/**
 * Whether a process of $uid runs the Pikkumies preinstall: its launch puts PIKKUMIES_SKIP_HERMES=1 in the environment of
 * the installer and everything it starts (scripts/lib/user/add/pikkumies.php). The installer also leaves one background
 * `pikkumies docs-fill` behind, which inherits that variable and sleeps up to an hour before it fills the documentation
 * cache; it takes no part in the checkout, so a process with a `docs-fill` argument does not count (mcxPikkumies
 * pikkumies/bin/pikkumies startDocsFill, DocSources::FILL_JITTER). Reads /proc only; a process that exits during the
 * scan is skipped.
 */
function pmssUserTransferPikkumiesPreinstallRunning(int $uid, string $proc = '/proc'): bool
{
    foreach (glob($proc.'/[0-9]*', GLOB_ONLYDIR) ?: [] as $dir) {
        $status = @file_get_contents($dir.'/status');
        if (!is_string($status) || !preg_match('/^Uid:\s+([0-9]+)\s/m', $status, $match) || (int) $match[1] !== $uid) continue;
        $environ = @file_get_contents($dir.'/environ');
        if (!is_string($environ) || strpos("\0".$environ."\0", "\0PIKKUMIES_SKIP_HERMES=1\0") === false) continue;
        $cmdline = @file_get_contents($dir.'/cmdline');
        if (is_string($cmdline) && in_array('docs-fill', explode("\0", $cmdline), true)) continue;
        return true;
    }
    return false;
}

/**
 * Before the first main pass of a migration whose source home has ~/.mcxPikkumies ($sourceHead: its HEAD, '' when
 * unknown; null when the source has none). The target's preinstall clones current main at account creation; copied
 * over that clone, the source's older HEAD and index sit among newer files they do not track, and every later update
 * stops. When the target checkout is at another commit, it is renamed to ~/.mcxPikkumies.kept-<UTC> as the account
 * (the installer's own convention; nothing is deleted), and the main passes then copy the source checkout whole.
 * A preinstall still running is waited for: renaming under a running clone or installer is unsafe. An --update pull
 * leaves the live account's checkout in place; its newer files are kept (ADR 0412).
 */
function pmssUserTransferSetAsidePikkumiesCheckout(array $cfg, ?string $sourceHead, array $ops = []): void
{
    if (isset($cfg['into']) || !empty($cfg['update']) || $sourceHead === null) return;
    $running = $ops['running'] ?? static function () use ($cfg): bool {
        return pmssUserTransferPikkumiesPreinstallRunning((int) $cfg['receiver']['uid']);
    };
    $sleep = $ops['sleep'] ?? 'sleep';
    $runner = $ops['runner'] ?? 'runStep';
    for ($waited = 0; $running(); $waited += 5) {
        if ($waited >= 600) {
            logMessage('[WARN] Pikkumies preinstall still running on the target after 600 s; its checkout stays in place '
                .'and the source checkout is copied over it (#1400)');
            return;
        }
        $sleep(5);
    }
    $user = $cfg['localUser'];
    $read = 'd="$HOME/.mcxPikkumies"; if [ -e "$d" ] || [ -L "$d" ]; then '
        .'printf "present=%s\n" "$(git -C "$d" rev-parse -q --verify HEAD 2>/dev/null)"; fi';
    if ($runner('Reading target Pikkumies checkout', pmssBuildUserShellNoPamCommand($user, $read)) !== 0) {
        throw new RuntimeException('Cannot read the target Pikkumies checkout; refusing transfer', 1);
    }
    $output = (string) ($GLOBALS['PMSS_LAST_COMMAND_OUTPUT']['stdout'] ?? '');
    if (!preg_match('/^present=([0-9a-f]*)\r?$/m', $output, $target)) return;
    if ($sourceHead !== '' && $target[1] === $sourceHead) return;
    $kept = '.mcxPikkumies.kept-'.gmdate('Ymd\THis\Z');
    // The main passes leave pikkumies/local to the target (a held partial copy keeps its eternals.hold there until the final
    // pass), so it goes back into the new folder; the rest of the clone is replaced by the source's.
    $asideDir = '"$HOME/"'.escapeshellarg($kept);
    if ($runner('Setting aside the target Pikkumies checkout', pmssBuildUserShellNoPamCommand($user,
        'mv -T -- "$HOME/.mcxPikkumies" '.$asideDir.' && if [ -d '.$asideDir.'/pikkumies/local ]; then '
        .'mkdir -p -- "$HOME/.mcxPikkumies/pikkumies" && cp -a -- '.$asideDir.'/pikkumies/local "$HOME/.mcxPikkumies/pikkumies/local"; fi')) !== 0) {
        throw new RuntimeException('Cannot set aside the target Pikkumies checkout (kept as ~/'.$kept.' when the rename succeeded); refusing transfer', 1);
    }
    logMessage(sprintf('[INFO] Target Pikkumies checkout (%s) differs from the source (%s); kept as ~/%s',
        $target[1] === '' ? 'no commit' : substr($target[1], 0, 12), $sourceHead === '' ? 'unknown' : substr($sourceHead, 0, 12), $kept));
}
