<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/AddUserFixture.php';

/**
 * Covers addUser nginx config verification helpers.
 */
class AddUserNginxConfigVerificationTest extends TestCase
{
    use AddUserFixture;

    public function testProvisioningFailsLoudlyWhenConfigIsMissing(): void
    {
        $missing = $this->observeUserConfigApply(['present' => []]);
        $this->assertSame(['fatal', 'FAIL', 'nginx config missing after regeneration; aborting provisioning', 'nginx_config_missing'], end($missing));
        $present = $this->observeUserConfigApply(['present' => ['/etc/nginx/users/fixtur01']]);
        $this->assertSame([], array_filter($present, static function (array $event): bool { return $event[0] === 'fatal'; }));
    }

    /** Each file a new account needs stops provisioning when it is missing, and only then. */
    public function testRequiredArtifactsStayAlongsideSuccessGuard(): void
    {
        $artifacts = ['rtorrent_config' => '.rtorrent.rc', 'lighttpd_config' => '.lighttpd.conf',
            'lighttpd_htpasswd' => '.lighttpd/.htpasswd', 'quota_snapshot' => '.quota'];
        // The stand-in for the fatal exit records instead of ending the process, so one run lists every missing file.
        $script = 'function pmssAddUserFatalExit($status, $detail, $message, $extra) { $GLOBALS["missing"][$extra["artifact"]] = [$status, $message, $extra["path"]]; }'
            .' $GLOBALS["missing"] = []; pmssAddUserVerifyArtifactsOrFail("no-such-account", getenv("FIXTURE_HOME")); echo json_encode($GLOBALS["missing"]);';

        foreach (array_merge([''], array_keys($artifacts)) as $absent) {
            $home = $this->pmssMakeTempDir('pmss-add-artifacts-');
            foreach ($artifacts as $label => $file) {
                if ($label !== $absent) $this->pmssWriteFile($home.'/'.$file, 'x');
            }
            $expected = ['nginx_config' => ['FAIL', 'missing_artifact', '/etc/nginx/users/no-such-account']];
            if ($absent !== '') $expected[$absent] = ['FAIL', 'missing_artifact', $home.'/'.$artifacts[$absent]];
            $this->assertSame($expected, $this->pmssRunRepoInlinePhpRequireJson('scripts/lib/user/add/artifactVerification.php',
                $script, ['FIXTURE_HOME' => $home]), 'absent: '.$absent);
        }
    }

    public function testAddUserVerifiesArtifactsBeforeReportingSuccess(): void
    {
        $complete = $this->observeAddUser(['present' => $this->addUserArtifacts()]);
        $steps = $this->addUserSteps($complete);
        $this->assertSame(0, $complete['exit'], implode(' | ', $steps));
        $this->assertSame('finalize SUCCESS', end($steps));
        foreach ($this->addUserArtifacts() as $missing) {
            $result = $this->observeAddUser(['present' => array_values(array_diff($this->addUserArtifacts(), [$missing]))]);
            $steps = $this->addUserSteps($result);
            $this->assertSame(1, $result['exit'], $missing);
            $this->assertSame('fatal missing_artifact', end($steps), $missing);
            $this->assertFalse(in_array('finalize SUCCESS', $steps, true), 'success must not be reported without '.$missing);
        }
    }

    public function testManagedNginxRestartMustSucceedBeforeSuccess(): void
    {
        $steps = $this->addUserSteps($this->observeAddUser(['present' => $this->addUserArtifacts()]));
        $this->assertTrue(array_search('step Restart nginx', $steps, true) < array_search('finalize SUCCESS', $steps, true), implode(' | ', $steps));
        $result = $this->observeAddUser(['present' => $this->addUserArtifacts(), 'failing' => 'createNginxConfig.php']);
        $steps = $this->addUserSteps($result);
        $this->assertSame(1, $result['exit']);
        $this->assertSame(['step Restart nginx', 'fatal nginx_restart_failed'], array_slice($steps, -2), implode(' | ', $steps));
        $this->assertFalse(in_array('finalize SUCCESS', $steps, true), 'a failed nginx restart must not be reported as success');
    }

    public function testAddUserRunsOneEnvironmentPassAfterConfiguration(): void
    {
        $steps = $this->addUserSteps($this->observeAddUser(['present' => $this->addUserArtifacts()]));
        $this->assertSame(1, count(array_keys($steps, 'environment', true)));
        $this->assertTrue(array_search('config', $steps, true) < array_search('environment', $steps, true));
        $this->assertTrue(array_search('environment', $steps, true) < array_search('step Start lighttpd', $steps, true), 'services start after the environment pass');
        $failed = $this->observeAddUser(['present' => $this->addUserArtifacts(), 'environmentOk' => false]);
        $steps = $this->addUserSteps($failed);
        $this->assertSame('fatal web_root_convergence_failed', end($steps));
        $this->assertFalse(in_array('step Start lighttpd', $steps, true), 'no service starts after a failed environment pass');
    }
}
