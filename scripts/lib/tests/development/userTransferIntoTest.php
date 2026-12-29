<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once dirname(__DIR__, 3).'/lib/userTransfer.php';

/** The removed side-folder route fails before I/O; every receive stays in the home root. */
class UserTransferIntoTest extends FunctionObservationTestCase
{
    public function testIntoIsRefusedInEveryFormAndCombination(): void
    {
        foreach ([['--into', 'old-copy'], ['--into=old-copy'], ['--into'], ['--into='],
            ['--into', 'old-copy', '--update'], ['--update', '--into=old-copy'],
            ['--into', 'old-copy', '--force'], ['--force', '--into'],
            ['--force', '--update', '--into=old-copy']] as $flags) {
            $this->assertRemoved(array_merge(['transfer', 'target', 'example.com'], $flags));
        }
        // Missing/bad positionals, help and invalid earlier options cannot hide the removal message.
        foreach ([['--into'], ['--help', '--into=x'], ['--main-passes=bad', '--into', 'old-copy'],
            ['bad_user', 'bad host', '--into=x'], ['--unknown', '--into=x'],
            ['--main-passes', '--into', 'old-copy']] as $arguments) {
            $this->assertRemoved(array_merge(['transfer'], $arguments));
        }
    }

    public function testIntoRejectsMissingTraversalShellAndWhitespaceValues(): void
    {
        foreach (['', '.', '..', '../old', 'old/next', '/old', 'old/', 'a b', "a\tb", "old\n", "a\0b", 'a\\b',
            '$(id)', '`id`', 'a;b', 'a:b', 'a*b', 'é', 'old-copy', '0', '-old'] as $dir) {
            $this->assertRemoved(['transfer', 'target', 'example.com', '--into='.$dir]);
        }
    }

    public function testNoAcceptedConfigCarriesAnIntoKey(): void
    {
        foreach ([[], ['--update'], ['--force'], ['--dry-run'], ['--bwlimit=5000'], ['--no-sleep']] as $flags) {
            $cfg = \pmssUserTransferParseCli(array_merge(['transfer', 'target', 'example.com'], $flags));
            $this->assertFalse(array_key_exists('into', $cfg));
        }
    }

    public function testMainRefusesBeforeHomeOrNetworkWork(): void
    {
        $fixture = $this->pmssObservationFunctionsFixture('TransferRemovedIntoFixture', ['pmssUserTransferMain'],
            'require_once '.var_export(dirname(__DIR__, 2).'/userTransfer.php', true).';'.<<<'PHP'
class RuntimeException extends \RuntimeException {}
// The real parser decides; its refusal reaches the copied entry point's own catch in this namespace.
function pmssUserTransferParseCli($argv) {
    try { return \pmssUserTransferParseCli($argv); }
    catch (\RuntimeException $e) { throw new RuntimeException($e->getMessage(), $e->getCode()); }
}
function posix_geteuid() { return 0; }
function pmssUserTransferAssertSafeLocalHome($user) { throw new \LogicException('must refuse before home access'); }
function runStep(...$args) { throw new \LogicException('must refuse before network access'); }
function pmssCliReturnWithStderr($message, $rc) { $GLOBALS['message'] = $message; return $rc; }
PHP
            , []);
        $rows = $this->pmssRunInlinePhpJson($fixture.self::pmssObservationRowsSource(<<<'PHP'
foreach ([['--into', 'old-copy'], ['--into=old-copy'], ['--into'], ['--update', '--into=x'], ['--force', '--into']] as $flags) {
    $rc = pmssUserTransferMain(array_merge(['transfer', 'target', 'example.com'], $flags));
    $rows[] = [$rc, $GLOBALS['message']];
}
PHP));
        foreach ($rows as [$rc, $message]) {
            $this->assertSame(1, $rc);
            $this->assertStringContainsAllStrings(['--into has been removed', 'same command without --into', '--update'], $message);
        }
    }

    public function testPassBuildersAndReceiverNeverSelectASideFolder(): void
    {
        foreach ([false, true] as $namespace) {
            foreach ([[], ['update' => true], ['force' => true], ['resumeStarted' => '1750000000.5'],
                ['bwlimit' => 5000], ['into' => 'old-copy'], ['into' => '0', 'update' => true]] as $options) {
                // Even a stale internal caller cannot select the deleted destination or receiver.
                $cfg = $options + ['localUser' => 'target', 'remoteUser' => 'target', 'hostname' => 'example.com',
                    'namespaceRsync' => $namespace, 'receiver' => ['uid' => 1200, 'gid' => 1200, 'home' => '/home/target',
                        'sourceUid' => 1300, 'sourceGid' => 1300, 'uidMap' => "0 1200 1\n", 'gidMap' => "0 1200 1\n"]];
                foreach (['pmssUserTransferBuildRsyncMain', 'pmssUserTransferBuildRsyncFinal'] as $builder) {
                    $script = $builder($cfg);
                    $this->assertStringContainsAndOmitsStrings(['/home/target/', 'env -u PMSS_USER_TRANSFER_PASSWORD setpriv'],
                        ['--ignore-existing', '--compare-dest', '/home/target/old-copy/', '/home/target/0/', 'O_NOFOLLOW', 'perl -'], $script);
                }
                $this->assertStringContainsAndOmitsStrings(['printf receiver'], ['O_NOFOLLOW', 'perl -', 'old-copy'],
                    \pmssUserTransferBuildReceiver($cfg, 'printf receiver'));
            }
        }
    }

    /** Every refused form gives the same in-place routes and a failing exit code. */
    private function assertRemoved(array $argv): void
    {
        try {
            \pmssUserTransferParseCli($argv);
            $this->fail('the removed option must refuse');
        } catch (\RuntimeException $e) {
            $this->assertSame(1, $e->getCode());
            $this->assertStringContainsAllStrings(['--into has been removed', 'rerun the same command without --into',
                'resume an unfinished move in place', '--update', 'account already in use on this server'], $e->getMessage());
        }
    }
}
