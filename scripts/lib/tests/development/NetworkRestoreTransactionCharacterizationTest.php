<?php
/** Lock scripts/lib/network/restoreRules.php transaction bytes and refusal order without host operations. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/network/iptables.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

class NetworkRestoreTransactionCharacterizationTest extends TestCase
{
    public function testTransactionModesRetainEmptyRulesOrderingAndFailureResults(): void
    {
        $filter = "*filter\n:INPUT ACCEPT [0:0]\n:FORWARD ACCEPT [0:0]\n:OUTPUT ACCEPT [0:0]\n";
        $nat = "*nat\n:PREROUTING ACCEPT [0:0]\n:INPUT ACCEPT [0:0]\n:OUTPUT ACCEPT [0:0]\n:POSTROUTING ACCEPT [0:0]\n";
        foreach ([
            [false, [], [], null],
            [true, [], [], "*filter\n-F OUTPUT\nCOMMIT\n"],
            [false, [8 => '-A INPUT -j ACCEPT', 2 => '-A OUTPUT -j ACCEPT'], [],
                $filter."-A INPUT -j ACCEPT\n-A OUTPUT -j ACCEPT\nCOMMIT\n"],
            [false, [], ['fixture' => '-A POSTROUTING -j MASQUERADE'], $nat."-A POSTROUTING -j MASQUERADE\nCOMMIT\n"],
            [false, ['fixture' => '-A INPUT -j DROP'], ['fixture' => '-A POSTROUTING -j MASQUERADE'],
                $filter."-A INPUT -j DROP\nCOMMIT\n".$nat."-A POSTROUTING -j MASQUERADE\nCOMMIT\n"],
            [true, [9 => '-A OUTPUT -j ACCEPT', 1 => '-A OUTPUT -j ACCEPT'], [],
                "*filter\n-F OUTPUT\n-A OUTPUT -j ACCEPT\n-A OUTPUT -j ACCEPT\nCOMMIT\n"],
        ] as [$outputOnly, $filterRules, $natRules, $payload]) {
            foreach ([true, false] as $restored) {
                $this->assertSame([$payload === null || $restored,
                    $payload === null ? [] : [['restore', $payload, $outputOnly]]],
                    $this->transaction($outputOnly, $filterRules, $natRules, $restored));
            }
        }
    }

    public function testMalformedRulesRefuseBeforeRestoreWithTheFirstLegacyDiagnostic(): void
    {
        foreach ([null, false, 42, [], new \stdClass(), '', 'plain', "-A OUTPUT\0 -j ACCEPT",
            '-A OUTPUT -j ACCEPT; true', "-A OUTPUT -j ACCEPT\n-A INPUT -j DROP"] as $bad) {
            foreach ([false, true] as $outputOnly) {
                $summary = is_scalar($bad) ? str_replace("\0", '<NUL>', (string) $bad) : gettype($bad);
                $expected = [false, [['log', 'ERROR', 'rejected unsafe iptables-restore rule: '.$summary]]];
                $this->assertSame($expected, $this->transaction($outputOnly, ['-A OUTPUT -j ACCEPT', $bad], []));
                if (!$outputOnly) {
                    $this->assertSame($expected, $this->transaction(false, ['-A INPUT -j DROP'], [$bad]));
                }
            }
        }
        foreach (['-A INPUT -j DROP', '-A OUTPUTX -j ACCEPT', '-P OUTPUT DROP', ' -A OUTPUT -j ACCEPT'] as $bad) {
            $this->assertSame([false, [['log', 'ERROR', 'rejected unsafe iptables-restore rule: '.$bad]]],
                $this->transaction(true, [$bad], []));
        }
        // Full-table application continues to accept other chains and explicit NAT prefixes verbatim.
        $this->assertSame([true, [['restore', "*filter\n:INPUT ACCEPT [0:0]\n:FORWARD ACCEPT [0:0]\n:OUTPUT ACCEPT [0:0]\n-A INPUT -j DROP\nCOMMIT\n".
            "*nat\n:PREROUTING ACCEPT [0:0]\n:INPUT ACCEPT [0:0]\n:OUTPUT ACCEPT [0:0]\n:POSTROUTING ACCEPT [0:0]\n-t nat -A OUTPUT -j ACCEPT\nCOMMIT\n", false]]],
            $this->transaction(false, ['-A INPUT -j DROP'], ['-t nat -A OUTPUT -j ACCEPT']));
    }

    private function transaction(bool $outputOnly, array $filter, array $nat, bool $restored = true): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('NetworkTransactionFixture', ['observe', 'operationObserve']).<<<'PHP'
function networkIptablesLog($level, $message) { observe(['log', $level, $message], null, 'log'); }
function networkIptablesRestore($data, $noflush = false) {
    return observe(['restore', $data, $noflush], $GLOBALS['restored'], 'restore');
}
PHP;
        // Export the stable facades on either revision; only the refactored tree needs the shared module.
        $script .= \pmssTestingFunctionExports(['networkApplyIptablesAtomically', 'networkReplaceOutputRulesAtomically'], 'NetworkTransactionFixture');
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/network/rules.php', 'NetworkTransactionFixture');
        if (function_exists('networkIptablesRuleSetsApply')) {
            $script .= \pmssTestingFunctionExport('networkIptablesRuleSetsApply', 'NetworkTransactionFixture');
        }
        $script .= '$GLOBALS["restored"] = '.var_export($restored, true).';';
        $script .= 'echo json_encode(operationObserve(__NAMESPACE__.'.var_export($outputOnly
            ? '\\networkReplaceOutputRulesAtomically' : '\\networkApplyIptablesAtomically', true).', '
            .var_export($outputOnly ? [$filter] : [$filter, $nat], true).'));';
        return $this->pmssRunInlinePhpJson($script);
    }
}
