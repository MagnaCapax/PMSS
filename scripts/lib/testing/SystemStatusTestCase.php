<?php
/** Share system-status host isolation, probe tracing and fault catalogs. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/TextContainerTestCase.php';
require_once __DIR__.'/../systemStatus.php';
require_once __DIR__.'/inputFixture.php';
require_once __DIR__.'/processFailureFixture.php';

/** Keep probe callbacks, input matrices and complete report expectations in each suite. */
abstract class SystemStatusTestCase extends TextContainerTestCase
{
    /** Supply every host callback explicitly; each suite overrides only its permitted observations. */
    protected function pmssStatusContext(array $context, array $overrides = []): array
    {
        $unexpected = static function (): void { throw new \RuntimeException('unexpected host probe'); };
        return array_replace([
            'codename' => 'bookworm', 'sourcesPath' => '/fixture/sources.list', 'probeSpecs' => [],
        ], array_fill_keys(['runCommand', 'isExecutable', 'pathExists', 'isFile', 'isDir',
            'filePerms', 'readFile', 'isLink', 'readLink'], $unexpected), $context, $overrides);
    }

    /** Record the observed argument before returning the caller's unchanged evidence value. */
    protected function pmssStatusCallback($value, array &$events, ?string $label = null): callable
    {
        return static function ($argument) use ($value, &$events, $label) {
            $events[] = $label === null ? $argument : [$label, $argument]; return $value;
        };
    }
}
