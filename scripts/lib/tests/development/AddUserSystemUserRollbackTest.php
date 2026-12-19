<?php
/** Verify unknown useradd status arms rollback only for newly present state. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';

class AddUserSystemUserRollbackTest extends LibraryFixtureTestCase
{
    public function testCreationStatusAndPartialStateKeepFailureAndRollbackBoundaries(): void
    {
        $cases = [];
        foreach ([-1, 0, 9, 12, 1] as $rc) {
            foreach ([false, true] as $account) {
                foreach ([false, true] as $home) {
                    $cases[] = [$rc, $account, $home];
                }
            }
        }

        $expected = [];
        foreach ($cases as [$rc, $account, $home]) {
            $armed = $rc === 0 || ($rc === -1 && ($account || $home));
            $fatal = $rc === 0 ? null : ['FAIL', 'Create system user failed; aborting provisioning', 'useradd_failed'];
            $expected[] = [
                $rc === 0 ? 'success boundary' : 'failure boundary', $fatal,
                $rc !== 0 && $armed, $armed, $armed,
                [['Create system user', "useradd --skel /etc/skel -m 'fixtur01'"]],
                $rc === -1 ? ['fixtur01'] : [],
                $rc === -1 && !$account ? ['/home/fixtur01'] : [],
            ];
        }
        // Intercept every command and account/home probe; no live account is touched.
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('AddUserSystemUserRollbackFixture', 'scripts/lib/user/add/failureRollback.php',
            ' require_once '.var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';'.<<<'PHP'
function runProvisionStep($description, $command) {
    $GLOBALS['steps'][] = [$description, $command];
    return $GLOBALS['rc'];
}
function pmssUserAccountLookup($name) {
    $GLOBALS['lookups'][] = $name;
    return $GLOBALS['account'] ? ['uid' => 1234] : null;
}
function is_dir($path) {
    $GLOBALS['homes'][] = $path;
    return $GLOBALS['home'];
}
function function_exists($name) {
    return $name === 'pmssAddUserFailureRollbackMarkSystemUserCreated' || \function_exists($name);
}
function pmssAddUserFatalExit($status, $detail, $code) {
    $GLOBALS['fatal'] = [$status, $detail, $code];
    $GLOBALS['armedAtFatal'] = !empty(pmssAddUserFailureRollbackStateRead()['systemUserCreated']);
    throw new \RuntimeException('failure boundary');
}
function pmssUserConfigNormaliseToggleValue($user, $key) {
    // A successful create reaches policy setup; stop before later provisioning.
    throw new \RuntimeException('success boundary');
}
PHP, ['systemUserCreate.php']).'$cases = '.var_export($cases, true).';'.FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ($cases as [$rc, $account, $home]) {
    $GLOBALS['rc'] = $rc;
    $GLOBALS['account'] = $account;
    $GLOBALS['home'] = $home;
    $GLOBALS['steps'] = $GLOBALS['lookups'] = $GLOBALS['homes'] = [];
    $GLOBALS['fatal'] = null;
    $GLOBALS['armedAtFatal'] = false;
    pmssAddUserFailureRollbackStateWrite([]);
    [, $boundary] = \pmssTestingOperationMessageCapture(__NAMESPACE__.'\\pmssAddUserSystemUserCreate',
        [['name' => 'fixtur01'], '/home/fixtur01'], \RuntimeException::class);
    if ($boundary === null) throw new \LogicException('creation did not reach a boundary');
    $state = pmssAddUserFailureRollbackStateRead();
    $rows[] = [$boundary, $GLOBALS['fatal'], $GLOBALS['armedAtFatal'],
        !empty($state['systemUserCreated']),
        pmssAddUserFailureRollbackShouldRun($state, ['status' => 'FAIL', 'exit_code' => 1]),
        $GLOBALS['steps'], $GLOBALS['lookups'], $GLOBALS['homes']];
}
PHP)));
    }
}
