<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/** The applied upload-cap record is read through a parser that fits the integer-setting reader's ($raw, &$error) call. */
class DelugeUploadThrottleAppliedReadTest extends TestCase
{
    private function readInChild(?string $contents): array
    {
        $dir = sys_get_temp_dir().'/pmss-deluge-cap-'.bin2hex(random_bytes(6));
        mkdir($dir.'/delugeUploadThrottle', 0700, true);
        if ($contents !== null) file_put_contents($dir.'/delugeUploadThrottle/capfixture', $contents);
        $lib = dirname(__DIR__, 2);
        $code = 'require_once '.var_export($lib.'/user/delugeUploadThrottle.php', true).';'
            .'try { echo json_encode(["ok", pmssDelugeUploadThrottleAppliedRead("capfixture")]); }'
            .'catch (\Throwable $e) { echo json_encode(["throw", get_class($e)]); }';
        $out = (string) shell_exec('PMSS_RUNTIME_DIR='.escapeshellarg($dir).' '.escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($code).' 2>&1');
        @unlink($dir.'/delugeUploadThrottle/capfixture');
        @rmdir($dir.'/delugeUploadThrottle');
        @rmdir($dir);
        return (array) json_decode(substr($out, (int) strrpos($out, '["')), true);
    }

    public function testAppliedRecordReadsItsValue(): void
    {
        $this->assertSame(['ok', 1234], $this->readInChild("1234\n"));
    }

    public function testMissingRecordReadsZeroAndMalformedReadsNull(): void
    {
        $this->assertSame(['ok', 0], $this->readInChild(null));
        $this->assertSame(['ok', null], $this->readInChild("12x\n"));
    }

    public function testNoCallerHandsTheBoolTakingDecimalParserToTheSettingReader(): void
    {
        $lib = dirname(__DIR__, 2);
        foreach (['user/deluge.php', 'user/delugeUploadThrottle.php', 'user/iopsLimit.php', 'user/trafficLimit.php'] as $file) {
            $this->assertFalse(
                (bool) preg_match("/pmssIntegerSetting\\w*\\([^;]*'pmssUnsignedDecimalIntParse'/", (string) file_get_contents($lib.'/'.$file)),
                $file.' passes pmssUnsignedDecimalIntParse by name; its second parameter is a bool, the reader passes &$error'
            );
        }
    }
}
