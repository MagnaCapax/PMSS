<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/MediaStackRunTrait.php';

/**
 * Static lint-style checks for etc/skel/install-media-stack.sh to ensure
 * critical defaults, URLs, and command wiring stay consistent.
 */
class installMediaStackScriptTest extends TestCase
{
    use MediaStackRunTrait;

    /** @var string */
    private $script;

    public function setUp(): void
    {
        $this->script = $this->pmssReadRepoFile('etc/skel/install-media-stack.sh');
    }

    /** Each needle must appear after the previous one; repeated needles are matched in turn. */
    private function assertSequence(array $needles, string $haystack): void
    {
        $offset = 0;
        foreach ($needles as $needle) {
            $position = strpos($haystack, $needle, $offset);
            $this->assertTrue($position !== false, 'Missing in order: '.$needle);
            $offset = $position + strlen($needle);
        }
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
        // With no override the installer downloads Sonarr 4 from main and Radarr and Prowlarr from master; an override wins.
        $config = $this->msSlice('SONARR_BRANCH="${OVR_SONARR_BRANCH:-main}"', '# Cloudplow: pinned');
        $resolve = ['servarr_resolve_download_url'];
        $body = 'SERVARR_ARCH=x64; OVR_RADARR_URL=; OVR_RADARR_VERSION=; OVR_PROWLARR_URL=; OVR_SONARR_URL=; getconf() { echo "glibc 2.36"; }; dpkg() { return 0; }'."\n";
        $urls = 'for app in sonarr radarr prowlarr; do servarr_resolve_download_url "$app"; echo "$SERVARR_DOWNLOAD_URL"; done';
        $default = $this->msRun($body.'OVR_SONARR_BRANCH=; OVR_RADARR_BRANCH=; OVR_PROWLARR_BRANCH=; OVR_SONARR_VERSION='."\n".$config."\n".$urls, $resolve);
        $this->assertSame(0, $default['rc'], $default['output']);
        $this->assertSame(implode("\n", ['https://services.sonarr.tv/v1/download/main/latest?version=4&os=linux&arch=x64',
            'https://radarr.servarr.com/v1/update/master/updatefile?os=linux&runtime=netcore&arch=x64',
            'https://prowlarr.servarr.com/v1/update/master/updatefile?os=linux&runtime=netcore&arch=x64']), $default['output']);
        $override = $this->msRun($body.'OVR_SONARR_BRANCH=develop; OVR_RADARR_BRANCH=nightly; OVR_PROWLARR_BRANCH=develop; OVR_SONARR_VERSION=5'."\n".$config."\n".$urls, $resolve);
        $this->assertStringContainsAllStrings(['/download/develop/latest?version=5&', '/update/nightly/updatefile?', '/update/develop/updatefile?'], $override['output']);
    }

    public function testJellyfinVersionRegexAcceptsTwoOrThreeSegments(): void
    {
        // Jellyfin's stable tarball moved from a 3-segment version (10.9.11) to a 2-segment one (12.1); a name the resolver
        // cannot read leaves the file name empty and aborts the whole installer.
        $step = $this->msSlice('JF_REPO_BASE="https://repo.jellyfin.org', "\n\t# Resolve the current .NET 8 patch");
        foreach (['jellyfin_12.1-amd64.tar.gz' => 'jellyfin_12.1-amd64.tar.gz', 'jellyfin_10.9.11-amd64.tar.gz' => 'jellyfin_10.9.11-amd64.tar.gz',
            'jellyfin_12.1-arm64.tar.gz' => '', 'jellyfin_12-amd64.tar.gz' => ''] as $listing => $expected) {
            $run = $this->msRun(implode("\n", ['JF_ARCH=amd64; JELLYFIN_INSTALL_ENABLED=1; OVR_JELLYFIN_URL=',
                'fetch_text() { printf "%s\n" '.escapeshellarg('<a href="'.$listing.'">'.$listing.'</a>').'; }',
                $step, 'echo "file=$JF_FILENAME"']));
            if ($expected === '') {
                $this->assertSame(1, $run['rc'], $listing);
                $this->assertStringContainsString('ERR:Could not resolve latest Jellyfin tarball', $run['output']);
                continue;
            }
            $this->assertSame(0, $run['rc'], $run['output']);
            $this->assertSame('file='.$expected, $run['output'], $listing);
        }
    }

    public function testJellyfinWebLinksKeepTrailingSlashWithoutDeadIndexPath(): void
    {
        // The credentials entry, the credentials file and the closing summary all print the web UI link with its trailing slash.
        $expected = 'https://host.example.invalid/user-fixtur01/apps/jellyfin/web/';
        $this->assertStringContainsString('JELLYFIN-URL = '.$expected."\n", $this->msSummaryRun(1)['output']."\n");
        $run = $this->msRun('MEDIA_STACK_CREDENTIALS_FILE="$HOME/.media-stack-credentials.txt"; media_stack_credentials_app_write jellyfin fixtur01 secret',
            ['media_stack_app_key', 'media_stack_credentials_key_set', 'media_stack_credentials_app_write']);
        $this->assertSame(0, $run['rc'], $run['output']);
        $this->assertStringContainsString("JELLYFIN_URL = ".$expected."\n", (string) file_get_contents($run['home'].'/.media-stack-credentials.txt'));

        foreach (['etc/skel/install-media-stack.sh', 'etc/skel/www/userMediaStackPanel.php', 'etc/skel/www/index.php', 'etc/skel/.bashrc'] as $path) {
            $this->assertStringNotContainsString('jellyfin/web/'.'index.html', $this->pmssReadRepoFile($path));
        }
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
            'MEDIA_STACK_APP_BASE=/user-fixtur01/apps',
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
        foreach (array('empty', 'truncated', 'valid', 'wildcard') as $name) {
            $this->pmssEnsureDir($home.'/'.$name);
        }
        $this->pmssWriteFile($home.'/empty/config.xml', '');
        $truncated = "<Config>\n  <Port>7878</Port>\n  <Original>keep these bytes";
        $this->pmssWriteFiles($home, ['truncated/config.xml' => $truncated,
            'valid/config.xml' => "<Config>\n  <Custom>preserved</Custom>\n  <Port>7878</Port>\n  <UrlBase></UrlBase>\n  <BindAddress>127.0.0.1</BindAddress>\n</Config>\n",
            // A config left with the wildcard bind must be brought back to loopback.
            'wildcard/config.xml' => "<Config>\n  <Port>7878</Port>\n  <UrlBase></UrlBase>\n  <BindAddress>*</BindAddress>\n</Config>\n"]);

        $functions = $this->pmssExtractShellFunctions($this->script, array(
            'servarr_config_xml_tag_converge', 'servarr_config_xml_converge',
        ));
        $script = implode("\n", array(
            '#!/usr/bin/env bash', 'set -euo pipefail',
            'HOME='.escapeshellarg($home), 'USERNAME=fixtur01', 'MEDIA_STACK_APP_BASE=/user-fixtur01/apps', 'DRY_RUN=0',
            'log_warn() { echo "WARN:$*"; }', 'log_info() { :; }',
            $functions,
            'for name in empty truncated valid wildcard; do servarr_config_xml_converge radarr "$HOME/$name" 17878 7878; done',
            '',
        ));
        $output = $this->pmssRunShellHarness($script);

        foreach (array('empty', 'truncated', 'valid', 'wildcard') as $name) {
            $config = (string) file_get_contents($home.'/'.$name.'/config.xml');
            $this->assertStringContainsAllStrings(array(
                '<Port>17878</Port>', '<UrlBase>/user-fixtur01/apps/radarr</UrlBase>',
                '<BindAddress>127.0.0.1</BindAddress>',
                '<AuthenticationRequired>Enabled</AuthenticationRequired>',
            ), $config);
            $this->assertStringNotContainsString('<BindAddress>*</BindAddress>', $config);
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
        // The venv requirements helper calls python3 for pip, from the venv, and never the bare python a host may not have.
        $venv = $this->pmssMakeTempDir('pmss-media-venv-');
        $this->pmssWriteFile($venv.'/bin/activate', '');
        $trace = $this->msRun(implode("\n", ['deactivate() { :; }',
            'python3() { echo "python3 $*" >> "$HOME/calls"; }; python() { echo "bare python $*" >> "$HOME/calls"; }',
            'python_venv_install_requirements '.escapeshellarg($venv).' '.escapeshellarg($venv.'/requirements.txt')]), ['python_venv_install_requirements']);
        $this->assertSame("python3 -m pip install -U pip\npython3 -m pip install -r ".$venv."/requirements.txt\n", (string) file_get_contents($trace['home'].'/calls'));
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
        // The install step hands the published hash to the download check and unpacks the runtime into ~/.bin/dotnet.
        $hash = str_repeat('b', 128);
        $step = $this->msSlice("# Install ASP.NET Core (.NET 8)\n", "\nlog_step \"Configuring Servarr authentication...\"");
        $run = $this->msRun(implode("\n", ['ASPDOTNET_URL=https://example.invalid/aspnetcore.tar.gz; ASPDOTNET_SHA512='.$hash,
            'fetch_verified_archive() { printf "%s|" "$@" > "$HOME/fetch-args"; cp '.escapeshellarg($this->msTarball(['dotnet' => 'runtime'], false)).' "$2"; }',
            'append_to_bashrc_custom_if_missing() { :; }', $step]), ['media_stack_home_path_is_safe', 'managed_install_path_reset', 'extract_tgz']);
        $this->assertSame(0, $run['rc'], $run['output']);
        $this->assertSame(['https://example.invalid/aspnetcore.tar.gz', 'aspnetcore.tar.gz', 'ASP.NET runtime', '', $hash, ''],
            explode('|', (string) file_get_contents($run['home'].'/fetch-args')));
        $this->assertSame('runtime', (string) file_get_contents($run['home'].'/.bin/dotnet/dotnet'));
        $this->assertFalse(file_exists($run['home'].'/.bin/dotnet/aspnetcore.tar.gz'));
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
        // Fresh or rerun, the configure step ends with a login, loopback binding and the exposure level the public proxy needs.
        $step = $this->msSlice("echo \"Configuring \${app^^}\"\nif [[ \$DRY_RUN -eq 0 ]]; then\n\tif [ ! -f \"\$datadir/\${app}.ini\" ]",
            'echo "${app^^} configured"');
        $key = 'password';
        $secret = 'dummy&pa\\ss/word#1|2';
        foreach ([false, true] as $rerun) {
            $home = $this->pmssMakeTempDir('pmss-media-run-home-');
            $ini = $home.'/.config/sabnzbd/sabnzbd.ini';
            if ($rerun) {
                $this->pmssWriteFile($ini, "[misc]\nport = 8080\nhost = 0.0.0.0\nusername = old\n".$key." = old\ninet_exposure = 0\nlanguage = de\n");
                chmod($ini, 0600);
            }
            $run = $this->msRun(implode("\n", ['app=sabnzbd; datadir="$HOME/.config/sabnzbd"; mkdir -p "$datadir"; SABNZBD_PORT=18080; SABNZBD_AUTH_USERNAME=fixtur01',
                'SABNZBD_'.strtoupper($key).'='.escapeshellarg($secret), $step]), ['existing_value_from_ini', 'sed_replacement_escape', 'sabnzbd_misc_value_set'], $home);
            $this->assertSame(0, $run['rc'], $run['output']);
            $config = (string) file_get_contents($ini);
            foreach (['username = fixtur01', $key.' = '.$secret, 'inet_exposure = 4', 'host = 127.0.0.1', 'port = 18080',
                'url_base = /user-fixtur01/apps/sabnzbd', 'host_whitelist = host.example.invalid'] as $line) {
                $this->assertSame(1, preg_match('/^'.preg_quote($line, '/').'$/m', $config), $line."\n".$config);
            }
            if ($rerun) {
                $this->assertStringContainsString('language = de', $config);
                $this->assertSame(0600, fileperms($ini) & 0777);
            }
        }
    }

    public function testJellyfinRemoteAccessDisabled(): void
    {
        // A fresh install and a config that already had remote access switched on both end with it off.
        foreach ([false, true] as $existing) {
            $run = $this->msJellyfinStep($this->msTarball(['jellyfin.dll' => 'dll']), $existing, 0);
            $this->assertSame(0, $run['rc'], $run['output']);
            $network = (string) file_get_contents($run['home'].'/.config/jellyfin/config/network.xml');
            $this->assertStringContainsString('<EnableRemoteAccess>false</EnableRemoteAccess>', $network);
            $this->assertStringNotContainsString('<EnableRemoteAccess>true</EnableRemoteAccess>', $network);
            $this->assertStringContainsAllStrings(['<PublicHttpPort>22100</PublicHttpPort>', '<InternalHttpPort>22100</InternalHttpPort>'], $network);
        }
    }

    public function testJellyfinLocalNetworkAddressSet(): void
    {
        $run = $this->msJellyfinStep($this->msTarball(['jellyfin.dll' => 'dll']), false, 0);
        $this->assertSame(0, $run['rc'], $run['output']);
        $network = (string) file_get_contents($run['home'].'/.config/jellyfin/config/network.xml');
        // Jellyfin treats these addresses as local: only loopback is listed, no subnet, and it listens on the account's port only.
        $this->assertSame(1, preg_match('#<LocalNetworkAddresses>(.*?)</LocalNetworkAddresses>#s', $network, $block));
        preg_match_all('#<string>([^<]*)</string>#', $block[1], $addresses);
        $this->assertSame(['127.0.0.1'], $addresses[1]);
        $this->assertStringContainsString('<LocalNetworkSubnets />', $network);
        $this->assertStringContainsAllStrings(['<PublicHttpPort>22100</PublicHttpPort>', '<InternalHttpPort>22100</InternalHttpPort>',
            '<BaseUrl>/user-fixtur01/apps/jellyfin</BaseUrl>', '<EnableUPnP>false</EnableUPnP>'], $network);
    }

    public function testJellyfinAspNetCoreUrlsUsed(): void
    {
        // First-start login setup, start-all and secure-app each start Jellyfin bound to loopback on the port they were given.
        $run = $this->msLaunchRun(false);
        $this->assertSame(0, $run['rc'], $run['output']);
        $tmp = $run['home'].'/.config/jellyfin/data/tmp';
        $this->assertSame(['dotnet urls=http://127.0.0.1:22101 tmp='.$tmp, 'dotnet urls=http://127.0.0.1:22102 tmp='.$tmp,
            'dotnet urls=http://127.0.0.1:22103 tmp='.$tmp], $this->msLines($run['output'], 'dotnet'));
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
        // The account's own temp dir exists when dotnet starts (the stand-in refuses to run without it); a path that cannot be a dir stops the launch.
        $run = $this->msLaunchRun(false);
        $this->assertSame(3, count($this->msLines($run['output'], 'dotnet')), $run['output']);
        $this->assertStringNotContainsString('launch: TMPDIR missing', $run['output']);
        $blocked = $this->msLaunchRun(true);
        $this->assertSame(0, $blocked['rc'], $blocked['output']);
        $this->assertSame([], $this->msLines($blocked['output'], 'dotnet'));
        $this->assertStringNotContainsString('launch: TMPDIR missing', $blocked['output']);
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
        // [account ffmpeg, system ffmpeg, explicit path] => [Jellyfin stays enabled, ffmpeg path handed to Jellyfin]
        foreach ([[['4.4', '', ''], 1, '@home/.bin/ffmpeg'], [['4.3', '', ''], 0, ''], [['4.3', '', '/opt/own/ffmpeg'], 1, '/opt/own/ffmpeg'],
            [['', '4.4', ''], 1, ''], [['4.3', '4.4', ''], 1, ''], [['', '4.3', ''], 0, '']] as [$given, $enabled, $path]) {
            $out = $this->ffmpegFallbackRun($given[0], $given[1], $given[2]);
            $this->assertSame('enabled='.$enabled.' ffmpeg='.str_replace('@home', $out['home'], $path), $this->msLines($out['output'], 'enabled')[0],
                implode('/', $given)."\n".$out['output']);
        }
        $none = $this->ffmpegFallbackRun('4.3', '', '');
        $this->assertStringContainsString('--jellyfin-ffmpeg='.$none['home'].'/.bin/ffmpeg', $none['output']);
    }

    public function testJellyfinFfmpegFallbackSkipsWithoutImplicitDownload(): void
    {
        // No usable FFmpeg: Jellyfin is skipped for this run and nothing is fetched from anywhere.
        foreach ([['', ''], ['4.3', ''], ['', '4.3']] as $given) {
            $out = $this->ffmpegFallbackRun($given[0], $given[1], '');
            $this->assertSame('enabled=0 ffmpeg=', $this->msLines($out['output'], 'enabled')[0], $out['output']);
            $this->assertFalse(file_exists($out['home'].'/calls'), 'something was fetched: '.(string) @file_get_contents($out['home'].'/calls'));
        }
    }

    /** Run the FFmpeg check with account, system and explicit FFmpeg as given ('' = absent); download tools only record that they were called. */
    private function ffmpegFallbackRun(string $accountVersion, string $systemVersion, string $explicit): array
    {
        $home = $this->pmssMakeTempDir('pmss-media-ffmpeg-home-');
        foreach (['.bin/ffmpeg' => $accountVersion, 'system/ffmpeg' => $systemVersion] as $path => $version) {
            if ($version !== '') {
                $this->pmssWriteExecutableFile($home.'/'.$path, "#!/usr/bin/env bash\necho 'ffmpeg version ".$version." Copyright (c) the FFmpeg developers'\n");
            }
        }
        $run = $this->msRun(implode("\n", [
            'JELLYFIN_INSTALL_ENABLED=1; JELLYFIN_SKIP_REASON=; JELLYFIN_MIN_FFMPEG_VERSION=4.4; OVR_JELLYFIN_FFMPEG='.escapeshellarg($explicit),
            'curl() { echo "curl $*" >> "$HOME/calls"; }; wget() { echo "wget $*" >> "$HOME/calls"; }; git() { echo "git $*" >> "$HOME/calls"; }',
            // `command -v ffmpeg` finds the stand-in system FFmpeg, if there is one, whatever the host has installed.
            'command() { if [[ "${1:-}" == -v && "${2:-}" == ffmpeg ]]; then [[ -x "$HOME/system/ffmpeg" ]] && echo "$HOME/system/ffmpeg"; return; fi; builtin command "$@"; }',
            'jellyfin_ffmpeg_configure_fallback',
            'echo "enabled=$JELLYFIN_INSTALL_ENABLED ffmpeg=$OVR_JELLYFIN_FFMPEG"; echo "$JELLYFIN_SKIP_REASON"',
        ]), ['jellyfin_ffmpeg_binary_version', 'jellyfin_ffmpeg_version_usable', 'jellyfin_ffmpeg_configure_fallback'], $home);
        $this->assertSame(0, $run['rc'], $run['output']);
        return $run;
    }

    public function testAutobrrRuntimeUsesLoopbackAndSubpathSettings(): void
    {
        // First-start seed, start-all and secure-app each start Autobrr on loopback, under the account's proxy path, with its own config dir.
        $run = $this->msLaunchRun(false);
        $this->assertSame(0, $run['rc'], $run['output']);
        $config = $run['home'].'/.config/autobrr';
        $this->assertSame(array_map(static function (int $port) use ($config): string {
            return 'autobrr host=127.0.0.1 port='.$port.' base=/user-fixtur01/apps/autobrr/ legacy=false args=--config='.$config;
        }, [23001, 23002, 23003]), $this->msLines($run['output'], 'autobrr'));
    }

    public function testMediaStackCredentialsUseDelugeStylePhpCsprngAndOwnerOnlyFile(): void
    {
        $key = '_'.strtoupper('password');
        $home = $this->pmssMakeTempDir('pmss-media-creds-home-');
        $file = $home.'/.media-stack-credentials.txt';
        // A rerun that skips Jellyfin over a loose old file: the old Jellyfin login is kept and the file ends owner-only.
        $this->pmssWriteFile($file, 'JELLYFIN'.$key." = keepme\n");
        chmod($file, 0644);
        $apps = ['SABNZBD' => 'sab1', 'RADARR' => 'rad1', 'SONARR' => 'son1', 'PROWLARR' => 'pro1', 'AUTOBRR' => 'aut1', 'JELLYFIN' => 'jel1'];
        $assign = implode('; ', array_map(static function (string $app, string $value) use ($key): string { return $app.$key.'='.$value; }, array_keys($apps), $apps));
        $run = $this->msRun(implode("\n", ['MEDIA_STACK_CREDENTIALS_FILE="$HOME/.media-stack-credentials.txt"; umask 000',
            'for i in 1 2 3; do media_stack_password_generate; done',
            'SABNZBD_AUTH_USERNAME=fixtur01; MEDIA_STACK_AUTH_USERNAME=fixtur01; '.$assign.'; JELLYFIN_INSTALL_ENABLED=0',
            'media_stack_credentials_file_write', 'cat "$MEDIA_STACK_CREDENTIALS_FILE"; echo "mode=$(stat -c %a "$MEDIA_STACK_CREDENTIALS_FILE")"; ls -A "$HOME"']),
            ['media_stack_password_generate', 'media_stack_credentials_file_write'], $home);
        $this->assertSame(0, $run['rc'], $run['output']);
        $generated = array_slice(explode("\n", $run['output']), 0, 3);
        foreach ($generated as $value) {
            $this->assertSame(1, preg_match('/^[ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789_-]{24}$/', $value), $value);
        }
        $this->assertSame(3, count(array_unique($generated)), 'generated values repeat');
        $this->assertStringContainsAllStrings(['SABNZBD'.$key.' = sab1', 'RADARR'.$key.' = rad1', 'JELLYFIN'.$key.' = keepme', 'mode=600'], $run['output']);
        $this->assertStringNotContainsString('jel1', $run['output']);
        $this->assertSame([], glob($home.'/.media-stack-credentials.txt.pmss.*'));
        // With Jellyfin installed its entry is the web link and the new login.
        $again = $this->msRun('MEDIA_STACK_CREDENTIALS_FILE="$HOME/.media-stack-credentials.txt"; SABNZBD_AUTH_USERNAME=u; MEDIA_STACK_AUTH_USERNAME=u; '.$assign
            .'; JELLYFIN_INSTALL_ENABLED=1; media_stack_credentials_file_write; cat "$MEDIA_STACK_CREDENTIALS_FILE"', ['media_stack_credentials_file_write']);
        $this->assertStringContainsAllStrings(['JELLYFIN_URL = https://host.example.invalid/user-fixtur01/apps/jellyfin/web/', 'JELLYFIN'.$key.' = jel1'], $again['output']);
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
        // A login change that times out, is refused, or leaves the API open to anyone is a failed seed: non-zero, no auth marked done.
        $timeout = $this->servarrSeedRun('000', '401');
        $this->assertSame('rc=1', $timeout['rc']);
        // The login is recorded before the change is sent (a change that times out can still be applied by the app).
        $this->assertOrderedStrings(['login-recorded', 'put-sent'], $timeout['trace']);
        $this->assertStringNotContainsString('tag:AuthenticationMethod=Forms', $timeout['trace']);
        foreach ([['200', '200'], ['200', '000'], ['500', '401'], ['401', '401']] as [$put, $open]) {
            $failed = $this->servarrSeedRun($put, $open);
            $this->assertSame('rc=1', $failed['rc'], 'change '.$put.', unauthenticated '.$open);
            $this->assertStringNotContainsString('tag:AuthenticationMethod=Forms', $failed['trace'], 'change '.$put.', unauthenticated '.$open);
        }
        $done = $this->servarrSeedRun('200', '401');
        $this->assertSame('rc=0', $done['rc']);
        $this->assertStringContainsString('tag:AuthenticationMethod=Forms', $done['trace']);
        $payload = json_decode($done['payload'], true);
        $this->assertSame(['forms', 'enabled', 'pw'], [$payload['authenticationMethod'], $payload['authenticationRequired'], $payload['password']]);
    }

    /** servarr_auth_seed against stand-in curl and tmux: the login change answers $putCode, the unauthenticated probe answers $openCode. */
    private function servarrSeedRun(string $putCode, string $openCode): array
    {
        $home = $this->pmssMakeTempDir('pmss-media-seedfail-home-');
        $bin = $this->pmssMakeTempDir('pmss-media-seedfail-bin-');
        $this->pmssWriteFile($home.'/.config/radarr/config.xml', "<Config><ApiKey>0123456789abcdef0123456789abcdef</ApiKey></Config>\n");
        $this->pmssWriteExecutableFile($bin.'/tmux', "#!/usr/bin/env bash\nexit 0\n");
        $this->pmssWriteExecutableFile($bin.'/curl', <<<'BASH'
#!/usr/bin/env bash
while [[ $# -gt 0 ]]; do
    case "$1" in
        -o) output="$2"; shift 2 ;;
        -w) code=1; shift 2 ;;
        -X) method="$2"; shift 2 ;;
        --data-binary) payload="${2#@}"; shift 2 ;;
        --max-time|-H|--config) shift 2 ;;
        *) shift ;;
    esac
done
if [[ "${method:-}" == PUT ]]; then cp "$payload" "$HOME/payload.json"; echo put-sent >> "$HOME/trace"; printf '%s' "$PUT_CODE"; exit 0; fi
if [[ -n "${code:-}" ]]; then printf '%s' "$OPEN_CODE"; exit 0; fi
if [[ -n "${output:-}" && "$output" != /dev/null ]]; then printf '{"updateMechanism":"script","updateScriptPath":""}\n' > "$output"; fi
exit 0
BASH
        );
        $run = $this->msRun(implode("\n", ['export PATH='.escapeshellarg($bin).':"$PATH" PUT_CODE='.$putCode.' OPEN_CODE='.$openCode,
            'MEDIA_STACK_CREDENTIALS_FILE="$HOME/.media-stack-credentials.txt"; DOTNET_ROOT_PATH=/opt/dotnet; MEDIA_STACK_APP_START_WAIT=3; MEDIA_STACK_APP_START_CEILING=30; MEDIA_STACK_AUTH_USERNAME=pmss; PMSS_MEDIA_STACK_SEED_PRIVATE=1',
            'servarr_config_auth_configured() { return 1; }; media_stack_credentials_value() { :; }; media_stack_app_key() { printf "%s" "$1"; }; sleep() { :; }',
            'servarr_config_xml_tag_converge() { printf "tag:%s=%s\n" "$2" "$3" >> "$HOME/trace"; }; media_stack_credentials_app_write() { echo login-recorded >> "$HOME/trace"; }',
            'rc=0; servarr_auth_seed radarr Radarr Radarr.dll 17878 v3 pw --nobrowser || rc=$?; echo "rc=$rc"']),
            ['media_stack_session_owned', 'media_stack_session_kill_owned', 'media_stack_wait_http_ok', 'media_stack_http_code', 'servarr_api_key_curl_config_write',
                'servarr_api_key_curl_config_wait', 'servarr_auth_payload_write', 'servarr_host_config_url', 'servarr_seed_log_fatal', 'media_stack_auth_seed_cleanup',
                'servarr_auth_seed_cleanup', 'servarr_auth_seed'], $home);
        $this->assertSame(0, $run['rc'], $run['output']);
        $lines = $this->msLines($run['output'], 'rc');
        return ['rc' => $lines[count($lines) - 1], 'trace' => (string) @file_get_contents($home.'/trace'), 'payload' => (string) @file_get_contents($home.'/payload.json')];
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
    }

    public function testJellyfinLibraryPathGuidanceIsPrinted(): void
    {
        // The closing summary names the media folder Jellyfin should use and tells the customer to type it, since Jellyfin cannot list /home.
        $installed = $this->msSummaryRun(1);
        $this->assertStringContainsString('JELLYFIN-MEDIA-PATH = '.$installed['home'].'/data'."\n", $installed['output']."\n");
        $this->assertSame(1, preg_match('#^JELLYFIN-LIBRARY-GUIDANCE = .*/home.*$#m', $installed['output']), $installed['output']);
        $skipped = $this->msSummaryRun(0);
        $this->assertStringContainsString('JELLYFIN-SKIPPED = no ffmpeg', $skipped['output']);
        $this->assertStringNotContainsString('JELLYFIN-MEDIA-PATH', $skipped['output']);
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
        // The first-start install and a secure-app retry both write the path before the login setup starts Jellyfin.
        $install = $this->msJellyfinStep($this->msTarball(['jellyfin.dll' => 'dll']), false, 0, '/opt/a&b/ffmpeg');
        $this->assertSame(0, $install['rc'], $install['output']);
        $this->assertStringContainsString('encoder-set-before-seed', $install['output']);
        $this->assertStringContainsString('encoder-set-before-seed', $this->msLaunchRun(false)['output']);
    }

    public function testJellyfinFfmpegPreflightRunsBeforeDataLossPrompt(): void
    {
        // A run that will skip Jellyfin (no usable FFmpeg) never offers to delete the Jellyfin config, so an answer of y cannot wipe it for nothing.
        $step = $this->msSlice('# Detect Architecture', "\n\tif [[ \$DRY_RUN -eq 0 ]]; then\n\t\tconfig_dirs=");
        foreach ([['4.3', 0, 0, false], ['4.4', 1, 1, true]] as [$version, $enabled, $reset, $asked]) {
            $home = $this->pmssMakeTempDir('pmss-media-preflight-home-');
            $this->pmssWriteExecutableFile($home.'/.bin/ffmpeg', "#!/usr/bin/env bash\necho 'ffmpeg version ".$version." Copyright (c) the FFmpeg developers'\n");
            $this->pmssWriteFile($home.'/.config/jellyfin/state.fixture', 'customer data');
            $run = $this->msRun(implode("\n", [
                'JELLYFIN_INSTALL_ENABLED=1; JELLYFIN_CONFIG_RESET=0; JELLYFIN_SKIP_REASON=; JELLYFIN_MIN_FFMPEG_VERSION=4.4; OVR_JELLYFIN_FFMPEG=',
                'jellyfin_sqlite_preflight() { :; }; command() { if [[ "${1:-}" == -v && "${2:-}" == ffmpeg ]]; then return 1; fi; builtin command "$@"; }',
                'preflight() {', $step, '}', 'preflight <<< y', 'echo "enabled=$JELLYFIN_INSTALL_ENABLED reset=$JELLYFIN_CONFIG_RESET"',
            ]), ['jellyfin_ffmpeg_binary_version', 'jellyfin_ffmpeg_version_usable', 'jellyfin_ffmpeg_configure_fallback'], $home);
            $this->assertSame(0, $run['rc'], $run['output']);
            $this->assertStringContainsString('enabled='.$enabled.' reset='.$reset, $run['output'], 'FFmpeg '.$version);
            $this->assertSame($asked, strpos($run['output'], 'WARNING:') !== false, 'FFmpeg '.$version.' prompt');
            $this->assertSame('customer data', file_get_contents($home.'/.config/jellyfin/state.fixture'));
        }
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
            if ($case[1] === 1 && $case[2] === 0) {
                $this->assertStringContainsString('Jellyfin users, metadata, and watch state will be lost.', $output);
            }
            $this->assertSame('preserved', file_get_contents($state));
            if ($case[1] === 1 && $case[3] === 0) {
                $this->assertStringContainsString('Leaving existing Jellyfin config untouched; skipping Jellyfin for this run.', $output);
            }
        }
    }

    public function testJellyfinConfigResetWaitsForDownloadedBuild(): void
    {
        // The customer's Jellyfin data is deleted only after a build was downloaded and unpacked: a failed download or a broken archive keeps it.
        $broken = $this->pmssMakeTempDir('pmss-media-broken-archive-').'/app.tar.gz';
        $this->pmssWriteFile($broken, 'not a tarball');
        foreach ([['', 'download fails'], [$broken, 'archive cannot be unpacked']] as [$archive, $label]) {
            $run = $this->msJellyfinStep($archive, true, 1);
            $this->assertTrue($run['rc'] !== 0, $label);
            $this->assertSame('customer data', file_get_contents($run['home'].'/.config/jellyfin/state.fixture'), $label);
            $this->assertStringNotContainsString('seeded', $run['output'], $label);
        }
        $good = $this->msTarball(['jellyfin.dll' => 'dll']);
        $reset = $this->msJellyfinStep($good, true, 1);
        $this->assertSame(0, $reset['rc'], $reset['output']);
        $this->assertFalse(file_exists($reset['home'].'/.config/jellyfin/state.fixture'), 'the reset was approved and the build is in hand');
        $this->assertSame('dll', file_get_contents($reset['home'].'/.bin/jellyfin/jellyfin.dll'));
        $this->assertTrue(file_exists($reset['home'].'/.config/jellyfin/config/network.xml'));
        $this->assertStringContainsString('seeded', $reset['output']);
        // Without an approved reset the same install keeps what the customer has.
        $kept = $this->msJellyfinStep($good, true, 0);
        $this->assertSame(0, $kept['rc'], $kept['output']);
        $this->assertSame('customer data', file_get_contents($kept['home'].'/.config/jellyfin/state.fixture'));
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
        // Only the account's own ~/.config/jellyfin is ever removed, and only when HOME is an absolute path; a link there is removed, never followed.
        $outside = $this->pmssMakeTempDir('pmss-media-outside-');
        $this->pmssWriteFile($outside.'/keep.fixture', 'not jellyfin');
        $cwd = $this->pmssMakeTempDir('pmss-media-reset-cwd-');
        $this->pmssWriteFiles($cwd, ['rel/.config/jellyfin/state.fixture' => 'x']);
        $home = $this->pmssMakeTempDir('pmss-media-reset-home-');
        $this->pmssWriteFiles($home, ['.config/jellyfin/state.fixture' => 'x', '.config/other/keep.fixture' => 'y', '.bin/keep.fixture' => 'z']);
        $linked = $this->pmssMakeTempDir('pmss-media-reset-linked-');
        $this->pmssEnsureDir($linked.'/.config');
        $this->assertTrue(symlink($outside, $linked.'/.config/jellyfin'));
        $run = $this->msRun(implode("\n", ['cd '.escapeshellarg($cwd),
            'for h in '.escapeshellarg($home).' rel '.escapeshellarg($linked).' "" /; do HOME="$h"; if jellyfin_config_dir_reset; then echo "result=removed"; else echo "result=refused"; fi; done']),
            ['media_stack_home_path_is_safe', 'jellyfin_config_dir_reset'], $home);
        $this->assertSame(0, $run['rc'], $run['output']);
        $this->assertSame(['result=removed', 'result=refused', 'result=removed', 'result=refused', 'result=refused'], $this->msLines($run['output'], 'result'));
        $this->assertFalse(file_exists($home.'/.config/jellyfin'));
        $this->assertTrue(file_exists($home.'/.config/other/keep.fixture'));
        $this->assertTrue(file_exists($home.'/.bin/keep.fixture'));
        $this->assertTrue(file_exists($cwd.'/rel/.config/jellyfin/state.fixture'));
        $this->assertTrue(file_exists($outside.'/keep.fixture'));
    }

    public function testLighttpdMediaStackFragmentRendererPreservesProxyContracts(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-stack-lighttpd-render-home-');
        $this->pmssEnsureDir($home.'/.lighttpd/custom.d');

        $functions = $this->pmssExtractShellFunctions($this->script, array(
            'media_stack_app_installed', 'lighttpd_media_stack_app_block_write',
            'lighttpd_media_stack_proxy_block_write',
            'lighttpd_media_stack_config_write',
        ));
        $script = implode("\n", array(
            '#!/usr/bin/env bash',
            'set -euo pipefail',
            'HOME='.escapeshellarg($home),
            'USERNAME=fixtur01 MEDIA_STACK_APP_BASE=/user-fixtur01/apps MEDIA_STACK_PUBLIC_BASE=/public-fixtur01',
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

        $expected = array(
            'Location rewriting belongs here via map-urlpath. map-urlpath',
            'also reverse-maps the Set-Cookie Path to the short /<app> form; nginx',
            'proxy_cookie_path restores the external prefix, which only nginx knows.',
            '"^/autobrr$" => "/public-fixtur01/autobrr/"',
            '"^/radarr$" => "/public-fixtur01/radarr/"',
            '"^/sonarr$" => "/public-fixtur01/sonarr/"',
            '"^/prowlarr$" => "/public-fixtur01/prowlarr/"',
            '"^/user-fixtur01/apps/autobrr$" => "/user-fixtur01/apps/autobrr/"',
            '"^/user-fixtur01/apps/prowlarr$" => "/user-fixtur01/apps/prowlarr/"',
        );
        foreach (array('sabnzbd' => 18080, 'radarr' => 17878, 'prowlarr' => 19696, 'sonarr' => 18989, 'autobrr' => 17474, 'jellyfin' => 18096) as $app => $port) {
            // API path from /public-fixtur01/<app>, mapped onto the account-path base URL.
            $expected[] = '$HTTP["url"] =~ "^/'.$app.'($|/)" {';
            $expected[] = '"port" => '.$port;
            $expected[] = '"/'.$app.'" => "/user-fixtur01/apps/'.$app.'"';
            // Browser path behind the panel login; the panel login stays out of the app except Jellyfin's own scheme.
            $expected[] = '$HTTP["url"] =~ "^/user-fixtur01/apps/'.$app.'($|/)" {';
            if ($app === 'jellyfin') {
                // Its own scheme and login: no lighttpd login, but a cached panel Basic header is removed before the proxy.
                array_push($expected, 'auth.require = ()', '$REQUEST_HEADER["Authorization"] =~ "^Basic " {', 'setenv.set-request-header = ( "Authorization" => "" )');
            } else {
                $expected[] = 'setenv.set-request-header = ( "Authorization" => "" )';
            }
            $expected[] = '"port" => '.$port;
        }
        $this->assertSequence($expected, $withJellyfin);
        $this->assertStringNotContainsString('"/public-fixtur01/', preg_replace('/^url\.redirect.*?^\)$/ms', '', $withJellyfin), 'only the redirects name the public path');
        $this->assertSame(1, substr_count($withJellyfin, 'auth.require = ()'));
        $this->assertSame(12, substr_count($withJellyfin, '"upgrade" => "enable"'));
        $this->assertSame(10, substr_count($withoutJellyfin, '"upgrade" => "enable"'));
        $this->assertStringNotContainsString('jellyfin', $withoutJellyfin);
    }

    public function testMoveAppPathsMovesOnlyPmssWrittenBaseUrlsAndRewritesRoutes(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-stack-move-paths-');
        $empty = $this->pmssMakeTempDir('pmss-media-stack-move-none-');
        $files = array(
            '.lighttpd/custom.d/media-stack.conf' => "\$HTTP[\"url\"] =~ \"^/sonarr(\\\$|/)\" {\n}\n",
            '.config/sonarr/config.xml' => "<Config>\n  <Port>18989</Port>\n  <UrlBase>/public-fixtur01/sonarr</UrlBase>\n</Config>\n",
            '.config/prowlarr/config.xml' => "<Config>\n  <Port>19696</Port>\n  <UrlBase>/public-fixtur01/prowlarr</UrlBase>\n</Config>\n",
            '.config/radarr/config.xml' => "<Config>\n  <Port>17878</Port>\n  <UrlBase>/mine</UrlBase>\n</Config>\n",
            '.config/sabnzbd/sabnzbd.ini' => "[misc]\nport = 18080\nurl_base = /public-fixtur01/sabnzbd\npassword = keep\n",
            '.config/autobrr/config.toml' => "port = 17474\nbaseUrl = \"/public-fixtur01/autobrr/\"\n",
            '.bashrc.custom' => "alias autobrr='tmux new-session -d -s \"autobrr\" \"AUTOBRR__BASE_URL=/public-\$(id -un)/autobrr/ x\"'\n",
            'bin/mediaStackLinks.sh' => $this->pmssReadRepoFile('etc/skel/bin/mediaStackLinks.sh'),
        );
        foreach ($files as $path => $content) {
            $this->pmssWriteRelativeFile($home, $path, $content);
        }
        chmod($home.'/.config/sabnzbd/sabnzbd.ini', 0600);
        // The links the apps hold about each other, as they sat in the databases when the apps were at the old base URLs.
        $withDatabases = trim((string) shell_exec('command -v sqlite3 2>/dev/null')) !== '';
        if ($withDatabases) {
            $this->pmssExecShellCommand('sqlite3 '.escapeshellarg($home.'/.config/prowlarr/prowlarr.db').' '.escapeshellarg('CREATE TABLE Applications (Id INTEGER PRIMARY KEY, Name TEXT, Settings TEXT);'
                ."INSERT INTO Applications (Name, Settings) VALUES ('Sonarr', '{\"prowlarrUrl\": \"http://127.0.0.1:19696/public-fixtur01/prowlarr\", \"baseUrl\": \"http://127.0.0.1:18989/public-fixtur01/sonarr\"}');"
                ."INSERT INTO Applications (Name, Settings) VALUES ('Radarr', '{\"prowlarrUrl\": \"http://127.0.0.1:19696/public-fixtur01/prowlarr\", \"baseUrl\": \"http://127.0.0.1:17878/public-fixtur01/radarr\"}');"));
        }
        $functions = $this->pmssExtractShellFunctions($this->script, array(
            'sed_replacement_escape', 'sabnzbd_misc_value_set', 'existing_value_from_ini', 'existing_port_from_ini',
            'existing_port_from_xml_tag', 'media_stack_app_installed', 'media_stack_literal_replace', 'media_stack_jellyfin_base_move',
            'media_stack_autobrr_alias_converge', 'lighttpd_media_stack_app_block_write',
            'lighttpd_media_stack_proxy_block_write', 'lighttpd_media_stack_config_write', 'media_stack_apps_on_account_path',
            'media_stack_links_move', 'media_stack_route_anchor_repair', 'media_stack_move_app_paths',
        ));
        $script = implode("\n", array(
            '#!/usr/bin/env bash', 'set -Eeuo pipefail',
            'HOME='.escapeshellarg($home),
            'MEDIA_STACK_APP_BASE=/user-fixtur01/apps MEDIA_STACK_PUBLIC_BASE=/public-fixtur01 AUTOBRR_BASE_URL=/user-fixtur01/apps/autobrr/',
            'JELLYFIN_CONFIG_DIR="$HOME/.config/jellyfin/config"',
            'log_info() { :; }', 'log_warn() { echo "WARN:$*"; }', 'log_err() { echo "ERR:$*"; }', 'log_ok() { echo "OK:$*"; }',
            'pick_existing_or_reserved_port() { printf "%s" "$1"; }',
            'media_stack_session_owned() { return 1; }',
            'media_stack_lighttpd_restart() { echo LIGHTTPD-RESTARTED; }',
            $functions,
            'media_stack_move_app_paths',
            'cp -a "$HOME/.config" "$HOME/.config-after-first"',
            'media_stack_move_app_paths',
            'HOME='.escapeshellarg($empty).' media_stack_move_app_paths',
            '',
        ));

        $output = $this->pmssRunShellHarness($script);

        $this->assertSame(1, substr_count($output, 'LIGHTTPD-RESTARTED'), 'only the run that moved something reloads the routes; the second run and a home without media stack are no-ops');
        foreach (array('sonarr/config.xml', 'prowlarr/config.xml', 'radarr/config.xml', 'sabnzbd/sabnzbd.ini', 'autobrr/config.toml') as $path) {
            $this->assertSame((string) file_get_contents($home.'/.config-after-first/'.$path), (string) file_get_contents($home.'/.config/'.$path), 'second run leaves '.$path);
        }
        $this->assertSame(array('.', '..'), scandir($empty), 'a home without media stack gets nothing');
        $this->assertStringNotContainsString('ERR:', $output);
        $read = function ($path) use ($home) { return (string) file_get_contents($home.'/'.$path); };
        $this->assertStringContainsString('<UrlBase>/user-fixtur01/apps/sonarr</UrlBase>', $read('.config/sonarr/config.xml'));
        $this->assertStringContainsString('<UrlBase>/user-fixtur01/apps/prowlarr</UrlBase>', $read('.config/prowlarr/config.xml'));
        $this->assertStringContainsString('<UrlBase>/mine</UrlBase>', $read('.config/radarr/config.xml'), 'a base URL the account chose stays');
        $this->assertStringContainsString("url_base = /user-fixtur01/apps/sabnzbd\npassword = keep\n", $read('.config/sabnzbd/sabnzbd.ini'));
        $this->assertSame(0600, fileperms($home.'/.config/sabnzbd/sabnzbd.ini') & 0777, 'the file keeps its mode');
        $this->assertStringContainsString('baseUrl = "/user-fixtur01/apps/autobrr/"', $read('.config/autobrr/config.toml'));
        $this->assertStringContainsString('AUTOBRR__BASE_URL=/user-$(id -un)/apps/autobrr/ x', $read('.bashrc.custom'));
        $routes = $read('.lighttpd/custom.d/media-stack.conf');
        foreach (array('sonarr' => 18989, 'prowlarr' => 19696, 'radarr' => 17878, 'sabnzbd' => 18080, 'autobrr' => 17474) as $app => $port) {
            $this->assertSequence(array('"^/user-fixtur01/apps/'.$app.'($|/)"', '"port" => '.$port), $routes);
        }
        $this->assertStringNotContainsString('jellyfin', $routes, 'Jellyfin is not installed in this fixture');
        $this->assertSame(array(), glob($home.'/.config/*/*.pmss.*'), 'no temporary files are left');
        if ($withDatabases) {
            $settings = function ($name) use ($home) {
                return trim($this->pmssExecShellCommand('sqlite3 '.escapeshellarg($home.'/.config/prowlarr/prowlarr.db')." \"SELECT Settings FROM Applications WHERE Name = '$name'\"")['output']);
            };
            $this->assertSame('{"prowlarrUrl": "http://127.0.0.1:19696/user-fixtur01/apps/prowlarr", "baseUrl": "http://127.0.0.1:18989/user-fixtur01/apps/sonarr"}', $settings('Sonarr'), 'the moved apps\' links follow');
            $this->assertSame('{"prowlarrUrl": "http://127.0.0.1:19696/user-fixtur01/apps/prowlarr", "baseUrl": "http://127.0.0.1:17878/public-fixtur01/radarr"}', $settings('Radarr'), 'the link to the app whose base URL the account chose stays');
            $this->assertTrue(is_file($home.'/.config/prowlarr/prowlarr.db.pmss-links.bak'), 'the edited database keeps a copy');
        }
    }

    public function testMediaStackRoutesMatchTheBareAddressAndOlderFragmentsAreRepaired(): void
    {
        $write = ['media_stack_app_installed', 'lighttpd_media_stack_app_block_write', 'lighttpd_media_stack_proxy_block_write', 'lighttpd_media_stack_config_write'];
        $ports = 'MEDIA_STACK_APP_BASE=/user-fixtur01/apps MEDIA_STACK_PUBLIC_BASE=/public-fixtur01; SABNZBD_PORT=18080; RADARR_PORT=17878; PROWLARR_PORT=19696; SONARR_PORT=18989; AUTOBRR_PORT=17474; JELLYFIN_PORT=18096';
        $home = $this->pmssMakeTempDir('pmss-media-routes-');
        $target = $home.'/.lighttpd/custom.d/media-stack.conf';
        $this->pmssWriteFile($target, '');
        $run = $this->msRun(implode("\n", [$ports, 'mkdir -p "$HOME/.config/jellyfin"', 'lighttpd_media_stack_config_write "$HOME/.lighttpd/custom.d/media-stack.conf"']), $write, $home);
        $this->assertSame(0, $run['rc'], $run['output']);
        $written = (string) file_get_contents($target);

        // Every route condition takes the app address with and without its trailing slash, and nothing longer.
        preg_match_all('/^\$HTTP\["url"\] =~ "(\^[^"]+)" \{$/m', $written, $conditions);
        $this->assertTrue(count($conditions[1]) >= 12, $written);
        foreach ($conditions[1] as $pattern) {
            $address = substr($pattern, 1, strpos($pattern, '(') - 1);
            foreach ([$address, $address.'/', $address.'/web/'] as $url) $this->assertSame(1, preg_match('#'.$pattern.'#', $url), $pattern.' '.$url);
            $this->assertSame(0, preg_match('#'.$pattern.'#', $address.'x'), $pattern);
        }

        // An install written with the literal dollar is put right in place, once; other lines and the mode stay.
        $older = str_replace('($|/)" {', '(\$|/)" {', $written)."# customer note (\\$|/)\n";
        file_put_contents($target, $older);
        chmod($target, 0640);
        $repair = "media_stack_lighttpd_restart() { echo LIGHTTPD-RESTARTED; }\nmedia_stack_route_anchor_repair; echo FIRST=\$?; media_stack_route_anchor_repair; echo AGAIN=\$?";
        $run = $this->msRun($repair, ['media_stack_route_anchor_repair'], $home);
        $this->assertStringContainsString("LIGHTTPD-RESTARTED\nFIRST=0\nAGAIN=0", $run['output']);
        $this->assertSame(1, substr_count($run['output'], 'LIGHTTPD-RESTARTED'), 'a second run changes nothing and restarts nothing');
        clearstatcache();
        $this->assertSame($written."# customer note (\\$|/)\n", (string) file_get_contents($target));
        $this->assertSame(0640, fileperms($target) & 0777);
        unlink($target);
        symlink($this->pmssWriteFile($home.'/elsewhere.conf', $older), $target);
        $run = $this->msRun($repair, ['media_stack_route_anchor_repair'], $home);
        $this->assertStringNotContainsString('LIGHTTPD-RESTARTED', $run['output'], 'a link is left alone');
        $this->assertSame($older, (string) file_get_contents($home.'/elsewhere.conf'));
    }

    public function testMoveStepRepairsAnOlderFragmentAlreadyOnTheAccountPath(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-move-repair-');
        $target = $home.'/.lighttpd/custom.d/media-stack.conf';
        $this->pmssWriteFile($target, '$HTTP["url"] =~ "^/user-fixtur01/apps/jellyfin(\$|/)" {'."\n}\n");
        $run = $this->msRun(implode("\n", ['MEDIA_STACK_APP_BASE=/user-fixtur01/apps', 'media_stack_apps_on_account_path() { :; }', 'media_stack_links_move() { :; }',
            'media_stack_lighttpd_restart() { echo LIGHTTPD-RESTARTED; }', 'media_stack_move_app_paths', 'media_stack_move_app_paths']),
            ['media_stack_route_anchor_repair', 'media_stack_move_app_paths'], $home);
        $this->assertSame(0, $run['rc'], $run['output']);
        $this->assertSame(1, substr_count($run['output'], 'LIGHTTPD-RESTARTED'), $run['output']);
        $this->assertSame('$HTTP["url"] =~ "^/user-fixtur01/apps/jellyfin($|/)" {'."\n}\n", (string) file_get_contents($target));

        // A change that cannot be written fails the step, so the account is not recorded as done; the links still move.
        $older = '$HTTP["url"] =~ "^/user-fixtur01/apps/jellyfin(\$|/)" {'."\n}\n";
        file_put_contents($target, $older);
        $run = $this->msRun(implode("\n", ['MEDIA_STACK_APP_BASE=/user-fixtur01/apps', 'media_stack_apps_on_account_path() { :; }',
            'media_stack_links_move() { echo LINKS-MOVED; }', 'media_stack_lighttpd_restart() { echo LIGHTTPD-RESTARTED; }',
            'log_err() { echo "$*"; }', 'sed() { return 4; }', 'media_stack_move_app_paths || echo MOVE-FAILED']),
            ['media_stack_route_anchor_repair', 'media_stack_move_app_paths'], $home);
        foreach (['Could not repair the routes', 'LINKS-MOVED', 'MOVE-FAILED'] as $line) $this->assertStringContainsString($line, $run['output']);
        $this->assertStringNotContainsString('LIGHTTPD-RESTARTED', $run['output']);
        $this->assertSame($older, (string) file_get_contents($target));
    }

    public function testLighttpdMediaStackFragmentWriteIsAtomic(): void
    {
        // A fragment that cannot be written or moved into place leaves the customer's current fragment as it was, with no temp file beside it.
        foreach (['write fails' => 'mkdir "$target.pmss.$$"', 'move fails' => 'mv() { return 1; }', 'works' => ':'] as $scenario => $setup) {
            $home = $this->pmssMakeTempDir('pmss-media-fragment-home-');
            $this->pmssWriteFile($home.'/.lighttpd/custom.d/media-stack.conf', "current fragment\n");
            $run = $this->msRun(implode("\n", ['SABNZBD_PORT=18080; RADARR_PORT=17878; PROWLARR_PORT=19696; SONARR_PORT=18989; AUTOBRR_PORT=17474; JELLYFIN_PORT=18096',
                'target="$HOME/.lighttpd/custom.d/media-stack.conf"', $setup, 'rc=0; lighttpd_media_stack_config_write "$target" || rc=$?; echo "rc=$rc"']),
                ['media_stack_app_installed', 'lighttpd_media_stack_app_block_write', 'lighttpd_media_stack_proxy_block_write', 'lighttpd_media_stack_config_write'], $home);
            $this->assertSame(0, $run['rc'], $run['output']);
            $fragment = (string) file_get_contents($home.'/.lighttpd/custom.d/media-stack.conf');
            if ($scenario === 'works') {
                $this->assertStringContainsString('rc=0', $run['output']);
                $this->assertStringContainsString('"port" => 17474', $fragment);
                $this->assertStringNotContainsString('current fragment', $fragment);
            } else {
                $this->assertStringContainsString('rc=1', $run['output'], $scenario);
                $this->assertSame("current fragment\n", $fragment, $scenario);
            }
            if ($scenario !== 'write fails') {
                $this->assertSame([], glob($home.'/.lighttpd/custom.d/*.pmss.*'), $scenario);
            }
        }
    }

    public function testHomePathGuardRunsBeforeLogFileCreation(): void
    {
        // An unsafe HOME is refused before the installer creates its log, so nothing is written under a path the account did not choose.
        $script = escapeshellarg($this->pmssRepoPath('etc/skel/install-media-stack.sh'));
        foreach (['relative/home' => 'HOME=relative/home', 'unset' => 'env -u HOME'] as $label => $setup) {
            $cwd = $this->pmssMakeTempDir('pmss-media-guard-cwd-');
            $result = $this->pmssExecShellCommand('cd '.escapeshellarg($cwd).' && '.$setup.' /bin/bash '.$script.' --uninstall');
            $this->assertTrue($result['rc'] !== 0, $label.': '.$result['output']);
            $this->assertSame([], array_values(array_diff(scandir($cwd), ['.', '..'])), $label.' left files behind');
        }
        $this->assertStringContainsString('Refusing to run media stack installer with unsafe HOME: relative/home',
            $this->pmssExecShellCommand('cd '.escapeshellarg($cwd).' && HOME=relative/home /bin/bash '.$script.' --uninstall')['output']);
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
        // --secure-app secures one installed app and nothing else: no dependency check, no release lookup, no download (every such tool records a call).
        $home = $this->pmssMakeTempDir('pmss-media-secure-home-');
        $bin = $this->pmssMakeTempDir('pmss-media-secure-bin-');
        $this->pmssWriteExecutableFile($home.'/.bin/dotnet/dotnet', "#!/usr/bin/env bash\nexit 0\n");
        $this->pmssWriteFiles($home, ['.bin/Radarr/Radarr.dll' => 'dll',
            '.config/radarr/config.xml' => "<Config>\n  <AuthenticationMethod>Forms</AuthenticationMethod>\n  <AuthenticationRequired>Enabled</AuthenticationRequired>\n</Config>\n"]);
        foreach (['curl', 'wget', 'dpkg', 'git', 'ss', 'getconf'] as $tool) {
            $this->pmssWriteExecutableFile($bin.'/'.$tool, "#!/usr/bin/env bash\necho \"".$tool." \$*\" >> \"\$HOME/calls\"\nexit 0\n");
        }
        $this->pmssWriteExecutableFile($bin.'/tmux', "#!/usr/bin/env bash\nexit 0\n");
        $run = 'HOME='.escapeshellarg($home).' PATH='.escapeshellarg($bin).':"$PATH" /bin/bash '.escapeshellarg($this->pmssRepoPath('etc/skel/install-media-stack.sh'));
        $secured = $this->pmssExecShellCommand($run.' --secure-app=radarr');
        $this->assertSame(0, $secured['rc'], $secured['output']);
        $this->assertStringContainsString('pmss-media-stack-secured:radarr', $secured['output']);
        $this->assertStringNotContainsString('Checking dependencies', $secured['output']);
        $this->assertFalse(file_exists($home.'/calls'), 'secure-app ran install steps: '.(string) @file_get_contents($home.'/calls'));
        $unknown = $this->pmssExecShellCommand($run.' --secure-app=sickrage');
        $this->assertTrue($unknown['rc'] !== 0, $unknown['output']);
        $this->assertStringNotContainsString('pmss-media-stack-secured', $unknown['output']);
        $this->assertFalse(file_exists($home.'/calls'));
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
        // An earlier install's public-path base URL moves; a base URL the account chose stays.
        $legacyConfig = $home.'/legacy/config.toml';
        $this->pmssWriteFile($legacyConfig, "port = 1\nbaseUrl = \"/public-fixtur01/autobrr/\"\n");
        $functions = $this->pmssExtractShellFunctions($this->script, array('autobrr_configure'));
        $script = implode("\n", array(
            '#!/usr/bin/env bash',
            'set -euo pipefail',
            'MEDIA_STACK_PUBLIC_BASE=/public-fixtur01 AUTOBRR_BASE_URL=/user-fixtur01/apps/autobrr/',
            $functions,
            'autobrr_configure '.escapeshellarg($newConfig).' 23456 newsecret',
            'autobrr_configure '.escapeshellarg($existingConfig).' 34567 newsecret',
            'autobrr_configure '.escapeshellarg($legacyConfig).' 45678 newsecret',
            'cat '.escapeshellarg($newConfig),
            'cat '.escapeshellarg($existingConfig),
            'cat '.escapeshellarg($legacyConfig),
            '',
        ));

        $output = $this->pmssRunShellHarness($script);

        $this->assertStringContainsAllStrings([
            'host = "127.0.0.1"',
            'port = 23456',
            'port = 34567',
            'custom = true',
            'baseUrl = "/user-fixtur01/apps/autobrr/"',
            'baseUrl = "/autobrr/"',
            'baseUrlModeLegacy = false',
            'baseUrlModeLegacy = true',
            'databaseType = "sqlite"',
            'sessionSecret = "newsecret"',
            'sessionSecret = "oldsecret"',
        ], $output);
        $this->assertSame(2, substr_count($output, 'baseUrl = "/user-fixtur01/apps/autobrr/"'));
        $this->assertStringNotContainsString('/public-fixtur01/', $output);
        $this->assertSame(2, substr_count($output, 'baseUrlModeLegacy = false'));
    }

    public function testSourceBashrcIsFailSoft(): void
    {
        // A customer .bashrc that ends in a failure or reads a variable that was never set must not stop the installer when it reloads the shell settings.
        $step = $this->msSlice("set +u\n# shellcheck disable=SC1091\nsource \"\$HOME/.bashrc\"", "\n\necho \"\"\nlog_step \"Starting applications\"");
        foreach (['false', ': "$FIXTURE_NEVER_SET"; true', 'return 1'] as $bashrc) {
            $home = $this->pmssMakeTempDir('pmss-media-bashrc-home-');
            $this->pmssWriteFile($home.'/.bashrc', $bashrc."\n");
            $run = $this->msRun($step."\necho installer-continued", [], $home);
            $this->assertSame(0, $run['rc'], $bashrc.': '.$run['output']);
            $this->assertStringContainsString('installer-continued', $run['output']);
        }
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
    }

    public function testServarrDownloadResolversPreserveUrlContracts(): void
    {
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
        $this->assertTrue(is_dir('/proc/self'), 'the process checks read /proc');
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
        $lines[] = 'running() { [[ "$(cut -d" " -f3 "/proc/$1/stat" 2>/dev/null || echo X)" != [ZX] ]]; }';
        // Wait (bounded) until every stand-in is up instead of sleeping a fixed time.
        $lines[] = 'for _ in $(seq 1 150); do up=0; while read -r name pid; do running "$pid" && up=$((up + 1)); done <"$FIX/pids"; [[ $up -eq '.count($launch).' ]] && break; sleep 0.1; done';
        // A fixture that exits on its own would read as "stopped": prove each one runs before the stop.
        $lines[] = 'while read -r name pid; do running "$pid" || echo "$name was not running before the stop"; done <"$FIX/pids"';
        $lines[] = $action;
        // Wait (bounded) until the set of running stand-ins stops changing: five equal samples in a row.
        $lines[] = 'prev=-1; same=0; for _ in $(seq 1 150); do now=0; while read -r name pid; do running "$pid" && now=$((now + 1)); done <"$FIX/pids"; '
            .'if [[ $now -eq $prev ]]; then same=$((same + 1)); else same=0; prev=$now; fi; [[ $same -ge 5 ]] && break; sleep 0.2; done';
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


    public function testDryRunUrlChecksUseHttpProbeHelpers(): void
    {
        // A URL check asks with a HEAD request first and a one-byte GET when the server refuses HEAD; without curl it uses wget the same way.
        $url = 'https://example.invalid/app.tar.gz';
        foreach ([
            // [tools present, curl HEAD ok, curl GET ok, wget spider ok, wget GET ok] => [reachable, calls made]
            [['curl'], 1, 0, 0, 0, true, ['curl -fsIL --max-time 10 '.$url]],
            [['curl'], 0, 1, 0, 0, true, ['curl -fsIL --max-time 10 '.$url, 'curl -fsSL --max-time 10 -r 0-0 -o /dev/null '.$url]],
            [['curl'], 0, 0, 0, 0, false, ['curl -fsIL --max-time 10 '.$url, 'curl -fsSL --max-time 10 -r 0-0 -o /dev/null '.$url]],
            [['wget'], 0, 0, 1, 0, true, ['wget -q --spider --timeout=10 '.$url]],
            [['wget'], 0, 0, 0, 1, true, ['wget -q --spider --timeout=10 '.$url, 'wget -q -O /dev/null --timeout=10 --tries=1 --max-redirect=5 '.$url]],
            [[], 0, 0, 0, 0, false, []],
        ] as [$tools, $headOk, $getOk, $spiderOk, $wgetGetOk, $reachable, $calls]) {
            $run = $this->msTools($tools, ['HEAD_OK' => $headOk, 'GET_OK' => $getOk, 'SPIDER_OK' => $spiderOk, 'WGET_GET_OK' => $wgetGetOk],
                'if check_url '.escapeshellarg($url).'; then echo reachable; else echo unreachable; fi; calls', ['check_url']);
            $this->assertSame(0, $run['rc'], $run['output']);
            $this->assertSame(array_merge([$reachable ? 'reachable' : 'unreachable'], $calls), explode("\n", $run['output']), implode(',', $tools).$headOk.$getOk.$spiderOk.$wgetGetOk);
        }
        // In a dry run a fetch only checks that the URL answers; no file is written.
        $run = $this->msTools(['curl'], ['HEAD_OK' => 1, 'GET_OK' => 1, 'SPIDER_OK' => 0, 'WGET_GET_OK' => 0],
            'DRY_RUN=1; fetch '.escapeshellarg($url).' "$HOME/out.tar.gz" && echo fetched; [[ ! -e "$HOME/out.tar.gz" ]] && echo nothing-written', ['check_url', 'fetch']);
        $this->assertStringContainsAllStrings(['OK:URL reachable (dry-run)', 'fetched', 'nothing-written'], $run['output']);
    }

    public function testMetadataFetchUsesCurlOrWgetHelper(): void
    {
        // Metadata comes back without the HTTP trailer, with a 20 s limit; wget is the fallback; a failed transfer returns nothing for a parser.
        $url = 'https://example.invalid/releases.json';
        $run = $this->msTools(['curl'], ['BODY' => '{"ok":true}', 'CURL_RC' => 0], 'fetch_text '.escapeshellarg($url).' Releases; echo "|rc=$?"; calls', ['fetch_text']);
        $this->assertSame("{\"ok\":true}|rc=0\ncurl -fsSL --max-time 20 ".$url.' -w'."\n".'%{http_code}', $run['output']);
        $failed = $this->msTools(['curl'], ['BODY' => 'partial', 'CURL_RC' => 22], 'log_err() { echo "ERR:$*" >&2; }; rc=0; out=$(fetch_text '.escapeshellarg($url).' Releases) || rc=$?; echo "out=[$out] rc=$rc"', ['fetch_text']);
        $this->assertStringContainsAllStrings(['out=[] rc=22', 'ERR:Releases metadata lookup failed (curl exit 22, HTTP 000)'], $failed['output']);
        $wget = $this->msTools(['wget'], ['BODY' => '{"ok":true}', 'WGET_RC' => 0], 'fetch_text '.escapeshellarg($url).'; echo; calls', ['fetch_text']);
        $this->assertSame("{\"ok\":true}\nwget -nv -O - --timeout=20 --tries=1 ".$url, $wget['output']);
        $none = $this->msTools([], [], 'rc=0; fetch_text '.escapeshellarg($url).' Releases || rc=$?; echo "rc=$rc"', ['fetch_text']);
        $this->assertStringContainsAllStrings(['neither curl nor wget is available', 'rc=1'], $none['output']);
    }
}
