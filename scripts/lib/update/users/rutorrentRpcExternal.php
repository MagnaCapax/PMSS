<?php
/** Exact external-door delivery anchors and checked account publication. @license GPL-3.0-only */

/** Append entries without changing the existing compatibility entries or their order. */
function pmssUserRutorrentRpcExternalPatches(): array
{
    $patches = [];
    foreach (['plugins/rpc/rpc.php' => "\t", 'plugins/httprpc/action.php' => "\t\t\t"] as $path => $indent) {
        $include = "require_once( '../../php/xmlrpc.php' );";
        $patches[] = [$path, $include, $include.<<<'PHP'

// Older accounts keep the untrusted door until the customer helper is delivered.
if(is_file(__DIR__.'/../../php/pmssRpcForward.php'))
	require_once __DIR__.'/../../php/pmssRpcForward.php';
PHP
        ];
        $send = 'rXMLRPCRequest::send($HTTP_RAW_POST_DATA,false);';
        $patches[] = [$path, $indent.'$result = '.$send,
            $indent.'$result = function_exists(\'pmssRutorrentRpcForward\')'."\n".$indent
                ."\t".'? pmssRutorrentRpcForward($HTTP_RAW_POST_DATA) : '.$send];
    }
    return $patches;
}

/** Keep old patch semantics; the new entries consume the hardened writer's result. */
function pmssUserRutorrentRpcCompatibilityPatch(string $path, string $legacy, string $patched): void
{
    if (strpos($patched, 'pmssRpcForward') !== false || strpos($patched, 'pmssRutorrentRpcForward') !== false) {
        pmssUserRutorrentRpcExternalPatch($path, $legacy, $patched);
    } else {
        pmssUserPatchWritableStrings($path, [['legacy' => $legacy, 'patched' => $patched]]);
    }
}

/** Publish new door edits through the hardened writer and report a refused write. */
function pmssUserRutorrentRpcExternalPatch(string $path, string $legacy, string $patched): bool
{
    if (!pmssUserPathWithinHomeRoot($path) || ($content = pmssReadRegularFileContents($path)) === null
        || strpos($content, $patched) !== false || strpos($content, $legacy) === false) return true;
    $metadata = @lstat($path);
    if (!pmssUserFileStatIsSingleRegular($metadata)) return false;
    $owner = posix_getpwuid($metadata['uid']);
    $group = posix_getgrgid($metadata['gid']);
    // Preserve modes/ownership while the managed writer handles account execution and symlink races.
    $written = is_array($owner) && is_array($group)
        && pmssWriteManagedFile($path, str_replace($legacy, $patched, $content),
            $owner['name'], $group['name'], $metadata['mode'] & 0777);
    if (!$written) error_log('Unable to publish ruTorrent external RPC compatibility patch');
    return $written;
}
