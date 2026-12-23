<?php
/** Install pinned qui without executing the downloaded binary. */
require_once __DIR__.'/remoteBinary.php';

$quiVersion = '1.40.0';
$quiSha256 = '4eb03e5a9ec247e353867193814eb0e0b838f4660d15c5c47cce93a8b727b27e';
$quiRoot = '/opt/qui';

$quiUrl = 'https://github.com/autobrr/qui/releases/download/v'.$quiVersion.'/qui_'.$quiVersion.'_linux_x86_64.tar.gz';
pmssPinnedRemotePortableInstall('qui', $quiUrl, $quiSha256, $quiRoot, 'qui', $quiVersion);
