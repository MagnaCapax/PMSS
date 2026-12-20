<?php
/** Characterize Deluge auth-file byte preservation, writer selection and refusal order. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once dirname(__DIR__, 2).'/user/delugePasswords.php';
require_once dirname(__DIR__, 2).'/testing/filesystem.php';

final class DelugeCredentialAuthCharacterizationTest extends TestCase
{
    private function fixtureScript(): string
    {
        $script = 'namespace DelugeAuthFixture;'.<<<'PHP'
function pmssUserFilePathIsSafe($path) { $GLOBALS['events'][] = ['safe']; return $GLOBALS['safe']; }
function lstat($path) { $GLOBALS['events'][] = ['stat']; return $GLOBALS['existing']; }
function pmssUserFileStatIsSingleRegular($stat) { $GLOBALS['events'][] = ['regular']; return $GLOBALS['regular']; }
function pmssReadRegularFileContentsVerified($path, $owner, $limit) {
    $GLOBALS['events'][] = ['read', $owner, $limit]; return $GLOBALS['raw'];
}
function pmssPathExistsOrLink($path) { $GLOBALS['events'][] = ['exists']; return $GLOBALS['exists']; }
function pmssWriteUserFile($path, $content, $owner, $mode) {
    $GLOBALS['events'][] = ['write', $content, $owner, $mode]; return $GLOBALS['written'];
}
function pmssAtomicWriteFile($path, $content, $mode) {
    $GLOBALS['events'][] = ['write', $content, null, $mode]; return $GLOBALS['written'];
}
PHP;
        return $script.\pmssTestingFunctionExports(['pmssDelugeAuthLocalclientPasswordRead',
            'pmssDelugeAuthWriteLocalclientPassword'], 'DelugeAuthFixture');
    }

    public function testFirstMatchingLineAndAppendShareExactLegacyBytesAndModes(): void
    {
        $script = $this->fixtureScript().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
$GLOBALS['safe'] = true; $GLOBALS['regular'] = true; $GLOBALS['existing'] = false;
foreach ([
    [null, "localclient:new-service:10\n"],
    ['', "\nlocalclient:new-service:10\n"],
    ["fixtur02:kept:5\n", "fixtur02:kept:5\nlocalclient:new-service:10\n"],
    ["localclient:old:4\r\nfixtur02:kept:5\r\n", "localclient:new-service:10\nfixtur02:kept:5\n"],
    ["localclient::1\nlocalclient:second:2\n", "localclient:new-service:10\nlocalclient:second:2\n"],
    ["localclient:bad:extra:10\n", "localclient:bad:extra:10\nlocalclient:new-service:10\n"],
    ["# comment\n\nlocalclient:old:1\n\n", "# comment\n\nlocalclient:new-service:10\n"],
] as [$raw, $expected]) foreach ([null, 'fixtur01'] as $owner) foreach ([false, true] as $written) {
    $GLOBALS['raw'] = $raw; $GLOBALS['exists'] = false; $GLOBALS['written'] = $written; $GLOBALS['events'] = [];
    $events = [['safe'], ['stat'], ['read', null, 65536]];
    if ($raw === null) $events[] = ['exists'];
    $events[] = ['write', $expected, $owner, 0600];
    if ([pmssDelugeAuthWriteLocalclientPassword('/fixture/auth', 'new-service', $owner), $GLOBALS['events']] !== [$written, $events]) $rows[] = [$raw, $owner, $written];
}
PHP);
        $this->assertSame([], $this->pmssRunInlinePhpJson($script));
    }

    public function testRefusalsNeverPublishOrReadPastTheirGuard(): void
    {
        $script = $this->fixtureScript().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['', 'bad:service', "bad\rservice", "bad\nservice"] as $password) {
    $GLOBALS['events'] = [];
    $rows[] = [pmssDelugeAuthWriteLocalclientPassword('/fixture/auth', $password), $GLOBALS['events']];
}
foreach ([
    [false, false, true, '', false, null],
    [true, [], false, '', false, 'fixtur01'],
    [true, [], true, null, false, null],
    [true, false, true, null, true, null],
] as [$safe, $existing, $regular, $raw, $exists, $owner]) {
    $GLOBALS['safe'] = $safe; $GLOBALS['existing'] = $existing; $GLOBALS['regular'] = $regular;
    $GLOBALS['raw'] = $raw; $GLOBALS['exists'] = $exists; $GLOBALS['events'] = [];
    $rows[] = [pmssDelugeAuthWriteLocalclientPassword('/fixture/auth', 'new-service', $owner), $GLOBALS['events']];
}
PHP);
        $this->assertSame(array_merge(array_fill(0, 4, [false, []]), [
            [false, [['safe']]], [false, [['safe'], ['stat'], ['regular']]],
            [false, [['safe'], ['stat'], ['read', null, 65536]]],
            [false, [['safe'], ['stat'], ['read', null, 65536], ['exists']]],
        ]), $this->pmssRunInlinePhpJson($script));
    }

    public function testReaderKeepsFirstValidCrLfRecordAndItsBound(): void
    {
        $script = $this->fixtureScript().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([null, '', 'localclient::10', "localclient:bad:extra:10\nlocalclient:kept:10\r\n",
    "localclient:first:1\nlocalclient:second:10\n"] as $raw) {
    $GLOBALS['raw'] = $raw; $GLOBALS['events'] = [];
    $rows[] = [pmssDelugeAuthLocalclientPasswordRead('/fixture/auth'), $GLOBALS['events']];
}
PHP);
        $events = [['read', null, 65536]];
        $this->assertSame([['', $events], ['', $events], ['', $events], ['kept', $events], ['first', $events]],
            $this->pmssRunInlinePhpJson($script));
    }
}
