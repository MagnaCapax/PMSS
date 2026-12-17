<?php
/**
 * Runs the support command's snapshot writer in its own process under umask 000, optionally with a file wrapper that
 * makes a write stop short or the flush fail, and prints what was left behind as JSON.
 * Argument: JSON {"mode":"ok|write|flush","home":"<dir>","bytes":<int>,"dirMode":<int|null>}
 */
$root = dirname(__DIR__, 4);
require_once $root.'/etc/skel/bin/pmssSupport/diagnostics.php';

/** Delegates every file operation to the native wrapper, except the write or flush it is told to fail. */
class SupportSnapshotFaultFile
{
    public static $mode = 'ok';
    public $context;
    private $handle;
    private $wrote = 0;

    private static function native(callable $call)
    {
        stream_wrapper_restore('file');
        try {
            return $call();
        } finally {
            stream_wrapper_unregister('file');
            stream_wrapper_register('file', self::class);
        }
    }

    public function stream_open($path, $mode, $options, &$openedPath)
    {
        $this->handle = self::native(function () use ($path, $mode) { return @fopen($path, $mode); });
        return is_resource($this->handle);
    }

    public function stream_write($data)
    {
        if (self::$mode === 'write') {
            // One short write of five bytes, then no progress at all.
            $room = max(0, 5 - $this->wrote);
            $data = substr($data, 0, $room);
        }
        $written = $data === '' ? 0 : self::native(function () use ($data) { return fwrite($this->handle, $data); });
        $this->wrote += (int) $written;
        return (int) $written;
    }

    public function stream_flush()
    {
        return self::$mode === 'flush' ? false : fflush($this->handle);
    }

    public function stream_close()
    {
        self::native(function () { fclose($this->handle); });
    }

    public function stream_read($count) { return self::native(function () use ($count) { return fread($this->handle, $count); }); }
    public function stream_eof() { return feof($this->handle); }
    public function stream_stat() { return fstat($this->handle); }
    public function stream_set_option($option, $arg1, $arg2) { return false; }

    public function url_stat($path, $flags)
    {
        return self::native(function () use ($path, $flags) {
            $stat = ($flags & STREAM_URL_STAT_LINK) ? @lstat($path) : @stat($path);
            return $stat === false ? false : $stat;
        });
    }

    public function mkdir($path, $mode, $options)
    {
        return self::native(function () use ($path, $mode, $options) { return @mkdir($path, $mode, (bool) ($options & STREAM_MKDIR_RECURSIVE)); });
    }

    public function unlink($path) { return self::native(function () use ($path) { return @unlink($path); }); }

    public function stream_metadata($path, $option, $value)
    {
        if ($option !== STREAM_META_ACCESS) return false;
        return self::native(function () use ($path, $value) { return @chmod($path, $value); });
    }
}

$case = json_decode((string) $argv[1], true);
$home = $case['home'];
$body = '';
for ($i = 0; strlen($body) < $case['bytes']; $i++) {
    $body .= sprintf("line %06d %s\n", $i, md5((string) $i));
}
$snapshotDir = $home.'/.support/requests';
if ($case['dirMode'] !== null) {
    mkdir($snapshotDir, 0700, true);
    chmod($snapshotDir, $case['dirMode']);
}

umask(0);
SupportSnapshotFaultFile::$mode = $case['mode'];
if ($case['mode'] !== 'ok') {
    stream_wrapper_unregister('file');
    stream_wrapper_register('file', SupportSnapshotFaultFile::class);
}
$error = null;
$path = null;
try {
    $path = pmssSupportSnapshotWrite(['home' => $home, 'body' => $body], ['snapshotDirectory' => '.support/requests']);
} catch (RuntimeException $exception) {
    $error = $exception->getMessage();
}
if ($case['mode'] !== 'ok') {
    stream_wrapper_restore('file');
}

clearstatcache();
$files = is_dir($snapshotDir) ? array_values(array_diff(scandir($snapshotDir), ['.', '..'])) : [];
echo json_encode([
    'error' => $error,
    'files' => $files,
    'dirMode' => is_dir($snapshotDir) ? fileperms($snapshotDir) & 0777 : null,
    'fileMode' => $path !== null ? fileperms($path) & 0777 : null,
    'sameBody' => $path !== null && (string) file_get_contents($path) === $body,
    'bodyBytes' => strlen($body),
]);
