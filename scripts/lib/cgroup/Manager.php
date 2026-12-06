<?php
/**
 * Cgroup CLI orchestration and stable public resource-sizing helpers.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

namespace PMSS\Cgroup;

require_once __DIR__ . '/SystemInterface.php';
require_once __DIR__ . '/ResourceSizing.php';
require_once __DIR__ . '/policy.php';
require_once __DIR__ . '/profiles.php';
require_once __DIR__ . '/cliInput.php';
require_once __DIR__ . '/cliDisplay.php';
require_once __DIR__ . '/ioPlan.php';
require_once __DIR__ . '/plan.php';
require_once __DIR__ . '/../cli/helpText.php';

class Manager extends ResourceSizing
{
    /** @var SystemInterface */
    private $sys;

    /** @var callable */
    private $stepRunner;

    public function __construct(SystemInterface $sys, ?callable $stepRunner = null)
    {
        $this->sys = $sys;
        $this->stepRunner = $stepRunner ?? static function (string $description, string $command): int {
            return \runStep($description, $command);
        };
    }

    public function run(array $argv): int
    {
        $args = array_slice($argv, 1);
        if (in_array('--help', $args, true) || in_array('-h', $args, true)) {
            echo pmssCgroupCliUsageText()."\n";
            return 0;
        }
        if (count($args) === 0) {
            return pmssCliReturnWithStderr(pmssCgroupCliUsageText()."\n", 2);
        }

        $user  = $args[0];
        $flags = array_slice($args, 1);
        $parseError = null;
        $plan = pmssCgroupCliParseFlagInputs($this->sys, $flags, $parseError) + ['options' => [], 'ioProperties' => []];
        $uid   = $this->sys->getUid($user);

        if ($uid < 0) {
            return pmssCliReturnWithStderr("Unknown user: $user\n", 1);
        }

        $slice = "user-".$uid.".slice";
        $mode  = $this->sys->getCgroupMode();
        echo "user=$user uid=$uid slice=$slice mode=$mode\n";

        $plan += ['slice' => $slice, 'uid' => $uid, 'mode' => $mode];

        if ($parseError !== null) {
            return pmssCliReturnWithStderr($parseError."\n", 2);
        }

        if (($invalidMessage = pmssCgroupCliValidateFlagOptions($plan['options'], $plan['io']['io-cost-qos'], $plan['io']['io-cost-model'])) !== null) {
            return pmssCliReturnWithStderr($invalidMessage."\n", 2);
        }

        if ($plan['actions']['wipe'] && (!empty($plan['options']) || !empty($plan['ioProperties']) || $plan['actions']['defaults'] || $plan['actions']['respectExisting']
            || array_filter($plan['io'], static function (string $value): bool { return $value !== ''; }) !== [])) {
            return pmssCliReturnWithStderr("Invalid --wipe combination: remove resource, IO, defaults, and respect-existing options before wiping\n", 2);
        }

        $policyIoPairs = $plan['actions']['defaults'] ? pmssCgroupCliDefaultsApply($this->sys, $plan['options']) : [];

        if ($plan['actions']['config']) pmssCgroupCliShowConfig($this->sys, $slice);
        if ($plan['actions']['status']) pmssCgroupCliShowStatus($this->sys, $slice, $uid);

        pmssCgroupCliExpandProfiles($plan['options']);

        if (!pmssCgroupCliPlanIo($this->sys, $plan, $policyIoPairs)) return 2;

        if (!$plan['actions']['status'] && !$plan['actions']['config'] && !$plan['actions']['wipe']
            && empty($plan['options']) && empty($plan['ioProperties']) && empty($plan['ioCostWrites']) && empty($plan['io']['device']) && empty($plan['io']['io-profile'])) {
            pmssCgroupCliShowConfig($this->sys, $slice);
            pmssCgroupCliShowStatus($this->sys, $slice, $uid);
        }

        $plan['properties'] = !empty($plan['options']) ? $this->computeSetProps($plan['options'], $this->sys->getTotalMemoryMiB()) : [];
        return pmssCgroupCliFinishPlan($this->sys, $plan, $this->stepRunner);
    }
}
