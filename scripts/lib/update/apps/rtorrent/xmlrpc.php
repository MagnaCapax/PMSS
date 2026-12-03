<?php
/** Bootstrap the legacy xmlrpc-c static library in the root compile workspace. @license GPL-3.0-only */

/** Retain the SVN revision, command bytes and fail-soft build result. */
function pmssRtorrentXmlrpcBuild(): void
{
    if (file_exists('/usr/local/lib/libxmlrpc_client.a')) return;
    echo "**** Updating xmlrpc-c to rev 3116\n";
    $xmlrpcVersion = '3116';
    $xmlrpcBuildRoot = '/root/compile';
    $xmlrpcBuildDir = $xmlrpcBuildRoot.'/xmlrpc-c';
    runStep(
        "Checking out and building xmlrpc-c rev {$xmlrpcVersion}",
        implode('; ', [
            'set -e',
            'mkdir -p '.escapeshellarg($xmlrpcBuildRoot),
            'rm -rf '.escapeshellarg($xmlrpcBuildDir),
            pmssBuildCommand('svn', ['checkout', 'https://svn.code.sf.net/p/xmlrpc-c/code/advanced', $xmlrpcBuildDir, '-r', $xmlrpcVersion]),
            'cd '.escapeshellarg($xmlrpcBuildDir),
            './configure',
            'make -j12',
            'make install',
            'ldconfig',
        ])
    );
}
