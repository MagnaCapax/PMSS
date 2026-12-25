<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../lighttpd/proxyRouteConverge.php';
require_once __DIR__.'/../../runtime/commandShell.php';

/** Routes are compared with the decided targets in an account's own files and rendered again only on drift. */
final class ProxyRouteConvergeTest extends TestCase
{
    /** A home with its custom.d directory and a root runtime directory for the retry stamp. */
    private function fixture(): array
    {
        $root = $this->pmssMakeTempDir('pmss-proxy-converge-');
        $home = $root.'/fixtur01';
        $this->pmssEnsureDir($home.'/.lighttpd/custom.d');
        $this->pmssEnsureDir($root.'/runtime');
        chmod($root.'/runtime', 0700);
        return [$home, $root.'/runtime'];
    }

    /** Write the fragment the renderer would write for a route and target. */
    private function fragment(string $home, string $route, $target): void
    {
        $this->pmssWriteFile($home.'/.lighttpd/custom.d/pmss-'.$route.'.conf', \pmssLighttpdManagedProxyFragment($route, 'fixtur01', $target));
    }

    /** Targets as the decision would answer, with no route but the ones named. */
    private function targets(array $named): array
    {
        return $named + array_fill_keys(PMSS_LIGHTTPD_PROXY_ROUTES, null);
    }

    /** Drift is any route whose fragment is missing, present without a target, or pointing elsewhere. */
    public function testStaleRoutesAreTheOnesThatDiffer(): void
    {
        [$home] = $this->fixture();
        $this->fragment($home, 'qbittorrent', 24000);
        $this->fragment($home, 'deluge', 24100);
        $this->fragment($home, 'invidious', 24200);
        $targets = $this->targets(['qbittorrent' => 24000, 'deluge' => 24101, 'rclone' => 24300]);
        $stale = \pmssLighttpdProxyRouteStale('fixtur01', $home, $targets, ['conflict' => static function (): bool { return false; }]);
        // deluge moved, invidious has a fragment but no target, rclone has a target but no fragment.
        $this->assertSame(['deluge', 'rclone', 'invidious'], $stale);
        $this->assertSame([], \pmssLighttpdProxyRouteStale('fixtur01', $home, $this->targets(['qbittorrent' => 24000, 'deluge' => 24100, 'invidious' => 24200])));
    }

    /** A route of an app that is not running has a fragment to remove even when nothing else changed. */
    public function testFragmentOfAStoppedAppIsStale(): void
    {
        [$home] = $this->fixture();
        $this->fragment($home, 'deluge', 24100);
        $this->assertSame(['deluge'], \pmssLighttpdProxyRouteStale('fixtur01', $home, $this->targets([])));
    }

    /** The managed name belongs to the renderer: any file at it, written by it or not, is removed when the route has no target. */
    public function testAFileAtAManagedNameWithoutATargetIsStale(): void
    {
        [$home] = $this->fixture();
        $this->pmssWriteFile($home.'/.lighttpd/custom.d/pmss-deluge.conf', "# not rendered here\n\$HTTP[\"url\"] =~ \"^/x/\" {\n  proxy.server = ( \"\" => (( \"host\" => \"127.0.0.1\",\n \"port\" => 24100\n )) )\n}\n");
        $this->assertSame(['deluge'], \pmssLighttpdProxyRouteStale('fixtur01', $home, $this->targets([])));
    }

    /** A route the writer yields to an account's own fragment with the same URL is not drift. */
    public function testYieldedRouteIsNotDrift(): void
    {
        [$home] = $this->fixture();
        $stale = \pmssLighttpdProxyRouteStale('fixtur01', $home, $this->targets(['deluge' => 24100]), ['conflict' => static function (): bool { return true; }]);
        $this->assertSame([], $stale);
        $stale = \pmssLighttpdProxyRouteStale('fixtur01', $home, $this->targets(['deluge' => 24100]), ['conflict' => static function (): bool { return false; }]);
        $this->assertSame(['deluge'], $stale);
    }

    /** Without a target a file or a link at the managed name is stale (an oversized file included); a directory is left alone. */
    public function testOnlyAFileOrLinkAtAManagedNameCountsWithoutATarget(): void
    {
        [$home] = $this->fixture();
        $path = $home.'/.lighttpd/custom.d/pmss-invidious.conf';
        $this->pmssWriteFile($path, str_repeat('x', 65537));
        $this->assertSame(['invidious'], \pmssLighttpdProxyRouteStale('fixtur01', $home, $this->targets([])));
        unlink($path);
        $this->assertTrue(symlink($home.'/missing-target', $path));
        $this->assertSame(['invidious'], \pmssLighttpdProxyRouteStale('fixtur01', $home, $this->targets([])));
        unlink($path);
        mkdir($path);
        $this->assertSame([], \pmssLighttpdProxyRouteStale('fixtur01', $home, $this->targets([])));
    }

    /** One render fixes every drifted route, and a pass with nothing drifted renders nothing. */
    public function testConvergeRendersOnceAndThenLeavesAMatchingAccountAlone(): void
    {
        [$home, $runtime] = $this->fixture();
        $this->fragment($home, 'deluge', 24100);
        $renders = 0;
        $targets = $this->targets(['qbittorrent' => 24000]);
        $ops = ['targets' => static function () use (&$targets): array { return $targets; }, 'holder' => static function (): string { return 'own'; },
            'refresh' => function (string $user) use (&$renders, $home, &$targets): array {
                $renders++;
                foreach (['deluge'] as $route) @unlink($home.'/.lighttpd/custom.d/pmss-'.$route.'.conf');
                $this->fragment($home, 'qbittorrent', 24000);
                return ['rc' => 0, 'timed_out' => false];
            }, 'now' => 5000, 'conflict' => static function (): bool { return false; }];
        $this->pmssWithEnv(['PMSS_RUNTIME_DIR' => $runtime], function () use ($home, $ops): void {
            \pmssLighttpdProxyRouteConverge('fixtur01', $home, $ops);
            \pmssLighttpdProxyRouteConverge('fixtur01', $home, $ops);
        });
        $this->assertSame(1, $renders);
    }

    /** Drift a render cannot resolve is retried at most every 600 s, and a render that fixes it leaves no stamp. */
    public function testUnresolvedDriftIsRetriedOnlyEveryTenMinutes(): void
    {
        [$home, $runtime] = $this->fixture();
        $renders = 0;
        $ops = ['targets' => function (): array { return $this->targets(['deluge' => 24100]); }, 'holder' => static function (): string { return 'own'; },
            'refresh' => static function () use (&$renders): array { $renders++; return ['rc' => 0, 'timed_out' => false]; },
            'conflict' => static function (): bool { return false; }];
        $this->pmssWithEnv(['PMSS_RUNTIME_DIR' => $runtime], function () use ($home, $ops): void {
            foreach ([1000, 1001, 1599, 1600, 1601] as $now) \pmssLighttpdProxyRouteConverge('fixtur01', $home, ['now' => $now] + $ops);
        });
        // 1000 renders and stamps; the next try is allowed once 600 s have passed (1600), not before.
        $this->assertSame(2, $renders);
    }

    /** Every render of the retry asks to keep an identical main config, so a retry that changes nothing restarts nothing (ADR 0407). */
    public function testEveryRenderAsksToKeepAnIdenticalMainConfig(): void
    {
        [$home, $runtime] = $this->fixture();
        $asked = [];
        $ops = ['targets' => function (): array { return $this->targets(['deluge' => 24100]); }, 'holder' => static function (): string { return 'own'; },
            'refresh' => static function (...$arguments) use (&$asked): array { $asked[] = $arguments; return ['rc' => 0, 'timed_out' => false]; },
            'conflict' => static function (): bool { return false; }];
        $this->pmssWithEnv(['PMSS_RUNTIME_DIR' => $runtime], function () use ($home, $ops): void {
            foreach ([1000, 1600] as $now) \pmssLighttpdProxyRouteConverge('fixtur01', $home, ['now' => $now] + $ops);
        });
        $this->assertSame([['fixtur01', false, true], ['fixtur01', false, true]], $asked);
    }

    /** A timed-out render writes no stamp of its own, and the account's active backoff skips every later pass. */
    public function testTimedOutRenderWritesNoStampAndAnActiveBackoffSkipsTheAccount(): void
    {
        [$home, $runtime] = $this->fixture();
        $renders = 0;
        $ops = ['targets' => function (): array { return $this->targets(['deluge' => 24100]); }, 'holder' => static function (): string { return 'own'; },
            'refresh' => static function () use (&$renders): array { $renders++; return ['rc' => 124, 'timed_out' => true]; },
            'conflict' => static function (): bool { return false; }, 'now' => 2000];
        $this->pmssWithEnv(['PMSS_RUNTIME_DIR' => $runtime], function () use ($home, $ops, &$renders): void {
            \pmssLighttpdProxyRouteConverge('fixtur01', $home, $ops);
            \pmssLighttpdProxyRouteConverge('fixtur01', $home, $ops);
            $this->assertSame(2, $renders);
            $this->assertFalse(is_file(\pmssUserWatchdogBackoffPath('fixtur01', 'proxy-route')));
            \pmssUserWatchdogBackoffRecord('fixtur01', 'lighttpd');
            \pmssLighttpdProxyRouteConverge('fixtur01', $home, $ops);
            $this->assertSame(2, $renders);
        });
    }

    /** Names that are not an account and home pairs that do not match reach no file and no render. */
    public function testInvalidAccountsAreIgnored(): void
    {
        $touched = 0;
        $ops = ['targets' => static function () use (&$touched): array { $touched++; return []; }, 'refresh' => static function () use (&$touched): array { $touched++; return []; }];
        foreach ([['', '/h/fixtur01'], ['../bad', '/h/bad'], ['fixtur02', '/h/fixtur01']] as $pair) {
            \pmssLighttpdProxyRouteConverge($pair[0], $pair[1], $ops);
        }
        $this->assertSame(0, $touched);
    }
}
