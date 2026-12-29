<?php
/** Characterize Deluge web-before-auth publication, rollback and WebUI hash updates. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once dirname(__DIR__, 2).'/user/delugePasswords.php';
require_once dirname(__DIR__, 2).'/testing/filesystem.php';

final class DelugeCredentialWebCharacterizationTest extends FunctionObservationTestCase
{
    private function fixtureScript(bool $transaction): string
    {
        $shims = <<<'PHP'
function pmssDelugeAuthPath($user) { return '/fixture/auth'; }
function pmssDelugeWebConfPath($user) { return '/fixture/web.conf'; }
function pmssUserFilePathIsSafe($path) { $GLOBALS['events'][] = ['safe', $path]; return $path !== $GLOBALS['unsafe']; }
function pmssRegularFilePathIsReadable($path) { $GLOBALS['events'][] = ['readable']; return $GLOBALS['readable']; }
function pmssDelugeReadWebConf($path) { $GLOBALS['events'][] = ['read']; return $GLOBALS['parsed']; }
function pmssDelugeWriteWebConf($path, $meta, $config, $owner) {
    $GLOBALS['events'][] = ['write', $path, $meta, $config, $owner]; return $GLOBALS['written'];
}
function pmssDelugeLegacySalt($salt) { return $salt === str_repeat('a', 40); }
function random_bytes($length) { $GLOBALS['events'][] = ['random', $length]; return str_repeat("\x01", $length); }
function pmssDelugeNormalizeEmptySessionsObject(&$config) { $GLOBALS['events'][] = ['normalize']; }
function pmssDelugeAuthWriteLocalclientPassword($path, $password, $owner) {
    $GLOBALS['events'][] = ['auth', $path, $password, $owner]; return $GLOBALS['auth'];
}
PHP;
        if ($transaction) $shims .= <<<'PHP'
function pmssDelugeWebPasswordWrite($path, $password, $owner) {
    $GLOBALS['events'][] = ['web', $path, $password, $owner]; return $GLOBALS['web'];
}
PHP;
        return $this->pmssObservationFunctionsFixture('DelugeWebFixture',
            [$transaction ? 'pmssDelugeServicePasswordApply' : 'pmssDelugeWebPasswordWrite'], $shims, []);
    }

    public function testTransactionRetainsWriteOrderAndRestoresOriginalConfigOnlyAfterAuthFailure(): void
    {
        $script = $this->fixtureScript(true).FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
$GLOBALS['unsafe'] = ''; $GLOBALS['parsed'] = ['meta' => ['file' => 2], 'config' => ['kept' => 'original']];
foreach ([[false, false, true], [true, true, true], [true, false, true], [true, false, false]] as [$web, $auth, $written]) {
    $GLOBALS['web'] = $web; $GLOBALS['auth'] = $auth; $GLOBALS['written'] = $written; $GLOBALS['events'] = [];
    $rows[] = [pmssDelugeServicePasswordApply('fixtur01', 'service-only'), $GLOBALS['events']];
}
PHP);
        $web = [['safe', '/fixture/auth'], ['safe', '/fixture/web.conf'], ['read'],
            ['web', '/fixture/web.conf', 'service-only', 'fixtur01']];
        $auth = array_merge($web, [['auth', '/fixture/auth', 'service-only', 'fixtur01']]);
        $rollback = array_merge($auth, [['write', '/fixture/web.conf', ['file' => 2], ['kept' => 'original'], 'fixtur01']]);
        $this->assertSame([[false, $web], [true, $auth], [false, $rollback], [false, $rollback]],
            $this->pmssRunInlinePhpJson($script));
    }

    public function testTransactionRefusesBeforePublicationAtEachBoundary(): void
    {
        $script = $this->fixtureScript(true).FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([['', '', null], ['service-only', '/fixture/auth', null], ['service-only', '/fixture/web.conf', null],
    ['service-only', '', null], ['service-only', '', ['meta' => [], 'config' => 'invalid']],
    ['service-only', '', ['meta' => 'invalid', 'config' => []]]] as [$password, $unsafe, $parsed]) {
    $GLOBALS['unsafe'] = $unsafe; $GLOBALS['parsed'] = $parsed; $GLOBALS['events'] = [];
    $rows[] = [pmssDelugeServicePasswordApply('fixtur01', $password), $GLOBALS['events']];
}
PHP);
        $read = [['safe', '/fixture/auth'], ['safe', '/fixture/web.conf'], ['read']];
        $this->assertSame([[false, []], [false, [['safe', '/fixture/auth']]],
            [false, [['safe', '/fixture/auth'], ['safe', '/fixture/web.conf']]],
            [false, $read], [false, $read], [false, $read]], $this->pmssRunInlinePhpJson($script));
    }

    public function testHashUpdateKeepsSaltPolicyMetadataOtherSettingsAndNoopBehavior(): void
    {
        $script = $this->fixtureScript(false).FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
$GLOBALS['unsafe'] = ''; $GLOBALS['readable'] = true;
foreach (['', [], 'short', str_repeat('z', 40), str_repeat('a', 40), str_repeat('1', 40), str_repeat('B', 40)] as $salt) {
    foreach ([false, true] as $matched) foreach ([false, true] as $written) {
        $config = ['pwd_salt' => $salt, 'pwd_sha1' => $matched && is_string($salt) ? sha1($salt.'service-only') : 'stale', 'kept' => 17];
        $GLOBALS['parsed'] = ['meta' => ['file' => 2], 'config' => $config];
        $GLOBALS['events'] = []; $GLOBALS['written'] = $written;
        $events = [['safe', '/fixture/web.conf'], ['readable'], ['read']];
        $retained = $salt === str_repeat('1', 40) || $salt === str_repeat('B', 40);
        $expectedSalt = $retained ? $salt : str_repeat('01', 20);
        if (!$retained) $events[] = ['random', 20];
        $noop = $retained && $matched;
        if (!$noop) {
            $config['pwd_salt'] = $expectedSalt; $config['pwd_sha1'] = sha1($expectedSalt.'service-only');
            $events[] = ['normalize'];
            $events[] = ['write', '/fixture/web.conf', ['file' => 2], $config, 'fixtur01'];
        }
        if ([pmssDelugeWebPasswordWrite('/fixture/web.conf', 'service-only', 'fixtur01'), $GLOBALS['events']] !== [$noop || $written, $events]) $rows[] = [$salt, $matched, $written];
    }
}
PHP);
        $this->assertSame([], $this->pmssRunInlinePhpJson($script));
    }

    public function testWebWriterRetainsEachPrepublicationRefusal(): void
    {
        $script = $this->fixtureScript(false).FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([['', '', true, null], ['service-only', '/fixture/web.conf', true, null],
    ['service-only', '', false, null], ['service-only', '', true, null],
    ['service-only', '', true, ['meta' => [], 'config' => false]],
    ['service-only', '', true, ['meta' => false, 'config' => []]]] as [$password, $unsafe, $readable, $parsed]) {
    $GLOBALS['unsafe'] = $unsafe; $GLOBALS['readable'] = $readable;
    $GLOBALS['parsed'] = $parsed; $GLOBALS['events'] = [];
    $rows[] = [pmssDelugeWebPasswordWrite('/fixture/web.conf', $password, 'fixtur01'), $GLOBALS['events']];
}
PHP);
        $safe = [['safe', '/fixture/web.conf']];
        $readable = array_merge($safe, [['readable']]);
        $read = array_merge($readable, [['read']]);
        $this->assertSame([[false, []], [false, $safe], [false, $readable], [false, $read],
            [false, $read], [false, $read]], $this->pmssRunInlinePhpJson($script));
    }
}
