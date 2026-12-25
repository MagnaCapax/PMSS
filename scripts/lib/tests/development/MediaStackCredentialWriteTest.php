<?php
/** Verify fail-closed credential publication in etc/skel/install-media-stack.sh. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class MediaStackCredentialWriteTest extends TestCase
{
    public function testEveryFailedPublicationStageRetainsOldBytesAndRemovesTemporaryFiles(): void
    {
        $source = $this->pmssReadRepoFile('etc/skel/install-media-stack.sh');
        foreach (['mktemp', 'awk', 'chmod', 'mv', 'printf1', 'printf2', 'printf3'] as $fault) {
            $home = $this->pmssMakeTempDir('pmss-credential-write-');
            $existing = strpos($fault, 'printf') !== 0;
            if ($existing) $this->pmssWriteRelativeFile($home, 'credentials', "RADARR_PASSWORD = old-secret\n");
            $shell = "#!/usr/bin/env bash\nset -euo pipefail\nHOME=".escapeshellarg($home)
                ."\nFAULT=".escapeshellarg($fault)."\n"
                .$this->pmssExtractShellFunction($source, 'media_stack_credentials_key_set')."\n";
            $shell .= <<<'BASH'
MEDIA_STACK_CREDENTIALS_FILE="$HOME/credentials"
log_err() { :; }
mktemp() { [[ "$FAULT" != mktemp ]] && command mktemp "$@"; }
awk() { echo partial; return 1; }
chmod() { [[ "$FAULT" != chmod ]] && command chmod "$@"; }
mv() { [[ "$FAULT" != mv ]] && command mv "$@"; }
count=0
printf() {
    count=$((count + 1))
    [[ "$FAULT" != "printf$count" ]] && command printf "$@"
}
if [[ "$FAULT" != awk ]]; then unset -f awk; fi
if media_stack_credentials_key_set RADARR_PASSWORD fixture-secret; then echo accepted; else echo refused; fi
BASH;
            $this->assertSame('refused', trim($this->pmssRunShellHarness($shell)), $fault);
            if ($existing) $this->assertSame("RADARR_PASSWORD = old-secret\n", file_get_contents($home.'/credentials'));
            else $this->assertFalse(file_exists($home.'/credentials'));
            $this->assertSame([], glob($home.'/credentials.pmss.*'), $fault);
        }
    }

    public function testAppWriterStopsOnTheFirstFailedKey(): void
    {
        $source = $this->pmssReadRepoFile('etc/skel/install-media-stack.sh');
        foreach ([1, 2, 3] as $failedKey) {
            $shell = "#!/usr/bin/env bash\nset -euo pipefail\nFAILED_KEY=$failedKey\n"
                .$this->pmssExtractShellFunctions($source, ['media_stack_app_key', 'media_stack_credentials_app_write'])."\n"
                .'HOSTNAME=fixture.invalid USERNAME=fixtur01 MEDIA_STACK_APP_BASE=/user-fixtur01/apps count=0' ."\n"
                .'media_stack_credentials_key_set() { count=$((count + 1)); [[ "$count" != "$FAILED_KEY" ]]; }' ."\n"
                .'if media_stack_credentials_app_write radarr fixtur01 fixture-secret; then echo accepted; else echo "refused:$count"; fi';
            $this->assertSame('refused:'.$failedKey, trim($this->pmssRunShellHarness($shell)));
        }
    }

    public function testSuccessfulWritesCreatePrivateEntriesAndPreserveOtherLogins(): void
    {
        $source = $this->pmssReadRepoFile('etc/skel/install-media-stack.sh');
        foreach (['', "SONARR_PASSWORD = retained-secret\nRADARR_PASSWORD = previous-secret\n"] as $before) {
            $home = $this->pmssMakeTempDir('pmss-credential-success-');
            if ($before !== '') $this->pmssWriteRelativeFile($home, 'credentials', $before);
            $shell = "#!/usr/bin/env bash\nset -euo pipefail\nHOME=".escapeshellarg($home)."\n"
                .$this->pmssExtractShellFunctions($source, ['media_stack_app_key', 'media_stack_credentials_key_set',
                    'media_stack_credentials_app_write'])."\n"
                .'MEDIA_STACK_CREDENTIALS_FILE="$HOME/credentials" HOSTNAME=fixture.invalid USERNAME=fixtur01 MEDIA_STACK_APP_BASE=/user-fixtur01/apps' ."\n"
                .'media_stack_credentials_app_write radarr fixtur01 fixture-secret' ."\necho written\n";
            $this->assertSame('written', trim($this->pmssRunShellHarness($shell)));
            $contents = file_get_contents($home.'/credentials');
            $this->assertStringContainsAllStrings(['RADARR_URL = https://fixture.invalid/user-fixtur01/apps/radarr/',
                'RADARR_USERNAME = fixtur01', 'RADARR_PASSWORD = fixture-secret'], $contents);
            if ($before !== '') $this->assertStringContainsString('SONARR_PASSWORD = retained-secret', $contents);
            $this->assertStringNotContainsString('previous-secret', $contents);
            $this->assertSame(0600, fileperms($home.'/credentials') & 0777);
            $this->assertSame([], glob($home.'/credentials.pmss.*'));
        }
    }

    public function testSecureSabnzbdCliLeavesIniUnchangedWhenCredentialWriteFails(): void
    {
        $home = $this->pmssMakeTempDir('pmss-secure-sab-write-');
        $ini = "[misc]\nusername = \npassword = \ninet_exposure = 0\n";
        $credentials = "SABNZBD_PASSWORD = fixture-secret\n";
        $this->pmssWriteRelativeFile($home, '.config/sabnzbd/sabnzbd.ini', $ini);
        $this->pmssWriteRelativeFile($home, '.bin/sabnzbd/sabnzbd/SABnzbd.py', 'fixture');
        $this->pmssWriteRelativeFile($home, '.media-stack-credentials.txt', $credentials);
        foreach (['tmux', 'curl'] as $command) {
            $this->pmssWriteExecutableFile($home.'/bin/'.$command, "#!/bin/bash\nexit 99\n");
        }
        $this->pmssWriteExecutableFile($home.'/bin/ip', "#!/bin/bash\nexit 1\n");
        $this->pmssWriteExecutableFile($home.'/bin/whoami', "#!/bin/bash\necho fixtur01\n");
        $this->pmssWriteExecutableFile($home.'/bin/hostname', "#!/bin/bash\necho fixture.invalid\n");
        // Only the credentials rewrite fails; ini and credential reads use the real awk.
        $this->pmssWriteExecutableFile($home.'/bin/awk', '#!/bin/bash'."\n"
            .'[[ "$*" != *"BEGIN { found = 0 }"* ]] || { echo partial; exit 1; }' ."\n"
            .'exec /usr/bin/awk "$@"' ."\n");
        $result = $this->pmssExecShellCommand('/bin/bash '.escapeshellarg($this->pmssRepoPath('etc/skel/install-media-stack.sh'))
            .' --skip-update --secure-app=sabnzbd', ['HOME' => $home, 'PATH' => $home.'/bin:'.getenv('PATH')]);
        $this->assertTrue($result['rc'] !== 0, $result['output']);
        $this->assertStringNotContainsString('pmss-media-stack-secured:', $result['output']);
        $this->assertSame($ini, file_get_contents($home.'/.config/sabnzbd/sabnzbd.ini'));
        $this->assertSame($credentials, file_get_contents($home.'/.media-stack-credentials.txt'));
        $this->assertSame([], glob($home.'/.media-stack-credentials.txt.pmss.*'));
    }
}
