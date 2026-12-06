<?php
/** Pure account resource sizing shared by CLI planning, bonus weights and slice health. @license GPL-3.0-only */
namespace PMSS\Cgroup;

/** No system interface, policy loading or host observations are needed for resource arithmetic. */
class ResourceSizing
{
    /** Project explicit options over memory-derived defaults in the legacy property order. */
    public function computeSetProps(array $opts, int $sysMemMiB): array
    {
        $props = $defaults = [];
        if (isset($opts['memory-high']) || isset($opts['memory-max'])) {
            $memory = self::computeMemoryProperties(
                isset($opts['memory-high']) ? (int)$opts['memory-high'] : null,
                isset($opts['memory-max']) ? (int)$opts['memory-max'] : null,
                $sysMemMiB
            );
            $props = array_intersect_key($memory, ['MemoryHigh' => true, 'MemoryMax' => true]);
            $weight = self::calculateWeightFromMemory($memory['memoryHighMiB']);
            // CPU keeps the full MemoryHigh curve; derived IOWeight stops at the BFQ-effective ceiling.
            $defaults = ['cpu-weight' => $weight, 'io-weight' => min($weight, 200)];
        }
        foreach (['cpu-weight' => 'CPUWeight', 'io-weight' => 'IOWeight', 'tasks-max' => 'TasksMax'] as $option => $property) {
            $value = $opts[$option] ?? $defaults[$option] ?? null;
            if ($value !== null) $props[$property] = (int) $value;
        }
        if (isset($opts['cpu-quota-percent'])) {
            $quota = $opts['cpu-quota-percent'];
            if ((is_string($quota) && strtolower($quota) === 'infinity') || (int)$quota === 0) {
                $props['CPUQuota'] = ''; // Empty string removes the limit.
            } elseif ((int)$quota > 0) {
                $props['CPUQuota'] = (int)$quota.'%';
            }
        }
        return $props;
    }

    /**
     * Derive a CPU/IO weight from a configured memory high watermark.
     * Formula mirrors the original userConfigCgroup.php helper:
     *   weight = clamp(round(8 * sqrt(MiB)), 10, 1000)
     * Static for production probes and tools; Manager inherits the existing public API.
     */
    public static function calculateWeightFromMemory(int $memoryHighMiB): int
    {
        return max(10, min(1000, (int) round(8 * sqrt(max(0, $memoryHighMiB)))));
    }

    /**
     * Compute the canonical memory properties used by userConfigCgroup.php.
     * @return array{memoryHighMiB:int,memoryMaxMiB:int,MemoryHigh:string,MemoryMax:string}
     */
    public static function computeMemoryProperties(?int $memoryHighMiB, ?int $memoryMaxMiB, int $sysMemMiB): array
    {
        $high = max(250, $memoryHighMiB ?? (int)($sysMemMiB * 0.10));
        $maxCap = $sysMemMiB > 0 ? (int) floor($sysMemMiB * 0.95) : PHP_INT_MAX;
        $max = $memoryMaxMiB ?? (int) floor($high * 1.25);
        // MemoryMax cannot exceed High + 2048 MiB whether explicit or derived.
        $max = max($high, min($max, $high + 2048, $maxCap));
        return [
            'memoryHighMiB' => $high,
            'memoryMaxMiB' => $max,
            'MemoryHigh' => $high.'M',
            'MemoryMax' => $max.'M',
        ];
    }
}
