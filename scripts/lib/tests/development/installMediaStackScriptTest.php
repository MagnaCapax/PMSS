<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/**
 * Static lint-style checks for etc/skel/install-media-stack.sh to ensure
 * critical defaults, URLs, and command wiring stay consistent.
 */
class installMediaStackScriptTest extends TestCase
{
    /** @var string */
    private $script;

    public function setUp(): void
    {
        $this->script = $this->pmssReadRepoFile('etc/skel/install-media-stack.sh');
    }

    public function testQuotaFilesReadsUsageAndSkipsUnlimitedQuotas(): void
    {
        $function = $this->pmssExtractShellFunction($this->script, 'media_stack_quota_files');
        foreach (array(
            '/dev/md2 18192 62914560 78643200 0 2807 30000 37500 0' => '2807 30000',
            '/dev/md2 18192 62914560 78643200 0 30001* 30000 37500 0' => '30001 30000',
            '/dev/md2 18192 62914560 78643200 0 2807 0 37500 0' => '',
        ) as $quotaLine => $expected) {
            $harness = "#!/usr/bin/env bash\nset -euo pipefail\n"
                .'quota() { printf "%s\\n" '.escapeshellarg($quotaLine)."; }\n"
                .$function."\nmedia_stack_quota_files\n";
            $this->assertSame($expected, trim($this->pmssRunShellHarness($harness)));
        }
    }

    public function testErrTrapIgnoresFailedCommandSubstitutionButReportsRealFailures(): void
    {
        $handler = $this->pmssExtractShellFunctions($this->script, array('media_stack_install_error'));
        $prelude = "set -Eeuo pipefail\nlog_err() { printf 'ERR %s\\n' \"\$*\" >&2; }\nmedia_stack_quota_files() { :; }\n"
            .$handler."\ntrap 'media_stack_install_error \"\$?\"' ERR\n";
        $output = $this->pmssRunShellHarness("#!/usr/bin/env bash\n"
            ."cat > \"\$(dirname \"\$0\")/sub.sh\" <<'SUB'\n".$prelude
            ."echo \"\$(false)\" >/dev/null\necho continued\nSUB\n"
            ."cat > \"\$(dirname \"\$0\")/real.sh\" <<'REAL'\n".$prelude
            ."false\necho unreachable\nREAL\n"
            ."bash \"\$(dirname \"\$0\")/sub.sh\"; echo \"sub_rc=\$?\"\n"
            ."bash \"\$(dirname \"\$0\")/real.sh\" || echo \"real_rc=\$?\"\n");
        // A failed $(...) that fires the inherited ERR trap in its subshell must not claim the install stopped.
        $this->assertStringContainsString("continued\nsub_rc=0", $output);
        $this->assertSame(1, substr_count($output, 'install stopped after a command failed'));
        $this->assertStringContainsAndOmitsStrings(['real_rc=1'], ['unreachable'], $output);
    }

    /** GH #1004: the account ceiling sits on user-<uid>.slice; the guard must find it from any cgroup. */
    public function testMemoryLimitDetectionReadsTheAccountSliceByUid(): void
    {
        $unlimited = '9223372036854771712';
        $mib = static function (int $n): string { return (string) ($n * 1024 * 1024); };
        $slice = 'memory/user.slice/user-1000.slice/';
        // [label, /proc/self/cgroup, files under the cgroup root, expected detection]
        $cases = array(
            // The reported account: the installer runs outside the slice (here under a service), limits on the slice.
            array('outside the slice', "4:memory:/system.slice/ssh.service\n", array(
                'memory/system.slice/ssh.service/memory.limit_in_bytes' => $unlimited,
                $slice.'memory.soft_limit_in_bytes' => $mib(1000), $slice.'memory.limit_in_bytes' => $mib(1250),
            ), $mib(1000)),
            // Inside a session scope below the slice: unchanged result.
            array('inside the slice', "4:memory:/user.slice/user-1000.slice/session-3.scope\n", array(
                'memory/user.slice/user-1000.slice/session-3.scope/memory.limit_in_bytes' => $unlimited,
                $slice.'memory.limit_in_bytes' => $mib(1250),
            ), $mib(1250)),
            // A tighter limit on the own cgroup still wins over the slice.
            array('tighter own cgroup', "4:memory:/user.slice/user-1000.slice/session-3.scope\n", array(
                'memory/user.slice/user-1000.slice/session-3.scope/memory.limit_in_bytes' => $mib(700),
                $slice.'memory.limit_in_bytes' => $mib(1250),
            ), $mib(700)),
            // Another account's slice is never read.
            array('other uid', "4:memory:/system.slice/ssh.service\n", array(
                'memory/user.slice/user-1001.slice/memory.limit_in_bytes' => '1048576',
            ), ''),
            // Unified layout, limit written on the slice.
            array('unified', "0::/system.slice/ssh.service\n", array(
                'user.slice/user-1000.slice/memory.high' => $mib(2048), 'user.slice/user-1000.slice/memory.max' => 'max',
            ), $mib(2048)),
            // Nothing readable anywhere: still no detection, so the guard keeps its warn-and-continue branch.
            array('nothing', "4:memory:/system.slice/ssh.service\n", array(), ''),
        );
        $functions = $this->pmssExtractShellFunctions($this->script, array(
            'media_stack_memory_value_is_finite',
            'media_stack_cgroup_limit_file_read',
            'media_stack_cgroup_limits_from_path',
            'media_stack_detected_memory_limit_bytes',
        ));
        foreach ($cases as list($label, $procCgroup, $files, $expected)) {
            $root = $this->pmssMakeTempDir('pmss-media-stack-cgroup-root-');
            $this->pmssEnsureDir($root);
            foreach ($files as $relative => $value) {
                $this->pmssWriteFile($root.'/'.$relative, $value."\n");
            }
            $procFile = $this->pmssWriteFile($root.'/proc-self-cgroup', $procCgroup);
            $output = $this->pmssRunShellHarness(implode("\n", array(
                '#!/usr/bin/env bash',
                'set -euo pipefail',
                'MEDIA_STACK_UNLIMITED_MEMORY_BYTES=$((1024 * 1024 * 1024 * 1024 * 1024))',
                'id() { echo 1000; }',
                'export PMSS_MEDIA_STACK_CGROUP_FILE='.escapeshellarg($procFile),
                'export PMSS_MEDIA_STACK_CGROUP_ROOT='.escapeshellarg($root),
                $functions,
                'echo "limit=$(media_stack_detected_memory_limit_bytes)"',
                '',
            )));
            $this->assertSame('limit='.$expected, trim($output), $label);
        }
    }

    public function testServarrBranchDefaultsAndOverridesPresent(): void
    {
        $this->assertStringContainsAllStrings(array(
            'SONARR_BRANCH="${OVR_SONARR_BRANCH:-main}"' => 'Sonarr default branch should be main',
            'RADARR_BRANCH="${OVR_RADARR_BRANCH:-master}"' => 'Radarr default branch should be master',
            'PROWLARR_BRANCH="${OVR_PROWLARR_BRANCH:-master}"' => 'Prowlarr default branch should be master',
            'SONARR_MAJOR="${OVR_SONARR_VERSION:-4}"' => 'Sonarr version default should be 4',
        ), $this->script);
    }

    public function testRadarrGlibcPinPresent(): void
    {
        $this->assertStringContainsString('v5.10.4.9218', $this->script);
    }

    public function testJellyfinVersionRegexAcceptsTwoOrThreeSegments(): void
    {
        // Jellyfin's stable tarball switched from a 3-segment version (10.9.11)
        // to 2-segment (12.1); a X.Y.Z-only regex leaves JF_FILENAME empty and
        // aborts the whole installer. The resolver must accept 2- or 3-segment
        // versions.
        $this->assertStringContainsString('[0-9]+){1,2}-${JF_ARCH}', $this->script);
    }

    public function testJellyfinWebLinksKeepTrailingSlashWithoutDeadIndexPath(): void
    {
        $this->assertStringContainsAllStrings([
            'JELLYFIN_URL = https://%s/public-%s/jellyfin/web/',
            'jellyfin) url_path="jellyfin/web/" ;;',
            'JELLYFIN-URL = https://${HOSTNAME}/public-${USERNAME}/jellyfin/web/',
        ], $this->script);

        foreach (['etc/skel/install-media-stack.sh', 'etc/skel/www/userMediaStackPanel.php', 'etc/skel/www/index.php', 'etc/skel/.bashrc'] as $path) {
            $this->assertStringNotContainsString('jellyfin/web/'.'index.html', $this->pmssReadRepoFile($path));
        }
    }

    public function testProwlarrRuntimeNetcorePresent(): void
    {
        $this->assertStringContainsAllStrings([
            'runtime=netcore&arch=${SERVARR_ARCH}',
            'SERVARR_DOWNLOAD_URL="${PROWLARR_UPDATE_BASE}/${PROWLARR_BRANCH}/updatefile?os=linux&runtime=netcore&arch=${SERVARR_ARCH}"',
        ], $this->script);
    }

    public function testInstallServarrAppCreatesLoopbackPublicConfig(): void
    {
        $this->assertStringContainsAndOmitsStrings([
            '<Config>',
            '/public-${USERNAME}/${app}</UrlBase>',
            '<BindAddress>127.0.0.1</BindAddress>',
        ], [
            '<BindAddress>*</BindAddress>' => 'Servarr defaults must not bind wildcard address',
        ], $this->script);
    }

    public function testServarrConfigSelectsScriptUpdatesWithoutScript(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-stack-update-policy-home-');
        $existingConfig = $home.'/existing';
        $this->pmssWriteFile(
            $existingConfig.'/config.xml',
            "<Config>\n  <UpdateMechanism>External</UpdateMechanism>\n  <UpdateAutomatically>True</UpdateAutomatically>\n</Config>\n"
        );

        $functions = $this->pmssExtractShellFunctions($this->script, array(
            'servarr_config_xml_tag_converge',
            'servarr_config_xml_converge',
        ));
        $script = implode("\n", array(
            '#!/usr/bin/env bash',
            'set -euo pipefail',
            'HOME='.escapeshellarg($home),
            'USERNAME=fixtur01',
            'DRY_RUN=0',
            'log_info() { :; }',
            $functions,
            'mkdir -p "$HOME/fresh"',
            'servarr_config_xml_converge radarr "$HOME/fresh" 17878 7878',
            'servarr_config_xml_converge radarr "$HOME/existing" 17879 7879',
            'cat "$HOME/fresh/config.xml"',
            'cat "$HOME/existing/config.xml"',
            '',
        ));

        $output = $this->pmssRunShellHarness($script);

        $this->assertSame(2, substr_count($output, '<UpdateMechanism>Script</UpdateMechanism>'));
        $this->assertSame(2, substr_count($output, '<UpdateAutomatically>False</UpdateAutomatically>'));
        $this->assertSame(2, substr_count($output, '<AuthenticationRequired>Enabled</AuthenticationRequired>'));
        $this->assertStringContainsAndOmitsStrings([], ['<UpdateMechanism>BuiltIn</UpdateMechanism>', '<UpdateMechanism>External</UpdateMechanism>', '<UpdateScriptPath>'], $output);
        $this->assertStringNotContainsString('<UpdateAutomatically>True</UpdateAutomatically>', $output);
    }

    public function testServarrConfigRepairsEmptyAndTruncatedFilesWithoutReplacingValidConfig(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-stack-config-repair-');
        foreach (array('empty', 'truncated', 'valid') as $name) {
            $this->pmssEnsureDir($home.'/'.$name);
        }
        $this->pmssWriteFile($home.'/empty/config.xml', '');
        $truncated = "<Config>\n  <Port>7878</Port>\n  <Original>keep these bytes";
        $this->pmssWriteFiles($home, ['truncated/config.xml' => $truncated,
            'valid/config.xml' => "<Config>\n  <Custom>preserved</Custom>\n  <Port>7878</Port>\n  <UrlBase></UrlBase>\n  <BindAddress>127.0.0.1</BindAddress>\n</Config>\n"]);

        $functions = $this->pmssExtractShellFunctions($this->script, array(
            'servarr_config_xml_tag_converge', 'servarr_config_xml_converge',
        ));
        $script = implode("\n", array(
            '#!/usr/bin/env bash', 'set -euo pipefail',
            'HOME='.escapeshellarg($home), 'USERNAME=fixtur01', 'DRY_RUN=0',
            'log_warn() { echo "WARN:$*"; }', 'log_info() { :; }',
            $functions,
            'for name in empty truncated valid; do servarr_config_xml_converge radarr "$HOME/$name" 17878 7878; done',
            '',
        ));
        $output = $this->pmssRunShellHarness($script);

        foreach (array('empty', 'truncated', 'valid') as $name) {
            $config = (string) file_get_contents($home.'/'.$name.'/config.xml');
            $this->assertStringContainsAllStrings(array(
                '<Port>17878</Port>', '<UrlBase>/public-fixtur01/radarr</UrlBase>',
                '<BindAddress>127.0.0.1</BindAddress>',
                '<AuthenticationRequired>Enabled</AuthenticationRequired>',
            ), $config);
        }
        $invalid = glob($home.'/truncated/config.xml.invalid-*');
        $this->assertSame(1, count($invalid));
        $this->assertSame($truncated, (string) file_get_contents($invalid[0]));
        $this->assertStringContainsString('WARN:Preserved invalid radarr config.xml', $output);
        $this->assertSame(array(), glob($home.'/empty/config.xml.invalid-*'));
        $this->assertSame(array(), glob($home.'/valid/config.xml.invalid-*'));
        $this->assertStringContainsString('<Custom>preserved</Custom>', (string) file_get_contents($home.'/valid/config.xml'));
    }

    public function testVenvPipBootstrapUsesPython3(): void
    {
        $this->assertStringContainsString('python_venv_install_requirements() {', $this->script);
        $this->assertTrue(
            substr_count($this->script, 'python_venv_install_requirements "$installdir"') === 2,
            'Cloudplow and SABnzbd should share the venv requirements helper'
        );
        $this->assertStringContainsString('python3 -m pip install -U pip >/dev/null 2>&1', $this->script);
        $this->assertTrue(
            strpos($this->script, 'python -m pip install -U pip >/dev/null 2>&1') === false,
            'Media stack venv bootstrap must not rely on bare python'
        );
    }

    public function testAspDotnetRuntimeUsesSharedArchiveExtractor(): void
    {
        $oldTarCommand = 'tar -xvzf '.'"aspnetcore.tar.gz"';
        $oldRemoveCommand = 'rm -f '.'"aspnetcore.tar.gz"';

        $this->assertStringContainsAndOmitsStrings(['extract_tgz "aspnetcore.tar.gz" "$installdir"'],
            [$oldTarCommand, $oldRemoveCommand], $this->script);
    }

    public function testAspnetcoreMetadataSelectsLatestReleaseForEachArchitecture(): void
    {
        foreach (['x64', 'arm64', 'arm'] as $arch) {
            $metadata = $this->aspnetcoreMetadataFixture($arch);
            // A previous release and a different runtime asset must never win selection.
            array_unshift($metadata['releases'], ['release-version' => '8.0.1']);
            array_unshift($metadata['releases'][1]['aspnetcore-runtime']['files'], ['name' => 'dotnet-runtime-linux-'.$arch.'.tar.gz']);
            $output = $this->aspnetcoreResolverHarness(json_encode($metadata), $arch);
            $file = $metadata['releases'][1]['aspnetcore-runtime']['files'][1];
            $this->assertStringContainsAllStrings(['resolved:'.$file['url'].'|'.strtolower($file['hash']), 'releases.json'], $output);
        }
        $this->assertStringContainsString('fetch_verified_archive "$ASPDOTNET_URL" "aspnetcore.tar.gz" "ASP.NET runtime" "" "$ASPDOTNET_SHA512"', $this->script);
    }

    public function testAspnetcoreMetadataRejectsMissingMalformedAndMismatchedFields(): void
    {
        $valid = $this->aspnetcoreMetadataFixture('x64');
        $invalid = ['{', 'null', '[]', '"text"'];
        foreach (['latest-release' => '9.0.1', 'releases' => null] as $key => $value) {
            $metadata = $valid;
            $metadata[$key] = $value;
            $invalid[] = json_encode($metadata);
        }
        foreach (['name' => 'aspnetcore-runtime-linux-arm.tar.gz', 'rid' => 'linux-arm',
            'url' => 'https://example.invalid/runtime.tar.gz', 'hash' => null,
            'hash-short' => str_repeat('a', 127), 'hash-nonhex' => str_repeat('z', 128)] as $key => $value) {
            $metadata = $valid;
            $metadata['releases'][0]['aspnetcore-runtime']['files'][0][strpos($key, 'hash') === 0 ? 'hash' : $key] = $value;
            $invalid[] = json_encode($metadata);
        }
        foreach (['version' => '8.0.1', 'files' => null] as $key => $value) {
            $metadata = $valid;
            $metadata['releases'][0]['aspnetcore-runtime'][$key] = $value;
            $invalid[] = json_encode($metadata);
        }
        foreach ($invalid as $json) {
            $output = $this->aspnetcoreResolverHarness($json, 'x64');
            $this->assertStringContainsAndOmitsStrings(['rejected'], ['resolved:'], $output);
        }
        // A transfer error must reject even a complete-looking response body.
        $this->assertStringContainsString('rejected', $this->aspnetcoreResolverHarness(json_encode($valid), 'x64', 1));
        $this->assertStringContainsString('rejected', $this->aspnetcoreResolverHarness(json_encode($valid), 'riscv64'));
    }

    private function aspnetcoreMetadataFixture(string $arch): array
    {
        return ['latest-release' => '8.0.33', 'releases' => [['release-version' => '8.0.33',
            'aspnetcore-runtime' => ['version' => '8.0.33', 'files' => [[
                'name' => 'aspnetcore-runtime-linux-'.$arch.'.tar.gz', 'rid' => 'linux-'.$arch,
                'url' => 'https://builds.dotnet.microsoft.com/dotnet/aspnetcore/Runtime/8.0.33/aspnetcore-runtime-8.0.33-linux-'.$arch.'.tar.gz',
                'hash' => str_repeat('A', 128),
            ]]],
        ]]];
    }

    private function aspnetcoreResolverHarness(string $json, string $arch, int $fetchRc = 0): string
    {
        return $this->pmssRunShellHarness("#!/usr/bin/env bash\nset -euo pipefail\n"
            .'DOTNET_ARCH='.escapeshellarg($arch)."\n"
            .'fetch_text() { echo "$1" >&2; printf "%s" '.escapeshellarg($json).'; return '.$fetchRc."; }\n"
            ."log_err() { echo \"\$*\" >&2; }\n"
            .$this->pmssExtractShellFunction($this->script, 'aspnetcore_resolve_download_url')."\n"
            .'if aspnetcore_resolve_download_url; then printf "resolved:%s|%s\\n" "$ASPDOTNET_URL" "$ASPDOTNET_SHA512"; else echo rejected; fi'."\n");
    }

    public function testArchiveSha512StopsFailuresAndPreservesExistingVerification(): void
    {
        $fixture = $this->pmssMakeTempFile('pmss-aspnetcore-archive-');
        $this->pmssWriteFile($fixture, 'runtime fixture');
        $functions = $this->pmssExtractShellFunction($this->script, 'fetch_verified_archive');
        $hash = hash('sha512', 'runtime fixture');
        foreach (['valid', 'mismatch', 'missing', 'fetch-failed', 'checksum-failed', 'dry-run', 'legacy'] as $scenario) {
            $archive = $scenario === 'missing' ? $fixture.'.missing' : $fixture;
            $expectedHash = $scenario === 'mismatch' ? str_repeat('0', 128) : ($scenario === 'legacy' ? '' : $hash);
            $output = $this->pmssRunShellHarness("#!/usr/bin/env bash\nset -euo pipefail\n"
                .'DRY_RUN='.($scenario === 'dry-run' ? '1' : '0')."\n"
                .'fetch() { echo fetched; return '.($scenario === 'fetch-failed' ? '1' : '0')."; }\n"
                .'verify_checksum() { echo existing-check; return '.($scenario === 'checksum-failed' ? '1' : '0')."; }\n"
                ."log_err() { echo \"\$*\" >&2; }\n"
                // Dry-run must not hash even when an old archive already exists.
                .($scenario === 'dry-run' ? "sha512sum() { echo unexpected-hash; return 1; }\n" : '')
                .$functions."\n(fetch_verified_archive https://example.invalid/runtime.tar.gz "
                .escapeshellarg($archive).' runtime "" '.escapeshellarg($expectedHash)
                .') && echo accepted || echo rejected'."\n");
            $accept = in_array($scenario, ['valid', 'dry-run', 'legacy'], true);
            $this->assertStringContainsAndOmitsStrings([$accept ? 'accepted' : 'rejected'],
                ['unexpected-hash'], $output);
            if ($scenario !== 'fetch-failed') {
                $this->assertStringContainsString('existing-check', $output);
            }
        }
    }

    public function testSabnzbdConfiguresAuthAndKeepsProxiedWebUiAccess(): void
    {
        $this->assertStringContainsAllStrings([
            'inet_exposure = 4',
            'sabnzbd_misc_value_set() {',
            'sabnzbd_misc_value_set "$datadir/${app}.ini" username "$SABNZBD_AUTH_USERNAME"',
            'sabnzbd_misc_value_set "$datadir/${app}.ini" password "$SABNZBD_PASSWORD"',
            'sabnzbd_misc_value_set "$datadir/${app}.ini" inet_exposure "4"',
        ], $this->script);
    }

    public function testManagedAppShellPathMarkersPresent(): void
    {
        $this->assertStringContainsAllStrings([
            '$HOME/.bin/cloudplow',
            '$HOME/.bin/autobrr',
            '$HOME/.config/sabnzbd',
            '$HOME/.config/autobrr',
            'export DOTNET_ROOT=$HOME/.bin/dotnet',
            'PATH="$PATH:$DOTNET_ROOT"',
            'PATH="$PATH:$HOME/.bin"',
            '.bashrc.custom',
        ], $this->script);
    }

    public function testJellyfinRemoteAccessDisabled(): void
    {
        $this->assertStringContainsString('<EnableRemoteAccess>false</EnableRemoteAccess>', $this->script);
    }

    public function testJellyfinLocalNetworkAddressSet(): void
    {
        $this->assertStringContainsString('<EnableRemoteAccess>false</EnableRemoteAccess>', $this->script);
        $this->assertOrderedStrings(array(
            '<LocalNetworkSubnets />',
            '<LocalNetworkAddresses>',
            '<string>127.0.0.1</string>',
            '</LocalNetworkAddresses>',
        ), $this->script);
        $removedHelper = 'ensure_jellyfin_local'.'_bind';
        $this->assertStringNotContainsString($removedHelper, $this->script);
    }

    public function testJellyfinAspNetCoreUrlsUsed(): void
    {
        $this->assertStringContainsAllStrings([
            'ASPNETCORE_URLS=',
            '127.0.0.1:',
        ], $this->script);
    }

    public function testJellyfinAliasUsesSelectedLoopbackPortWithoutBootstrapConfig(): void
    {
        foreach (array(
            array('', "22100\n", '22100'),
            array('<InternalHttpPort>8096</InternalHttpPort>', "22101\n", '22101'),
            array('<InternalHttpPort>22102</InternalHttpPort>', '', '22102'),
            array('<PublicHttpPort>22103</PublicHttpPort>', '', '22103'),
        ) as $case) {
            $home = $this->pmssMakeTempDir('pmss-jellyfin alias-');
            if ($case[0] !== '') {
                $this->pmssWriteRelativeFile($home, '.config/jellyfin/config/network.xml', $case[0]);
            }
            if ($case[1] !== '') {
                $this->pmssWriteRelativeFile($home, '.media-stack-port-jellyfin', $case[1]);
            }
            $output = $this->pmssRunShellHarness($this->jellyfinAliasHarness($home)."\n"
                .'jellyfin_alias_write; source "$HOME/.bashrc.custom"; eval jellyfin'."\n");
            $this->assertStringContainsString('url=http://127.0.0.1:'.$case[2], $output);
            $this->assertStringContainsString('tmp='.$home.'/.config/jellyfin/data/tmp', $output);
        }
    }

    public function testJellyfinLaunchesCreateAccountTempBeforeStarting(): void
    {
        // Cover startup, private login setup and post-setup restart commands.
        $launches = array_filter(explode("\n", $this->script), function ($line) {
            return strpos($line, ' jellyfin.dll 2>&1') !== false;
        });
        $this->assertEquals(3, count($launches));
        foreach ($launches as $launch) {
            $this->assertOrderedStrings(array(
                'export TMPDIR=\"$JELLYFIN_DATA_DIR/tmp\";',
                'mkdir -p \"$JELLYFIN_DATA_DIR/tmp\" && cd ',
                ' jellyfin.dll 2>&1',
            ), $launch);
        }
    }

    public function testJellyfinAliasDoesNotLaunchWhenTempPathIsBlocked(): void
    {
        $home = $this->pmssMakeTempDir('pmss-jellyfin-temp-blocked-');
        $this->pmssWriteRelativeFile($home, '.media-stack-port-jellyfin', "22105\n");
        $this->pmssWriteRelativeFile($home, '.config/jellyfin/data/tmp', 'blocked');
        $output = $this->pmssRunShellHarness($this->jellyfinAliasHarness($home)."\n".<<<'BASH'
jellyfin_alias_write; source "$HOME/.bashrc.custom"
if eval jellyfin; then exit 1; fi
printf 'launch-blocked\n'
BASH
        );
        $this->assertStringContainsString('launch-blocked', $output);
        $this->assertStringNotContainsString('url=', $output);
    }

    public function testJellyfinAliasUpgradeIsExactIdempotentAndHonorsDryRun(): void
    {
        $home = $this->pmssMakeTempDir('pmss-jellyfin-alias-upgrade-');
        $this->pmssWriteRelativeFile($home, '.media-stack-port-jellyfin', "22104\n");
        $output = $this->pmssRunShellHarness($this->jellyfinAliasHarness($home)."\n".<<<'BASH'
jellyfin_alias_write
printf '%s\n' "$jellyfin_alias_legacy" 'alias fixtur01="printf preserved"' >"$HOME/.bashrc.custom"
cp "$HOME/.bashrc.custom" "$HOME/before"
DRY_RUN=1; jellyfin_alias_write; cmp "$HOME/before" "$HOME/.bashrc.custom"
DRY_RUN=0; JELLYFIN_INSTALL_ENABLED=0; jellyfin_alias_write; cmp "$HOME/before" "$HOME/.bashrc.custom"
JELLYFIN_INSTALL_ENABLED=1; jellyfin_alias_write; jellyfin_alias_write
[[ $(grep -c '^alias jellyfin=' "$HOME/.bashrc.custom") -eq 1 ]]
[[ $(grep '^alias jellyfin=' "$HOME/.bashrc.custom") == "$jellyfin_alias" ]]
source "$HOME/.bashrc.custom"; eval jellyfin; eval fixtur01
printf '%s\n' "${jellyfin_alias_legacy/ionice -c 2 -n 4/ionice -c 3}" >"$HOME/.bashrc.custom"
jellyfin_alias_write
grep -Fq 'ASPNETCORE_URLS=\"http://127.0.0.1:22104\"' "$HOME/.bashrc.custom"
grep -Fq 'ionice -c 2 -n 4' "$HOME/.bashrc.custom"
if grep -Fq 'ionice -c 3' "$HOME/.bashrc.custom"; then exit 1; fi
printf '%s\n' "$jellyfin_alias_previous" >"$HOME/.bashrc.custom"
jellyfin_alias_write; jellyfin_alias_write
[[ $(grep '^alias jellyfin=' "$HOME/.bashrc.custom") == "$jellyfin_alias" ]]
source "$HOME/.bashrc.custom"; eval jellyfin
printf '%s\n' "alias jellyfin='printf custom'" >"$HOME/.bashrc.custom"
jellyfin_alias_write; source "$HOME/.bashrc.custom"; eval jellyfin
BASH
        );
        $this->assertStringContainsAllStrings(array('url=http://127.0.0.1:22104', 'preserved', 'custom'), $output);
    }

    public function testManagedAliasBlocksRefreshOnlyWhenReappended(): void
    {
        $dotnet = "# Added by PMSS media stack installer (.NET 8)\nexport DOTNET_ROOT=preserved\nexport PATH\n";
        $jellyfin = "# PMSS Jellyfin alias (updated Nov 2025)\nalias jellyfin='printf old-jellyfin'\n";
        $media = "# PMSS Media stack aliases (updated Nov 2025)\nalias sonarr='printf obsolete'\nalias sabnzbd='printf obsolete'\n";
        $user = "# Customer shell settings\nalias fixtur01='printf preserved'\n";
        $start = strpos($this->script, '# Aliases (Sonarr fix, PATH added above)');
        $end = strpos($this->script, '# Lighttpd config (use $HOSTNAME)', $start);
        $aliases = substr($this->script, $start, $end - $start);
        $functions = $this->pmssExtractShellFunctions($this->script, array(
            'bashrc_custom_media_stack_blocks_strip', 'append_to_bashrc_custom_if_missing',
        ));

        // Exercise the real full-run alias slice with old, duplicate, missing and custom blocks.
        foreach (array(
            array(0, 0, $dotnet.$jellyfin.$media.$user),
            array(1, 0, $dotnet.$jellyfin.$media.$user),
            array(0, 1, $dotnet.$jellyfin.$media.$user),
            array(1, 1, $dotnet.$jellyfin.$media.$user),
            array(0, 0, $dotnet.$jellyfin.$media.$media.$user),
            array(1, 0, $user."alias jellyfin='printf custom'\n"),
            array(0, 0, ''),
        ) as $case) {
            $home = $this->pmssMakeTempDir('pmss-media-alias-refresh-');
            $target = $home.'/.bashrc.custom';
            if ($case[2] !== '') {
                $this->pmssWriteFile($target, $case[2]);
            }
            $harness = "#!/usr/bin/env bash\nset -euo pipefail\nHOME=".escapeshellarg($home)."\n"
                .'JELLYFIN_PORT=22104; JELLYFIN_INSTALL_ENABLED='.$case[0].'; DRY_RUN='.$case[1]."\n"
                .'log_info() { :; }; log_warn() { :; }; log_err() { echo "$*" >&2; }'."\n"
                .$functions."\n".$aliases;
            $this->pmssRunShellHarness($harness);
            $content = (string) file_get_contents($target);
            $backups = glob($target.'.pmss-media-stack.*.bak');
            if ($case[1]) {
                $this->assertSame($case[2], $content);
                $this->assertSame(array(), $backups);
                continue;
            }
            $this->assertSame(1, substr_count($content, '# PMSS Media stack aliases (updated Nov 2025)'));
            $this->assertStringContainsString('alias autobrr=', $content);
            $this->assertStringNotContainsString('printf obsolete', $content);
            if ($case[2] !== '') {
                $this->assertEquals(1, count($backups));
                $this->assertSame($case[2], (string) file_get_contents($backups[0]));
                $this->assertStringContainsString($user, $content);
            }
            if (strpos($case[2], $dotnet) !== false) {
                $this->assertStringContainsString($dotnet, $content);
                if ($case[0]) {
                    $this->assertStringNotContainsString('printf old-jellyfin', $content);
                    $this->assertStringContainsString('ASPNETCORE_URLS=', $content);
                } else {
                    $this->assertStringContainsString($jellyfin, $content);
                }
            }
            if (strpos($case[2], 'printf custom') !== false) {
                $this->assertStringContainsString("alias jellyfin='printf custom'", $content);
            }
            $this->pmssRunShellHarness($harness);
            $refreshed = (string) file_get_contents($target);
            $this->assertSame(1, substr_count($refreshed, '# PMSS Media stack aliases (updated Nov 2025)'));
            $this->assertSame(substr_count($content, 'alias jellyfin='), substr_count($refreshed, 'alias jellyfin='));
            if ($case[2] !== '') {
                $this->assertSame($case[2], (string) file_get_contents($backups[0]));
            }
        }
    }

    public function testManagedBlockStripDefaultsToAllAndPreservesIncompleteBlocks(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-alias-strip-');
        $user = "alias fixtur01='printf preserved'\n";
        $incomplete = "# PMSS Media stack aliases (updated Nov 2025)\nalias sonarr='printf incomplete'\n";
        $this->pmssWriteFile($home.'/.bashrc.custom', $user
            ."# Added by PMSS media stack installer (.NET 8)\nexport PATH\n"
            ."# PMSS Jellyfin alias (updated Nov 2025)\nalias jellyfin='printf old'\n"
            ."# PMSS Media stack aliases (updated Nov 2025)\nalias sabnzbd='printf old'\n".$incomplete);
        $this->pmssRunShellHarness("#!/usr/bin/env bash\nset -euo pipefail\nHOME=".escapeshellarg($home)."\n"
            ."DRY_RUN=0; log_info() { :; }; log_err() { echo \"\$*\" >&2; }\n"
            .$this->pmssExtractShellFunction($this->script, 'bashrc_custom_media_stack_blocks_strip')
            ."\nbashrc_custom_media_stack_blocks_strip\n");
        $this->assertSame($user.$incomplete, (string) file_get_contents($home.'/.bashrc.custom'));
    }

    /** Build only the alias/port slice; tmux and priority commands are harmless stubs. */
    private function jellyfinAliasHarness(string $home): string
    {
        $this->pmssWriteExecutableFile($home.'/.bin/dotnet/dotnet', "#!/bin/bash\n"
            .'[[ -d "$TMPDIR" ]] || exit 1'."\n"
            .'printf \'url=%s\\ntmp=%s\\n\' "$ASPNETCORE_URLS" "$TMPDIR"'."\n");
        $start = strpos($this->script, '# Aliases (Sonarr fix, PATH added above)');
        $end = strpos($this->script, "# shellcheck disable=SC2016\nappend_to_bashrc_custom_if_missing", $start);
        $portsStart = strpos($this->script, 'JELLYFIN_PORT="$(existing_port_from_xml_tag');
        $portsEnd = strpos($this->script, 'USERNAME=$(whoami)', $portsStart);
        return implode("\n", array(
            '#!/usr/bin/env bash',
            'set -euo pipefail; shopt -s expand_aliases',
            'HOME='.escapeshellarg($home),
            'DRY_RUN=0; JELLYFIN_INSTALL_ENABLED=1; JELLYFIN_CONFIG_DIR="$HOME/.config/jellyfin/config"',
            'log_info() { :; }; log_warn() { :; }; log_err() { echo "$*" >&2; }',
            'tmux() { /bin/bash -c "${@: -1}"; }; ionice() { shift 4; "$@"; }; nice() { shift 2; "$@"; }',
            'export -f tmux ionice nice',
            $this->pmssExtractShellFunctions($this->script, array(
                'append_to_bashrc_custom_if_missing', 'bashrc_custom_media_stack_blocks_strip', 'existing_port_from_xml_tag',
                'media_stack_port_is_valid', 'media_stack_reserved_port_read', 'pick_existing_or_reserved_port',
            )),
            substr($this->script, $portsStart, $portsEnd - $portsStart),
            "jellyfin_alias_write() {\n".substr($this->script, $start, $end - $start)."\n}",
        ));
    }

    public function testJellyfinFfmpegFallbackUsesExistingOverridePath(): void
    {
        $this->assertStringContainsAllStrings([
            'JELLYFIN_MIN_FFMPEG_VERSION="4.4"',
            'jellyfin_ffmpeg_configure_fallback',
            'OVR_JELLYFIN_FFMPEG="$home_ffmpeg"',
            'dpkg --compare-versions "$version" ge "$JELLYFIN_MIN_FFMPEG_VERSION"',
        ], $this->script);
    }

    public function testJellyfinFfmpegFallbackSkipsWithoutImplicitDownload(): void
    {
        $staticFfmpegPrefix = 'JELLYFIN_STATIC_'.'FFMPEG';
        $this->assertStringContainsAndOmitsStrings([
            'JELLYFIN_INSTALL_ENABLED=0',
            'Skipping Jellyfin: FFmpeg ${JELLYFIN_MIN_FFMPEG_VERSION}+ is required',
            'bash install-media-stack.sh --jellyfin-ffmpeg=$home_ffmpeg',
        ], [
            $staticFfmpegPrefix => 'Installer must not auto-download third-party static FFmpeg builds',
        ], $this->script);
    }

    public function testAutobrrRuntimeUsesLoopbackAndSubpathSettings(): void
    {
        $this->assertStringContainsAllStrings([
            'AUTOBRR__HOST=127.0.0.1',
            'AUTOBRR_BASE_URL="/public-$(id -un)/autobrr/"',
            'AUTOBRR__BASE_URL=$AUTOBRR_BASE_URL',
            'AUTOBRR__BASE_URL_MODE_LEGACY=false',
            '--config=\\"$HOME/.config/autobrr\\"',
        ], $this->script);
        $this->assertSame(3, substr_count($this->script, 'AUTOBRR__BASE_URL=$AUTOBRR_BASE_URL'));
        $this->assertStringContainsAllStrings(['"http://127.0.0.1:${seed_port}${AUTOBRR_BASE_URL}"',
            'AUTOBRR__BASE_URL=/public-$(id -un)/autobrr/ AUTOBRR__BASE_URL_MODE_LEGACY=false'], $this->script);
    }

    public function testMediaStackCredentialsUseDelugeStylePhpCsprngAndOwnerOnlyFile(): void
    {
        $this->assertStringContainsAllStrings([
            'MEDIA_STACK_CREDENTIALS_FILE="$HOME/.media-stack-credentials.txt"',
            'media_stack_password_generate() {',
            'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789-_',
            'random_int(0, $maxIndex)',
            'media_stack_credentials_file_write() {',
            'mktemp "${MEDIA_STACK_CREDENTIALS_FILE}.pmss.XXXXXX"',
            'chmod 600 "$MEDIA_STACK_CREDENTIALS_FILE"',
            'media_stack_credentials_summary_print',
            'SABNZBD_PASSWORD = %s',
            'RADARR_PASSWORD = %s',
            'JELLYFIN_PASSWORD = %s',
        ], $this->script);
    }

    public function testServarrHostConfigUrlUsesUrlBase(): void
    {
        // Servarr answers unprefixed API paths with an empty 307 once UrlBase is set (Refs #858).
        $script = implode("\n", array(
            '#!/usr/bin/env bash', 'set -euo pipefail', 'dir=$(mktemp -d)',
            $this->pmssExtractShellFunctions($this->script, array('servarr_host_config_url')),
            'probe() { printf "%s\n" "<Config>" "$1" "</Config>" >"$dir/config.xml"; servarr_host_config_url "$dir/config.xml" 17878 "$2"; printf "\n"; }',
            'probe "  <UrlBase>/public-fixtur02/radarr</UrlBase>" v3',
            'probe "  <UrlBase>/public-fixtur02/prowlarr/</UrlBase>" v1',
            'probe "  <UrlBase></UrlBase>" v3',
            'probe "  <UrlBase />" v3',
            'servarr_host_config_url "$dir/missing.xml" 17878 v3; printf "\n"',
            'rm -rf "$dir"', '',
        ));
        $this->assertSame(implode("\n", array(
            'http://127.0.0.1:17878/public-fixtur02/radarr/api/v3/config/host',
            'http://127.0.0.1:17878/public-fixtur02/prowlarr/api/v1/config/host',
            'http://127.0.0.1:17878/api/v3/config/host',
            'http://127.0.0.1:17878/api/v3/config/host',
            'http://127.0.0.1:17878/api/v3/config/host',
        )), $this->pmssRunShellHarness($script));
    }

    public function testServarrAuthSeedingUsesLocalApiAndFailsClosed(): void
    {
        $this->assertStringContainsAllStrings([
            'servarr_auth_seed() {',
            'base_url=$(servarr_host_config_url "$config_file" "$seed_port" "$api_version")',
            '$data["authenticationMethod"] = "forms"',
            '$data["authenticationRequired"] = "enabled"',
            'servarr_credentials_mark_existing_unknown() {',
            'RADARR_PASSWORD="[existing Radarr password preserved; not known to installer]"',
            'password not changed',
            'servarr_config_xml_tag_converge "$config_file" AuthenticationMethod Forms',
            'servarr_config_xml_tag_converge "$config_file" AuthenticationRequired Enabled',
            'MEDIA_STACK_APP_START_WAIT=600',
            'MEDIA_STACK_APP_START_CEILING=3600',
            'servarr_api_key_curl_config_wait "$config_file" "$curl_config" "$MEDIA_STACK_APP_START_WAIT" "$session" "$seed_log" "$seed_log_offset" "$deadline"',
            'media_stack_wait_http_ok "$base_url" "$MEDIA_STACK_APP_START_WAIT" "$session" "$curl_config" "$seed_log" "$seed_log_offset" "$deadline"',
            'curl -fsS --max-time 90 --config "$curl_config" "$base_url" -o "$response_json"',
            'media_stack_http_code "${base_url}/1" --config "$curl_config" -X PUT -H \'Content-Type: application/json\' --data-binary "@${payload_json}" --max-time 90',
            'unauthenticated API returned HTTP ${unauth_code}',
            'Radarr auth seeding failed; not starting media stack',
            'Prowlarr auth seeding failed; not starting media stack',
            'Sonarr auth seeding failed; not starting media stack',
        ], $this->script);

        // The login is recorded before the PUT: a PUT that times out can still be applied by the app (#858).
        $seed = $this->pmssExtractShellFunction($this->script, 'servarr_auth_seed');
        $this->assertOrderedStrings(array(
            'media_stack_credentials_app_write "$app" "$MEDIA_STACK_AUTH_USERNAME" "$password"',
            'put_code=$(media_stack_http_code "${base_url}/1"',
            'if [[ "$put_code" == "000" ]]; then',
            'log_ok "${install_name} app-level auth configured"',
        ), $seed);
        $this->assertSame(1, substr_count($seed, 'media_stack_credentials_app_write'));
    }

    public function testMediaStackHttpCodePrintsOneCodeWhenNoResponseArrives(): void
    {
        // curl -w prints 000 itself when nothing answers; the old `|| printf '000'` then printed 000000 (#858).
        $function = $this->pmssExtractShellFunction($this->script, 'media_stack_http_code');
        $script = implode("\n", array(
            '#!/usr/bin/env bash', 'set -euo pipefail',
            $function,
            'curl() { printf 000; return 28; }',
            'echo "timeout=$(media_stack_http_code http://x)"',
            'curl() { return 7; }',
            'echo "silent=$(media_stack_http_code http://x)"',
            'curl() { printf 202; }',
            'echo "ok=$(media_stack_http_code http://x)"',
        ));
        $this->assertSame("timeout=000\nsilent=000\nok=202", $this->pmssRunShellHarness($script));
    }

    public function testAuthSeedCleanupStopsProcessBeforeRemovingSecrets(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-media-auth-cleanup-');
        $first = $this->pmssWriteFile($dir.'/request.json', 'secret');
        $second = $this->pmssWriteFile($dir.'/headers.conf', 'secret');
        $functions = $this->pmssExtractShellFunctions($this->script, ['media_stack_auth_seed_cleanup']);
        $script = implode("\n", [
            '#!/usr/bin/env bash', 'set -euo pipefail',
            'FIRST='.escapeshellarg($first), 'SECOND='.escapeshellarg($second),
            'media_stack_session_kill_owned() { [[ -f "$FIRST" && -f "$SECOND" ]] && printf "stopped:%s\n" "$1"; }',
            $functions,
            'media_stack_auth_seed_cleanup auth-seed "$FIRST" "$SECOND"',
            '[[ ! -e "$FIRST" && ! -e "$SECOND" ]] && echo removed',
        ]);
        $this->assertSame("stopped:auth-seed\nremoved", $this->pmssRunShellHarness($script));
    }

    public function testServarrSeedWaitsIgnoreOldFatalLogAndStopOnNewFatalLog(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-stack-fatal-seed-');
        $log = $home.'/radarr-auth-seed.log';
        $this->pmssWriteFile($log, "old run: Non-recoverable failure\n");
        $functions = $this->pmssExtractShellFunctions($this->script, array(
            'servarr_seed_log_fatal', 'media_stack_wait_http_ok',
            'servarr_api_key_curl_config_write', 'servarr_api_key_curl_config_wait',
        ));
        $script = implode("\n", array(
            '#!/usr/bin/env bash', 'set -euo pipefail',
            'LOG='.escapeshellarg($log), 'CONFIG='.escapeshellarg($home.'/config.xml'),
            'CURL_CONFIG='.escapeshellarg($home.'/curl.conf'),
            'printf "<Config></Config>\\n" > "$CONFIG"',
            'curl() { return 1; }',
            'tmux() { [[ "$1" == has-session ]]; }',
            'log_err() { echo "ERR:$*"; }',
            'sleep() { if [[ "$APPEND_FATAL" == 1 ]]; then echo "new run: Non-recoverable failure" >> "$LOG"; APPEND_FATAL=0; fi; }',
            $functions,
            'APPEND_FATAL=0; offset=$(stat -c %s "$LOG")',
            'rc=0; servarr_api_key_curl_config_wait "$CONFIG" "$CURL_CONFIG" 1 seed "$LOG" "$offset" || rc=$?; echo "old_key=$rc"',
            'rc=0; media_stack_wait_http_ok http://x 1 seed "" "$LOG" "$offset" || rc=$?; echo "old_http=$rc"',
            'APPEND_FATAL=1; rc=0; servarr_api_key_curl_config_wait "$CONFIG" "$CURL_CONFIG" 10 seed "$LOG" "$offset" || rc=$?; echo "new_key=$rc"',
            'offset=$(stat -c %s "$LOG"); APPEND_FATAL=1',
            'rc=0; media_stack_wait_http_ok http://x 10 seed "" "$LOG" "$offset" || rc=$?; echo "new_http=$rc"',
            '',
        ));
        $output = $this->pmssRunShellHarness($script);
        $this->assertStringContainsAllStrings(array(
            'old_key=1', 'old_http=1', 'new_key=2', 'new_http=2',
            'ERR:App reported a fatal startup error; see '.$log,
        ), $output);
    }

    public function testMediaStackWaitHttpOkReadyFailFastAndTimeout(): void
    {
        // Exercises the live readiness path (previously only string-asserted):
        //   ready  -> rc 0 once curl answers 2xx
        //   death  -> rc 2 immediately when the tmux session is gone (fail fast)
        //   budget -> rc 1 after the attempt budget with no session to watch
        $function = $this->pmssExtractShellFunction($this->script, 'media_stack_wait_http_ok');
        $bin = $this->pmssMakeTempDir('pmss-media-wait-bin-');

        // curl mock: fails until it has been called more than $READY_AFTER times.
        $this->pmssWriteExecutableFile($bin.'/curl', <<<'BASH'
#!/usr/bin/env bash
state="${STATE:-/dev/null}"
ready_after="${READY_AFTER:-999999}"
count=0
[[ -f "$state" ]] && count=$(cat "$state")
count=$((count + 1))
[[ "$state" != /dev/null ]] && echo "$count" > "$state"
[[ "$count" -gt "$ready_after" ]] && exit 0
exit 1
BASH
        );
        // tmux mock: has-session exit is $SESSION_ALIVE (0 alive, 1 gone); all else ok.
        $this->pmssWriteExecutableFile($bin.'/tmux', <<<'BASH'
#!/usr/bin/env bash
[[ "$1" == "has-session" ]] && exit "${SESSION_ALIVE:-0}"
exit 0
BASH
        );
        // sleep mock: no-op so the budget run does not actually wait.
        $this->pmssWriteExecutableFile($bin.'/sleep', "#!/usr/bin/env bash\nexit 0\n");

        $run = function (string $body) use ($function, $bin): string {
            $harness = implode("\n", array(
                '#!/usr/bin/env bash',
                'set -euo pipefail',
                'PATH='.escapeshellarg($bin).':$PATH',
                $function,
                $body,
                '',
            ));
            return $this->pmssRunShellHarness($harness);
        };

        $stateReady = $this->pmssMakeTempDir('pmss-media-wait-s1-').'/s';
        $this->assertStringContainsString('rc=0', $run(
            'export STATE='.escapeshellarg($stateReady).' READY_AFTER=2'."\n"
            .'rc=0; media_stack_wait_http_ok http://x 10 "" || rc=$?; echo "rc=$rc"'
        ), 'wait must report ready (rc 0) once curl answers 2xx');

        $this->assertStringContainsString('rc=2', $run(
            'export SESSION_ALIVE=1'."\n"
            .'rc=0; media_stack_wait_http_ok http://x 999 seed-session || rc=$?; echo "rc=$rc"'
        ), 'wait must fail fast (rc 2) when the tmux session has exited, not exhaust the budget');

        $this->assertStringContainsString('rc=1', $run(
            'rc=0; media_stack_wait_http_ok http://x 3 "" || rc=$?; echo "rc=$rc"'
        ), 'wait must time out (rc 1) after the budget when there is no session to watch');
    }

    public function testServarrAuthSeedAuthenticatesProbeReadAndWrite(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-auth-seed-home-');
        $bin = $this->pmssMakeTempDir('pmss-media-auth-seed-bin-');
        $trace = $home.'/curl-trace';
        $apiKey = '0123456789abcdef0123456789abcdef';
        $this->pmssEnsureDir($home.'/tmp');
        $this->pmssWriteFile($home.'/.config/radarr/config.xml', "<Config></Config>\n");

        $this->pmssWriteExecutableFile($bin.'/tmux', <<<'BASH'
#!/usr/bin/env bash
[[ "$1" == "has-session" ]] && exit 0
exit 0
BASH
        );
        $this->pmssWriteExecutableFile($bin.'/curl', <<<'BASH'
#!/usr/bin/env bash
curl_config="" output="" write_format="" method="GET" data_binary=""
while [[ $# -gt 0 ]]; do
    case "$1" in
        --config) curl_config="${2:-}"; shift 2 ;;
        -o) output="${2:-}"; shift 2 ;;
        -w) write_format="${2:-}"; shift 2 ;;
        -X) method="${2:-}"; shift 2 ;;
        --data-binary) data_binary="${2:-}"; shift 2 ;;
        --max-time|-H) shift 2 ;;
        *) shift ;;
    esac
done
authenticated=0
if [[ -n "$curl_config" && -f "$curl_config" && "$(cat "$curl_config")" == "$EXPECTED_HEADER" ]]; then
    [[ "$(stat -c '%a' "$curl_config")" == "600" ]] || exit 23
    authenticated=1
fi
if [[ "$method" == "PUT" ]]; then
    [[ "$authenticated" -eq 1 ]] || { printf '401'; exit 0; }
    payload_file="${data_binary#@}"
    grep -q '"updateMechanism":"builtIn"' "$payload_file" || exit 24
    printf 'write:authenticated\n' >> "$TRACE"
    printf '200'
    exit 0
fi
if [[ -n "$write_format" ]]; then
    [[ "$authenticated" -eq 0 ]] || { printf '200'; exit 0; }
    printf 'verify:unauthenticated\n' >> "$TRACE"
    printf '401'
    exit 0
fi
if [[ -n "$output" && "$output" != "/dev/null" ]]; then
    [[ "$authenticated" -eq 1 ]] || exit 22
    printf '{"updateMechanism":"script","updateScriptPath":""}\n' > "$output"
    printf 'read:authenticated\n' >> "$TRACE"
    exit 0
fi
[[ "$authenticated" -eq 1 ]] || exit 22
printf 'probe:authenticated\n' >> "$TRACE"
BASH
        );

        $functions = $this->pmssExtractShellFunctions($this->script, array(
            'media_stack_session_owned',
            'media_stack_session_kill_owned',
            'media_stack_wait_http_ok',
            'media_stack_http_code',
            'servarr_api_key_curl_config_write',
            'servarr_api_key_curl_config_wait',
            'servarr_auth_payload_write',
            'servarr_host_config_url',
            'media_stack_auth_seed_cleanup',
            'servarr_auth_seed_cleanup',
            'servarr_auth_seed',
        ));
        $script = implode("\n", array(
            '#!/usr/bin/env bash',
            'set -euo pipefail',
            'export HOME='.escapeshellarg($home),
            'export TMPDIR='.escapeshellarg($home.'/tmp'),
            'export PATH='.escapeshellarg($bin).':$PATH',
            'export TRACE='.escapeshellarg($trace),
            'export EXPECTED_HEADER='.escapeshellarg('header = "X-Api-Key: '.$apiKey.'"'),
            'DOTNET_ROOT_PATH=/opt/dotnet',
            'MEDIA_STACK_APP_START_WAIT=600',
            'MEDIA_STACK_APP_START_CEILING=3600',
            'MEDIA_STACK_AUTH_USERNAME=pmss',
            'PMSS_MEDIA_STACK_SEED_PRIVATE=1',
            'servarr_config_auth_configured() { return 1; }',
            'servarr_config_xml_tag_converge() { printf "tag:%s=%s\\n" "$2" "$3" >> "$TRACE"; }',
            'media_stack_credentials_value() { :; }',
            'media_stack_app_key() { printf "%s" "$1"; }',
            'log_info() { :; }',
            'log_warn() { :; }',
            'log_err() { :; }',
            'log_ok() { :; }',
            'media_stack_credentials_app_write() { :; }',
            'sleep() { if ! grep -q "<ApiKey>" "$HOME/.config/radarr/config.xml"; then printf '.escapeshellarg("<Config><ApiKey>{$apiKey}</ApiKey></Config>\n").' > "$HOME/.config/radarr/config.xml"; fi; }',
            $functions,
            'servarr_auth_seed radarr Radarr Radarr.dll 17878 v3 test-password --nobrowser',
            'for invalid_key in "" short 0123456789abcdef0123456789abcde 0123456789abcdef0123456789abcde!; do',
            '  printf "<Config><ApiKey>%s</ApiKey></Config>\n" "$invalid_key" > "$HOME/.config/radarr/config.xml"',
            '  invalid_config=$(mktemp); if servarr_api_key_curl_config_write "$HOME/.config/radarr/config.xml" "$invalid_config"; then exit 91; fi; rm -f "$invalid_config"',
            'done',
            'echo invalid_keys_rejected',
            'shopt -s nullglob; leftovers=("$TMPDIR"/*); echo "leftovers=${#leftovers[@]}"',
            '',
        ));

        $output = $this->pmssRunShellHarness($script);
        $traceOutput = (string) file_get_contents($trace);

        $this->assertOrderedStrings(array(
            'probe:authenticated',
            'read:authenticated',
            'write:authenticated',
            'verify:unauthenticated',
            'tag:UpdateMechanism=Script',
        ), $traceOutput);
        $this->assertStringContainsString('invalid_keys_rejected', $output);
        $this->assertStringContainsString('leftovers=0', $output, 'seed must remove temporary files containing credentials');
    }

    /** --secure-app and the auth seed treat an app as protected only when the panel would: a login method AND AuthenticationRequired=Enabled. */
    public function testServarrAuthConfiguredMatchesPanelProtectedCheck(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-media-auth-configured-');
        $functions = $this->pmssExtractShellFunctions($this->script, array('servarr_config_auth_configured'));
        $cases = array(
            'forms-enabled' => array('<AuthenticationMethod>Forms</AuthenticationMethod><AuthenticationRequired>Enabled</AuthenticationRequired>', 0),
            'basic-enabled' => array('<AuthenticationMethod>Basic</AuthenticationMethod><AuthenticationRequired>Enabled</AuthenticationRequired>', 0),
            'external-enabled' => array('<AuthenticationMethod>External</AuthenticationMethod><AuthenticationRequired>Enabled</AuthenticationRequired>', 0),
            'forms-local-exempt' => array('<AuthenticationMethod>Forms</AuthenticationMethod><AuthenticationRequired>DisabledForLocalAddresses</AuthenticationRequired>', 1),
            'forms-no-required-tag' => array('<AuthenticationMethod>Forms</AuthenticationMethod>', 1),
            'none-enabled' => array('<AuthenticationMethod>None</AuthenticationMethod><AuthenticationRequired>Enabled</AuthenticationRequired>', 1),
        );
        foreach ($cases as $name => $case) {
            $config = $dir.'/'.$name.'.xml';
            $this->pmssWriteFile($config, "<Config>\n  ".$case[0]."\n</Config>\n");
            $script = "set -u\n".$functions."\nservarr_config_auth_configured ".escapeshellarg($config)."\n";
            $this->assertSame($case[1], $this->pmssExecArgvCommand(['bash', '-c', $script], [], '')['rc'], $name);
        }
    }

    public function testAutobrrAuthSeedingUsesCliAndPreservesExistingUsers(): void
    {
        $this->assertStringContainsAllStrings([
            'autobrr_auth_seed() {',
            'AUTOBRR__PORT=\"$seed_port\"',
            'autobrrctl" --config "$datadir" create-user "$MEDIA_STACK_AUTH_USERNAME"',
            'Autobrr user already exists or could not be changed; preserving existing Autobrr credentials',
            'Autobrr auth seeding failed; not starting media stack',
            'sqlite3 -readonly "$1" \'SELECT COUNT(*) FROM users;\'',
        ], $this->script);
    }

    public function testSeedPrivateWrapperKeepsRequestsAndTmuxInOneNamespace(): void
    {
        $bin = $this->pmssMakeTempDir('pmss-seed-private-bin-');
        $trace = $bin.'/trace';
        $this->pmssWriteExecutableFile($bin.'/unshare', <<<'BASH'
#!/usr/bin/env bash
printf 'unshare:%s\n' "$*" >>"$TRACE"
export PMSS_TEST_PRIVATE=1
shift 3
exec "$@"
BASH
        );
        $this->pmssWriteExecutableFile($bin.'/ip', <<<'BASH'
#!/usr/bin/env bash
[[ "${PMSS_TEST_PRIVATE:-0}" == 1 ]] || exit 90
printf 'ip:%s\n' "$*" >>"$TRACE"
BASH
        );
        $this->pmssWriteExecutableFile($bin.'/tmux', <<<'BASH'
#!/usr/bin/env bash
[[ "${PMSS_TEST_PRIVATE:-0}" == 1 && "$1" == -S && "$2" == */socket ]] || exit 91
printf 'tmux:%s\n' "${*:3}" >>"$TRACE"
BASH
        );
        $script = "#!/usr/bin/env bash\nset -euo pipefail\n"
            .'export PATH='.escapeshellarg($bin).':$PATH' ."\n"
            .'export TRACE='.escapeshellarg($trace)."\n"
            .'MEDIA_STACK_AUTH_USERNAME=expected' ."\n"
            .'log_err() { echo "$*" >&2; }' ."\n"
            .'seed_probe() { [[ "$PMSS_TEST_PRIVATE" == 1 && "$PMSS_MEDIA_STACK_SEED_PRIVATE" == 1 && "$MEDIA_STACK_AUTH_USERNAME" == expected && "$1" == \'secret with $quotes\' ]] || return 92; tmux new-session -d -s auth-seed; echo seeded; }' ."\n"
            .$this->pmssExtractShellFunction($this->script, 'media_stack_auth_seed_private')."\n"
            .'media_stack_auth_seed_private seed_probe \'secret with $quotes\'' ."\n";
        $this->assertSame('seeded', trim($this->pmssRunShellHarness($script)));
        $log = file_get_contents($trace);
        $this->assertOrderedStrings(['unshare:--user --map-root-user --net bash -s', 'ip:link set lo up', 'tmux:new-session', 'tmux:kill-server'], $log);
        $this->assertStringNotContainsString('secret', $log);
    }

    public function testPrivateSeedFailureNeverCallsTheSeedOnSharedLoopback(): void
    {
        foreach (['unshare', 'ip'] as $failedTool) {
            $bin = $this->pmssMakeTempDir('pmss-seed-refusal-bin-');
            $this->pmssWriteExecutableFile($bin.'/unshare', "#!/usr/bin/env bash\n"
                .($failedTool === 'unshare' ? 'cat >/dev/null; exit 1' : 'shift 3; exec "$@"')."\n");
            $this->pmssWriteExecutableFile($bin.'/ip', "#!/usr/bin/env bash\nexit 1\n");
            $script = "#!/usr/bin/env bash\nset -euo pipefail\n"
                .'export PATH='.escapeshellarg($bin).':$PATH' ."\n"
                .'log_err() { echo "$*"; }' ."\n"
                .'seed_probe() { echo must-not-run; }' ."\n"
                .$this->pmssExtractShellFunction($this->script, 'media_stack_auth_seed_private')."\n"
                .'if media_stack_auth_seed_private seed_probe; then exit 99; fi' ."\n";
            $output = $this->pmssRunShellHarness($script);
            $this->assertStringNotContainsString('must-not-run', $output);
            $this->assertStringContainsString('No shared-loopback fallback', $output);
        }
    }

    public function testSeedDispatchPreservesConfiguredAppsBeforeCheckingNamespaces(): void
    {
        $home = $this->pmssMakeTempDir('pmss-seed-dispatch-');
        $this->pmssWriteFiles($home, ['jellyfin/system.xml' => '<IsStartupWizardCompleted>true</IsStartupWizardCompleted>',
            'autobrr/autobrr.db' => 'prior-database']);
        $script = "#!/usr/bin/env bash\nset -euo pipefail\n"
            .'HOME='.escapeshellarg($home)."\nJELLYFIN_CONFIG_DIR=\"\$HOME/jellyfin\"\n"
            .'log_info() { :; }; log_warn() { :; }; log_err() { echo "$*"; }' ."\n"
            .'media_stack_credentials_value() { echo preserved; }; media_stack_app_key() { echo RADARR; }' ."\n"
            .'servarr_config_auth_configured() { return 0; }; autobrr_user_count() { echo 1; }' ."\n"
            .'media_stack_auth_seed_private() { echo dispatched:$1; return 17; }' ."\n"
            .$this->pmssExtractShellFunctions($this->script, ['servarr_auth_seed', 'autobrr_auth_seed', 'jellyfin_auth_seed'])."\n"
            .'servarr_auth_seed radarr Radarr Radarr.dll 7878 v3 secret' ."\n"
            .'autobrr_auth_seed "$HOME/autobrr" secret 7474' ."\n"
            .'jellyfin_auth_seed secret 8096' ."\n"
            .'[[ "$AUTOBRR_PASSWORD" == preserved && "$JELLYFIN_PASSWORD" == preserved ]] || exit 93' ."\n"
            .'echo preserved' ."\n"
            .'servarr_config_auth_configured() { return 1; }; autobrr_user_count() { echo 0; }' ."\n"
            .'JELLYFIN_CONFIG_DIR="$HOME/empty"' ."\n"
            .'servarr_auth_seed radarr Radarr Radarr.dll 7878 v3 secret || echo rc:$?' ."\n"
            .'autobrr_auth_seed "$HOME/autobrr" secret 7474 || echo rc:$?' ."\n"
            .'jellyfin_auth_seed secret 8096 || echo rc:$?' ."\n";
        // Avoid the real sqlite binary; this dispatch test needs only a command preflight.
        $script = str_replace('set -euo pipefail', "set -euo pipefail\nsqlite3() { :; }", $script);
        $this->assertSame("preserved\ndispatched:servarr_auth_seed\nrc:17\ndispatched:autobrr_auth_seed\nrc:17\ndispatched:jellyfin_auth_seed\nrc:17", trim($this->pmssRunShellHarness($script)));
        $this->assertSame('prior-database', file_get_contents($home.'/autobrr/autobrr.db'));
    }

    public function testAutobrrPostSeedUserCountsFailWithoutDeletingDatabase(): void
    {
        foreach (['0', '1', '2', 'unknown'] as $count) {
            $home = $this->pmssMakeTempDir('pmss-autobrr-count-');
            $this->pmssWriteFile($home.'/config/autobrr.db', 'preserve-me');
            $this->pmssWriteExecutableFile($home.'/.bin/autobrr/autobrrctl', "#!/usr/bin/env bash\ncat >/dev/null\n");
            $script = "#!/usr/bin/env bash\nset -euo pipefail\n"
                .'HOME='.escapeshellarg($home)."\nPMSS_MEDIA_STACK_SEED_PRIVATE=1\nMEDIA_STACK_AUTH_USERNAME=expected\n"
                .'log_ok() { echo ok; }; log_err() { echo "$*"; }' ."\n"
                .'media_stack_credentials_app_write() { :; }' ."\n"
                .'autobrr_user_count() { if [[ ! -f "$HOME/counted" ]]; then touch "$HOME/counted"; echo 0; else echo '.escapeshellarg($count).'; fi; }' ."\n"
                .$this->pmssExtractShellFunction($this->script, 'autobrr_auth_seed')."\n"
                .'autobrr_auth_seed "$HOME/config" secret 7474 || echo refused' ."\n";
            $output = $this->pmssRunShellHarness($script);
            if ($count === '1') {
                $this->assertSame('ok', trim($output));
            } else {
                $this->assertStringContainsAllStrings(['stop and reinstall', 'refused'], $output);
            }
            $this->assertSame('preserve-me', file_get_contents($home.'/config/autobrr.db'));
        }
    }

    public function testJellyfinStartupWizardAdminIsSeededAndVerified(): void
    {
        $this->assertStringContainsAllStrings([
            'jellyfin_auth_seed() {',
            '${base_url}/Startup/User',
            '${base_url}/Startup/Complete',
            '${base_url}/Users/AuthenticateByName',
            'Authorization: MediaBrowser Client="PMSS"',
            'Jellyfin admin login verification failed',
            'Jellyfin auth seeding failed; not starting media stack',
        ], $this->script);
    }

    public function testJellyfinPostSeedRequiresExactlyTheExpectedUser(): void
    {
        $expectedUser = '[{"Name":"expected"}]';
        $cases = [];
        foreach (['[]', $expectedUser, '[{"Name":"other"}]', '[{"Name":"expected"},{"Name":"other"}]', '{}', 'invalid'] as $users) {
            $cases[] = [$users, '200', 0, 'testtoken'];
        }
        // A plausible response body must not hide HTTP/transport failures or a rejected token.
        foreach (['000', '302', '401', '403', '500'] as $status) {
            $cases[] = [$expectedUser, $status, 0, 'testtoken'];
        }
        $cases[] = [$expectedUser, '200', 18, 'testtoken'];
        foreach (['', 'bad-token', 'bad"token', null, 123] as $token) {
            $cases[] = [$expectedUser, '200', 0, $token];
        }
        foreach (['000', '302', '401', '403', '500'] as $loginStatus) {
            $cases[] = [$expectedUser, '200', 0, 'testtoken', $loginStatus];
        }
        $cases[] = [$expectedUser, '200', 0, 'testtoken', '200', 18];
        foreach ($cases as $case) {
            [$users, $status, $curlExit, $token] = $case;
            $loginStatus = $case[4] ?? '200';
            $loginExit = $case[5] ?? 0;
            $home = $this->pmssMakeTempDir('pmss-jellyfin-count-');
            $this->pmssEnsureDir($home.'/tmp');
            $this->pmssWriteFile($home.'/config/system.xml', '<ServerConfiguration/>');
            $script = "#!/usr/bin/env bash\nset -euo pipefail\n"
                .'export HOME='.escapeshellarg($home)."\nexport TMPDIR=\"\$HOME/tmp\"\n"
                .'USERS='.escapeshellarg($users)."\n"
                .'HTTP_STATUS='.escapeshellarg($status).'; CURL_EXIT='.$curlExit."\n"
                .'LOGIN_STATUS='.escapeshellarg($loginStatus).'; LOGIN_EXIT='.$loginExit."\n"
                .'AUTH_RESPONSE='.escapeshellarg(json_encode(['AccessToken' => $token]))."\n"
                .'JELLYFIN_CONFIG_DIR="$HOME/config"; JELLYFIN_LOG_DIR="$HOME"; JELLYFIN_DATA_DIR="$HOME/data"' ."\n"
                .'DOTNET_ROOT_PATH=/opt/dotnet; MEDIA_STACK_APP_START_WAIT=1; MEDIA_STACK_AUTH_USERNAME=expected; PMSS_MEDIA_STACK_SEED_PRIVATE=1' ."\n"
                .'log_info() { :; }; log_ok() { echo ok; }; log_err() { echo "$*"; }' ."\n"
                .'media_stack_session_kill_owned() { :; }; tmux() { :; }' ."\n"
                .'media_stack_wait_http_ok() { return 0; }; jellyfin_startup_base_url() { echo "$1"; }' ."\n"
                .'media_stack_credentials_app_write() { :; }' ."\n"
                .'jellyfin_auth_payload_write() { printf "{}" >"$1"; }; media_stack_json_escape() { printf \'"%s"\' "$1"; }' ."\n"
                .<<<'SH'
curl() {
    if [[ "$*" != *"/Users"* ]]; then printf 204; return 0; fi
    [[ "$*" != *testtoken* ]] || return 1
    local target="" header="" login=0
    [[ "$*" != *"/Users/AuthenticateByName"* ]] || login=1
    while (($#)); do
        if [[ "$1" == --config ]]; then
            [[ "$(stat -c %a "$2")" == 600 ]] || return 1
            header=$(php -r 'echo json_decode(substr(file_get_contents($argv[1]), 9), true);' "$2")
        fi
        # curl assigns repeated output options to successive URLs; the first wins here.
        if [[ "$1" == -o && -z "$target" ]]; then target="$2"; fi
        shift
    done
    [[ "$(stat -c %a "$target")" == 600 ]] || return 1
    if [[ "$login" == 1 ]]; then
        printf '%s' "$AUTH_RESPONSE" >"$target"
        printf '%s' "$LOGIN_STATUS"
        return "$LOGIN_EXIT"
    fi
    touch "$HOME/users-requested"
    [[ "$header" == 'Authorization: MediaBrowser Client="PMSS", Device="media-stack-installer", DeviceId="pmss-media-stack", Version="1", Token="testtoken"' ]] || return 1
    printf '%s' "$USERS" >"$target"
    printf '%s' "$HTTP_STATUS"
    return "$CURL_EXIT"
}

SH
                .$this->pmssExtractShellFunctions($this->script, ['media_stack_http_code', 'media_stack_auth_seed_cleanup', 'jellyfin_auth_seed'])."\n"
                .'jellyfin_auth_seed secret 8096 || echo refused' ."\n"
                .'if [[ -e "$JELLYFIN_CONFIG_DIR/.pmss-auth-seed-pending" ]]; then jellyfin_auth_seed secret 8096 || echo pending-refused; fi' ."\n";
            $output = trim($this->pmssRunShellHarness($script));
            $loginOk = $loginStatus === '200' && $loginExit === 0;
            if ($users === $expectedUser && $status === '200' && $curlExit === 0 && $token === 'testtoken' && $loginOk) {
                $this->assertSame('ok', $output);
            } else {
                $this->assertStringContainsAllStrings(['stop and reinstall', 'refused', 'pending-refused',
                    'HTTP '.(!$loginOk ? $loginStatus : ($token === 'testtoken' ? $status : '200'))], $output);
                $this->assertSame(0600, fileperms($home.'/config/.pmss-auth-seed-pending') & 0777);
            }
            $this->assertSame($loginOk && $token === 'testtoken', is_file($home.'/users-requested'));
            $this->assertStringNotContainsString('testtoken', $output);
            $this->assertSame('<ServerConfiguration/>', file_get_contents($home.'/config/system.xml'));
            $this->assertSame([], glob($home.'/tmp/*'));
        }
    }

    public function testJellyfinStartupBaseUrlWaitsForHttp200WithOrWithoutPrefix(): void
    {
        // Jellyfin 12 answers 302 unprefixed and 503 prefixed while booting; 10.11 answers unprefixed only.
        $script = implode("\n", array(
            '#!/usr/bin/env bash', 'set -euo pipefail',
            $this->pmssExtractShellFunctions($this->script, array('media_stack_http_code', 'jellyfin_startup_base_url')),
            'sleep() { :; }',
            'curl() { local url="${*: -1}" n; n=$(($(cat "$calls") + 1)); echo "$n" >"$calls"',
            '  case "$mode" in',
            '  jf12) if [[ $url == */public-fixtur02/jellyfin/* ]]; then if ((n > 6)); then printf 200; else printf 503; fi; else printf 302; fi ;;',
            '  jf1011) if [[ $url == */public-fixtur02/jellyfin/* ]]; then printf 404; elif ((n > 3)); then printf 200; else printf 000; fi ;;',
            '  *) printf 302 ;;',
            '  esac; }',
            'probe() { mode="$1"; calls=$(mktemp); echo 0 >"$calls"; dir=$(mktemp -d)',
            '  [[ -n "$2" ]] && printf "<X>\n  <BaseUrl>%s</BaseUrl>\n</X>\n" "$2" >"$dir/$3"',
            '  jellyfin_startup_base_url http://127.0.0.1:8096 "$dir" 5 || printf "fail"; printf "\n"; rm -rf "$dir" "$calls"; }',
            'probe jf12 /public-fixtur02/jellyfin network.xml',
            'probe jf12 /public-fixtur02/jellyfin/ system.xml',
            'probe jf1011 /public-fixtur02/jellyfin network.xml',
            'probe jf1011 "" ""',
            'probe never /public-fixtur02/jellyfin network.xml', '',
        ));
        $this->assertSame(implode("\n", array(
            'http://127.0.0.1:8096/public-fixtur02/jellyfin',
            'http://127.0.0.1:8096/public-fixtur02/jellyfin',
            'http://127.0.0.1:8096',
            'http://127.0.0.1:8096',
            'fail',
        )), $this->pmssRunShellHarness($script));
        $this->assertStringContainsAllStrings([
            'if ! base_url=$(jellyfin_startup_base_url "$base_url" "$JELLYFIN_CONFIG_DIR" "$MEDIA_STACK_APP_START_WAIT"); then',
            'Jellyfin startup API never answered HTTP 200, with or without BaseUrl',
        ], $this->script);
    }

    public function testJellyfinLibraryPathGuidanceIsPrinted(): void
    {
        $this->assertStringContainsAllStrings([
            'echo "JELLYFIN-MEDIA-PATH = $HOME/data"',
            'echo "JELLYFIN-LIBRARY-GUIDANCE = Jellyfin cannot list /home on PMSS;',
            'type the full path above into the folder field instead of selecting /home."',
        ], $this->script);
    }

    public function testJellyfinXmlTagSetterEscapesValues(): void
    {
        $script = implode("\n", array(
            '#!/usr/bin/env bash', 'set -euo pipefail', 'file=$(mktemp)',
            $this->pmssExtractShellFunctions($this->script, array('xml_escape', 'sed_replacement_escape', 'jellyfin_xml_tag_set')),
            'printf "%s\n" "<ServerConfiguration>" "  <BaseUrl>old</BaseUrl>" "</ServerConfiguration>" > "$file"',
            'jellyfin_xml_tag_set "$file" ServerConfiguration BaseUrl "/public-a&b/jellyfin"; cat "$file"', '',
        ));
        $this->assertSame("<ServerConfiguration>\n  <BaseUrl>/public-a&amp;b/jellyfin</BaseUrl>\n</ServerConfiguration>", $this->pmssRunShellHarness($script));
    }

    public function testJellyfinEncoderPathIsSetBeforeFirstStartAndOnSecureRetry(): void
    {
        $script = implode("\n", array(
            '#!/usr/bin/env bash', 'set -euo pipefail', 'JELLYFIN_CONFIG_DIR=$(mktemp -d)',
            $this->pmssExtractShellFunctions($this->script, array('xml_escape', 'sed_replacement_escape', 'jellyfin_xml_tag_set', 'jellyfin_encoding_ffmpeg_set')),
            'OVR_JELLYFIN_FFMPEG="/opt/a&b/ffmpeg"; jellyfin_encoding_ffmpeg_set; cat "$JELLYFIN_CONFIG_DIR/encoding.xml"',
            'printf "%s\n%s\n%s\n" "<EncodingOptions>" "  <EncoderAppPath />" "</EncodingOptions>" > "$JELLYFIN_CONFIG_DIR/encoding.xml"',
            'OVR_JELLYFIN_FFMPEG="/opt/updated/ffmpeg"; jellyfin_encoding_ffmpeg_set; cat "$JELLYFIN_CONFIG_DIR/encoding.xml"',
            'OVR_JELLYFIN_FFMPEG=""; jellyfin_encoding_ffmpeg_set; cat "$JELLYFIN_CONFIG_DIR/encoding.xml"', '',
        ));
        $first = "<EncodingOptions>\n  <EncoderAppPath>/opt/a&amp;b/ffmpeg</EncoderAppPath>\n</EncodingOptions>";
        $updated = "<EncodingOptions>\n  <EncoderAppPath>/opt/updated/ffmpeg</EncoderAppPath>\n</EncodingOptions>";
        $this->assertSame($first."\n".$updated."\n".$updated, $this->pmssRunShellHarness($script));
        $this->assertSame(3, substr_count($this->script, 'jellyfin_encoding_ffmpeg_set'));
        $this->assertTrue(strpos($this->script, 'jellyfin_encoding_ffmpeg_set', strpos($this->script, 'media_stack_secure_jellyfin()')) < strpos($this->script, 'jellyfin_auth_seed "$JELLYFIN_PASSWORD"', strpos($this->script, 'media_stack_secure_jellyfin()')));
        $this->assertStringNotContainsString('"FFmpegPath"', $this->script);
    }

    public function testJellyfinFfmpegPreflightRunsBeforeDataLossPrompt(): void
    {
        $preflight = strpos($this->script, "\n\tjellyfin_ffmpeg_configure_fallback\n");
        $prompt = strpos($this->script, 'WARNING: %s exists and will be removed');

        $this->assertTrue($preflight !== false, 'Jellyfin FFmpeg pre-flight call missing');
        $this->assertTrue($prompt !== false, 'Jellyfin data-loss prompt missing');
        $this->assertTrue($preflight < $prompt, 'FFmpeg pre-flight must run before Jellyfin config deletion prompt');
        $this->assertStringContainsString('Leaving existing Jellyfin config untouched because this run will skip Jellyfin.', $this->script);
    }

    public function testJellyfinPromptDeclinePreservesStateAndContinues(): void
    {
        $start = strpos($this->script, '# Safety check for existing Jellyfin config/data');
        $this->assertTrue($start !== false);
        $end = strpos($this->script, "\n\tif [[ \$DRY_RUN -eq 0 ]]; then", $start);
        $this->assertTrue($end !== false);
        $preflight = substr($this->script, $start, $end - $start);

        // Only a single y/Y authorizes a reset; declining must allow runtime repair.
        foreach (array(
            ['y', 1, 0, 1, 1], ['Y', 1, 0, 1, 1],
            ['n', 1, 0, 0, 0], ['N', 1, 0, 0, 0], ['', 1, 0, 0, 0],
            ['yes', 1, 0, 0, 0], ['yY', 1, 0, 0, 0],
            ['N', 0, 0, 0, 0], ['N', 1, 1, 1, 0],
        ) as $case) {
            $home = $this->pmssMakeTempDir('pmss-jellyfin-prompt-');
            $state = $this->pmssWriteRelativeFile($home, '.config/jellyfin/state.fixture', 'preserved');
            $harness = implode("\n", array(
                '#!/usr/bin/env bash', 'set -euo pipefail',
                'HOME='.escapeshellarg($home),
                'JELLYFIN_CONFIG_RESET=0; JELLYFIN_INSTALL_ENABLED='.$case[1].'; DRY_RUN='.$case[2],
                'log_warn() { printf "%s\\n" "$*"; }',
                'preflight() {', $preflight, '}',
                'preflight <<< '.escapeshellarg($case[0]),
                'printf "\\ncontinued:%s:%s\\n" "$JELLYFIN_INSTALL_ENABLED" "$JELLYFIN_CONFIG_RESET"', '',
            ));
            $output = $this->pmssRunShellHarness($harness);
            $this->assertStringContainsString('continued:'.$case[3].':'.$case[4], $output);
            $this->assertSame('preserved', file_get_contents($state));
            if ($case[1] === 1 && $case[3] === 0) {
                $this->assertStringContainsString('Leaving existing Jellyfin config untouched; skipping Jellyfin for this run.', $output);
            }
        }
    }

    public function testJellyfinConfigResetWaitsForDownloadedBuild(): void
    {
        $preflight = strpos($this->script, '# Safety check for existing Jellyfin config/data');
        $portPick = strpos($this->script, 'JELLYFIN_PORT="$(pick_existing_or_reserved_port');
        $servarrSeed = strpos($this->script, 'log_step "Configuring Servarr authentication..."');
        $download = strpos($this->script, 'fetch_verified_archive "$JELLYFIN_URL"');
        $extract = strpos($this->script, 'extract_tgz "${app}.tar.gz" "${app}" 1', $download);
        $reset = strpos($this->script, "\n\t\tjellyfin_config_dir_reset\n", $extract);
        $mkdir = strpos($this->script, 'mkdir -p "$datadir" "$logdir" "$configdir"', $reset);
        $chmod = strpos($this->script, 'chmod 700 "$HOME/.config/jellyfin"', $mkdir);
        $network = strpos($this->script, 'if [ ! -f "$configdir/network.xml" ]; then', $chmod);

        $this->assertStringContainsAllStrings(['JELLYFIN_CONFIG_RESET=0', 'JELLYFIN_CONFIG_RESET=1'], $this->script);
        $this->assertTrue($preflight !== false && $portPick !== false && $servarrSeed !== false && $download !== false);
        $this->assertTrue($extract !== false && $reset !== false && $mkdir !== false && $chmod !== false && $network !== false);
        $this->assertTrue($preflight < $portPick && $portPick < $servarrSeed && $servarrSeed < $download);
        $this->assertTrue($download < $extract && $extract < $reset && $reset < $mkdir && $mkdir < $chmod && $chmod < $network);
        $this->assertStringNotContainsString('jellyfin_config_dir_reset', substr($this->script, $preflight, $portPick - $preflight));
    }

    public function testLighttpdMediaStackMigrationMarkersPresent(): void
    {
        $this->assertStringContainsAllStrings([
            '/.lighttpd/custom.d/media-stack.conf',
            'prepare_lighttpd_media_stack_paths',
            'custom-migrated.conf',
            'lighttpd_custom_has_legacy_media_stack_rules',
            'lighttpd_custom_strip_managed_media_stack_routes',
            'Removed PMSS-managed media stack proxy routes',
        ], $this->script);
    }

    public function testLighttpdManagedRouteStripPreservesUserRulesSnapshot(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-stack-lighttpd-strip-home-');
        $fragment = $home.'/custom-migrated.conf';
        $functions = $this->pmssExtractShellFunctions($this->script, array('lighttpd_custom_strip_managed_media_stack_routes'));
        $script = implode("\n", array(
            '#!/usr/bin/env bash',
            'set -euo pipefail',
            'FRAGMENT='.escapeshellarg($fragment),
            'log_info() { echo "INFO:$*"; }',
            'log_warn() { echo "WARN:$*"; }',
            'cat > "$FRAGMENT" <<\'LIGHTTPD\'',
            '# User-owned route before',
            '$HTTP["url"] =~ "^/custom(\$|/)" {',
            '  proxy.server = ( "" => ( ( "host" => "127.0.0.1", "port" => 12000 ) ) )',
            '}',
            '$HTTP["url"] =~ "^/sabnzbd(\$|/)" {',
            '  proxy.server = ( "" => ( ( "host" => "127.0.0.1", "port" => 18080 ) ) )',
            '}',
            '$HTTP["url"] =~ "^/radarr(\$|/)" {',
            '  proxy.server = ( "" => ( ( "host" => "127.0.0.1", "port" => 17878 ) ) )',
            '}',
            '# User-owned route after',
            '$HTTP["url"] =~ "^/custom-after(\$|/)" {',
            '  proxy.server = ( "" => ( ( "host" => "127.0.0.1", "port" => 12001 ) ) )',
            '}',
            'LIGHTTPD',
            $functions,
            'lighttpd_custom_strip_managed_media_stack_routes "$FRAGMENT"',
            '',
        ));

        $this->pmssRunShellHarness($script);

        $expected = <<<'LIGHTTPD'
# User-owned route before
$HTTP["url"] =~ "^/custom(\$|/)" {
  proxy.server = ( "" => ( ( "host" => "127.0.0.1", "port" => 12000 ) ) )
}
# User-owned route after
$HTTP["url"] =~ "^/custom-after(\$|/)" {
  proxy.server = ( "" => ( ( "host" => "127.0.0.1", "port" => 12001 ) ) )
}
LIGHTTPD;
        $this->assertSame($expected."\n", (string) file_get_contents($fragment));
    }

    public function testManagedBinPathsRefreshInPlace(): void
    {
        $removedHelper = 'managed_install_path_reset_target'.'_is_safe';
        $this->assertStringContainsAndOmitsStrings([
            'Keeping existing ~/.bin contents outside PMSS-managed app paths.',
            'managed_install_path_reset',
        ], [
            $removedHelper,
            'rm -rf "$HOME/.bin"' => 'Installer must not delete the entire ~/.bin directory on reruns',
        ], $this->script);
    }

    public function testManagedInstallPathResetRefusesUnsafeTargets(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-stack-reset-home-');
        $this->pmssWriteFiles($home, ['.bin/Radarr/file' => 'managed', '.bin/keep/file' => 'preserve']);
        $this->pmssEnsureDir($home.'/.config/sabnzbd');
        $this->pmssEnsureDir($home.'/.config/unmanaged');

        $functions = $this->pmssExtractShellFunctions($this->script, array(
            'media_stack_home_path_is_safe',
            'media_stack_managed_paths',
            'media_stack_managed_path_allowed',
            'media_stack_managed_path_remove',
            'managed_install_path_reset',
        ));
        $script = implode("\n", array(
            '#!/usr/bin/env bash',
            'set -euo pipefail',
            'HOME='.escapeshellarg($home),
            'DRY_RUN=0',
            'log_info() { echo "INFO:$*"; }',
            'log_err() { echo "ERR:$*"; }',
            $functions,
            'if managed_install_path_reset "$HOME/.bin/Radarr"; then echo "safe_removed"; else echo "safe_failed"; fi',
            'if [[ -e "$HOME/.bin/Radarr" ]]; then echo "safe_still_exists"; fi',
            'if managed_install_path_reset "$HOME/.bin"; then echo "unsafe_allowed"; else echo "unsafe_refused"; fi',
            'if managed_install_path_reset "$HOME/.bin/../outside"; then echo "traversal_allowed"; else echo "traversal_refused"; fi',
            'media_stack_managed_path_allowed "$HOME/.config/sabnzbd" && echo "managed_allowed"',
            'if media_stack_managed_path_allowed "$HOME/.config/unmanaged"; then echo "unmanaged_allowed"; elif [[ -d "$HOME/.config/unmanaged" ]]; then echo "unmanaged_preserved"; fi',
            'media_stack_managed_path_remove "$HOME/.config/sabnzbd" && [[ ! -e "$HOME/.config/sabnzbd" ]] && echo "managed_removed"',
            'if [[ -f "$HOME/.bin/keep/file" ]]; then echo "keep_preserved"; fi',
            '',
        ));

        $output = $this->pmssRunShellHarness($script);

        $this->assertStringContainsAndOmitsStrings([
            'safe_removed',
            'unsafe_refused',
            'traversal_refused',
            'managed_allowed',
            'managed_removed',
            'unmanaged_preserved',
            'keep_preserved',
        ], [
            'safe_still_exists' => $output,
            'unsafe_allowed' => $output,
            'traversal_allowed' => $output,
            'unmanaged_allowed' => $output,
        ], $output);
    }

    public function testUninstallRemovesRuntimeArtifactsAndPreservesCredentials(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-stack-uninstall-home-');
        $bin = $this->pmssMakeTempDir('pmss-media-stack-uninstall-bin-');
        $this->pmssWriteFiles($home, ['.install-media-stack.log' => "old installer output\n",
            '.media-stack-status.json' => "{\"state\":\"failed\"}\n", '.media-stack-credentials.txt' => "preserve\n"]);
        $customDir = $home.'/.lighttpd/custom.d';
        $custom = '$HTTP["url"] =~ "^/custom/" { }'."\n";
        $this->pmssWriteFiles($customDir, [
            'media-stack.conf' => '$HTTP["url"] =~ "^/sonarr/" { }'."\n",
            'custom-migrated.conf' => '$HTTP["url"] =~ "^/radarr/" { }'."\n".$custom,
            'customer.conf' => '$HTTP["url"] =~ "^/public-fixtur01/jellyfin/" { }'."\n".$custom,
            'untouched.conf' => $custom,
        ]);
        $this->pmssWriteExecutableFile($bin.'/tmux', "#!/usr/bin/env bash\nexit 0\n");
        $this->pmssWriteExecutableFile($bin.'/pgrep', "#!/usr/bin/env bash\nexit 1\n");
        $this->pmssWriteExecutableFile($bin.'/ps', "#!/usr/bin/env bash\nexit 1\n");

        $script = implode("\n", array(
            '#!/usr/bin/env bash',
            'set -euo pipefail',
            'export HOME='.escapeshellarg($home),
            'export PATH='.escapeshellarg($bin).':/usr/bin:/bin',
            '/bin/bash '.escapeshellarg($this->pmssRepoPath('etc/skel/install-media-stack.sh')).' --uninstall',
            '',
        ));

        $output = $this->pmssRunShellHarness($script);

        $this->assertStringContainsString('PMSS media stack uninstall complete.', $output);
        $this->assertFalse(file_exists($home.'/.install-media-stack.log'));
        $this->assertFalse(file_exists($home.'/.media-stack-status.json'));
        $this->assertSame("preserve\n", (string) file_get_contents($home.'/.media-stack-credentials.txt'));
        $this->assertFalse(file_exists($customDir.'/media-stack.conf'));
        foreach (['custom-migrated.conf', 'customer.conf', 'untouched.conf'] as $fragment) {
            $this->assertSame($custom, file_get_contents($customDir.'/'.$fragment));
        }
    }

    public function testUninstallNamesDefaultCaseServarrDataWithoutRemovingIt(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-stack-uninstall-default-case-home-');
        $bin = $this->pmssMakeTempDir('pmss-media-stack-uninstall-default-case-bin-');
        $elsewhere = $this->pmssMakeTempDir('pmss-media-stack-uninstall-default-case-link-');
        // A capitalized folder is the app's own default data folder; the lowercase one is installer-managed.
        $this->pmssWriteFiles($home, ['.config/Prowlarr/prowlarr.db' => "keep\n", '.config/prowlarr/config.xml' => "managed\n"]);
        $this->pmssEnsureDir($home.'/.config');
        $this->assertTrue(symlink($elsewhere, $home.'/.config/Sonarr'), 'fixture symlink');
        $this->pmssWriteExecutableFile($bin.'/tmux', "#!/usr/bin/env bash\nexit 0\n");
        $this->pmssWriteExecutableFile($bin.'/pgrep', "#!/usr/bin/env bash\nexit 1\n");
        $this->pmssWriteExecutableFile($bin.'/ps', "#!/usr/bin/env bash\nexit 1\n");

        $run = function (string $flags) use ($home, $bin): string {
            return $this->pmssRunShellHarness(implode("\n", array(
                '#!/usr/bin/env bash',
                'set -euo pipefail',
                'export HOME='.escapeshellarg($home),
                'export PATH='.escapeshellarg($bin).':/usr/bin:/bin',
                '/bin/bash '.escapeshellarg($this->pmssRepoPath('etc/skel/install-media-stack.sh')).' --uninstall'.$flags,
                '',
            )));
        };

        // Dry run reports the folder too, and removes nothing.
        $dryOutput = $run(' --dry-run');
        $this->assertStringContainsString('Not removed: '.$home.'/.config/Prowlarr', $dryOutput);
        $this->assertTrue(is_dir($home.'/.config/prowlarr'));

        $output = $run('');

        $this->assertStringContainsString('PMSS media stack uninstall complete.', $output);
        $this->assertStringContainsString('Not removed: '.$home.'/.config/Prowlarr', $output);
        $this->assertStringContainsString('rm -rf -- '.$home.'/.config/Prowlarr', $output);
        // Uninstall no longer stops a separately started copy, so the notice says to stop it first (#1324).
        $this->assertStringContainsString('stop any copy of Prowlarr that still uses it, then remove it', $output);
        $this->assertSame("keep\n", (string) file_get_contents($home.'/.config/Prowlarr/prowlarr.db'));
        $this->assertFalse(file_exists($home.'/.config/prowlarr'), 'the managed lowercase folder is still removed');
        // A symlink and an absent folder are neither named nor touched.
        $this->assertStringNotContainsString('.config/Sonarr', $output);
        $this->assertStringNotContainsString('.config/Radarr', $output);
        $this->assertTrue(is_link($home.'/.config/Sonarr'));
    }

    /** Run `install-media-stack.sh --uninstall` against a fixture home; returns the combined output. */
    private function uninstallRun(string $home, string $flags = ''): string
    {
        $bin = $this->pmssMakeTempDir('pmss-media-stack-uninstall-run-bin-');
        $this->pmssWriteExecutableFile($bin.'/tmux', "#!/usr/bin/env bash\nexit 0\n");
        $this->pmssWriteExecutableFile($bin.'/pgrep', "#!/usr/bin/env bash\nexit 1\n");
        $this->pmssWriteExecutableFile($bin.'/ps', "#!/usr/bin/env bash\nexit 1\n");

        return $this->pmssRunShellHarness(implode("\n", array(
            '#!/usr/bin/env bash',
            'set -euo pipefail',
            'export HOME='.escapeshellarg($home),
            'export PATH='.escapeshellarg($bin).':/usr/bin:/bin',
            '/bin/bash '.escapeshellarg($this->pmssRepoPath('etc/skel/install-media-stack.sh')).' --uninstall'.$flags,
            '',
        )));
    }

    public function testUninstallNamesEachCapitalizedServarrDefaultFolder(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-stack-uninstall-each-');
        $this->pmssWriteFiles($home, ['.config/Radarr/radarr.db' => 'r', '.config/Sonarr/sonarr.db' => 's', '.config/Prowlarr/prowlarr.db' => 'p']);

        $output = $this->uninstallRun($home);

        foreach (['Radarr', 'Sonarr', 'Prowlarr'] as $app) {
            $this->assertStringContainsString('Not removed: '.$home.'/.config/'.$app, $output);
            $this->assertTrue(is_dir($home.'/.config/'.$app), $app.' data is kept');
        }
        $this->assertStringContainsString('PMSS media stack uninstall complete.', $output);
    }

    public function testUninstallNoticeQuotesThePathForTheRemovalCommand(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-stack-uninstall-quote-').'/home dir';
        $this->pmssWriteFile($home.'/.config/Prowlarr/prowlarr.db', 'p');

        $output = $this->uninstallRun($home);

        $this->assertStringContainsString('rm -rf -- '.str_replace(' ', '\\ ', $home).'/.config/Prowlarr', $output);
    }

    public function testUninstallIsSilentAboutAbsentAndNonDirectoryDefaultFolders(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-stack-uninstall-absent-');
        // A regular file with the app's name is not an app data folder.
        $this->pmssWriteFiles($home, ['.config/Radarr' => 'a file, not a folder', '.config/rclone/rclone.conf' => 'keep']);

        $output = $this->uninstallRun($home);

        $this->assertStringNotContainsString('Not removed', $output);
        $this->assertSame('keep', file_get_contents($home.'/.config/rclone/rclone.conf'), 'unrelated config is untouched and unnamed');
        $this->assertSame('a file, not a folder', file_get_contents($home.'/.config/Radarr'));
    }

    public function testUninstallRerunKeepsTheDataAndNamesItAgain(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-stack-uninstall-rerun-');
        $this->pmssWriteFiles($home, ['.config/Prowlarr/prowlarr.db' => 'p', '.config/prowlarr/config.xml' => 'managed']);

        $first = $this->uninstallRun($home);
        $second = $this->uninstallRun($home);

        $this->assertStringContainsString('Not removed: '.$home.'/.config/Prowlarr', $first);
        $this->assertStringContainsString('Not removed: '.$home.'/.config/Prowlarr', $second);
        $this->assertSame('p', file_get_contents($home.'/.config/Prowlarr/prowlarr.db'));
        $this->assertFalse(file_exists($home.'/.config/prowlarr'));
    }

    public function testUninstallNeverNamesAnotherAccountsFolders(): void
    {
        $base = $this->pmssMakeTempDir('pmss-media-stack-uninstall-two-');
        $this->pmssWriteFile($base.'/mine/.install-media-stack.log', 'log');
        $this->pmssWriteFile($base.'/other/.config/Prowlarr/prowlarr.db', 'theirs');

        $output = $this->uninstallRun($base.'/mine');

        $this->assertStringNotContainsString('Not removed', $output);
        $this->assertSame('theirs', file_get_contents($base.'/other/.config/Prowlarr/prowlarr.db'));
    }

    public function testUninstallStillRemovesCapitalizedBinDirectoriesTheInstallerCreates(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-stack-uninstall-bin-');
        $this->pmssWriteFiles($home, ['.bin/Radarr/Radarr.dll' => 'x', '.bin/Prowlarr/Prowlarr.dll' => 'x', '.bin/keep/file' => 'keep']);

        $output = $this->uninstallRun($home);

        $this->assertFalse(file_exists($home.'/.bin/Radarr'));
        $this->assertFalse(file_exists($home.'/.bin/Prowlarr'));
        $this->assertSame('keep', file_get_contents($home.'/.bin/keep/file'));
        $this->assertStringNotContainsString('Not removed', $output);
    }

    public function testUninstallNoticeIsPrintedBeforeTheCompletionLine(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-stack-uninstall-order-');
        $this->pmssWriteFile($home.'/.config/Sonarr/sonarr.db', 's');

        $output = $this->uninstallRun($home);

        $this->assertOrderedStrings(['Not removed: '.$home.'/.config/Sonarr', 'PMSS media stack uninstall complete.'], $output);
    }

    public function testJellyfinConfigResetUsesExactPathGuard(): void
    {
        $removedHelper = 'jellyfin_config_dir_reset_target'.'_is_safe';
        $this->assertStringNotContainsString($removedHelper, $this->script);
        $this->assertStringContainsString('if ! media_stack_home_path_is_safe || [[ "$path" != "$HOME/.config/jellyfin" ]]; then', $this->script);
        $this->assertTrue(
            strpos($this->script, 'rm -rf "$HOME/.config/jellyfin"') === false,
            'Jellyfin config reset must route through the exact-path guard'
        );
    }

    public function testJellyfinPromptExplainsDataLoss(): void
    {
        $this->assertStringContainsString('Jellyfin users, metadata, and watch state will be lost.', $this->script);
    }

    public function testLighttpdMediaStackFragmentRendererPreservesProxyContracts(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-stack-lighttpd-render-home-');
        $this->pmssEnsureDir($home.'/.lighttpd/custom.d');

        $functions = $this->pmssExtractShellFunctions($this->script, array(
            'media_stack_app_installed',
            'lighttpd_media_stack_proxy_block_write',
            'lighttpd_media_stack_config_write',
        ));
        $script = implode("\n", array(
            '#!/usr/bin/env bash',
            'set -euo pipefail',
            'HOME='.escapeshellarg($home),
            'USERNAME=fixtur01',
            'SABNZBD_PORT=18080 RADARR_PORT=17878 PROWLARR_PORT=19696 SONARR_PORT=18989 AUTOBRR_PORT=17474 JELLYFIN_PORT=18096',
            'JELLYFIN_INSTALL_ENABLED=1',
            $functions,
            'mkdir -p "$HOME/.bin/jellyfin" "$HOME/.config/jellyfin"',
            'touch "$HOME/.bin/jellyfin/jellyfin.dll"',
            'lighttpd_media_stack_config_write "$HOME/.lighttpd/custom.d/media-stack.conf"',
            'cp "$HOME/.lighttpd/custom.d/media-stack.conf" "$HOME/.lighttpd/custom.d/media-stack-installed.conf"',
            'JELLYFIN_INSTALL_ENABLED=0',
            // Regenerate the existing fragment, then exercise each watchdog marker alone.
            'lighttpd_media_stack_config_write "$HOME/.lighttpd/custom.d/media-stack.conf"',
            'rmdir "$HOME/.config/jellyfin"',
            'lighttpd_media_stack_config_write "$HOME/.lighttpd/custom.d/media-stack-binary-only.conf"',
            'rm "$HOME/.bin/jellyfin/jellyfin.dll"',
            'mkdir -p "$HOME/.config/jellyfin"',
            'lighttpd_media_stack_config_write "$HOME/.lighttpd/custom.d/media-stack-config-only.conf"',
            'rmdir "$HOME/.config/jellyfin"',
            'lighttpd_media_stack_config_write "$HOME/.lighttpd/custom.d/media-stack-no-jellyfin.conf"',
            'JELLYFIN_INSTALL_ENABLED=1',
            'lighttpd_media_stack_config_write "$HOME/.lighttpd/custom.d/media-stack-not-installed.conf"',
            '',
        ));

        $this->pmssRunShellHarness($script);
        $withJellyfin = (string) file_get_contents($home.'/.lighttpd/custom.d/media-stack.conf');
        $withoutJellyfin = (string) file_get_contents($home.'/.lighttpd/custom.d/media-stack-no-jellyfin.conf');
        foreach (array('installed', 'binary-only', 'config-only') as $case) {
            $this->assertSame($withJellyfin, (string) file_get_contents($home.'/.lighttpd/custom.d/media-stack-'.$case.'.conf'));
        }
        $this->assertSame($withoutJellyfin, (string) file_get_contents($home.'/.lighttpd/custom.d/media-stack-not-installed.conf'));

        $this->assertOrderedStrings(array(
            'Location rewriting belongs here via map-urlpath. map-urlpath',
            'also reverse-maps the Set-Cookie Path to the short /<app> form; nginx',
            'proxy_cookie_path restores the external prefix, which only nginx knows.',
            '"^/autobrr$" => "/public-fixtur01/autobrr/"',
            '"^/radarr$" => "/public-fixtur01/radarr/"',
            '"^/sonarr$" => "/public-fixtur01/sonarr/"',
            '"^/prowlarr$" => "/public-fixtur01/prowlarr/"',
            '$HTTP["url"] =~ "^/sabnzbd(\$|/)" {',
            '"port" => 18080',
            '"upgrade" => "enable"',
            '"/sabnzbd" => "/public-fixtur01/sabnzbd"',
            '$HTTP["url"] =~ "^/radarr(\$|/)" {',
            '"port" => 17878',
            '"/radarr" => "/public-fixtur01/radarr"',
            '$HTTP["url"] =~ "^/prowlarr(\$|/)" {',
            '"port" => 19696',
            '"/prowlarr" => "/public-fixtur01/prowlarr"',
            '$HTTP["url"] =~ "^/sonarr(\$|/)" {',
            '"port" => 18989',
            '"/sonarr" => "/public-fixtur01/sonarr"',
            '$HTTP["url"] =~ "^/autobrr(\$|/)" {',
            '"port" => 17474',
            '"/autobrr" => "/public-fixtur01/autobrr"',
            '$HTTP["url"] =~ "^/jellyfin(\$|/)" {',
            '"port" => 18096',
            '"/jellyfin" => "/public-fixtur01/jellyfin"',
        ), $withJellyfin);
        $this->assertSame(6, substr_count($withJellyfin, '"upgrade" => "enable"'));
        $this->assertSame(5, substr_count($withoutJellyfin, '"upgrade" => "enable"'));
        $this->assertStringNotContainsString('jellyfin', $withoutJellyfin);
    }

    public function testLighttpdMediaStackFragmentWriteIsAtomic(): void
    {
        $this->assertStringContainsAllStrings(['local temp_target="${target}.pmss.$$"', '} >"$temp_target" || {',
            'if ! mv "$temp_target" "$target"; then'], $this->script);
    }

    public function testHomePathGuardRunsBeforeLogFileCreation(): void
    {
        $this->assertStringContainsString('media_stack_home_path_is_safe() {', $this->script);
        $guard = strpos($this->script, 'if ! media_stack_home_path_is_safe; then');
        $logFile = strpos($this->script, 'LOG_FILE="$HOME/.install-media-stack.log"');

        $this->assertTrue($guard !== false, 'HOME path guard missing');
        $this->assertTrue($logFile !== false, 'Log file setup missing');
        $this->assertTrue($guard < $logFile, 'HOME must be validated before touching the log file');
    }

    public function testHomePathGuardRejectsUnsafeValues(): void
    {
        $functions = $this->pmssExtractShellFunctions($this->script, array('media_stack_home_path_is_safe'));
        $script = implode("\n", array(
            '#!/usr/bin/env bash',
            'set -euo pipefail',
            $functions,
            'HOME=/home/fixtur01; if media_stack_home_path_is_safe; then echo safe_home; fi',
            'HOME=/; if media_stack_home_path_is_safe; then echo root_allowed; else echo root_refused; fi',
            'unset HOME; if media_stack_home_path_is_safe; then echo unset_allowed; else echo unset_refused; fi',
            'HOME=relative; if media_stack_home_path_is_safe; then echo relative_allowed; else echo relative_refused; fi',
            '',
        ));

        $output = $this->pmssRunShellHarness($script);

        $this->assertStringContainsAndOmitsStrings(
            ['safe_home', 'root_refused', 'unset_refused', 'relative_refused'],
            ['root_allowed' => $output, 'unset_allowed' => $output, 'relative_allowed' => $output],
            $output
        );
    }

    public function testDryRunLoggingPresent(): void
    {
        $this->assertStringContainsString('[dry-run]', $this->script);
    }

    public function testVerifyOnlyModePresent(): void
    {
        $this->assertStringContainsString('--verify-only', $this->script);
    }

    public function testStartStoppedModeUsesAliasesAndSkipsLiveSessions(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-start-stopped-');
        $bin = $this->pmssMakeTempDir('pmss-media-start-stopped-bin-');
        $this->pmssWriteExecutableFile($bin.'/tmux', <<<'BASH'
#!/usr/bin/env bash
if [[ "$1" == "has-session" && "$3" == "=radarr" ]]; then
    exit 0
fi
if [[ "$1" == "list-panes" && "$4" == "=radarr" ]]; then
    echo 'cd "$HOME/.bin/Radarr" && dotnet Radarr.dll'
    exit 0
fi
if [[ "$1" == "list-panes" ]]; then exit 1; fi
if [[ "$1" == "has-session" ]]; then
    exit 1
fi
printf '%s\n' "$*" >> "$HOME/tmux-actions"
BASH
        );
        $this->pmssWriteFile($home.'/.bashrc.custom', <<<'BASHRC'
alias sonarr='tmux new-session -d -s sonarr true'
alias radarr='tmux new-session -d -s radarr true'
BASHRC
        );
        $function = $this->pmssExtractShellFunction($this->script, 'media_stack_session_owned')."\n"
            .$this->pmssExtractShellFunction($this->script, 'media_stack_start_stopped');
        $harness = implode("\n", array(
            '#!/usr/bin/env bash',
            'set -euo pipefail',
            'HOME='.escapeshellarg($home),
            'PATH='.escapeshellarg($bin).':$PATH',
            'MEDIA_STACK_BASE_SESSIONS=(sonarr radarr prowlarr sabnzbd cloudplow autobrr)',
            'START_APP=""',
            'log_ok() { echo "OK:$*"; }',
            'log_warn() { echo "WARN:$*"; }',
            'log_err() { echo "ERR:$*"; }',
            $function,
            'media_stack_start_stopped',
            'cat "$HOME/tmux-actions"',
            '',
        ));

        $output = $this->pmssRunShellHarness($harness);

        $this->assertStringContainsAndOmitsStrings(['OK:Started sonarr', 'new-session -d -s sonarr true'],
            ['new-session -d -s radarr true'], $output);
    }

    public function testCloudplowConfigIsCreatedBeforeFirstSession(): void
    {
        $home = $this->pmssMakeTempDir('pmss-cloudplow-first-start-');
        $this->pmssWriteRelativeFile($home, '.bin/dotnet/dotnet', 'binary');
        $this->pmssWriteRelativeFile($home, '.bin/cloudplow/cloudplow/cloudplow.py', 'binary');
        $this->pmssWriteExecutableFile($home.'/.bin/cloudplow/bin/python3', <<<'BASH'
#!/usr/bin/env bash
for arg in "$@"; do
    case "$arg" in --config=*) config=${arg#*=} ;; esac
done
printf '{"core":{},"remotes":{"google":{}}}\n' > "$config"
printf 'config\n' >> "$HOME/actions"
BASH
        );
        $functions = $this->pmssExtractShellFunctions($this->script, array(
            'media_stack_cloudplow_config_ensure', 'media_stack_start_apps',
        ));
        $harness = implode("\n", array(
            '#!/usr/bin/env bash', 'set -euo pipefail',
            'HOME='.escapeshellarg($home),
            'DOTNET_ROOT_PATH="$HOME/.bin/dotnet" JELLYFIN_INSTALL_ENABLED=0 JELLYFIN_MIN_FFMPEG_VERSION=5 AUTOBRR_PORT=12345 AUTOBRR_BASE_URL=/autobrr/',
            'log_warn() { :; }',
            'media_stack_start_servarr_app() { :; }',
            'media_stack_start_tmux_app() { [[ "$1" != cloudplow ]] || printf "session:%s\n" "$1" >> "$HOME/actions"; }',
            $functions, 'media_stack_start_apps', 'cat "$HOME/actions"', '',
        ));
        $output = $this->pmssRunShellHarness($harness);
        $this->assertSame("config\nsession:cloudplow", $output);
        $this->assertSame([], json_decode(file_get_contents($home.'/.config/cloudplow/config.json'), true)['uploader']);
        $this->assertStringContainsString('media_stack_cloudplow_config_ensure',
            $this->pmssExtractShellFunction($this->script, 'media_stack_start_stopped'));
        $this->assertStringContainsString('sleep 3',
            $this->pmssExtractShellFunction($this->script, 'media_stack_verify_sessions'));
    }

    public function testStartStoppedCreatesMissingCloudplowConfig(): void
    {
        $home = $this->pmssMakeTempDir('pmss-cloudplow-recovery-');
        $bin = $this->pmssMakeTempDir('pmss-cloudplow-recovery-bin-');
        $this->pmssWriteRelativeFile($home, '.bin/cloudplow/cloudplow/cloudplow.py', 'binary');
        $this->pmssWriteFile($home.'/.bashrc.custom', "alias cloudplow='tmux new-session -d -s cloudplow true'\n");
        $this->pmssWriteExecutableFile($home.'/.bin/cloudplow/bin/python3', <<<'BASH'
#!/usr/bin/env bash
for arg in "$@"; do
    case "$arg" in --config=*) printf '{"core":{},"remotes":{"google":{}}}\n' > "${arg#*=}" ;; esac
done
BASH
        );
        $this->pmssWriteExecutableFile($bin.'/tmux', <<<'BASH'
#!/usr/bin/env bash
if [[ "$1" == list-panes || "$1" == has-session ]]; then exit 1; fi
[[ -f "$HOME/.config/cloudplow/config.json" ]] || exit 2
printf 'started\n' >> "$HOME/actions"
BASH
        );
        $functions = $this->pmssExtractShellFunctions($this->script, array(
            'media_stack_app_installed', 'media_stack_session_owned',
            'media_stack_cloudplow_config_ensure', 'media_stack_start_stopped',
        ));
        $harness = implode("\n", array(
            '#!/usr/bin/env bash', 'set -euo pipefail',
            'HOME='.escapeshellarg($home), 'PATH='.escapeshellarg($bin).':$PATH',
            'MEDIA_STACK_BASE_SESSIONS=(cloudplow) START_APP=cloudplow',
            'log_ok() { :; }', 'log_warn() { :; }', 'log_err() { :; }',
            $functions, 'media_stack_start_stopped', 'cat "$HOME/actions"', '',
        ));
        $this->assertSame('started', $this->pmssRunShellHarness($harness));
    }

    public function testStoppedMarkerSkipsBulkButExplicitStartTargetsOneApp(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-marker-');
        $bin = $this->pmssMakeTempDir('pmss-media-marker-bin-');
        $this->pmssWriteExecutableFile($bin.'/tmux', <<<'BASH'
#!/usr/bin/env bash
if [[ "$1" == has-session ]]; then exit 1; fi
printf '%s\n' "$*" >> "$HOME/actions"
BASH
        );
        $this->pmssWriteFile($home.'/.bashrc.custom', "alias sonarr='tmux new-session -s sonarr'\nalias radarr='tmux new-session -s radarr'\n");
        $this->pmssWriteRelativeFile($home, '.bin/Sonarr/Sonarr.dll', 'binary');
        $this->pmssWriteFile($home.'/.sonarrDisable', '');
        $function = $this->pmssExtractShellFunction($this->script, 'media_stack_app_installed')."\n"
            .$this->pmssExtractShellFunction($this->script, 'media_stack_session_owned')."\n"
            .$this->pmssExtractShellFunction($this->script, 'media_stack_start_stopped');
        $harness = implode("\n", array('#!/usr/bin/env bash', 'set -euo pipefail',
            'HOME='.escapeshellarg($home), 'PATH='.escapeshellarg($bin).':$PATH',
            'MEDIA_STACK_BASE_SESSIONS=(sonarr radarr)', 'START_APP=""',
            'log_ok() { :; }', 'log_warn() { :; }', 'log_err() { :; }',
            $function, 'media_stack_start_stopped', 'START_APP=sonarr',
            'media_stack_start_stopped', 'cat "$HOME/actions"', ''));
        $output = $this->pmssRunShellHarness($harness);
        $this->assertSame(1, substr_count($output, 'new-session -s sonarr'));
        $this->assertSame(1, substr_count($output, 'new-session -s radarr'));
        $this->assertStringContainsAllStrings(['APP_ACTION_REQUESTED=0',
            'media_stack_app_id_valid "${START_APP:-$STOP_APP}"', 'media_stack_session_kill_owned "$STOP_APP"'], $this->script);
    }

    public function testStartStoppedHonoursTheBootRelaunchAppList(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-app-list-');
        $bin = $this->pmssMakeTempDir('pmss-media-app-list-bin-');
        $this->pmssWriteExecutableFile($bin.'/tmux', <<<'BASH'
#!/usr/bin/env bash
if [[ "$1" == has-session || "$1" == list-panes ]]; then exit 1; fi
printf '%s\n' "$*" >> "$HOME/actions"
BASH
        );
        $this->pmssWriteFile($home.'/.bashrc.custom', "alias sonarr='tmux new-session -s sonarr'\nalias radarr='tmux new-session -s radarr'\n");
        $function = $this->pmssExtractShellFunction($this->script, 'media_stack_session_owned')."\n"
            .$this->pmssExtractShellFunction($this->script, 'media_stack_start_stopped');
        $harness = implode("\n", array('#!/usr/bin/env bash', 'set -euo pipefail',
            'HOME='.escapeshellarg($home), 'PATH='.escapeshellarg($bin).':$PATH',
            'MEDIA_STACK_BASE_SESSIONS=(sonarr radarr)', 'START_APP=""', ': > "$HOME/actions"',
            'log_ok() { :; }', 'log_warn() { :; }', 'log_err() { :; }', $function,
            'PMSS_MEDIA_STACK_START_APPS=radarr media_stack_start_stopped',
            'echo "listed:$(cat "$HOME/actions")"', ': > "$HOME/actions"',
            'PMSS_MEDIA_STACK_START_APPS= media_stack_start_stopped',
            'echo "empty:$(cat "$HOME/actions")"',
            'media_stack_start_stopped',
            'echo "unset:$(cat "$HOME/actions")"', ''));

        $output = $this->pmssRunShellHarness($harness);

        $this->assertStringContainsString("listed:new-session -s radarr\nempty:\nunset:new-session -s sonarr\nnew-session -s radarr", $output);
        $this->assertStringNotContainsString('listed:new-session -s sonarr', $output);
    }

    public function testAppStopFlagKillsOnlyValidatedSession(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-stop-');
        $bin = $this->pmssMakeTempDir('pmss-media-stop-bin-');
        $this->pmssWriteExecutableFile($bin.'/tmux', <<<'BASH'
#!/usr/bin/env bash
if [[ "$1" == list-panes ]]; then cat "$HOME/pane-command"; exit 0; fi
printf '%s\n' "$*" >> "$HOME/actions"
BASH
        );
        $base = 'HOME='.escapeshellarg($home).' PATH='.escapeshellarg($bin).':"$PATH" /bin/bash '
            .escapeshellarg($this->pmssRepoPath('etc/skel/install-media-stack.sh'));
        $this->pmssWriteFile($home.'/pane-command', "bash\n");
        $foreign = $this->pmssExecShellCommand($base.' --stop-app=sonarr');
        $this->assertSame(0, $foreign['rc'], $foreign['output']);
        $this->assertFalse(file_exists($home.'/actions'));
        $this->pmssWriteFile($home.'/pane-command', "cd \"\$HOME/.bin/Sonarr\" && dotnet Sonarr.dll\n");
        $good = $this->pmssExecShellCommand($base.' --stop-app=sonarr');
        $this->assertSame(0, $good['rc'], $good['output']);
        $this->assertSame("kill-session -t =sonarr\n", file_get_contents($home.'/actions'));
        $bad = $this->pmssExecShellCommand($base.' --stop-app=../../evil');
        $this->assertTrue($bad['rc'] !== 0);
        $this->assertSame("kill-session -t =sonarr\n", file_get_contents($home.'/actions'));
    }

    public function testSecureAppModeIsScopedAndSkipsFullInstallResolution(): void
    {
        $this->assertStringContainsAllStrings([
            '--secure-app=APP',
            '--skip-update | --uninstall | --start-stopped | --start-app=* | --stop-app=* | --secure-app=*)',
            '--secure-app=*) SECURE_APP=${arg#*=} ;;',
            'media_stack_secure_app_id_valid() {',
            'jellyfin | radarr | sonarr | prowlarr | sabnzbd | autobrr)',
            'media_stack_secure_app() {',
            'media_stack_credentials_app_write() {',
            'media_stack_stop_app_for_auth() {',
            "printf 'pmss-media-stack-secured:%s\\n' \"\$1\"",
            'if [[ -n "$SECURE_APP" ]]; then',
        ], $this->script);

        $secureSkip = strpos($this->script, 'if [[ -z "$SECURE_APP" ]]; then');
        $dependencyCheck = strpos($this->script, 'log_step "Checking dependencies..."');
        $secureDispatch = strpos($this->script, 'if [[ -n "$SECURE_APP" ]]; then');
        $fullInstallPorts = strrpos($this->script, 'SABNZBD_PORT=$(pick_existing_or_reserved_port');

        $this->assertTrue($secureSkip !== false, 'Secure mode skip guard missing');
        $this->assertTrue($dependencyCheck !== false, 'Dependency check missing');
        $this->assertTrue($secureDispatch !== false, 'Secure mode dispatch missing');
        $this->assertTrue($fullInstallPorts !== false, 'Full install port selection missing');
        $this->assertTrue($secureSkip < $dependencyCheck, 'Secure mode must skip release/dependency resolution');
        $this->assertTrue($secureDispatch < $fullInstallPorts, 'Secure mode must exit before full install port selection');
    }

    public function testDryRunUrlChecksUseHttpProbeHelpers(): void
    {
        $this->assertStringContainsAllStrings([
            'if [[ $DRY_RUN -eq 1 ]]; then',
            'check_url "$url"',
            'curl -fsIL --max-time 10 "$url"',
            'wget -q --spider --timeout=10 "$url"',
        ], $this->script);
    }

    public function testMetadataFetchUsesCurlOrWgetHelper(): void
    {
        $this->assertStringContainsAllStrings([
            'fetch_text() {',
            'curl -fsSL --max-time 20 "$url"',
            'wget -nv -O - --timeout=20 --tries=1 "$url"',
            'SABNZBD_RELEASE_JSON=$(fetch_text "https://api.github.com/repos/sabnzbd/sabnzbd/releases/latest" "SABnzbd")',
            'https://api.github.com/repos/autobrr/autobrr/releases/latest',
            'autobrr_resolve_download_url',
            'JF_REPO_INDEX=$(fetch_text "$JF_REPO_BASE" "Jellyfin")',
            'Could not resolve SABnzbd release metadata from GitHub',
        ], $this->script);
    }

    public function testAutobrrResolverSelectsReleaseAssetForArchitecture(): void
    {
        $functions = $this->pmssExtractShellFunctions($this->script, array('autobrr_resolve_download_url'));
        $script = implode("\n", array(
            '#!/usr/bin/env bash',
            'set -euo pipefail',
            'AUTOBRR_ARCH=x86_64',
            'OVR_AUTOBRR_URL=https://mirror.example/autobrr.tar.gz',
            'log_err() { echo "ERR:$*"; }',
            $functions,
            'autobrr_resolve_download_url',
            'echo "override=$AUTOBRR_VERSION|$AUTOBRR_URL"',
            'OVR_AUTOBRR_URL=',
            'fetch_text() { printf "%s\\n" \'{\' \'  "tag_name": "v1.83.0",\' \'  "browser_download_url": "https://github.com/autobrr/autobrr/releases/download/v1.83.0/autobrr_1.83.0_linux_x86_64.tar.gz"\' \'}\'; }',
            'autobrr_resolve_download_url',
            'echo "release=$AUTOBRR_VERSION|$AUTOBRR_URL"',
            '',
        ));

        $output = $this->pmssRunShellHarness($script);

        $this->assertStringContainsAllStrings([
            'override=override|https://mirror.example/autobrr.tar.gz',
            'release=v1.83.0|https://github.com/autobrr/autobrr/releases/download/v1.83.0/autobrr_1.83.0_linux_x86_64.tar.gz',
        ], $output);
    }

    public function testAutobrrConfigPreservesExistingSettingsAndConvergesPort(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-stack-autobrr-config-');
        $newConfig = $home.'/new/config.toml';
        $existingConfig = $home.'/existing/config.toml';
        $this->pmssEnsureDir(dirname($newConfig));
        $this->pmssWriteFile($existingConfig, "host = \"127.0.0.1\"\nport = 12345\nbaseUrl = \"/autobrr/\"\nbaseUrlModeLegacy = true\nsessionSecret = \"oldsecret\"\ncustom = true\n");
        $functions = $this->pmssExtractShellFunctions($this->script, array('autobrr_configure'));
        $script = implode("\n", array(
            '#!/usr/bin/env bash',
            'set -euo pipefail',
            'AUTOBRR_BASE_URL=/public-fixtur01/autobrr/',
            $functions,
            'autobrr_configure '.escapeshellarg($newConfig).' 23456 newsecret',
            'autobrr_configure '.escapeshellarg($existingConfig).' 34567 newsecret',
            'cat '.escapeshellarg($newConfig),
            'cat '.escapeshellarg($existingConfig),
            '',
        ));

        $output = $this->pmssRunShellHarness($script);

        $this->assertStringContainsAllStrings([
            'host = "127.0.0.1"',
            'port = 23456',
            'port = 34567',
            'custom = true',
            'baseUrl = "/public-fixtur01/autobrr/"',
            'baseUrl = "/autobrr/"',
            'baseUrlModeLegacy = false',
            'baseUrlModeLegacy = true',
            'databaseType = "sqlite"',
            'sessionSecret = "newsecret"',
            'sessionSecret = "oldsecret"',
        ], $output);
        $this->assertSame(1, substr_count($output, 'baseUrl = "/public-fixtur01/autobrr/"'));
        $this->assertSame(1, substr_count($output, 'baseUrlModeLegacy = false'));
    }

    public function testLogFilePathSetOnce(): void
    {
        $this->assertStringContainsString('LOG_FILE="$HOME/.install-media-stack.log"', $this->script);
    }

    public function testTmuxDoesNotUseGlobalPkill(): void
    {
        $this->assertTrue(strpos($this->script, 'pkill -9 -f -u "$USERNAME" tmux') === false, 'Must not pkill all tmux sessions for the user');
    }

    public function testTmuxKillIsScopedToNamedSessions(): void
    {
        $this->assertStringContainsAllStrings([
            'MEDIA_STACK_STOP_SESSIONS=(sabnzbd radarr prowlarr sonarr cloudplow autobrr)',
            'media_stack_sessions "${MEDIA_STACK_STOP_SESSIONS[@]}"',
            'while IFS= read -r app; do',
            'media_stack_session_kill_owned "$app"',
        ], $this->script);
    }

    public function testSourceBashrcIsFailSoft(): void
    {
        $this->assertStringContainsString('source "$HOME/.bashrc" || true', $this->script);
    }

    public function testPortSelectionPrefersReservationAndPreservesLegacyExistingPort(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-stack-port-selection-');
        $this->pmssWriteFiles($home, ['.media-stack-port-sabnzbd' => "21000\n", '.media-stack-port-sonarr' => "22000\n"]);
        $functions = $this->pmssExtractShellFunctions($this->script, array(
            'media_stack_port_is_valid',
            'media_stack_reserved_port_read',
            'pick_existing_or_reserved_port',
        ));
        $script = implode("\n", array(
            '#!/usr/bin/env bash',
            'set -euo pipefail',
            'HOME='.escapeshellarg($home),
            'log_warn() { echo "WARN:$*" >&2; }',
            'log_err() { echo "ERR:$*" >&2; }',
            $functions,
            'echo "reserved=$(pick_existing_or_reserved_port 8080 sabnzbd)"',
            'echo "legacy=$(pick_existing_or_reserved_port 8081 radarr)"',
            'echo "invalid=$(pick_existing_or_reserved_port abc sonarr)"',
            'set +e',
            '(pick_existing_or_reserved_port abc prowlarr >/dev/null)',
            'echo "missing_rc=$?"',
            '',
        ));

        $output = $this->pmssRunShellHarness($script);

        $this->assertStringContainsAllStrings([
            'reserved=21000',
            'legacy=8081',
            'invalid=22000',
            'missing_rc=1',
            'WARN:No PMSS reservation for radarr; preserving its existing port',
            "WARN:Ignoring invalid existing port 'abc'",
            'ERR:No PMSS-reserved port is available for prowlarr; run a full PMSS update first',
        ], $output);
        $this->assertStringNotContainsString('random_'.'open_port', $this->script);
    }

    public function testJellyfinSedDoesNotUseSlashDelimitersWithClosingTags(): void
    {
        $this->assertStringContainsAndOmitsStrings([
            's|(<PublicHttpPort>)[^<]*(</PublicHttpPort>)|',
            's|(<InternalHttpPort>)[^<]*(</InternalHttpPort>)|',
        ], [
            's/\\(<PublicHttpPort>\\)' => 'Must not use / delimiters that break on </tag>',
        ], $this->script);
    }

    public function testServarrDownloadResolversPreserveUrlContracts(): void
    {
        $this->assertStringContainsAndOmitsStrings([
            'for servarr_spec in \\',
            '"radarr|Radarr|$HOME/.config/radarr|$RADARR_PORT|7878|echo"',
            '"prowlarr|Prowlarr|$HOME/.config/prowlarr|$PROWLARR_PORT|9696|log_step"',
            '"sonarr|Sonarr|$HOME/.config/sonarr|$SONARR_PORT|8989|log_step"',
        ], [
            'servarr_resolve'.'_radarr_download_url',
            'servarr_resolve'.'_prowlarr_download_url',
            'servarr_resolve'.'_sonarr_download_url',
        ], $this->script);

        $functions = $this->pmssExtractShellFunctions($this->script, array(
            'servarr_resolve_download_url',
        ));
        $script = implode("\n", array(
            '#!/usr/bin/env bash',
            'set -euo pipefail',
            'SERVARR_ARCH=x64',
            'RADARR_BRANCH=master',
            'PROWLARR_BRANCH=master',
            'SONARR_BRANCH=main',
            'SONARR_MAJOR=4',
            'RADARR_UPDATE_BASE=https://radarr.servarr.com/v1/update',
            'PROWLARR_UPDATE_BASE=https://prowlarr.servarr.com/v1/update',
            'SONARR_DL_BASE=https://services.sonarr.tv/v1/download',
            'OVR_RADARR_URL=https://mirror.example/radarr.tar.gz',
            'OVR_RADARR_VERSION=',
            'OVR_PROWLARR_URL=https://mirror.example/prowlarr.tar.gz',
            'OVR_SONARR_URL=',
            'SERVARR_DOWNLOAD_URL=',
            'log_warn() { echo "WARN:$*" >&2; }',
            'getconf() { echo "glibc 2.36"; }',
            'dpkg() { return 0; }',
            $functions,
            'servarr_resolve_download_url "radarr"',
            'echo "radarr_override=$SERVARR_DOWNLOAD_URL"',
            'OVR_RADARR_URL=',
            'OVR_RADARR_VERSION=v5.10.4.9218',
            'servarr_resolve_download_url "radarr"',
            'echo "radarr_pin=$SERVARR_DOWNLOAD_URL"',
            'OVR_RADARR_VERSION=',
            'servarr_resolve_download_url "radarr"',
            'echo "radarr_api=$SERVARR_DOWNLOAD_URL"',
            'servarr_resolve_download_url "prowlarr"',
            'echo "prowlarr_override=$SERVARR_DOWNLOAD_URL"',
            'OVR_PROWLARR_URL=',
            'servarr_resolve_download_url "prowlarr"',
            'echo "prowlarr_api=$SERVARR_DOWNLOAD_URL"',
            'OVR_SONARR_URL=https://mirror.example/sonarr.tar.gz',
            'servarr_resolve_download_url "sonarr"',
            'echo "sonarr_override=$SERVARR_DOWNLOAD_URL"',
            'OVR_SONARR_URL=',
            'servarr_resolve_download_url "sonarr"',
            'echo "sonarr_api=$SERVARR_DOWNLOAD_URL"',
            '',
        ));

        $output = $this->pmssRunShellHarness($script);

        $this->assertStringContainsAllStrings([
            'radarr_override=https://mirror.example/radarr.tar.gz',
            'radarr_pin=https://github.com/Radarr/Radarr/releases/download/v5.10.4.9218/Radarr.master.5.10.4.9218.linux-core-x64.tar.gz',
            'radarr_api=https://radarr.servarr.com/v1/update/master/updatefile?os=linux&runtime=netcore&arch=x64',
            'prowlarr_override=https://mirror.example/prowlarr.tar.gz',
            'prowlarr_api=https://prowlarr.servarr.com/v1/update/master/updatefile?os=linux&runtime=netcore&arch=x64',
            'sonarr_override=https://mirror.example/sonarr.tar.gz',
            'sonarr_api=https://services.sonarr.tv/v1/download/main/latest?version=4&os=linux&arch=x64',
        ], $output);
    }

    public function testServarrRadarrResolverPreservesOldGlibcPin(): void
    {
        $functions = $this->pmssExtractShellFunctions($this->script, array(
            'servarr_resolve_download_url',
        ));
        $script = implode("\n", array(
            '#!/usr/bin/env bash',
            'set -euo pipefail',
            'SERVARR_ARCH=x64',
            'RADARR_BRANCH=master',
            'RADARR_UPDATE_BASE=https://radarr.servarr.com/v1/update',
            'OVR_RADARR_URL=',
            'OVR_RADARR_VERSION=',
            'SERVARR_DOWNLOAD_URL=',
            'log_warn() { echo "WARN:$*"; }',
            'getconf() { echo "glibc 2.31"; }',
            'dpkg() { return 1; }',
            $functions,
            'servarr_resolve_download_url "radarr"',
            'echo "url=$SERVARR_DOWNLOAD_URL"',
            '',
        ));

        $output = $this->pmssRunShellHarness($script);

        $this->assertStringContainsAllStrings([
            'WARN:Detected GLIBC 2.31 < 2.33',
            'url=https://github.com/Radarr/Radarr/releases/download/v5.10.4.9218/Radarr.master.5.10.4.9218.linux-core-x64.tar.gz',
        ], $output);
    }

    /**
     * Start real processes in each shape the installer launches, plus processes whose command line only names an
     * app, run $action, and report each one as "<name> stopped|alive" (survivors are then killed).
     */
    private function appProcessStopRun(string $home, string $action): string
    {
        $fix = $this->pmssMakeTempDir('pmss-media-stack-process-fix-');
        // The stand-in interpreters are copies of the PHP binary (a coreutils copy can be a multicall binary that
        // refuses an unknown name); the stand-in entry files are PHP scripts that keep the process alive.
        foreach ([$home.'/.bin/dotnet/dotnet', $home.'/.bin/autobrr/autobrr', $fix.'/py/python3', $fix.'/opt/dotnet/dotnet'] as $binary) {
            $this->pmssEnsureDir(dirname($binary));
            $this->assertTrue(copy(PHP_BINARY, $binary) && chmod($binary, 0755));
        }
        $this->pmssWriteFiles($home, array_fill_keys(['.bin/Radarr/Radarr.dll', '.bin/Sonarr/Sonarr.dll',
            '.bin/Prowlarr/Prowlarr.dll', '.bin/jellyfin/jellyfin.dll', '.bin/sabnzbd/sabnzbd/SABnzbd.py',
            '.bin/cloudplow/cloudplow/cloudplow.py', '.config/autobrr/config.toml', '.config/sabnzbd/sabnzbd.log'],
            "<?php sleep(60);\n"));
        $this->pmssWriteFiles($fix, ['opt/Radarr/Radarr.dll' => "<?php sleep(60);\n"]);
        $launch = [
            'radarr' => 'cd "$HOME/.bin/Radarr" && exec "$HOME/.bin/dotnet/dotnet" Radarr.dll',
            'sonarr-alias' => 'cd / && exec "$HOME/.bin/dotnet/dotnet" "$HOME/.bin/Sonarr/Sonarr.dll"',
            'prowlarr' => 'cd "$HOME/.bin/Prowlarr" && exec "$HOME/.bin/dotnet/dotnet" Prowlarr.dll',
            'jellyfin' => 'cd "$HOME/.bin/jellyfin" && exec "$HOME/.bin/dotnet/dotnet" jellyfin.dll',
            'sabnzbd' => 'cd "$HOME/.bin/sabnzbd/sabnzbd" && exec "$FIX/py/python3" SABnzbd.py -b 0',
            'cloudplow' => 'exec "$FIX/py/python3" "$HOME/.bin/cloudplow/cloudplow/cloudplow.py" run',
            'autobrr' => 'exec "$HOME/.bin/autobrr/autobrr" -r "sleep(60);"',
            'config-tail' => 'exec tail -f "$HOME/.config/autobrr/config.toml"',
            'log-tail' => 'exec tail -f "$HOME/.config/sabnzbd/sabnzbd.log"',
            'opt-copy' => 'cd "$FIX/opt/Radarr" && exec "$FIX/opt/dotnet/dotnet" "$FIX/opt/Radarr/Radarr.dll"',
            'launcher' => 'exec -a "bash -c install-media-stack.sh Radarr.dll SABnzbd.py autobrr" '.escapeshellarg(PHP_BINARY).' -r "sleep(60);"',
            'entry-reader' => 'cd "$HOME/.bin/sabnzbd/sabnzbd" && exec tail -f SABnzbd.py',
        ];
        $lines = ['#!/usr/bin/env bash', 'set -uo pipefail', 'export HOME='.escapeshellarg($home), 'FIX='.escapeshellarg($fix)];
        foreach ($launch as $name => $command) {
            // disown: the shell must not print a "Killed" job notice into the report.
            $lines[] = '( '.$command.' ) </dev/null >/dev/null 2>&1 & echo "'.$name.' $!" >>"$FIX/pids"; disown';
        }
        $lines[] = 'sleep 0.5';
        $lines[] = 'running() { [[ "$(cut -d" " -f3 "/proc/$1/stat" 2>/dev/null || echo X)" != [ZX] ]]; }';
        // A fixture that exits on its own would read as "stopped": prove each one runs before the stop.
        $lines[] = 'while read -r name pid; do running "$pid" || echo "$name was not running before the stop"; done <"$FIX/pids"';
        $lines[] = $action;
        $lines[] = 'sleep 0.5';
        $lines[] = 'while read -r name pid; do';
        $lines[] = '  if running "$pid"; then echo "$name alive"; kill -9 "$pid"; else echo "$name stopped"; fi';
        $lines[] = 'done <"$FIX/pids"';
        $lines[] = 'wait 2>/dev/null || true';
        return $this->pmssRunShellHarness(implode("\n", $lines)."\n");
    }

    public function testUninstallStopsOnlyTheInstallersAppProcesses(): void
    {
        $bin = $this->pmssMakeTempDir('pmss-media-stack-process-bin-');
        $this->pmssWriteExecutableFile($bin.'/tmux', "#!/usr/bin/env bash\nexit 0\n");
        $uninstall = 'PATH='.escapeshellarg($bin).':/usr/bin:/bin /bin/bash '
            .escapeshellarg($this->pmssRepoPath('etc/skel/install-media-stack.sh')).' --uninstall';

        // A command line that only names an app is no proof of the installer's process (#1324).
        $output = $this->appProcessStopRun($this->pmssMakeTempDir('pmss-media-stack-process-home-'), $uninstall.' >/dev/null 2>&1');
        $this->assertSame(implode("\n", ['radarr stopped', 'sonarr-alias stopped', 'prowlarr stopped', 'jellyfin stopped',
            'sabnzbd stopped', 'cloudplow stopped', 'autobrr stopped', 'config-tail alive', 'log-tail alive',
            'opt-copy alive', 'launcher alive', 'entry-reader alive']), $output);

        $dry = $this->appProcessStopRun($this->pmssMakeTempDir('pmss-media-stack-process-dry-'), $uninstall.' --dry-run | grep -c "would stop media stack tmux sessions and app processes"');
        $this->assertSame("1\n".implode(" alive\n", ['radarr', 'sonarr-alias', 'prowlarr', 'jellyfin', 'sabnzbd', 'cloudplow',
            'autobrr', 'config-tail', 'log-tail', 'opt-copy', 'launcher', 'entry-reader']).' alive', $dry);
    }

    public function testAppProcessStopFollowsARemovedInstallDirectoryAndStopsOneApp(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-stack-process-one-');
        $functions = $this->pmssExtractShellFunctions($this->script, ['media_stack_app_processes_kill']);
        $prefix = 'log_err() { echo "err:$*"; }; USERNAME=$(id -un) DRY_RUN=0';
        $harness = $this->pmssMakeTempDir('pmss-media-stack-process-fn-').'/functions.sh';
        $this->pmssWriteFile($harness, $prefix."\n".$functions."\n");
        // A rerun removes ~/.bin/Prowlarr before it stops the old process, whose cwd then reads "(deleted)".
        $output = $this->appProcessStopRun($home, '. '.escapeshellarg($harness).' && rm -rf "$HOME/.bin/Prowlarr" && '
            .'media_stack_app_processes_kill prowlarr && media_stack_app_processes_kill radarr && '
            .'{ media_stack_app_processes_kill sickrage || echo "rc=$?"; }');
        $this->assertSame("unknown media-stack app: sickrage\nerr:Could not select sickrage processes to stop\nrc=1\n"
            ."radarr stopped\nsonarr-alias alive\nprowlarr stopped\n".implode(" alive\n", ['jellyfin', 'sabnzbd', 'cloudplow',
            'autobrr', 'config-tail', 'log-tail', 'opt-copy', 'launcher', 'entry-reader']).' alive', $output);
    }

    public function testServarrInstallHelperRunsSharedDownloadAndConfigSequence(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-stack-servarr-home-');
        $trace = $home.'/trace.log';
        $this->pmssEnsureDir($home.'/.bin');

        $functions = $this->pmssExtractShellFunctions($this->script, array('fetch_verified_archive', 'servarr_install_from_url'));
        $script = implode("\n", array(
            '#!/usr/bin/env bash',
            'set -euo pipefail',
            'HOME='.escapeshellarg($home),
            'TRACE='.escapeshellarg($trace),
            'USERNAME=fixtur01',
            'DRY_RUN=0',
            'log_info() { echo "info:$*" >> "$TRACE"; }',
            'log_err() { echo "err:$*" >> "$TRACE"; }',
            'managed_install_path_reset() { echo "reset:$1" >> "$TRACE"; }',
            'media_stack_app_processes_kill() { echo "kill-app:$1" >> "$TRACE"; }',
            'fetch() { echo "fetch:$1|$2" >> "$TRACE"; return 0; }',
            'verify_checksum() { echo "verify:$1|$2" >> "$TRACE"; return 0; }',
            'extract_tgz() { echo "extract:$*" >> "$TRACE"; }',
            'servarr_config_xml_converge() { echo "config:$1|$2|$3|$4" >> "$TRACE"; }',
            $functions,
            'servarr_install_from_url "radarr" "Radarr" "$HOME/.config/radarr" "17878" "7878" "https://example.invalid/updatefile?os=linux"',
            '',
        ));

        $this->pmssRunShellHarness($script);
        $traceOutput = (string) file_get_contents($trace);

        $this->assertOrderedStrings(array(
            'reset:'.$home.'/.bin/Radarr',
            'kill-app:radarr',
            'info:Radarr URL: https://example.invalid/updatefile?os=linux',
            'fetch:https://example.invalid/updatefile?os=linux|Radarr.tar.gz',
            'verify:Radarr.tar.gz|updatefile',
            'extract:Radarr.tar.gz',
            'config:radarr|'.$home.'/.config/radarr|17878|7878',
        ), $traceOutput);
    }


    public function testPortPickerKeepsDiagnosticsOutOfItsCapturedValue(): void
    {
        // pick_existing_or_reserved_port() returns DATA on stdout and is called inside
        // $( ). While the log helpers wrote to stdout, its warning was captured into the
        // port value and its fatal error vanished into the assignment entirely, leaving
        // set -e to kill the installer with nothing printed. (Refs #857)
        $functions = $this->pmssExtractShellFunctions(
            $this->script,
            array('log_warn', 'log_err', 'pick_existing_or_reserved_port')
        );
        $script = implode("\n", array(
            '#!/usr/bin/env bash',
            'set -euo pipefail',
            'C_WARN=""; C_ERR=""; C_RESET=""',
            'media_stack_reserved_port_read() { return 1; }',
            'media_stack_port_is_valid() { [[ "$1" =~ ^[0-9]+$ ]]; }',
            $functions,
            'port=$(pick_existing_or_reserved_port 8080 radarr)',
            'echo "captured:[${port}]"',
            'fatal=$(pick_existing_or_reserved_port "" sonarr) || fatal="<aborted>"',
            'echo "fatal:[${fatal}]"',
            '',
        ));

        $output = $this->pmssRunShellHarness($script);

        // The value carries the port and nothing else...
        $this->assertStringContainsAllStrings(['captured:[8080]', 'fatal:[<aborted>]'], $output);
        // ...while both diagnostics still reach the operator on stderr.
        $this->assertStringContainsAllStrings(['preserving its existing port',
            'No PMSS-reserved port is available for sonarr'], $output);
    }

    public function testPortReservationFailureReachesStderrAndStopsInstaller(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-stack-port-failure-');
        $functions = $this->pmssExtractShellFunctions($this->script, array(
            'log_warn', 'log_err', 'media_stack_port_is_valid',
            'media_stack_reserved_port_read', 'pick_existing_or_reserved_port',
        ));

        // Keep the assignment unguarded: an || fallback would hide set -e behavior.
        foreach (array('', 'abc', '0', '65536', '-1') as $existing) {
            $harness = $home.'/run.sh';
            $this->pmssWriteExecutableFile($harness, implode("\n", array(
                '#!/usr/bin/env bash',
                'set -Eeuo pipefail',
                'HOME='.escapeshellarg($home),
                'C_WARN=""; C_ERR=""; C_RESET=""',
                $functions,
                'port=$(pick_existing_or_reserved_port '.escapeshellarg($existing).' sonarr)',
                'printf "continued:%s\\n" "$port"',
                '',
            )));

            // Observe streams separately; merged output cannot prove stderr delivery.
            $capture = $this->pmssExecShellCommandWithTempStderr(escapeshellarg($harness));
            $stderr = (string) file_get_contents($capture['stderrPath']);
            $this->assertSame(1, $capture['result']['rc']);
            $this->assertSame('', $capture['result']['output']);
            $this->assertStringContainsString(
                '[ERR ] No PMSS-reserved port is available for sonarr; run a full PMSS update first',
                $stderr
            );
            if ($existing !== '') {
                $this->assertStringContainsString("[WARN] Ignoring invalid existing port '".$existing."'", $stderr);
            }
        }
    }

}
