<?php
/**
 * Kernel image retention: purge superseded images through apt so /boot keeps room for the next pin (ADR 0392).
 *
 * @license GPL-3.0-only
 */
require_once __DIR__.'/kernelPin.php';
require_once __DIR__.'/bootDefaultsGrub.php';

/** Stock Debian image releases (6.1.0-59-amd64, also the cloud and rt flavours); any other name is never purged. */
const PMSS_KERNEL_RETENTION_DEBIAN = '/^\d+\.\d+\.\d+-\d+(?:-(?:cloud|rt))?-amd64$/D';
/** Zabbly image releases (7.3.11-zabbly+), the family the pin comes from. */
const PMSS_KERNEL_RETENTION_ZABBLY = '/^\d+\.\d+\.\d+-zabbly\+$/D';

/**
 * Decide from observations only: the images to purge and keep, or why nothing happens.
 *
 * Kept: the running kernel, the pinned release, every image above the running kernel (so the boot choice and the newest
 * installed image never change), and one fallback, the newest other stock Debian image (it carries Debian's own security fixes).
 * Only images with both boot files are purged, and only Debian and Zabbly names.
 */
function pmssKernelRetentionPlan(array $state): array
{
    $skip = static function (string $reason): array {
        return ['action' => 'skip', 'reason' => $reason, 'purge' => [], 'keep' => []];
    };
    if ($state['distro']['name'] !== 'debian' || $state['distro']['version'] !== 12) return $skip('requires Debian 12');
    if ($state['hold'] !== null) return $skip('kernel-pin-hold: '.($state['hold'] !== '' ? $state['hold'] : 'safety hold (no readable reason)'));
    // GRUB_DEFAULT=0 boots the highest version; any other value names an entry this planner cannot resolve to an image.
    if ($state['grubDefault'] !== '0') return $skip('GRUB_DEFAULT='.$state['grubDefault'].' selects the boot entry; images stay as they are');
    if (!$state['menu']) return $skip('the boot menu grub.cfg is not readable');
    $images = [];
    foreach ($state['images'] as $release => $row) {
        $release = (string) $release;
        if ($row['files'] && (preg_match(PMSS_KERNEL_RETENTION_DEBIAN, $release) === 1 || preg_match(PMSS_KERNEL_RETENTION_ZABBLY, $release) === 1)) {
            $images[$release] = $row['version'];
        }
    }
    // Never prune around a kernel that is not an image package of ours: nothing says what would still boot.
    if (!isset($images[$state['running']])) return $skip('the running kernel '.$state['running'].' is not an installed Debian or Zabbly image');
    $keep = [$state['running'], PMSS_KERNEL_PIN_RELEASE];
    // GRUB boots the highest release first and a reboot warrant compares the running kernel with the newest image: every image above
    // the running kernel stays (a pin or a fix waiting for its boot, a trial), so the purge never changes what the next boot would run.
    foreach (array_keys($state['images']) as $release) {
        if (version_compare((string) $release, $state['running']) > 0) $keep[] = (string) $release;
    }
    $keep = array_values(array_unique($keep));
    $fallback = null;
    foreach ($images as $release => $version) {
        if (in_array((string) $release, $keep, true) || preg_match(PMSS_KERNEL_RETENTION_DEBIAN, (string) $release) !== 1) continue;
        if ($fallback === null || version_compare($version, $images[$fallback]) > 0) $fallback = (string) $release;
    }
    if ($fallback !== null) $keep[] = $fallback;
    $purge = array_values(array_diff(array_map('strval', array_keys($images)), $keep));
    sort($purge);
    return ['action' => $purge === [] ? 'skip' : 'purge', 'reason' => $purge === [] ? 'nothing superseded to purge' : '',
        'purge' => $purge, 'keep' => array_values(array_intersect($keep, array_map('strval', array_keys($images))))];
}

/** GRUB_DEFAULT as written in the grub defaults file: '0' when unset, 'unreadable' when the file cannot be read. */
function pmssKernelRetentionGrubDefault(string $grubPath): string
{
    $lines = @file($grubPath, FILE_IGNORE_NEW_LINES);
    if ($lines === false) return 'unreadable';
    $value = '0';
    foreach ($lines as $line) {
        if (preg_match('/^\s*GRUB_DEFAULT\s*=\s*(.*)$/', $line, $match) === 1) $value = pmssBootDefaultsGrubValueUnquote(trim($match[1]));
    }
    return $value;
}

/** Observe the host without changing it; the pin's own observation supplies the distro and the safety hold. */
function pmssKernelRetentionState(): array
{
    $boot = pmssResolvePathFromEnv('PMSS_KERNEL_PIN_BOOT_PATH', '/boot');
    $images = $rows = [];
    @exec("dpkg-query -W -f='\${Package} \${Version} \${Status}\\n' 'linux-image-[0-9]*' 2>/dev/null", $rows);
    foreach ($rows as $row) {
        if (preg_match('/^linux-image-(\S+) (\S+) (?:install|hold) ok installed$/D', $row, $match) === 1) {
            $images[$match[1]] = ['version' => $match[2], 'files' => is_file($boot.'/vmlinuz-'.$match[1]) && is_file($boot.'/initrd.img-'.$match[1])];
        }
    }
    $pin = pmssPinnedKernelState();
    return ['distro' => $pin['distro'], 'hold' => $pin['hold'], 'running' => php_uname('r'), 'images' => $images,
        'grubDefault' => pmssKernelRetentionGrubDefault(pmssResolvePathFromEnv('PMSS_KERNEL_PIN_GRUB_PATH', '/etc/default/grub')),
        'menu' => is_readable($boot.'/grub/grub.cfg')];
}

/** Run a read-only command and return array(exit code, output lines). */
function pmssKernelRetentionCapture(string $command): array
{
    $lines = [];
    @exec($command.' 2>&1', $lines, $rc);
    return [$rc, $lines];
}

/**
 * Update step: purge the superseded kernel images, only the ones apt's own simulation says it will remove alone.
 *
 * @param callable      $log      message sink
 * @param callable|null $observe  state reader (tests), default pmssKernelRetentionState
 * @param callable|null $capture  read-only command runner returning array(rc, lines) (tests)
 * @param callable|null $runner   runStep-compatible runner (tests)
 */
function pmssKernelRetentionApply(callable $log, ?callable $observe = null, ?callable $capture = null, ?callable $runner = null): void
{
    $plan = pmssKernelRetentionPlan(($observe ?: 'pmssKernelRetentionState')());
    if ($plan['action'] === 'skip') {
        $log('[SKIP] Kernel images: '.$plan['reason']);
        return;
    }
    $capture = $capture ?: 'pmssKernelRetentionCapture';
    $runner = $runner ?: 'runStep';
    $packages = array_map(static function (string $release): string { return 'linux-image-'.$release; }, $plan['purge']);
    $names = implode(' ', array_map('escapeshellarg', $packages));
    // apt's own simulation must name exactly these packages: a dependency that would go with them stops the purge.
    list($rc, $lines) = $capture(aptCmd('-s purge '.$names));
    $removed = [];
    foreach ($lines as $line) {
        if (preg_match('/^(?:Purg|Remv) (\S+)/', $line, $match) === 1) $removed[] = $match[1];
    }
    sort($removed);
    $expected = $packages;
    sort($expected);
    if ($rc !== 0 || $removed !== $expected) {
        $log('[WARN] Kernel images: apt would remove '.($removed === [] ? 'nothing' : implode(' ', $removed)).' for '.implode(' ', $expected).'; nothing purged');
        return;
    }
    if (pmssEnvFlagEnabled('PMSS_DRY_RUN')) {
        $log('[DRY-RUN] Kernel images: would purge '.implode(' ', $plan['purge']).'; keeping '.implode(' ', $plan['keep']));
        return;
    }
    $log('[INFO] Kernel images: purging '.implode(' ', $plan['purge']).'; keeping '.implode(' ', $plan['keep']));
    if ($runner('Purging superseded kernel images', aptCmd('purge -y '.$names)) !== 0) {
        $log('[WARN] Kernel images: apt purge failed; the pinned kernel step runs on what /boot holds');
    }
    // The kernel package hooks (zz-update-grub) regenerate the boot menu; the highest image is never purged, so a menu entry that
    // outlives a purged image is a lower one that nothing boots by default.
}
