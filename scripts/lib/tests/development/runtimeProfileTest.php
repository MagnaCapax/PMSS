<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';

// Provide a stub logger before loading the profile helpers.
if (!function_exists('logmsg')) {
    function logmsg(string $message): void
    {
        $GLOBALS['PMSS_TEST_LOGS'][] = $message;
    }
}

require_once dirname(__DIR__, 2).'/log.php';
require_once dirname(__DIR__, 2).'/update/runtime/profile.php';

class RuntimeProfileTest extends TestCase
{
    public function testDeclaredBusyExitRecordsSkipWithoutFailureWarning(): void
    {
        $logDir = $this->pmssMakeTempDir('pmss-step-skip-log-');
        $profilePath = $this->pmssMakeTempPath('pmss-step-skip-profile-', '.json');
        $code = 'require '.var_export($this->pmssRepoPath('scripts/lib/update/runtime/commands.php'), true).'; '
            .'$GLOBALS["PMSS_PROFILE"] = []; '
            .'runUserStep("account", "Checking lighttpd instance", "exit 75", [75]); '
            .'runStep("ordinary failure", "exit 75"); '
            .'runStep("ordinary success", "exit 0"); '
            .'pmssProfileSummary(); '
            .'echo "PROFILE=".json_encode($GLOBALS["PMSS_PROFILE"])."\n";';
        $result = $this->pmssExecInlinePhp($code,
            ['PMSS_LOG_DIR' => $logDir, 'PMSS_PROFILE_OUTPUT' => $profilePath, 'PMSS_DRY_RUN' => '0']
        );
        $this->assertSame(0, $result['rc'], $result['output']);
        $this->assertSame(1, substr_count($result['output'], 'Command failed (rc=75)'));
        $this->assertStringContainsString('Step status summary: 1 OK, 1 ERR, 1 SKIP', $result['output']);
        $profile = $this->pmssReadJsonArrayFile($profilePath);
        $statuses = array_column($profile, 'status');
        sort($statuses);
        $this->assertSame(['ERR', 'OK', 'SKIP'], $statuses);
        $skipped = array_values(array_filter($profile, static function (array $entry): bool {
            return $entry['status'] === 'SKIP';
        }));
        $this->assertSame(75, $skipped[0]['rc']);
    }

    private function resetState(): void
    {
        $GLOBALS['PMSS_TEST_LOGS'] = [];
        unset($GLOBALS['PMSS_PROFILE']);
        $GLOBALS['PMSS_JSON_LOG_PATH'] = null;
        $this->pmssTrackEnvOverrides([
            'PMSS_JSON_LOG' => null,
            'PMSS_PROFILE_OUTPUT' => null,
        ]);
    }

    public function testRecordProfileInitializesStoreAndAppendsEntry(): void
    {
        $this->resetState();
        $this->assertTrue(empty($GLOBALS['PMSS_PROFILE'] ?? []));

        $this->recordProfileEntry(['description' => 'Sample', 'duration' => 0.1]);

        $this->assertTrue(is_array($GLOBALS['PMSS_PROFILE']));
        $this->assertEquals(1, count($GLOBALS['PMSS_PROFILE'] ?? []));
    }

    public function testProfileSummaryOutputFileWriteDependsOnRecordedEntries(): void
    {
        foreach ([['pmss-profile-', true], ['pmss-profile-empty-', false]] as [$prefix, $hasEntry]) {
            $this->resetState();
            $tmpProfile = $this->pmssMakeTempPath($prefix);
            $this->pmssTrackEnvOverrides(['PMSS_PROFILE_OUTPUT' => $tmpProfile, 'PMSS_JSON_LOG' => null]);
            if ($hasEntry) {
                $this->recordProfileEntry(['description' => 'First', 'duration' => 0.2]);
            }

            pmssProfileSummary();

            $this->assertSame($hasEntry, file_exists($tmpProfile), 'profile output file state');
            if ($hasEntry) {
                $this->pmssReadJsonArrayFile($tmpProfile, null, 'Profile output should contain recorded entries');
            }
        }
    }

    public function testProfileSummaryToleratesMalformedEntries(): void
    {
        $this->resetState();

        $tmpJson = $this->pmssMakeTempPath('pmss-profile-json-');
        $tmpProfile = $this->pmssMakeTempPath('pmss-profile-malformed-');
        $this->pmssTrackEnvOverrides([
            'PMSS_JSON_LOG' => $tmpJson,
            'PMSS_PROFILE_OUTPUT' => $tmpProfile,
        ]);

        $stringableCommand = \pmssTestingStringableValue("cmd\ntext");
        $GLOBALS['PMSS_PROFILE'] = [
            [
                'description' => "valid\nstep",
                'command' => 'true',
                'status' => 'OK',
                'rc' => 0,
                'duration' => 0.5,
            ],
            [
                'description' => ['not' => 'scalar'],
                'command' => $stringableCommand,
                'status' => null,
                'rc' => 'bad',
                'duration' => 'bad',
            ],
            'diagnostic garbage',
        ];

        pmssProfileSummary();

        $this->assertProfileStatusCounts($tmpJson, ['OK' => 1, 'OTHER' => 1]);

        $profile = $this->pmssReadJsonArrayFile($tmpProfile, null, 'Profile output should contain normalized entries');
        $this->assertSame(2, count($profile));
        $this->assertSame('valid step', $profile[0]['description']);
        $this->pmssAssertArraySubsetSame([
            'description' => 'array', 'command' => 'cmd text', 'status' => 'OTHER', 'rc' => 0,
        ], $profile[1]);
        $this->assertEquals(0.0, $profile[1]['duration']);
    }

    public function testProfileSummaryBucketsStatusCountsInJsonEvents(): void
    {
        foreach ([
            'known statuses' => [
                [
                    ['description' => 'ok-step', 'duration' => 0.1],
                    ['description' => 'err-step', 'command' => 'false', 'status' => 'ERR', 'rc' => 1, 'duration' => 0.2],
                    ['description' => 'skip-step', 'command' => '', 'status' => 'SKIP', 'duration' => 0.3, 'dry_run' => true],
                ],
                ['OK' => 1, 'ERR' => 1, 'SKIP' => 1],
            ],
            'unknown status' => [
                [
                    ['description' => 'ok-step', 'status' => 'ok', 'duration' => 0.1],
                    ['description' => 'warn-step', 'status' => 'warn', 'duration' => 0.2],
                ],
                ['OK' => 1, 'OTHER' => 1],
            ],
        ] as $label => [$entries, $expected]) {
            $this->resetState();
            $tmpJson = $this->pmssMakeTempPath('pmss-profile-json-');
            $this->pmssTrackEnvOverrides(['PMSS_JSON_LOG' => $tmpJson]);
            foreach ($entries as $entry) {
                $this->recordProfileEntry($entry);
            }

            pmssProfileSummary();

            $this->assertTrue(file_exists($tmpJson), $label);
            $this->assertProfileStatusCounts($tmpJson, $expected);
        }
    }

    public function testProfileSummaryEncodingFailuresPreserveReports(): void
    {
        // Each text field can contain raw command bytes that are not valid UTF-8.
        foreach (['description', 'command', 'status', 'stdout_excerpt', 'stderr_excerpt', 'duration'] as $field) {
            foreach ([true, false] as $existing) {
                $this->resetState();
                $root = $this->pmssMakeTempDir('pmss-profile-encoding-');
                $path = $existing ? $root.'/report.json' : $root.'/missing/report.json';
                if ($existing) {
                    $this->pmssWriteFile($path, "prior report\n");
                    chmod($path, 0644);
                }
                $this->pmssTrackEnvOverrides(['PMSS_PROFILE_OUTPUT' => $path]);
                $GLOBALS['PMSS_PROFILE'] = [[$field => $field === 'duration' ? INF : "invalid\xFF"]];

                pmssProfileSummary();

                if ($existing) {
                    $this->assertSame("prior report\n", file_get_contents($path), $field);
                    clearstatcache(true, $path);
                    $this->assertSame(0640, fileperms($path) & 0777, $field);
                } else {
                    $this->assertFalse(file_exists(dirname($path)), $field);
                }
            }
        }
    }

    public function testProfileSummaryPreservesSuccessfulReportBytes(): void
    {
        foreach ([false, true] as $fallback) {
            $this->resetState();
            $root = $this->pmssMakeTempDir('pmss-profile-bytes-');
            $jsonPath = $root.'/events.jsonl';
            $path = $fallback ? $jsonPath.'.profile.json' : $root.'/nested/report.json';
            $this->pmssTrackEnvOverrides([
                'PMSS_JSON_LOG' => $fallback ? $jsonPath : null,
                'PMSS_PROFILE_OUTPUT' => $fallback ? null : $path,
            ]);
            $GLOBALS['PMSS_PROFILE'] = [
                ['description' => 'fast / step', 'duration' => 0.1],
                ['description' => 'slow step', 'duration' => 0.2],
            ];
            $expected = array_map('pmssProfileSummaryEntry', array_reverse($GLOBALS['PMSS_PROFILE']));

            pmssProfileSummary();

            $this->assertSame(json_encode($expected, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), file_get_contents($path));
        }
    }

    public function testProfileSummaryReportIsForRootAlsoWhenItAlreadyExists(): void
    {
        foreach ([false, true] as $exists) {
            $this->resetState();
            $path = $this->pmssMakeTempDir('pmss-profile-mode-').'/report.json';
            if ($exists) {
                $this->pmssWriteFile($path, 'report from an earlier run');
                chmod($path, 0644);
            }
            $this->pmssTrackEnvOverrides(['PMSS_PROFILE_OUTPUT' => $path, 'PMSS_JSON_LOG' => null]);
            $GLOBALS['PMSS_PROFILE'] = [['description' => 'step', 'duration' => 0.1]];

            pmssProfileSummary();

            clearstatcache(true, $path);
            $this->assertSame(0640, fileperms($path) & 0777);
            $this->pmssReadJsonArrayFile($path, null, 'Profile output should contain recorded entries');
        }
    }

    public function testProfileSummaryRefusesUnsafeReportPaths(): void
    {
        $root = $this->pmssMakeTempDir('pmss-profile-path-');
        $outside = $this->pmssWriteFile($root.'/outside.json', 'prior report');
        symlink($outside, $root.'/linked.json');
        symlink($root, $root.'/linked-dir');

        foreach ([$root.'/linked.json', $root.'/linked-dir/new.json', $root.'/../escaped.json', 'relative-report.json'] as $path) {
            $this->resetState();
            $this->pmssTrackEnvOverrides(['PMSS_PROFILE_OUTPUT' => $path]);
            $GLOBALS['PMSS_PROFILE'] = [['description' => 'step', 'duration' => 0.1]];

            pmssProfileSummary();

            $this->assertSame('prior report', file_get_contents($outside));
            $this->assertFalse(file_exists($root.'/new.json'));
        }
    }

    public function testProfileSummaryReportsFailedOutputWrite(): void
    {
        $root = $this->pmssMakeTempDir('pmss-profile-write-');
        // The suite may already have loaded the bootstrap logger, whose output path is fixed.
        // Isolate this assertion so it exercises the profile helper's file logger contract.
        $script = 'require_once '.var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).'; $root = '.var_export($root, true).';'
            .'putenv("PMSS_PROFILE_OUTPUT=".$root);'
            .'$GLOBALS["PMSS_PROFILE"] = [["description" => "step", "duration" => 0.1]];'
            .'$GLOBALS["PMSS_LOGMSG_DEFAULTS"] = ["dir" => $root, "base_name" => "profile-warning"];'
            .'$GLOBALS["PMSS_LOGMSG_USES_LOGMESSAGE"] = false;'
            .'pmssTestingStdoutCapture("pmssProfileSummary");'
            .'echo json_encode([is_dir($root), strpos((string) @file_get_contents($root."/profile-warning.log"),'
            .'"[WARN] Unable to write complete step profile report") !== false]);';
        $this->assertSame([true, true], $this->pmssRunRepoInlinePhpRequireJson('scripts/lib/update/runtime/profile.php', $script));
    }

    private function recordProfileEntry(array $overrides = []): void
    {
        pmssRecordProfile(array_replace([
            'description' => 'step',
            'command' => 'true',
            'status' => 'OK',
            'rc' => 0,
            'duration' => 0.0,
            'dry_run' => false,
            'stdout_excerpt' => '',
            'stderr_excerpt' => '',
        ], $overrides));
    }

    private function assertProfileStatusCounts(string $jsonPath, array $expected): void
    {
        $summaryEvents = array_values(array_filter(pmssJsonLineFileRead($jsonPath), static function (array $decoded): bool {
            return ($decoded['event'] ?? '') === 'profile_summary';
        }));
        $this->assertTrue(count($summaryEvents) >= 1, 'Expected at least one profile_summary JSON event');
        $last = end($summaryEvents);
        $this->assertTrue(isset($last['status_counts']) && is_array($last['status_counts']));
        foreach ($expected as $status => $count) {
            $this->assertEquals($count, $last['status_counts'][$status] ?? null);
        }
    }
}
