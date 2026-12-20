<?php
/** Exercise create-only CA bundle setup without accessing the host trust store. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

final class TorrentClientsCaBundleTest extends TestCase
{
    public function testCaBundleOwnershipTypeAndOccupancyMatrix(): void
    {
        $bundle = '/etc/ssl/certs/ca-certificates.crt';
        $link = '/etc/ssl/cert.pem';
        $safe = ['/etc/ssl' => ['mode' => 0040755, 'uid' => 0],
            '/etc/ssl/certs' => ['mode' => 0040755, 'uid' => 0],
            $bundle => ['mode' => 0100644, 'uid' => 0]];
        $cases = [[$safe, false, false, true, '']];
        foreach ($safe as $path => $stat) {
            $missing = $safe;
            unset($missing[$path]);
            $cases[] = [$missing, false, false, false, '[WARN]'];
            foreach ([['uid' => 1000], ['mode' => $stat['mode'] | 0020],
                ['mode' => $stat['mode'] | 0002], ['mode' => 0120777],
                ['mode' => $path === $bundle ? 0040755 : 0100644], ['mode' => 0010644]] as $bad) {
                $unsafe = $safe;
                $unsafe[$path] = array_replace($stat, $bad);
                $cases[] = [$unsafe, false, false, false, '[WARN]'];
            }
        }
        // lstat must retain all occupied names, even a link with no target.
        foreach ([['mode' => 0100644, 'uid' => 0], ['mode' => 0040755, 'uid' => 0],
            ['mode' => 0120777, 'uid' => 0, 'target' => $bundle],
            ['mode' => 0120777, 'uid' => 1000, 'target' => '/missing']] as $occupied) {
            $cases[] = [$safe + [$link => $occupied], false, false, false, '[WARN]'];
        }
        $cases[] = [$safe, true, false, false, '[DRY RUN]'];
        $cases[] = [$safe, false, true, false, '[WARN]'];
        $expected = [];
        foreach ($cases as [$stats, $dry, $failure, $created, $notice]) {
            $expected[] = [$created ? $bundle : ($stats[$link]['target'] ?? null),
                isset($stats[$link]) ? $stats[$link] : null,
                !$dry && !isset($stats[$link]) && ($created || $failure) ? [[$bundle, $link]] : [],
                $notice];
        }
        $library = $this->pmssInlinePhpLibraryInNamespace('scripts/lib/torrentClients/caBundle.php', 'CaBundleFixture');
        $result = $this->pmssRunInlinePhpJson(<<<'PHP'
namespace CaBundleFixture;
function clearstatcache(...$args) {}
function lstat($path) { return $GLOBALS['stats'][$path] ?? false; }
function getenv($name) { return $name === 'PMSS_DRY_RUN' && $GLOBALS['dry'] ? '1' : false; }
function error_log($message) { $GLOBALS['messages'][] = $message; }
function symlink($target, $link) {
    $GLOBALS['calls'][] = [$target, $link];
    if ($GLOBALS['failure']) return false;
    $GLOBALS['target'] = $target;
    return true;
}
PHP
            .$library.'$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as [$stats, $dry, $failure]) {
    $GLOBALS['stats'] = $stats;
    $GLOBALS['dry'] = $dry;
    $GLOBALS['failure'] = $failure;
    $GLOBALS['messages'] = $GLOBALS['calls'] = [];
    $GLOBALS['target'] = $stats['/etc/ssl/cert.pem']['target'] ?? null;
    pmssTorrentClientsCaBundleEnsure();
    $messages = $GLOBALS['messages'];
    $rows[] = [$GLOBALS['target'], $GLOBALS['stats']['/etc/ssl/cert.pem'] ?? null, $GLOBALS['calls'],
        count($messages) === 0 ? '' : (count($messages) !== 1 ? 'multiple'
            : (strpos($messages[0], '[DRY RUN]') === 0 ? '[DRY RUN]' : explode(' ', $messages[0])[0]))];
}
echo json_encode($rows);
PHP
        );
        $this->assertSame($expected, $result);
    }

    public function testNativeSymlinkIsCreateOnlyAndRerunsPreserveIt(): void
    {
        $root = $this->pmssMakeTempDir('pmss-ca-bundle-');
        $this->pmssWriteRelativeFile($root, 'certs/ca-certificates.crt', 'fixture trust bundle');
        $library = $this->pmssInlinePhpLibraryInNamespace('scripts/lib/torrentClients/caBundle.php', 'CaBundleNativeFixture');
        $result = $this->pmssRunInlinePhpJson('namespace CaBundleNativeFixture; $GLOBALS["root"] = '
            .var_export($root, true).';'.<<<'PHP'
function fixturePath($path) { return $GLOBALS['root'].substr($path, strlen('/etc/ssl')); }
function clearstatcache(...$args) { \clearstatcache(); }
function lstat($path) {
    $stat = @\lstat(fixturePath($path));
    if ($stat !== false) $stat['uid'] = 0;
    return $stat;
}
function getenv($name) { return false; }
function error_log($message) { $GLOBALS['messages'][] = $message; }
function symlink($target, $link) {
    // Simulate another creator winning after lstat: native symlink must refuse replacement.
    if ($GLOBALS['race']) \symlink('/missing', fixturePath($link));
    return @\symlink($target, fixturePath($link));
}
PHP
            .$library.<<<'PHP'
$GLOBALS['messages'] = [];
$GLOBALS['race'] = false;
pmssTorrentClientsCaBundleEnsure();
$first = \lstat($GLOBALS['root'].'/cert.pem');
pmssTorrentClientsCaBundleEnsure();
$second = \lstat($GLOBALS['root'].'/cert.pem');
$rows = [\readlink($GLOBALS['root'].'/cert.pem'), $first['ino'] === $second['ino'], count($GLOBALS['messages'])];
\unlink($GLOBALS['root'].'/cert.pem');
$GLOBALS['race'] = true;
pmssTorrentClientsCaBundleEnsure();
$rows[] = \readlink($GLOBALS['root'].'/cert.pem');
$rows[] = count($GLOBALS['messages']);
echo json_encode($rows);
PHP
        );
        $this->assertSame(['/etc/ssl/certs/ca-certificates.crt', true, 1, '/missing', 2], $result);
        $this->assertSame('fixture trust bundle', file_get_contents($root.'/certs/ca-certificates.crt'));
    }
}
