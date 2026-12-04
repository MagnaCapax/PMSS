<?php
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/update/runtime/stepPolicy.php';
require_once __DIR__.'/../common/TestCase.php';

class UpdateStep2ErrorHandlingPolicyWiringTest extends TestCase
{
    /** scripts/lib/runtime/config.php preserves operator overrides rather than testing their truthiness. */
    public function testConstantDefaultsPreserveValuesTypesAndRepeatedDefinitions(): void
    {
        set_error_handler(static function ($severity, $message) { throw new \ErrorException($message, 0, $severity); });
        try {
            \pmssConstantDefaultsDefine([]);
            foreach ([false, 0, 0.0, '', null, 'fixture', [], ['nested' => true]] as $index => $value) {
                $name = 'PMSS_TEST_CONSTANT_DEFAULTS_'.$index;
                \pmssConstantDefaultsDefine([$name => $value]);
                \pmssConstantDefaultsDefine([$name => 'replacement']);
                $this->assertSame([true, $value], [defined($name), constant($name)]);
            }
        } finally { restore_error_handler(); }
    }

    public function testStepPolicyWiringContractsStayStable(): void
    {
        $this->pmssAssertRepoFileContainsAllStrings('scripts/lib/update/runtime/stepPolicy.php', ['PMSS_UPDATE_STEP_CLASS_SOFT_FAIL', 'PMSS_UPDATE_STEP_CLASS_MUST_SUCCEED', 'PMSS_UPDATE_STEP_CLASS_SKIP_IF_MISSING', 'pmssUpdateStep2ClassificationIsKnown', 'unknown_classification', 'pmssUpdateStep2HandleClassifiedFailure']);
        $this->pmssAssertRepoFileContainsAllStrings('scripts/util/update-step2.php', ["'update/runtime/stepPolicy.php'", "['Applying runtime service templates', 'pmssApplyRuntimeTemplates', [], PMSS_UPDATE_STEP_CLASS_MUST_SUCCEED]", "['Applying journald runtime limits', 'pmssApplyJournaldLimits', ['logmsg'], PMSS_UPDATE_STEP_CLASS_SOFT_FAIL]", "pmssRunProfiledCallable('Configuring web stack', 'pmssConfigureWebStack', [], PMSS_UPDATE_STEP_CLASS_MUST_SUCCEED);"]);
        $this->pmssAssertRepoFileSubstringCountAtLeast(
            'scripts/util/update-step2.php',
            'PMSS_UPDATE_STEP_CLASS_MUST_SUCCEED',
            2,
            'Expected at least two MUST_SUCCEED annotations in update-step2'
        );
    }

    public function testStepPolicyClassificationsAreExplicitlyAllowlisted(): void
    {
        foreach ([
            \PMSS_UPDATE_STEP_CLASS_SOFT_FAIL => true,
            \PMSS_UPDATE_STEP_CLASS_MUST_SUCCEED => true,
            \PMSS_UPDATE_STEP_CLASS_SKIP_IF_MISSING => true,
            '' => false,
            'must-success' => false,
            'warning' => false,
            "soft_fail\n" => false,
        ] as $classification => $expected) {
            $this->assertSame($expected, \pmssUpdateStep2ClassificationIsKnown($classification), $classification);
        }
    }
}
