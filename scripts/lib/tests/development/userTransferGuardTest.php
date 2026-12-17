<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../userTransfer.php';

class UserTransferGuardTest extends TestCase
{
    /** The source account's password reaches the transfer through the environment only, never through a script file. */
    public function testUserTransferLibraryAvoidsEmbeddingPasswordInScripts(): void
    {
        $secret = 'Fx-pw-9zQ-secret-4417';
        $previous = getenv('PMSS_USER_TRANSFER_PASSWORD');
        putenv('PMSS_USER_TRANSFER_PASSWORD='.$secret);
        try {
            $this->assertSame($secret, \pmssUserTransferResolvePassword());
            $cfg = ['localUser' => 'fixtur01', 'remoteUser' => 'fixtur01', 'hostname' => 'example.com', 'password' => $secret,
                'receiver' => ['uid' => 1200, 'gid' => 1200, 'home' => '/home/fixtur01', 'uidMap' => "0 1200 1\n100000 200000 65536\n",
                    'gidMap' => "0 1200 1\n100000 200000 65536\n", 'sourceUid' => 1300, 'sourceGid' => 1300]];
            $scripts = \pmssUserTransferScratchPayloads($cfg) + [
                'eternalHold' => \pmssUserTransferBuildEternalSourceCommand($cfg, 1893456000),
                'eternalRelease' => \pmssUserTransferBuildEternalSourceCommand($cfg, null),
                'eternalOff' => \pmssUserTransferBuildEternalSourceOffCommand($cfg),
            ];
            $this->assertTrue(count($scripts) >= 9, 'every generated script must be checked');
            foreach ($scripts as $name => $script) {
                $this->assertTrue(strpos($script, $secret) === false, 'the password must not be written into the '.$name.' script');
            }
            $this->assertStringContainsString('env(PMSS_USER_TRANSFER_PASSWORD)', $scripts['expect']);
        } finally {
            putenv($previous === false ? 'PMSS_USER_TRANSFER_PASSWORD' : 'PMSS_USER_TRANSFER_PASSWORD='.$previous);
        }
    }
}
