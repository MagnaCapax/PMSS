<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/** Legacy Welcome mutations share the panel's POST/XHR contract. */
class WelcomeLegacyActionGuardTest extends TestCase
{
    public function testRestoreAndRotateCallGuardBeforeMutation(): void
    {
        $this->pmssWithCustomerPanelRender(function (string $home, callable $render, string $runRoot): void {
            // The legacy forms live in the page variant without the configure page.
            $this->assertTrue(unlink($home.'/www/configure.php'));
            $prepend = $runRoot.'/post.php';
            $this->pmssWriteFile($prepend, '<?php require '.var_export($runRoot.'/php-cli-bootstrap.php', true).'; $_POST = json_decode((string) getenv("POST_BODY"), true);');
            $request = function (string $query, array $post, bool $xhr) use ($home, $prepend, $runRoot): string {
                $env = ['HOME' => $home, 'USER' => 'renderuser', 'PMSS_HOME_DIR' => $runRoot.'/home', 'PMSS_TEST_MODE' => '1', 'REQUEST_METHOD' => 'POST',
                    'QUERY_STRING' => $query, 'SERVER_NAME' => 'render.test', 'POST_BODY' => json_encode($post)];
                if ($xhr) $env['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
                return $this->pmssRunShellCommand('sh -c '.escapeshellarg('cd '.escapeshellarg($home.'/www').' && '.$this->pmssBuildArgvCommand([PHP_BINARY, '-d', 'allow_url_fopen=0',
                    '-d', 'auto_prepend_file='.$prepend, 'welcome.php'])), $env, '2>/dev/null');
            };
            // A POST without the XHR marker stops before the page, so before any restore or password rotation.
            $this->assertSame('', $request('restore=config', ['archivePath' => '/nonexistent'], false), 'restore without the marker');
            $this->assertSame('', $request('', ['delugePasswordRotate' => '1'], false), 'rotate without the marker');
            // With the marker, a rotation still needs the account password: without it, or with a wrong one, nothing changes and nothing is shown.
            $auth = $home.'/.config/deluge/auth';
            $before = (string) file_get_contents($auth);
            foreach ([[], ['password' => 'wrong'], ['password' => ['array']]] as $credentials) {
                $page = $request('', ['delugePasswordRotate' => '1'] + $credentials, true);
                $this->assertStringContainsString('The password you entered was not accepted. Nothing was changed.', $page, 'rotate without the account password');
                $this->assertStringNotContainsString('test-deluge-password', $page);
            }
            $this->assertSame($before, (string) file_get_contents($auth), 'a refused rotation leaves the auth file as it was');
            // The same restore request with the marker is processed: the page answers it.
            $this->assertStringContainsString('Restore not run:', $request('restore=config', ['archivePath' => '/nonexistent'], true));
            // A plain visit explains the restore form and never restores anything.
            $this->assertStringContainsString('Use the restore form to choose an uploaded backup archive.', $render('welcome.php', ['minBytes' => 5000, 'query' => 'restore=config'])['stdout']);
        });
    }

    public function testLegacyFormsSendRequestedWithHeader(): void
    {
        $page = $this->pmssWithCustomerPanelRender(function (string $home, callable $render): string {
            $this->assertTrue(unlink($home.'/www/configure.php'));
            return $render('welcome.php', ['minBytes' => 5000, 'query' => ''])['stdout'];
        });
        $this->assertTrue(preg_match_all('/<form\b[^>]*method="post"[^>]*>/i', $page, $forms) >= 1, 'the page carries its legacy post forms');
        foreach ($forms[0] as $form) {
            $this->assertStringContainsString('onsubmit="return pmssWelcomeActionSubmit(this)"', $form, 'every legacy form is submitted by the script');
        }
        $this->assertSame(1, preg_match('/function pmssWelcomeActionSubmit\(form\) \{(.*?)return false;/s', $page, $handler), 'the submit handler is on the page');
        $this->assertStringContainsString('X-Requested-With', $handler[1], 'the handler marks its request, or the guard refuses every legitimate user');
    }

    public function testHeaderlessPostStopsBeforeMutationAndHeaderedPostContinues(): void
    {
        $guard = $this->pmssRepoPath('etc/skel/www/scriptsIncFrontend.php');
        $sentinel = $this->pmssMakeTempDir('pmss-welcome-guard-').'/mutation';
        foreach (['GET', 'POST', 'POST-XHR'] as $case) {
            @unlink($sentinel);
            $script = <<<'PHP'
$_SERVER = ['REQUEST_METHOD' => %s];
if (%s === 'POST-XHR') $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
require %s;
http_response_code(200);
register_shutdown_function(function () { echo json_encode([http_response_code(), file_exists(%s)]); });
pmssFrontendPostActionRequired();
file_put_contents(%s, 'changed');
PHP;
            $run = $this->pmssExecInlinePhp(sprintf(
                $script, var_export($case === 'POST-XHR' ? 'POST' : $case, true), var_export($case, true),
                var_export($guard, true), var_export($sentinel, true), var_export($sentinel, true)
            ));
            $this->assertSame(0, $run['rc']);
            $this->pmssAssertArraySubsetSame([$case === 'GET' ? 405 : ($case === 'POST' ? 403 : 200), $case === 'POST-XHR'],
                $this->pmssDecodeJsonArray($run['output']));
        }
    }
}
