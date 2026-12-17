<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/**
 * Covers addUser nginx config verification helpers.
 */
class AddUserNginxConfigVerificationTest extends TestCase
{
    public function testCanonicalNginxConfigPathStaysInProvisioningGuards(): void
    {
        $this->pmssAssertRepoFileContainsAllStrings('scripts/lib/user/add/userConfigApply.php', ["'/etc/nginx/users/'.\$user['name']"]);
        $this->pmssAssertRepoFileContainsAllStrings('scripts/lib/user/add/artifactVerification.php', ["'/etc/nginx/users/'.\$userName"]);
    }

    public function testProvisioningFailsLoudlyWhenConfigIsMissing(): void
    {
        $this->pmssAssertRepoFileContainsAllStrings('scripts/lib/user/add/userConfigApply.php', ['nginx config missing after regeneration; aborting provisioning', "pmssAddUserFatalExit('FAIL', 'nginx config missing after regeneration; aborting provisioning', 'nginx_config_missing');"]);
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
        $this->pmssAssertRepoFileContainsOrderedStrings('scripts/addUser.php', [
            "pmssAddUserVerifyArtifactsOrFail(\$user['name'], \$homePath);",
            "finalizeProvision('SUCCESS', 'completed', 0);",
        ], '', 'artifact verification must happen before SUCCESS is reported: ');
    }

    public function testManagedNginxRestartMustSucceedBeforeSuccess(): void
    {
        $this->pmssAssertRepoFileContainsOrderedStrings('scripts/addUser.php', [
            'pmssAddUserRunRequiredProvisionStep(',
            "'Restart nginx'",
            '/scripts/util/createNginxConfig.php --user %s --restart',
            "'nginx_restart_failed'",
            "finalizeProvision('SUCCESS', 'completed', 0);",
        ]);
        $this->pmssAssertRepoFileNotContainsString('scripts/addUser.php', 'systemctl restart nginx || /etc/init.d/nginx restart || true');
    }
}
