<?php
/** Verify scripts/lib/systemStatus.php filesystem text evidence without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../systemStatus.php';
require_once __DIR__.'/../../testing/inputFixture.php';

final class SystemStatusFilesystemTextSafetyTest extends TestCase
{
    public function testMalformedReadsNeverConvertOrConsumeStreams(): void
    {
        $this->pmssAssertNoPhpWarnings(function (): void {
            $this->assertSame([[true, 0], true, false, 0, 0, 0],
                \pmssTestingTextContainerCapture('bookworm', function ($containers, $stream): array {
                    foreach (array_merge([null, false, true, 0, 1, -1, 0.0, 1.0, INF, NAN], $containers) as $value) {
                        foreach (['bookworm', ''] as $codename) {
                            $rows = $this->observe($value, $value, $codename);
                            $this->assertSources($rows, $codename, false);
                            $this->assertUnreadableLinks($rows);
                            $component = $this->observe($value, $value, $codename, false);
                            $this->assertSame($rows['Component: apt.sources']['status'], $component['apt.sources']['status']);
                            $this->assertSame($rows['Component: apt.sources']['detail'], $component['apt.sources']['detail']);
                        }
                    }
                    return [is_resource($stream), ftell($stream)];
                }));
        });
    }

    public function testNulAnywhereCannotEstablishTextEvidence(): void
    {
        foreach (['bookworm', '/opt/flexget/bin/flexget'] as $text) {
            foreach (\pmssTestingNulInsertions($text) as $value) {
                foreach (['bookworm', ''] as $codename) {
                    $rows = $this->observe($value, $value, $codename);
                    $this->assertSources($rows, $codename, false);
                    $this->assertUnreadableLinks($rows);
                }
            }
        }
    }

    public function testValidSourcesKeepCaseInsensitiveMatchingAndUnknownCodenameBehavior(): void
    {
        foreach (['bookworm', ''] as $codename) {
            foreach (['', '0', 'bullseye', "deb fixture BOOKWORM main\n", ' bookworm '] as $value) {
                $match = $codename === '' || stripos($value, $codename) !== false;
                $rows = $this->observe($value, '', $codename);
                $this->assertSources($rows, $codename, $match);
                $component = $this->observe($value, '', $codename, false);
                $this->assertSame(\pmssStatus('apt.sources', $match ? 'OK' : 'WARN',
                    $match ? 'contains '.$codename : 'codename mismatch'), $component['apt.sources']);
            }
        }
    }

    public function testValidLinkTextKeepsExactTargetComparisonAndFormatting(): void
    {
        foreach (['flexget', 'pyload'] as $app) {
            $expected = '/opt/'.$app.'/bin/'.$app;
            $name = 'CLI symlink: '.($app === 'pyload' ? 'pyLoad' : $app);
            foreach ([$expected, '', '0', 'relative/target', ' '.$expected.' ', "/fixture/quote'target"] as $value) {
                $rows = $this->observe('bookworm', $value);
                $detail = $value === '' ? '/usr/local/bin/'.$app.' symlink target unreadable'
                    : '/usr/local/bin/'.$app.' -> '.$value.($value === $expected ? '' : ' (expected '.$expected.')');
                $this->assertSame(\pmssStatus($name, $value === $expected ? 'OK' : 'WARN', $detail), $rows[$name]);
            }
        }
    }

    public function testComponentOnlyReadsSourcesOnceAndMissingSourcesSkipTheRead(): void
    {
        foreach ([true, false] as $present) {
            $reads = [];
            $rows = $this->observe('ignored', new \stdClass(), 'bookworm', false, [
                'isFile' => static function () use ($present): bool { return $present; },
                'readFile' => static function ($path) use (&$reads): string { $reads[] = $path; return 'bookworm'; },
                'readLink' => static function (): void { throw new \RuntimeException('unexpected link read'); },
            ]);
            $this->assertSame($present ? ['/fixture/sources.list'] : [], $reads);
            $this->assertSame(['os.codename', 'apt.sources'], array_keys($rows));
            $this->assertSame(\pmssStatus('apt.sources', $present ? 'OK' : 'WARN',
                $present ? 'contains bookworm' : 'missing sources.list'), $rows['apt.sources']);
        }
    }

    public function testReadFaultsKeepTheirIdentity(): void
    {
        foreach (['readFile', 'readLink'] as $boundary) {
            foreach ([\RuntimeException::class, \Error::class] as $kind) {
                $fault = new $kind('read failure');
                $this->assertSame([null, $fault], \pmssTestingOperationCapture(function () use ($boundary, $fault): array {
                    return $this->observe('bookworm', '', 'bookworm', true, [
                        $boundary => static function () use ($fault): void { throw $fault; },
                    ]);
                }, []));
            }
        }
    }

    /** Supply every host observation directly; component-only calls skip system reads. */
    private function observe($sources, $link, string $codename = 'bookworm', bool $system = true, array $overrides = []): array
    {
        $unexpected = static function (): void { throw new \RuntimeException('unexpected host probe'); };
        $context = array_replace([
            'codename' => $codename, 'sourcesPath' => '/fixture/sources.list', 'probeSpecs' => [],
            'runCommand' => $unexpected, 'isExecutable' => $unexpected, 'pathExists' => $unexpected,
            'isFile' => static function ($path): bool { return $path === '/fixture/sources.list'; },
            'isDir' => $unexpected, 'filePerms' => $unexpected,
            'readFile' => static function ($path) use ($sources) { return $path === '/fixture/sources.list' ? $sources : ''; },
            'isLink' => static function (): bool { return true; },
            'readLink' => static function () use ($link) { return $link; },
        ], $overrides);
        return array_column(\pmssStatusChecks($context, $system), null, 'name');
    }

    /** Both report views share the same source observation and mismatch decision. */
    private function assertSources(array $rows, string $codename, bool $match): void
    {
        $this->assertSame(\pmssStatus('Component: apt.sources', $match ? 'OK' : 'WARN',
            $match ? 'contains '.$codename : 'codename mismatch'), $rows['Component: apt.sources']);
        if ($codename === '') $this->assertSame(false, isset($rows['Sources codename match']));
        else $this->assertSame(\pmssStatus('Sources codename match', $match ? 'OK' : 'WARN',
            $match ? 'sources.list references '.$codename : $codename.' not present in sources.list'), $rows['Sources codename match']);
    }

    /** Both virtualenv links use their existing unreadable-target diagnostic. */
    private function assertUnreadableLinks(array $rows): void
    {
        foreach (['flexget' => 'flexget', 'pyload' => 'pyLoad'] as $app => $label) {
            $name = 'CLI symlink: '.$label;
            $this->assertSame(\pmssStatus($name, 'WARN', '/usr/local/bin/'.$app.' symlink target unreadable'), $rows[$name]);
        }
    }
}
