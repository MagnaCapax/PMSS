<?php
/** Bounded delivery of the getplugins compression fix to old configs. @license GPL-3.0-only */

/**
 * Insert the template's endpoint-only switch without interpreting account settings.
 * Null means an unrecognised or invalid config; an existing compression policy wins.
 */
function pmssUserRutorrentCompressionRepair(string $content): ?string
{
    try {
        $tokens = token_get_all($content, TOKEN_PARSE);
    } catch (\ParseError $error) {
        return null;
    }
    if (strpos($content, 'zlib.output_compression') !== false) return $content;

    // Use a real PHP comment in the historical template, never a match inside a string.
    $offset = 0;
    $anchors = [];
    foreach ($tokens as $token) {
        $text = is_array($token) ? $token[1] : $token;
        if (is_array($token) && $token[0] === T_COMMENT && trim($text) === '// for php') $anchors[] = $offset;
        $offset += strlen($text);
    }
    if (count($anchors) !== 1) return null;
    $block = <<<'PHP'
// The plugin list must fit the web server's in-memory queue at disk quota (#1266, #1454).
	if(isset($_SERVER['SCRIPT_FILENAME']) && basename($_SERVER['SCRIPT_FILENAME'])==='getplugins.php')
		@ini_set('zlib.output_compression','1');
PHP;
    $newline = strpos($content, "\r\n") !== false ? "\r\n" : "\n";
    $updated = substr_replace($content, str_replace("\n", $newline, $block).$newline.$newline."\t", $anchors[0], 0);
    try {
        token_get_all($updated, TOKEN_PARSE);
    } catch (\ParseError $error) {
        return null;
    }
    return $updated;
}

/** Repair only config.php; failed delivery prevents the caller's refresh completion marker. */
function pmssUserMigrateRutorrentCompression(array $ctx): bool
{
    if (pmssEnvFlagEnabled('PMSS_DRY_RUN')) return true;
    [$user, $home] = pmssUserContextIdentity($ctx);
    $path = $home.'/www/rutorrent/conf/config.php';
    // This repair never creates a config or invokes the two-file generator.
    if (!pmssPathExistsOrLink($path)) return true;
    $metadata = null;
    $content = pmssUserPathWithinHomeRoot($path) && pmssPathWithinResolvedRoot($path, $home)
        && pmssUserFilePathIsSafe($path)
        ? pmssReadRegularFileContentsVerified($path, null, 1048576, $metadata) : null;
    $updated = $content === null ? null : pmssUserRutorrentCompressionRepair($content);
    if ($updated !== null && $updated === $content) return true;

    // The account writer uses its primary group. Refuse unusual ownership instead of changing it.
    $account = posix_getpwnam($user);
    $preservable = is_array($metadata) && ($metadata['mode'] & 07000) === 0
        && ($metadata['uid'] === 0 || (is_array($account)
            && $metadata['uid'] === $account['uid'] && $metadata['gid'] === $account['gid']));
    // The replacement must remain readable under the same bound on the next pass.
    $written = $updated !== null && strlen($updated) <= 1048576 && $preservable
        && pmssReplaceUserFilePreservingMetadata($path, $updated);
    pmssUserLog($user, $written ? 'Updated ruTorrent getplugins compression'
        : '[WARN] ruTorrent compression repair refused or failed; config.php retained, retry next update');
    return $written;
}
