<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../update/users/rutorrentCompression.php';

class RutorrentCompressionMigrationTest extends TestCase
{
    private const LEGACY = <<<'PHP'
<?php
// for php
@define('PHP_USE_GZIP', false, true);
@define('PHP_GZIP_LEVEL', 7, true);
$scgi_host = 'unix:///custom/socket';
$topDirectory = '/custom/data/';
$tempDirectory = '/custom/tmp/';
$do_diagnostic = false;
PHP;

    public function testCustomValuesSurviveAndOnlyGetpluginsEnablesCompression(): void
    {
        $this->pmssSkipUnlessFunctionExists('gzencode');
        $updated = \pmssUserRutorrentCompressionRepair(self::LEGACY);
        foreach (['/home/u/www/rutorrent/php/getplugins.php' => '1', 'getplugins.php' => '1',
            'getsettings.php' => '', 'getplugins.php.bak' => '', 'xgetplugins.php' => '', '' => ''] as $script => $compression) {
            $path = $this->pmssWriteFile($this->pmssMakeTempDir('pmss-compression-').'/config.php', $updated);
            $result = $this->pmssRunInlinePhpJson('ini_set("zlib.output_compression", "0"); $_SERVER["SCRIPT_FILENAME"] = '
                .var_export($script, true).'; require '.var_export($path, true).';'
                .'echo json_encode([(bool) ini_get("zlib.output_compression"), $scgi_host, $topDirectory, $tempDirectory, $do_diagnostic, PHP_GZIP_LEVEL, PHP_USE_GZIP]);');
            $this->assertSame([(bool) $compression, 'unix:///custom/socket', '/custom/data/', '/custom/tmp/', false, 7, false], $result);
        }
    }

    public function testRerunIsByteIdenticalIncludingCrLf(): void
    {
        foreach ([self::LEGACY, str_replace("\n", "\r\n", self::LEGACY)] as $source) {
            $updated = \pmssUserRutorrentCompressionRepair($source);
            $this->assertTrue(is_string($updated) && $updated !== $source);
            $this->assertSame($updated, \pmssUserRutorrentCompressionRepair($updated));
            $this->assertSame(substr($source, strpos($source, '// for php')), substr($updated, strpos($updated, '// for php')));
            if (strpos($source, "\r\n") !== false) $this->assertSame(0, preg_match('/(?<!\r)\n/', $updated));
        }
    }

    public function testCurrentTemplateAndCustomCompressionPolicyRemainUnchanged(): void
    {
        foreach ([$this->pmssReadRepoFile('etc/seedbox/config/template.rutorrent.config'),
            self::LEGACY."\nini_set('zlib.output_compression', '0');",
            self::LEGACY."\n// custom zlib.output_compression policy"] as $source) {
            $this->assertSame($source, \pmssUserRutorrentCompressionRepair($source));
        }
    }

    public function testMalformedUnknownAndAmbiguousConfigsAreRefused(): void
    {
        foreach (['', '<?php broken(', '<?php $x = 1;', self::LEGACY."\n// for php\n",
            '<?php $x = "// for php";', "plain text\n// for php"] as $source) {
            $this->assertSame(null, \pmssUserRutorrentCompressionRepair($source));
        }
    }

    public function testRepairNeverExecutesAccountPhp(): void
    {
        $sentinel = $this->pmssMakeTempDir('pmss-compression-exec-').'/executed';
        $source = self::LEGACY.'; file_put_contents('.var_export($sentinel, true).', "executed");';
        $this->assertTrue(is_string(\pmssUserRutorrentCompressionRepair($source)));
        $this->assertFalse(file_exists($sentinel));
    }
}
