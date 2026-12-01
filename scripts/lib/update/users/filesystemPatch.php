<?php
/** Guarded compatibility patches with metadata-preserving publication. @license GPL-3.0-only */

/**
 * Apply a text patch to a writable tenant file when it exists.
 *
 * @param string   $path    Writable file path in the tenant home.
 * @param callable $patcher Content transformer that returns updated text.
 */
function pmssUserPatchWritableFile(string $path, callable $patcher): void
{
    if (!pmssUserPathWithinHomeRoot($path)
        || ($content = pmssReadRegularFileContents($path)) === null
        || $content === '') {
        return;
    }

    $updated = $patcher($content);
    if (is_string($updated) && $updated !== $content) {
        pmssReplaceUserFilePreservingMetadata($path, $updated);
    }
}

/** @param array<int, array{legacy:string,patched:string}> $replacements */
function pmssUserPatchWritableStrings(string $path, array $replacements): void
{
    pmssUserPatchWritableFile($path, static function (string $updated) use ($replacements): string {
        foreach ($replacements as $replacement) {
            $placeholder = '';
            if (strpos($replacement['patched'], $replacement['legacy']) !== false
                && strpos($updated, $replacement['patched']) !== false) {
                $placeholder = '__PMSS_PATCHED_'.sha1($replacement['patched']).'__';
                while (strpos($updated, $placeholder) !== false) {
                    $placeholder .= '_X';
                }
                $updated = str_replace($replacement['patched'], $placeholder, $updated);
            }
            // str_replace applies these in order and ignores an empty placeholder.
            $updated = str_replace([$replacement['legacy'], $placeholder], $replacement['patched'], $updated);
        }
        return $updated;
    });
}

/**
 * Replacement rows for the download code of file manager copies made before byte ranges were
 * answered exactly: the original text and the text an earlier row left in account copies.
 *
 * @return array<int, array{legacy:string,patched:string}>
 */
function pmssUserFilemanagerDownloadRows(): array
{
    $legacy = <<<'PHP'
    $range = 0;
    $size = filesize($fileLocation);

    if (isset($_SERVER['HTTP_RANGE'])) {
        list($a, $range) = explode("=", $_SERVER['HTTP_RANGE']);
        $range = str_replace("-", "", $range);
        $size2 = $size - 1;
        $new_length = $size - $range;
        header("HTTP/1.1 206 Partial Content");
        header("Content-Length: $new_length");
        header("Content-Range: bytes $range$size2/$size");
    } else {
        $size2 = $size - 1;
        header("Content-Range: bytes 0-$size2/$size");
        header("Content-Length: " . $size);
    }

    if ($size == 0) {
        die('Zero byte file! Aborting download');
    }
    @ini_set('magic_quotes_runtime', 0);
    $fp = fopen("$fileLocation", "rb");

    fseek($fp, $range);
    set_time_limit(0);
    @ob_end_flush();

    while (!feof($fp) and (connection_status() == 0)) {
        print(@fread($fp, 1024*$chunkSize));
        flush();
        @ob_flush();
//        sleep(1);
    }
    fclose($fp);
PHP;
    // The same lines as fm_download_file() in etc/skel/www/filemanager.php.
    $patched = <<<'PHP'
    $size = filesize($fileLocation);
    $fp = fopen("$fileLocation", "rb");
    if ($fp === false) {
        header("HTTP/1.1 403 Forbidden");
        return false;
    }
    $first = 0;
    $last = $size - 1;

    // One byte range is answered as asked. Several ranges, a malformed header or a validator
    // this page never issued (If-Range) get the whole file, as RFC 9110 section 14.2 allows.
    if ($size > 0 && isset($_SERVER['HTTP_RANGE']) && !isset($_SERVER['HTTP_IF_RANGE'])
        && preg_match('/^bytes=\s*(\d*)-(\d*)\s*$/iD', $_SERVER['HTTP_RANGE'], $range) && $range[1] . $range[2] !== ''
        && ($range[1] === '' || $range[2] === '' || (int) $range[1] <= (int) $range[2])) {
        if ($range[1] !== '') {
            $first = (int) $range[1];
            $last = $range[2] === '' ? $last : min($last, (int) $range[2]);
        } else {
            $first = max(0, $size - (int) $range[2]);
        }
        if ($first > $last) {
            header("HTTP/1.1 416 Range Not Satisfiable");
            header("Content-Range: bytes */$size");
            header("Content-Length: 0");
            return false;
        }
        header("HTTP/1.1 206 Partial Content");
        header("Content-Range: bytes $first-$last/$size");
    }
    header("Content-Length: " . ($last - $first + 1));

    if ($size == 0) {
        die('Zero byte file! Aborting download');
    }

    fseek($fp, $first);
    set_time_limit(0);
    @ob_end_flush();

    for ($left = $last - $first + 1; $left > 0 && connection_status() == 0; $left -= strlen($chunk)) {
        $chunk = @fread($fp, min($left, 1024 * $chunkSize));
        if ($chunk === false || $chunk === '') {
            break;
        }
        print($chunk);
        flush();
        @ob_flush();
    }
    fclose($fp);
PHP;
    $earlierRow = '        $range = str_replace("-", "", $range);';
    $original = '        str_replace($range, "-", $range);';

    return [
        ['legacy' => $legacy, 'patched' => $patched],
        ['legacy' => str_replace($earlierRow, $original, $legacy), 'patched' => $patched],
    ];
}
