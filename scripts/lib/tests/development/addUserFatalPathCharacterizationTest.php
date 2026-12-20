<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';

final class AddUserFatalPathCharacterizationTest extends LibraryFixtureTestCase
{
    public function testFatalExitEmitsFatalSummaryAndJsonMarkers(): void
    {
        $result = $this->fatalExitHarness(array(
            'detail' => 'User already exists; refusing to overwrite',
            'message' => 'user_exists',
        ));

        $this->assertSame(1, $result['rc']);
        $this->assertStringContainsAllStrings(['FATAL: User already exists; refusing to overwrite', '###ADDUSER:ERROR user=fixtur01'], $result['output']);
        $this->assertTrue(strpos($result['output'], 'FATAL: User already exists; refusing to overwrite') < strpos($result['output'], '###ADDUSER:ERROR user=fixtur01'));
        $this->assertTrue(is_array($result['summary_json']), 'Expected fatal exit to emit a JSON summary line');
        $this->pmssAssertArraySubsetSame(['status' => 'ERROR', 'message' => 'user_exists'], $result['summary_json']);
    }

    public function testFatalExitAddsExtraSummaryFieldsToJsonPayload(): void
    {
        $result = $this->fatalExitHarness(array(
            'detail' => 'Invalid username "fixtur01/evil": slash not allowed',
            'message' => 'invalid_username',
            'extra' => array(
                'reason' => 'invalid_character',
                'detail' => 'slash not allowed',
            ),
        ));

        $this->pmssAssertArraySubsetSame(['reason' => 'invalid_character', 'detail' => 'slash not allowed',
            'message' => 'invalid_username'], $result['summary_json']);
    }

    public function testFatalExitWritesOptionalStderrLineForAutomation(): void
    {
        $result = $this->fatalExitHarness(array(
            'detail' => 'Invalid username "fixtur01/evil": slash not allowed',
            'message' => 'invalid_username',
            'stderr' => 'ERROR: Invalid username "fixtur01/evil": slash not allowed',
        ));

        $this->assertStringContainsAllStrings(['ERROR: Invalid username "fixtur01/evil": slash not allowed', '###ADDUSER_JSON:'], $result['output']);
        $this->assertStringContainsString('ERROR: Invalid username "fixtur01/evil": slash not allowed', $result['stderr']);
    }

    /** Provisioning stops with a fatal exit when the nginx config is not there after regeneration; a present one lets it finish. */
    public function testUserConfigApplyAbortsWhenTheNginxConfigIsMissingAfterRegeneration(): void
    {
        $home = $this->pmssMakeTempDir('pmss-adduser-apply-');
        $script = $this->pmssLibraryFixture('AddUserApplyFixture', 'scripts/lib/user/add/userConfigApply.php', "\n".<<<'PHP'
class users { public function addUser($name, $payload) { $GLOBALS['calls'][] = ['addUser', $name]; } }
function pmssEnsureIntelRenderNodeDenies($logger) { $GLOBALS['calls'][] = ['render-node-policy']; }
function runProvisionStep($description, $command, $logCommand = null, $stdin = null) { $GLOBALS['calls'][] = ['step', $description]; return 0; }
function pmssAddUserRunRequiredProvisionStep($description, $command, $failure, $code, $logCommand = null, $stdin = null) { runProvisionStep($description, $command); }
function pmssAddUserFatalExit($status, $detail, $message) { $GLOBALS['calls'][] = ['fatal', $message]; throw new \RuntimeException($message); }
function logProvisionMessage($message) {}
function pmssUpdateQbittorrentPassword($user, $password) { $GLOBALS['calls'][] = ['password-sync', $user]; return true; }
function is_file($path) { return $path === '/etc/nginx/users/fixtur01' && !empty($GLOBALS['nginxConfigPresent']); }
PHP);
        $script .= FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([false, true] as $present) {
    $GLOBALS['nginxConfigPresent'] = $present;
    $GLOBALS['calls'] = [];
    try {
        pmssAddUserUserConfigApply(new users(), ['name' => 'fixtur01', 'memory' => 1024, 'quota' => 100, 'password' => 'fixture-credential'], getenv('FIXTURE_HOME'));
    } catch (\RuntimeException $stop) {
    }
    $rows[] = $GLOBALS['calls'];
}
PHP);
        [$missing, $present] = $this->pmssRunInlinePhpJson($script, ['FIXTURE_HOME' => $home]);
        $steps = static function (array $calls): array {
            return array_values(array_map(static function ($call) { return $call[1] ?? $call[0]; }, array_filter($calls, static function ($call) { return $call[0] === 'step'; })));
        };
        $this->assertSame(['nginx_config_missing'], array_values(array_map(static function ($call) { return $call[1]; }, array_filter($missing, static function ($call) { return $call[0] === 'fatal'; }))));
        $this->assertTrue(in_array('Regenerate nginx config', $steps($missing), true), 'the nginx config was regenerated first');
        $this->assertSame([], array_filter($missing, static function ($call) { return $call[0] === 'password-sync'; }), 'nothing continues after the abort');
        $this->assertSame([], array_filter($present, static function ($call) { return $call[0] === 'fatal'; }));
        $this->assertSame([['password-sync', 'fixtur01']], array_values(array_filter($present, static function ($call) { return $call[0] === 'password-sync'; })));
    }

    /**
     * @param array<string,mixed> $overrides
     *
     * @return array<string,mixed>
     */
    private function fatalExitHarness(array $overrides = array()): array
    {
        $options = array_merge(
            array(
                'status' => 'ERROR',
                'user' => 'fixtur01',
                'detail' => 'fatal detail',
                'message' => 'fatal_message',
                'extra' => array(),
                'stderr' => null,
                'steps' => 3,
                'ok' => 2,
                'err' => 1,
                'last_error' => 'step rc=1',
            ),
            $overrides
        );

        $provisionLogPath = $this->pmssMakeTempFile('pmss-adduser-provision-log-');
        $userLogPath = $this->pmssMakeTempFile('pmss-adduser-user-log-');
        $stderrPath = $this->pmssMakeTempFile('pmss-adduser-stderr-');
        $scriptPath = $this->pmssMakeTempPhpPath('pmss-adduser-fatal-', 'harness');
        $libraryPath = $this->pmssRepoPath('scripts/lib/user/add/provisioningRuntime.php');

        file_put_contents($scriptPath, implode("\n", array(
            '<?php',
            "if (!function_exists('pmssLogAppendTimestampedLine')) {",
            "function pmssLogAppendTimestampedLine(string \$path, string \$message, string \$timestampFormat = '[Y-m-d H:i:s] ', string \$prefix = '', ?int \$mode = null): bool",
            '{',
            "    return file_put_contents(\$path, date('Y-m-d H:i:s').' '.\$prefix.\$message.PHP_EOL, FILE_APPEND) !== false;",
            '}',
            '}',
            'function pmssUserBaseContext(string $action, string $phase, string $username, array $extra = array()): array',
            '{',
            "    return array_merge(array('action' => \$action, 'phase' => \$phase, 'username' => \$username), \$extra);",
            '}',
            'function pmssUserWriteLogs(array $payload): void',
            '{',
            '    file_put_contents('.var_export($userLogPath, true).', json_encode($payload, JSON_UNESCAPED_SLASHES).PHP_EOL, FILE_APPEND);',
            '}',
            'function pmssUserLifecycleContextLog($action, $phase, $username, $extra): void',
            '{',
            '    pmssUserWriteLogs(pmssUserBaseContext($action, $phase, $username, $extra));',
            '}',
            'require '.var_export($libraryPath, true).';',
            '$user = array('.var_export('name', true).' => '.var_export((string) $options['user'], true).');',
            '$provisionStart = microtime(true) - 1;',
            '$provisionStats = array('.var_export('steps', true).' => '.(int) $options['steps'].', '.var_export('ok', true).' => '.(int) $options['ok'].', '.var_export('err', true).' => '.(int) $options['err'].', '.var_export('last_error', true).' => '.var_export($options['last_error'], true).');',
            '$provisionFinalized = false;',
            'pmssAddUserFatalExit('.var_export((string) $options['status'], true).', '.var_export((string) $options['detail'], true).', '.var_export((string) $options['message'], true).', '.var_export($options['extra'], true).', '.var_export($options['stderr'], true).');',
        ))."\n");

        $result = $this->pmssExecShellCommand(
            escapeshellarg(PHP_BINARY).' '.escapeshellarg($scriptPath),
            array(
                'PMSS_ADDUSER_LOG_PATH' => $provisionLogPath,
                'PMSS_TEST_MODE' => '1',
            ),
            '2>'.escapeshellarg($stderrPath)
        );

        $result['stderr'] = (string) @file_get_contents($stderrPath);
        $result['provision_log'] = (string) @file_get_contents($provisionLogPath);
        $result['user_log_lines'] = @file($userLogPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: array();
        foreach (explode("\n", trim($result['output'])) as $line) {
            if (strpos($line, '###ADDUSER_JSON:') !== 0) {
                continue;
            }

            $result['summary_json'] = $this->pmssDecodeJsonArray(
                substr($line, strlen('###ADDUSER_JSON:')),
                'Expected fatal exit JSON line to decode'
            );
            return $result;
        }

        throw new \AssertionError('Expected fatal exit JSON summary in output: '.$result['output']);
    }

}
