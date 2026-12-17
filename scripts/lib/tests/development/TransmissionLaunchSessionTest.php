<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/transmissionLaunch.php';
require_once dirname(__DIR__, 2).'/user/transmissionSettings.php';

/**
 * A Transmission start from the panel runs under php-cgi. When lighttpd restarts, the php-cgi process
 * group is terminated, so a foreground daemon that stayed in it died with the panel. The launcher puts
 * the daemon in its own session.
 */
final class TransmissionLaunchSessionTest extends TestCase
{
    public function testSetsidLaunchedBackgroundProcessLeavesTheCallerSession(): void
    {
        [$root, $home, $store] = $this->pmssTorrentClientStoreFixture('pmss-transmission-session-', 'transmission', '4.1.3', [], 't', 0700);
        $this->pmssEnsureDir($home.'/.config/transmission-daemon', 0700);
        $this->pmssEnsureDir($home.'/.lighttpd', 0700);
        // The stand-in daemon reports the session it runs in, then its own pid.
        $binary = $store.'/transmission/4.1.3/transmission-daemon';
        $this->pmssWriteExecutableFile($binary, "#!/bin/sh\ncut -d' ' -f6 /proc/\$\$/stat > ".escapeshellarg($home.'/session')
            ."\necho \$\$ > ".escapeshellarg($home.'/pid')."\n");
        symlink($store.'/transmission/4.1.3', $home.'/bin/transmission/default');
        $projection = $this->pmssWriteFile($root.'/projection.json', json_encode(['versions' => [[
            'client' => 'transmission', 'version' => '4.1.3', 'kind' => 'static', 'rpcUnixSocket' => true]]]));
        $this->pmssWriteFile($home.'/.config/transmission-daemon/settings.json',
            \pmssTransmissionSettingsContent('{}', $home.'/.lighttpd/transmission.sock', '/user-t/transmission/'));

        $started = \pmssTransmissionLaunch($home, ['storeRoot' => $store, 'projection' => $projection,
            'native' => static function (): array { return []; },
            'probe' => static function () use ($home): bool { return trim((string) @file_get_contents($home.'/pid')) !== ''; }]);

        $this->assertTrue($started, 'the daemon was started');
        $pid = (int) trim((string) file_get_contents($home.'/pid'));
        $session = (int) trim((string) file_get_contents($home.'/session'));
        $this->assertTrue($pid > 1 && $session > 0, 'the daemon reported its pid and session');
        // A daemon left in the caller's session ends with the caller's process group.
        $this->assertTrue($session !== posix_getsid(0), 'the daemon runs in a session of its own');
    }
}
