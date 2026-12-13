<?php
/** Guard storage-health counter captures without device access or command execution. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/storageHealth/deviceParse.php';

class StorageHealthMetricCaptureSafetyTest extends TestCase
{
    /** Native match success does not imply that a rule defines a counter capture. */
    public function testRulesWithoutCounterGroupsLeaveMetricsUntouched(): void
    {
        foreach (['/counter\s*:\s*\d+/', '/counter\s*:\s*(?:\d+)/',
            '/counter\s*:\s*(?=\d)/', '/(?<=counter : )\d+/', '/^counter : 7$/'] as $pattern) {
            $this->assertSame(1, preg_match($pattern, 'counter : 7', $matches));
            $this->assertSame(false, isset($matches[1]));
            $metrics = ['counter' => 3, 'copy' => 3, 'retained' => 'fixture'];
            $this->assertSame($metrics, $this->parse(['counter : 7'], [$pattern => ['counter', 'copy']], $metrics));
        }
    }

    /** Alternative branches and optional trailing captures can also match without group one. */
    public function testUnmatchedOptionalCounterGroupsLeaveMetricsUntouched(): void
    {
        foreach ([['counter : unknown', '/counter\s*:\s*(?:(\d+)|unknown)/'],
            ['counter : ', '/counter\s*:\s*(\d+)?/'],
            ['counter : unknown', '/(?:counter : unknown|counter : (\d+))/'],
            ['counter : unknown', '/counter : (?<counter>\d+)?unknown/'],
            ['counter : unknown', '/(?:(\d+)|counter : unknown)/']] as [$chunk, $pattern]) {
            $this->assertSame(1, preg_match($pattern, $chunk, $matches));
            $this->assertSame(false, isset($matches[1]));
            $metrics = ['counter' => 3, 'retained' => 'fixture'];
            $this->assertSame($metrics, $this->parse([$chunk], [$pattern => ['counter']], $metrics));
        }
    }

    /** Missing captures must not stop later rules/chunks or erase an earlier intact observation. */
    public function testMissingCapturesPreserveOrderedParsingAndTargetAliases(): void
    {
        $missing = '/ignored : \d+/';
        $valid = '/counter : (\d+)/';
        $metrics = ['counter' => null, 'copy' => null, 'retained' => 'fixture'];
        foreach ([[$missing => ['counter', 'copy'], $valid => ['counter', 'copy']],
            [$valid => ['counter', 'copy'], $missing => ['counter', 'copy']]] as $patterns) {
            foreach ([['ignored : 8', 'counter : 7'], ['counter : 7', 'ignored : 8'],
                ['ignored : 8', 'counter : 7', 'ignored : 9'],
                ['counter : 2', 'ignored : 8', 'counter : 7'],
                ["ignored : 8\ncounter : 7\nignored : 9"]] as $chunks) {
                $this->assertSame(['counter' => 7, 'copy' => 7, 'retained' => 'fixture'],
                    $this->parse($chunks, $patterns, $metrics));
            }
        }
    }

    /** An existing string capture still uses decimal validation, including empty/overflow results. */
    public function testPresentCapturesRetainZeroBoundsAndUnavailableValues(): void
    {
        foreach ([['0', 0], ['007', 7], [(string) PHP_INT_MAX, PHP_INT_MAX],
            [PHP_INT_MAX.'0', null], ['', null], ['unknown', null]] as [$raw, $value]) {
            $this->assertSame(['counter' => $value, 'copy' => $value], $this->parse(
                ['counter : '.$raw], ['/counter : (.*)/' => ['counter', 'copy']], ['counter' => 3, 'copy' => 3]));
        }
    }

    /** Promote missing-index warnings as well as native argument failures to test failures. */
    private function parse(array $chunks, array $patterns, array $metrics): array
    {
        set_error_handler(static function ($severity, $message, $file, $line): void {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            return \pmssStorageHealthMetricsParse($chunks, $patterns, $metrics);
        } finally {
            restore_error_handler();
        }
    }
}
