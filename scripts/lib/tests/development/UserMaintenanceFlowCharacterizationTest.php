<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once __DIR__.'/../../update/userMaintenance.php';

/** Characterize the single maintenance queue using deterministic, in-memory observations. */
class UserMaintenanceFlowCharacterizationTest extends LibraryFixtureTestCase
{
    public function testSortedQueuePreservesStagesCommandArgumentsAndSummaryFieldOrder(): void
    {
        $result = $this->trace(['users' => ['fixtur10', 'fixtur02']]);
        $summary = ['total' => 2, 'processed' => 2, 'skipped' => 0, 'skip_reasons' => []];
        $this->pmssAssertArraySubsetSame(['summary' => $summary,
            'json' => ['event' => 'user_maintenance_summary', 'status' => 'ok'] + $summary], $result);
        $this->assertSame(['fixtur02', 'fixtur10'], array_column($this->events($result, 'resume'), 1));
        $accountEvents = array_values(array_filter($result['events'], static function ($row): bool {
            return isset($row[1]) && $row[1] === 'fixtur02';
        }));
        $this->assertSame(['resume', 'reset', 'heal', 'quota', 'environment', 'docker', 'post', 'post',
            'user_log', 'lighttpd', 'profile', 'marker'], array_column($accountEvents, 0));
        $this->assertSame([
            ['post', 'fixtur02', 'Synchronizing per-user htpasswd', "/scripts/util/checkUserHtpasswd.php 'fixtur02'", []],
            ['post', 'fixtur02', 'Checking lighttpd instance', "/scripts/cron/checkLighttpdInstances.php 'fixtur02'", [75]],
        ], array_slice($this->events($result, 'post'), 0, 2));
        $this->pmssAssertArraySubsetSame([8 => ['user_log', 'fixtur02', 'update-step2: user maintenance finished (1.00s)'], 10 => ['profile', 'fixtur02', ['updateUser fixtur02', '', 'OK', 0, 1, false]]], $accountEvents);
        $this->assertSame('', $result['output']);
    }

    public function testInvalidEntriesRetainReasonsAndNeverReachAccountWork(): void
    {
        foreach (['' => 'empty username entry', " \t" => 'empty username entry', 'bad;user' => 'invalid username',
            '../fixtur01' => 'invalid username'] as $user => $reason) {
            $result = $this->trace(['users' => [$user]]);
            $label = trim($user) === '' ? '(empty)' : $user;
            $this->assertSame(['total' => 1, 'processed' => 0, 'skipped' => 1,
                'skip_reasons' => [$label.': '.$reason]], $result['summary']);
            foreach (['resume', 'reset'] as $event) $this->assertSame([], $this->events($result, $event), $event);
            $this->assertSame(['log', "[WARN] Account '{$label}' skipped during environment refresh: {$reason}"],
                $this->events($result, 'log')[1]);
        }
        $this->assertSame(['total' => 1, 'processed' => 1, 'skipped' => 0, 'skip_reasons' => []],
            $this->trace(['users' => [' fixtur01 ']])['summary']);
    }

    public function testResumeAndPackageChangeGatesKeepTheirShortCircuitOrder(): void
    {
        foreach ([
            [false, true, false, 1, 1, 1], [true, true, false, 1, 1, 0],
            [true, false, false, 0, 1, 0], [false, false, false, 0, 1, 0],
            // After a Docker package change an account that was already done gets the whole refresh again.
            [true, true, true, 1, 1, 1], [true, false, true, 0, 1, 0],
        ] as [$resumed, $heal, $changed, $processed, $healCalls, $markers]) {
            $result = $this->trace(['resumed' => $resumed ? ['fixtur01'] : [], 'heal' => $heal, 'docker_changed' => $changed]);
            $this->assertSame($processed, $result['summary']['processed']);
            $this->assertSame($healCalls, count($this->events($result, 'heal')));
            $this->assertSame($markers, count($this->events($result, 'marker')));
            if (!$processed) {
                $this->assertSame(['fixtur01: UserMaintenanceFlowFixture\\RuntimeException: cgroup slice memory policy refresh failed'],
                    $result['summary']['skip_reasons']);
                $this->assertSame([], $this->events($result, 'quota'));
            }
        }
    }

    public function testOptionalCheckAvailabilityAndBusyExitPolicyRetainTheirOwnLabels(): void
    {
        $paths = ['/scripts/util/checkUserHtpasswd.php', '/scripts/cron/checkLighttpdInstances.php'];
        $labels = ['Legacy htpasswd sync', 'Lighttpd instance check'];
        foreach ([[], [$paths[0]], [$paths[1]], $paths] as $helpers) {
            $result = $this->trace(['helpers' => $helpers]);
            $this->assertSame($helpers, array_map(static function ($row): string {
                return explode(' ', $row[3], 2)[0];
            }, $this->events($result, 'post')));
            $phases = ['Environment (HTTP/ruTorrent/permissions + linger/systemd/rootless Docker)'];
            foreach ($paths as $index => $path) if (in_array($path, $helpers, true)) $phases[] = $labels[$index];
            $this->assertSame(['log', 'Updating user fixtur01 phases: '.implode(', ', $phases)], $this->events($result, 'log')[1]);
        }
        foreach ([0 => 0, 1 => 2, 75 => 1, 127 => 2] as $rc => $warnings) {
            $result = $this->trace(['post_rc' => $rc]);
            $messages = array_column($this->events($result, 'user_log'), 2);
            $this->assertSame($warnings, count(array_filter($messages, static function ($message): bool {
                return strpos($message, '[WARN]') === 0;
            })));
            $this->assertSame(1, count($this->events($result, 'marker')));
        }
    }

    public function testIncompleteLighttpdRemainsProcessedAndKeepsTheRunWarning(): void
    {
        $result = $this->trace(['users' => ['fixtur01', 'fixtur02'], 'incomplete' => ['fixtur01']]);
        $this->assertSame(['total' => 2, 'processed' => 2, 'skipped' => 0, 'skip_reasons' => []], $result['summary']);
        $this->assertSame('warn', $result['json']['status']);
        $this->assertSame([['marker', 'fixtur02']], $this->events($result, 'marker'));
        $this->assertSame(['profile', 'fixtur01', ['updateUser fixtur01', '', 'ERR', 1, 1, false]], $this->events($result, 'profile')[0]);
        $this->assertSame(['log', '[WARN] Processed 2 of 2 users'], end($result['events']));
    }

    public function testThrowablesSkipOnlyTheAffectedAccountButResetRemainsOutsideTheCatch(): void
    {
        foreach (['environment', 'docker', 'post', 'user_log', 'lighttpd', 'profile', 'marker'] as $fault) {
            $result = $this->trace(['users' => ['fixtur01', 'fixtur02'], 'fault' => $fault]);
            $this->assertSame(['total' => 2, 'processed' => 1, 'skipped' => 1,
                'skip_reasons' => ['fixtur01: Error: fixture fault']], $result['summary'], $fault);
            $this->assertSame('warn', $result['json']['status']);
            $this->assertTrue(in_array(['marker', 'fixtur02'], $result['events'], true));
        }
        $result = $this->trace(['fault' => 'reset']);
        $this->pmssAssertArraySubsetSame(['thrown' => ['Error', 'fixture fault'], 'summary' => null, 'json' => null], $result);
    }

    /** Update step 2 holds root cron off, so an account whose refresh threw or returned false still gets the lighttpd check cron would have run. */
    public function testAbortedEnvironmentStepStillChecksLighttpdAndKeepsTheSkip(): void
    {
        $ofFixtur01 = static function (array $rows): array {
            return array_values(array_filter($rows, static function ($row): bool { return ($row[1] ?? '') === 'fixtur01'; }));
        };
        $result = $this->trace(['users' => ['fixtur01', 'fixtur02'], 'fault' => 'environment']);
        $this->assertSame(['total' => 2, 'processed' => 1, 'skipped' => 1, 'skip_reasons' => ['fixtur01: Error: fixture fault']], $result['summary']);
        $this->assertSame([['post', 'fixtur01', 'Checking lighttpd instance', "/scripts/cron/checkLighttpdInstances.php 'fixtur01'", [75]]],
            $ofFixtur01($this->events($result, 'post')));
        foreach (['docker', 'marker'] as $event) $this->assertSame([], $ofFixtur01($this->events($result, $event)), $event);
        $this->assertTrue(in_array(['marker', 'fixtur02'], $result['events'], true));

        // A check that itself fails must not replace the reason the account was skipped for.
        $result = $this->trace(['fault' => 'environment', 'post_throw' => true]);
        $this->assertSame(['fixtur01: Error: fixture fault'], $result['summary']['skip_reasons']);

        // Only the lighttpd check is cron's job: without that helper nothing runs.
        $this->assertSame([], $this->events($this->trace(['fault' => 'environment', 'helpers' => ['/scripts/util/checkUserHtpasswd.php']]), 'post'));
        // A refresh that returned false (web root not reconciled, suspended) is checked too, keeps its reason and stops before docker and the marker.
        foreach (['web-root-reconcile-failed', 'suspended'] as $reason) {
            $result = $this->trace(['environment_ok' => false, 'reason' => $reason]);
            $this->assertSame([['post', 'fixtur01', 'Checking lighttpd instance', "/scripts/cron/checkLighttpdInstances.php 'fixtur01'", [75]]], $this->events($result, 'post'), $reason);
            $this->assertSame(['fixtur01: UserMaintenanceFlowFixture\\RuntimeException: user environment convergence failed: '.$reason], $result['summary']['skip_reasons']);
            foreach (['docker', 'marker'] as $event) $this->assertSame([], $this->events($result, $event), $event);
        }
    }

    /**
     * A lighttpd still down after its account's turn is checked again, at most once per 900 s of the run, while the queue goes on:
     * root cron is off until it ends. Eight accounts, the clock moves tick seconds per account turn.
     */
    public function testLighttpdThatStaysDownIsCheckedAgainOncePerIntervalWhileTheQueueRuns(): void
    {
        $users = ['fixtur01', 'fixtur02', 'fixtur03', 'fixtur04', 'fixtur05', 'fixtur06', 'fixtur07', 'fixtur08'];
        // Account turn at which each check of $account ran: the last account that had started when it fired.
        $checkTurns = function (array $result, string $account): array {
            $turns = [];
            $current = '';
            foreach ($result['events'] as $row) {
                if ($row[0] === 'resume') $current = $row[1];
                if ($row[0] === 'post' && $row[1] === $account && $row[2] === 'Checking lighttpd instance') $turns[] = $current;
            }
            return $turns;
        };
        // Stays down: its own check in its turn, then one retry whenever 900 s of the run have passed, before the next account starts.
        $down = $this->trace(['users' => $users, 'tick' => 500, 'down' => ['fixtur01', 'fixtur02', 'fixtur03'], 'parked' => ['fixtur02']]);
        $this->assertSame(['fixtur01', 'fixtur03', 'fixtur05', 'fixtur07'], $checkTurns($down, 'fixtur01'));
        // Another account's start-up failure shares the schedule; a parked account and a running one are never retried.
        $this->assertSame(['fixtur03', 'fixtur05', 'fixtur07'], array_slice($checkTurns($down, 'fixtur03'), 0, 3));
        $this->assertSame(['fixtur02'], $checkTurns($down, 'fixtur02'));
        $this->assertSame(['fixtur04'], $checkTurns($down, 'fixtur04'));
        $this->assertSame(8, $down['summary']['processed']);
        // Up after the second retry: no further check.
        $healed = $this->trace(['users' => $users, 'tick' => 500, 'down' => ['fixtur01'], 'heals_after' => ['fixtur01' => 3]]);
        $this->assertSame(['fixtur01', 'fixtur03', 'fixtur05'], $checkTurns($healed, 'fixtur01'));
        // An account whose refresh aborted and whose lighttpd is down is retried the same way.
        $aborted = $this->trace(['users' => $users, 'tick' => 500, 'down' => ['fixtur01'], 'fault' => 'environment']);
        $this->assertSame(['fixtur01', 'fixtur03', 'fixtur05', 'fixtur07'], $checkTurns($aborted, 'fixtur01'));
        $this->assertSame(1, $aborted['summary']['skipped']);
        // Less than 900 s of queue: nothing to retry yet.
        $this->assertSame(['fixtur01'], $checkTurns($this->trace(['users' => $users, 'tick' => 100, 'down' => ['fixtur01']]), 'fixtur01'));
        // A probe that throws never stops the queue and never starts a retry.
        $probe = $this->trace(['users' => $users, 'tick' => 500, 'down' => ['fixtur01'], 'probe_throws' => true]);
        $this->assertSame(8, $probe['summary']['processed']);
        $this->assertSame(['fixtur01'], $checkTurns($probe, 'fixtur01'));
        // Nothing noted when every lighttpd runs.
        $this->assertSame(['fixtur01'], $checkTurns($this->trace(['users' => $users, 'tick' => 500]), 'fixtur01'));
    }

    public function testEnvironmentFailureReasonsRetainOriginalBytesAndStopBeforeDocker(): void
    {
        foreach ([null, '', '  ', 'home-missing', ' home-missing '] as $reason) {
            $result = $this->trace(['environment_ok' => false, 'reason' => $reason]);
            $message = 'user environment convergence failed'.(is_string($reason) && trim($reason) !== '' ? ': '.$reason : '');
            $this->assertSame(['fixtur01: UserMaintenanceFlowFixture\\RuntimeException: '.$message], $result['summary']['skip_reasons']);
            foreach (['docker', 'marker'] as $event) $this->assertSame([], $this->events($result, $event), $event);
        }
    }

    public function testPruneGatesEmptyRunsAndTtyPresentationKeepTheirContracts(): void
    {
        foreach ([[false, false, 1], [true, false, 0], [false, true, 0]] as [$dry, $testing, $prunes]) {
            $result = $this->trace(['users' => [], 'dry' => $dry, 'testing' => $testing]);
            $this->assertSame(['total' => 0, 'processed' => 0, 'skipped' => 0, 'skip_reasons' => []], $result['summary']);
            $this->assertSame('ok', $result['json']['status']);
            $this->assertSame($prunes, count($this->events($result, 'prune')));
        }
        $result = $this->trace(['tty' => true]);
        $this->assertSame("\n<35>Updating user fixtur01</35>\n"
            ."  <33>* Environment (HTTP/ruTorrent/permissions + linger/systemd/rootless Docker)</33>\n"
            ."  <33>* Legacy htpasswd sync</33>\n  <33>* Lighttpd instance check</33>\n", $result['output']);
    }

    private function events(array $result, string $event): array
    {
        return array_values(array_filter($result['events'], static function ($row) use ($event): bool { return $row[0] === $event; }));
    }

    /** Load the real queue and account sequence; every external action below records only data. */
    private function trace(array $config): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('UserMaintenanceFlowFixture', 'scripts/lib/update/userMaintenance.php', <<<'PHP'
\putenv('PMSS_TEST_MODE=1');
\putenv('PMSS_DRY_RUN=0');
const PMSS_CRON_LOCK_BUSY_EXIT = 75;
class RuntimeException extends \RuntimeException {}
class UserConfigStore {}
class users { public static function listHomeUsers() { return $GLOBALS['config']['users'] ?? ['fixtur01']; } }
function effect($stage, $user) {
    $GLOBALS['events'][] = [$stage, $user];
    if (($GLOBALS['config']['fault'] ?? '') === $stage && $user === 'fixtur01') throw new \Error('fixture fault');
}
function pmssEnvFlagEnabled($key) { return $key === 'PMSS_DRY_RUN' ? ($GLOBALS['config']['dry'] ?? false) : ($GLOBALS['config']['testing'] ?? true); }
function getenv($key) { return !empty($GLOBALS['config']['docker_changed']) ? '1' : '0'; }
function pmssUserMaintenancePruneStaleLinger() { effect('prune', ''); return 3; }
function pmssUserRefreshSignature($sha) { effect('signature', $sha); return 'signature-'.$sha; }
function pmssValidateUsername($user) { return preg_match('/^fixtur[0-9]{2}$/', $user) === 1; }
function pmssUserRefreshAlreadyDone($user, $signature) { $GLOBALS['turns']++; effect('resume', $user); return in_array($user, $GLOBALS['config']['resumed'] ?? [], true); }
function pmssUserCgroupSliceSelfHeal($user, $store) { effect('heal', $user); return $GLOBALS['config']['heal'] ?? true; }
function pmssUserMaintenanceRepairLegacyCpuQuota($user) { effect('quota', $user); }
function pmssUserLighttpdRefreshFailed($user, $value = null) {
    effect($value === null ? 'lighttpd' : 'reset', $user);
    return $value === null && in_array($user, $GLOBALS['config']['incomplete'] ?? [], true);
}
function pmssUpdateUserEnvironment($user, $sha, &$reason) {
    effect('environment', $user); $reason = $GLOBALS['config']['reason'] ?? null;
    return $GLOBALS['config']['environment_ok'] ?? true;
}
function pmssEnsureLingerAndDocker($user) { effect('docker', $user); }
function pmssBuildCommand($path, $args) { return $path.' '.escapeshellarg($args[0]); }
function runUserStep($user, $label, $command, $skip) {
    effect('post', $user); $GLOBALS['events'][count($GLOBALS['events']) - 1] = ['post', $user, $label, $command, $skip];
    if (!empty($GLOBALS['config']['post_throw'])) throw new \Error('post fault');
    if (strpos($command, 'checkLighttpdInstances') !== false) {
        $GLOBALS['checks'][$user] = ($GLOBALS['checks'][$user] ?? 0) + 1;
        if ($GLOBALS['checks'][$user] >= ($GLOBALS['config']['heals_after'][$user] ?? PHP_INT_MAX)) $GLOBALS['healed'][] = $user;
    }
    return $GLOBALS['config']['post_rc'] ?? 0;
}
function pmssUserLog($user, $message) {
    // Abort logging fails once: the catch's own warning must remain observable.
    $fault = ($GLOBALS['config']['fault'] ?? '') === 'user_log' && $user === 'fixtur01' && empty($GLOBALS['logFaulted']);
    $GLOBALS['events'][] = ['user_log', $user, $message];
    if ($fault) { $GLOBALS['logFaulted'] = true; throw new \Error('fixture fault'); }
}
function logMessage($message) { $GLOBALS['events'][] = ['log', $message]; }
function pmssLogJson($payload) { $GLOBALS['json'] = $payload; }
function pmssCommandProfileRecord(...$args) {
    $user = substr($args[0], strlen('updateUser '));
    // A failed completed-pass profile still permits the catch's error profile.
    if (count($args) === 6) effect('profile', $user);
    else $GLOBALS['events'][] = ['profile', $user];
    $GLOBALS['events'][count($GLOBALS['events']) - 1] = ['profile', $user, $args];
}
function pmssUserRefreshMarkDone($user, $signature) { effect('marker', $user); }
function pmssUserRefreshStateRestrict() {}
// Lighttpd retry state: accounts in config[down] have no process until a lighttpd check has run heals_after[user] times.
function pmssResolvePathFromEnv($key, $default) { return $default; }
function pmssLighttpdWatchdogRetryAllowed($user, $homeRoot) { return !in_array($user, $GLOBALS['config']['parked'] ?? [], true); }
function pmssUserWatchdogProcessRunning($user, $name) { if (!empty($GLOBALS['config']['probe_throws'])) throw new \Error('probe fault'); return !in_array($user, $GLOBALS['config']['down'] ?? [], true) || in_array($user, $GLOBALS['healed'], true); }
// One account per tick seconds: the clock moves when an account starts its turn.
function time() { return 1000000 + $GLOBALS['turns'] * ($GLOBALS['config']['tick'] ?? 0); }
function pmssStreamIsTty($stream) { return $GLOBALS['config']['tty'] ?? false; }
function pmssCliAnsiStyle($text, $color) { return '<'.$color.'>'.$text.'</'.$color.'>'; }
function pmssLogWhitespaceCollapse($text) { return preg_replace('/\s+/', ' ', $text); }
function microtime($asFloat) { return (float) ++$GLOBALS['clock']; }
function is_file($path) { return in_array($path, $GLOBALS['config']['helpers'] ?? ['/scripts/util/checkUserHtpasswd.php', '/scripts/cron/checkLighttpdInstances.php'], true); }
PHP
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/outputFixture.php'), true).';$GLOBALS["config"] = '.var_export($config, true).';'
            .'$GLOBALS["events"] = []; $GLOBALS["clock"] = 0; $GLOBALS["json"] = null; $GLOBALS["turns"] = 0; $GLOBALS["healed"] = []; $GLOBALS["checks"] = [];', ['users/maintenanceAccount.php']).<<<'PHP'
[[$summary, $thrown], $output] = \pmssTestingStdoutCapture('pmssTestingOperationSnapshot', [__NAMESPACE__.'\\pmssUpdateAllUsers', ['index-sha']]);
echo json_encode(['summary' => $summary, 'events' => $GLOBALS['events'], 'json' => $GLOBALS['json'], 'output' => $output, 'thrown' => $thrown]);
PHP);
    }
}
