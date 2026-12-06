<?php
/** Verify failure-status diagnostics in scripts/lib/traffic/collection.php without commands. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/traffic.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';

final class TrafficCollectionStatusSafetyTest extends TestCase
{
    public function testMalformedStatusesCannotConvertOrInterruptFailureHandling(): void
    {
        // Exercise both command boundaries with and without a warning sink.
        $observed = \pmssTestingTextContainerCapture('0', function (array $statuses): void {
            set_error_handler(static function ($severity, $message): void { throw new \RuntimeException($message); });
            try {
                foreach ($statuses as $name => $status) {
                    foreach ([1, 2] as $failedAt) {
                        foreach ([true, false] as $logging) {
                            $this->assertSame($this->expectedFailure($failedAt, $logging, 'invalid'),
                                $this->collect($status, $failedAt, $logging), $name);
                        }
                    }
                }
            } finally {
                restore_error_handler();
            }
        });
        // The helper also records resource liveness and every conversion hook count.
        $this->assertSame([null, true, false, 0, 0, 0], $observed);
    }

    public function testScalarStatusesRetainStrictSuccessAndDiagnosticBytes(): void
    {
        foreach ([null, false, true, '', '0', 'failed', 0.0, 1.5, -1, 1, 124, PHP_INT_MAX] as $status) {
            foreach ([1, 2] as $failedAt) {
                foreach ([true, false] as $logging) {
                    $this->assertSame($this->expectedFailure($failedAt, $logging, (string) $status),
                        $this->collect($status, $failedAt, $logging));
                }
            }
        }
    }

    public function testNativeSuccessRetainsFilteredSampleAndCommandOrder(): void
    {
        foreach ([1, 2] as $failedAt) {
            foreach ([true, false] as $logging) {
                $this->assertSame(["header\nrow", [],
                    ['/sbin/iptables -nvx -L OUTPUT', '/sbin/iptables -Z OUTPUT']],
                    $this->collect(0, $failedAt, $logging));
            }
        }
    }

    /** Inject a status by reference; native exec cannot supply containers or objects. */
    private function collect($status, int $failedAt, bool $logging): array
    {
        $commands = $messages = [];
        $usage = \pmssTrafficCollectOutputUsage(
            static function (string $command, array &$output, &$rc) use ($status, $failedAt, &$commands): void {
                $commands[] = $command;
                $output = ['header', ' MARK removed', 'row'];
                $rc = count($commands) === $failedAt ? $status : 0;
            },
            $logging ? static function (string $message) use (&$messages): void { $messages[] = $message; } : null
        );
        return [$usage, $messages, $commands];
    }

    /** List failures prevent reset; reset failures retain the already collected sample. */
    private function expectedFailure(int $failedAt, bool $logging, string $status): array
    {
        return [$failedAt === 1 ? null : "header\nrow", $logging ? [$failedAt === 1
            ? "Failed to list iptables OUTPUT counters before reset (rc={$status})."
            : "Failed to zero iptables OUTPUT counters after collection (rc={$status})."] : [],
            $failedAt === 1 ? ['/sbin/iptables -nvx -L OUTPUT']
                : ['/sbin/iptables -nvx -L OUTPUT', '/sbin/iptables -Z OUTPUT']];
    }
}
