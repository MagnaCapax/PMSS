<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class UpdateCompressionCharacterizationTest extends TestCase
{
    public function testStartRtorrentReusesSharedProcessLookups(): void
    {
        $this->pmssAssertRepoFileContainsAllStrings('scripts/startRtorrent', [
            "pmssUserWatchdogProcessPids(\$user, '^rtorrent', [], \$rtorrentRc, \$rtorrentOut)",
            "rtorrentProcessExecutorPids(\$user, \$executorRc, \$executorOut)['all']",
        ]);
        $this->pmssAssertRepoFileNotContainsString('scripts/lib/rtorrent/process.php', 'function rtorrentProcess'.'PgrepExact(');
    }

    public function testInlineHelperCompressionContractsStayLocal(): void
    {
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/util/update-step2.php', [
            "pmssRunProfiledStep('Adjusting lighttpd security settings'",
            "runStep('Restricting /etc/lighttpd directory permissions', 'chmod 750 /etc/lighttpd');",
            "logmsg('[SKIP] lighttpd .htpasswd missing; per-user instances manage authentication');",
            "pmssRunProfiledStep('Cleaning mediaarea bootstrap package state'",
            'pmssDpkgStatusIndicatesPresent(pmssRepoMediaareaDpkgStatus())',
            "runStep('Marking repo-mediaarea for deinstallation', \$setSelection);",
        ], [
            'pmssAdjust'.'LighttpdSecurity' => 'update-step2.php should own the lighttpd hardening block directly',
            'pmssCleanup'.'MediaareaBootstrapPackage' => 'update-step2.php should own the mediaarea bootstrap cleanup directly',
            'pmssUpdateStep2Register'.'WebRefreshShutdownGuard' => 'phase-2 should keep one shutdown rescue lifecycle',
            'pmssUpdateStep2Register'.'PermissionShutdownGuard' => 'phase-2 should keep one shutdown rescue lifecycle',
            'pmssUpdateStep2Mark'.'WebRefreshRequired' => 'the pending refresh state should not need setter wrappers',
            'pmssUpdateStep2Mark'.'WebRefreshCompleted' => 'the pending refresh state should not need setter wrappers',
        ]);
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/lib/update/apt.php', [
            "require_once __DIR__.'/distro.php';",
            'pmssDebianReleaseSpecs()[$version] ?? null',
        ], [
            'static $targets = [' => 'apt.php should not keep a second Debian release target table',
        ]);
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/lib/update/runtime/processes.php', [
            "foreach (['TERM' => max(0, \$timeoutSeconds), 'KILL' => 5] as \$signal => \$waitSeconds)",
            "runStep(\$description.' (SIG'.\$signal.')'",
            'graceful stop',
            'processes linger after SIGKILL',
            "\$selector = '-x '.escapeshellarg(\$name).",
            "\$probeCommand = 'pgrep '.\$selector.' >/dev/null 2>&1';",
            'exec($probeCommand, $_, $probeStatus);',
            '[SKIP] {$description} (no {$name} processes)',
            '$deadline = microtime(true) + $waitSeconds;',
            'usleep(250000);',
        ], [
            'function pmssWaitFor'.'ProcessExit(' => 'process wait logic should be localized inside killProcess()',
            'function pmssProcess'.'Running(' => 'process presence checks should stay localized inside killProcess()',
            '$process'.'Running = static function' => 'killProcess() should keep the process probe inline without a local closure',
            '$waitFor'.'ProcessExit = static function' => 'killProcess() should keep the wait loops inline without a local closure',
        ]);
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/lib/update/services/systemd.php', [
            "pmssRefreshManagedPathFile(\n        \$dropinFile",
        ], [
            'file_put_contents($dropinFile' => 'cron drop-ins should not bypass the managed-file refresher',
            'chmod($dropinFile' => 'cron drop-in mode belongs to the managed write path',
        ]);
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/lib/update/systemPrep/systemdSlicesEnsure.php', [
            "pmssRefreshManagedPathFile(\$target, \$raw, 'systemd drop-in'",
        ], [
            'function pmssSystemdDropin'.'Install(' => 'systemd drop-in writes should use the shared managed-file writer directly',
            'pmssWriteManagedPathFile(' => 'systemd drop-ins should have one convergence path through the managed-file refresher',
            '$write'.'FailurePrefix' => 'systemd drop-in writes should not keep a dead temp-write prefix concept',
            'Failed to write'.' temp' => 'systemd drop-in callers should log the single managed-write failure path',
        ]);
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/lib/update/systemPrep/systemdSliceDropins.php', [
            "pmssRefreshManagedPathFile(\$target, \$body, 'systemd drop-in'",
        ], [
            'function pmssSystemdDropin'.'Install(' => 'systemd drop-in writes should use the shared managed-file writer directly',
            'pmssWriteManagedPathFile(' => 'systemd drop-ins should have one convergence path through the managed-file refresher',
            '$write'.'FailurePrefix' => 'systemd drop-in writes should not keep a dead temp-write prefix concept',
            'Failed to write'.' temp' => 'systemd drop-in callers should log the single managed-write failure path',
        ]);
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/lib/update/services/sshd.php', [
            "pmssResolvePathFromEnv('PMSS_CONFIG_DIR', '/etc/seedbox/config').'/template.ssh.service.pmss-starvation.conf'",
        ], ['function pmssSshdStarvation'.'DropinTemplatePath(' => 'the sole drop-in caller should resolve its template directly']);
        $this->pmssAssertRepoFileContainsAllStrings('scripts/lib/lighttpd/proxyFragments.php', [
            "require_once __DIR__.'/proxyRoutes.php';", "require_once __DIR__.'/proxyPorts.php';",
        ]);
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/lib/lighttpd/proxyRoutes.php', [
            "\$fragment .= '\$HTTP[\"url\"] == \"'.\$base",
        ], ['function pmssLighttpdProxyExact'.'RedirectFragment(' => 'the sole redirect renderer should stay with route framing']);
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/lib/lighttpd/watchdogSocketListeners.php', [
            'function pmssLighttpdWatchdogListeningSocketSnapshot(', 'function pmssLighttpdWatchdogSocketPathsFromLines(',
        ], [
            'function pmssLighttpdWatchdogListeningSocketPath'.'s(' => 'callers should consume paths from the status-preserving snapshot',
            'pmssLighttpdWatchdogListeningSocketPath'.'sFromLines(' => 'the parser name should not retain the removed pass-through prefix',
        ]);
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/lib/user/userConfigPolicy.php', [
            'function pmssUserConfigNormaliseToggleValue(',
        ], ['function pmssUserScheduledConfigBackup'.'Enabled(' => 'scheduled backup policy is consumed from its normalized payload']);
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/lib/update/logging.php', [
            "gmdate('Ymd-His')",
            "bin2hex(random_bytes(3))",
            "substr(hash('sha256', \$timestamp.\$host.microtime(true)), 0, 6)",
        ], [
            'function pmssBuild'.'CorrelationId(' => 'logging.php should keep correlation ID generation inside pmssCorrelationId()',
        ]);
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/update.php', [
            "bin2hex(random_bytes(3))",
            "PMSS_CORRELATION_ENV.'='.\$generated",
            'is_readable(VERSION_FILE)',
        ], [
            'function pmssBuild'.'CorrelationId(' => 'update.php should keep correlation ID generation inside pmssCorrelationId()',
            'function pmssInstalledVersion'.'Line(' => 'the snapshot guard should read its sole version marker directly',
        ]);
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/lib/quota/snapshotText.php', [
            "preg_replace('/^([0-9]+)(\\*)?$/', '\$1K\$2', array_slice(\$tokens, 1, 3), -1, \$changed)",
            'array_splice($tokens, 1, 3, $sizes);',
        ], [
            'function pmssQuotaSnapshotNormalize'.'SizeToken(' => 'quotaSnapshot.php should keep bare-size token normalization inside the line normalizer',
        ]);
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/lib/user/torrentPort.php', [
            "pmssRequireRelativeFiles(__DIR__, ['../lighttpd/userConfigApply.php', '../torrentClients/identity.php', 'qbittorrent.php', 'identity.php']);",
            'pmssQbittorrentConfigMutate(',
        ], [
            'function pmssTorrentPort'.'FileWrite(' => 'torrentPort.php should not grow a second qBittorrent file-writer helper',
            '@tempnam($dir, basename($configPath).\'.pmss-tmp-\')' => 'qBittorrent port repair should use the shared config writer instead of an inline temp-file path',
        ]);
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/suspend.php', [
            "/etc/seedbox/config/template.suspended.notice.html",
            "pmssSuspendedFallbackHtml(\$username)",
            "pmssReplaceAccountFile(\$username, \$homeDir, \$suspendRoot.'/index.html', \$html, 0644, true)",
        ], [
            'function pmssRender'.'SuspendedHtml(' => 'suspend.php should keep suspended landing template selection inside pmssCreateSuspendedLanding()',
        ]);
    }

    public function testNginxSubdomainTemplateOutputSnapshot(): void
    {
        require_once dirname(__DIR__, 3).'/lib/nginxConfig/templates.php';
        $templates = \pmssNginxUserSubdomainTemplates();
        $this->assertSame(['public', 'publicSuspended', 'publicMoved'], array_keys($templates));
        $this->assertSame('6e20c14f77230945c86831ecfedaebdab241c3eb1f4c74f351586b594e4f4e78', hash('sha256', $templates['public']));
        $this->assertSame('fbad0d59cc6f243a41b0aa7a142a8766f49c795a779c6a236f92675c9bfcc5e5', hash('sha256', $templates['publicSuspended']));
    }

    public function testUpdateStep2OwnsWebStackConfiguration(): void
    {
        $this->assertTrue(!is_file($this->pmssRepoPath('scripts/lib/update/webStack.php')), 'Expected one-call update/webStack.php helper file to be removed');
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/util/update-step2.php', [
            'function pmssConfigureWebStack(): void',
            "runStep('Post-update nginx configuration refresh', '/scripts/util/createNginxConfig.php --reload')",
            "pmssSystemdUnitActionIfPresent('lighttpd', 'Disabling lighttpd systemd service', 'disable');",
            "if ((int) \$distribution['version'] > 0 && (int) \$distribution['version'] < 10)",
        ], [
            "require_once __DIR__.'/../lib/update/webStack.php';" => 'update-step2.php should stop requiring the removed webStack.php module',
            'update-rc.d lighttpd' => 'update-step2.php aborts unsupported Debian versions before web-stack configuration, so legacy sysvinit branches should stay removed',
        ]);
    }

    public function testRootlessDockerUnitParsingBelongsToDockerMaintenanceModule(): void
    {
        $symbol = 'pmssReadSystemd'.'UnitExecStartBinary';

        $this->pmssAssertRepoFileContainsString('scripts/lib/update/userMaintenance.php', "'users/docker.php'");
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/lib/update/users/dockerInstall.php', [
            'function pmssUserDockerUnitExecBinary(',
            "if (\$trim === '' || strpos(\$trim, 'ExecStart=') !== 0)",
            "return \$parts && \$parts[0] !== '' ? trim(\$parts[0], \"\\\"'\") : null;",
        ], ['function '.$symbol.'(' => 'dockerInstall.php should own rootless Docker unit parsing directly']);
        $this->pmssAssertRepoFileNotContainsString(
            'scripts/lib/update/userMaintenance.php',
            "ExecStart=",
            'userMaintenance.php should not parse rootless Docker units'
        );
    }

    public function testUserConfigKeepsQbittorrentBootstrapInline(): void
    {
        $symbol = 'userConfigure'.'Qbittorrent';

        $this->pmssAssertRepoFileNotContainsFunction('scripts/lib/user/qbittorrent.php', $symbol, 'qbittorrent.php should no longer export a one-call user bootstrap wrapper');
        $this->pmssAssertRepoFileContainsAllStrings('scripts/util/userConfig.php', [
            'template.qbittorrent.conf',
            "pmssQbittorrentApplyUploadThrottle(\$user['name'], \$throttle);",
        ]);
    }

    public function testShowTrafficReusesLocalnetKeysAndKeepsBarInDisplay(): void
    {
        $splitSymbol = 'pmssShowTrafficSplit'.'LocalnetUser';
        $barSymbol = 'pmssShowTrafficRender'.'Bar';

        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/lib/traffic/reportModel.php', [
            'pmssListManagedUsersResult($listUsersScript)',
            'pmssTrafficUserKeyBaseUser($thisUser)',
        ], ['function '.$splitSymbol.'(' => 'showTraffic should reuse shared traffic user-key helpers']);
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/lib/traffic/reportDisplay.php', [
            "str_repeat('#', \$filled)",
            "str_repeat('-', 10 - \$filled)",
        ], [
            'function '.$barSymbol.'(' => 'showTraffic.php should keep the extended output bar rendering in the shared report helper',
        ]);
    }

    public function testStorageToolsShareLsblkDiskInventoryParser(): void
    {
        $symbol = 'pmssStorageHealthDisk'.'InventoryFromLsblk';

        $this->assertTrue(!is_file($this->pmssRepoPath('scripts/lib/storageHealth/disks.php')), 'Expected one-call storageHealth/disks.php helper file to be removed');
        $this->pmssAssertRepoFileContainsAllStrings('scripts/lib/storageHealth/common.php', [
            'function '.$symbol.'(',
            'function pmssStorageHealthDiskInventoryRead(): array',
            'return '.$symbol."((string) (\$result['stdout'] ?? ''));",
        ]);
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/util/storageHealthSnapshot.php', [
            'foreach (pmssStorageHealthDiskInventoryRead() as $disk)',
        ], [
            "preg_split('/\\r?\\n/', trim((string) \$lsblkOut))" => 'snapshot should not keep a local lsblk parser',
            $symbol.'((string) shell_exec' => 'snapshot should check lsblk exit status before parsing inventory output',
        ]);
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/lib/storageBenchmark/device.php', [
            'foreach (pmssStorageHealthDiskInventoryRead() as $meta)',
        ], [
            $symbol.'((string) shell_exec' => 'storageBenchmark.php should check lsblk exit status before parsing inventory output',
        ]);
        $this->pmssAssertRepoFileContainsString('scripts/util/storageBenchmark.php', "require_once __DIR__.'/../lib/storageBenchmark.php';");
        $this->pmssAssertRepoFileNotContainsString('scripts/lib/storageHealth.php', "'disks'", 'storageHealth.php should stop requiring the removed disks.php module');
    }

    public function testStorageHealthSnapshotKeepsJsonAppendsInline(): void
    {
        $wrapperNeedle = '$append'.'Json = static function';

        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/util/storageHealthSnapshot.php', [
            "require_once __DIR__.'/../lib/log.php';",
            '$snapshotEntries[] = pmssStorageHealthSnapshotSmart($disk, $last, $timestamp);',
            '$snapshotEntries[] = $nvme;',
            '$snapshotEntries = array_merge($snapshotEntries, pmssStorageHealthSnapshotRaid($timestamp));',
            'foreach ($snapshotEntries as $entry)',
            'pmssJsonLineAppend($logPath, $entry)',
        ], [$wrapperNeedle => 'storageHealthSnapshot.php should rely on the shared JSONL append helper instead of a local wrapper']);
    }

    public function testStorageHealthSnapshotUsesSharedCliOptionParser(): void
    {
        $helperSymbol = 'pmssStorageHealthSnapshot'.'ParseCli';

        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/util/storageHealthSnapshot.php', [
            "require_once __DIR__.'/../lib/cli/optionParser.php';",
            '$parsed = pmssParseCliTokensOrHelp($argv, ',
            "pmssCliOptionPresent(\$parsed, 'quiet')",
            "pmssCliOptionString(\$parsed, 'json', null, '/var/log/pmss/storage-health.jsonl')",
        ], [
            'function '.$helperSymbol.'(' => 'storageHealthSnapshot.php should use the shared CLI parser without adding a local wrapper',
            "array_pad(explode('=', \$arg, 2), 2, null)",
        ]);
    }

    public function testSharedCompressionSourceContractsStayTableDriven(): void
    {
        $this->pmssAssertRepoFileContractCases([
            'scripts/util/storageBenchmark.php' => [
                'required' => ['exit(storageBenchmarkMain($argv ?? []));'],
            ],
            'scripts/lib/storageBenchmark/cli.php' => [
                'required' => [
                    'function storageBenchmarkMain(array $argv): int',
                    "'--device-runtime'",
                    "'--require-idle'",
                ],
                'forbidden' => [
                    'function consume'.'CliValue(' => 'storageBenchmark.php should keep one shared CLI dispatcher instead of a standalone consume helper',
                ],
            ],
            'scripts/lib/update.php' => [
                'required' => [
                    "pmssSkeletonBase().'/'.\$file",
                    "'version.php'",
                ],
                'forbidden' => [
                    'function pmssSkeleton'.'Path(' => 'update.php should keep skeleton path joins inline inside updateUserFile()',
                    'function update'.'AptSources(' => 'update.php should keep the canonical pmssUpdateAptSources() symbol only',
                    'function generate'.'Motd(' => 'update.php should not keep a dead MOTD wrapper once callers use Motd::motdGenerate() directly',
                ],
            ],
            'scripts/lib/version.php' => [
                'required' => ['function getPmssVersion('],
            ],
            'scripts/lib/update/users/filesystem.php' => [
                'forbidden' => [
                    'function pmssUserPatch'.'TorrentFrontends(' => 'filesystem.php should not restore removed torrent frontend patch wrappers',
                    "require_once '/scripts/lib/user/torrentPort.php';",
                    "is_readable('/scripts/lib/user/torrentPort.php')",
                    'pmssDelugePortEnsureCurrentUser',
                    'pmssQbittorrentPortEnsureCurrentUser',
                ],
            ],
            'scripts/lib/update/users.php' => [
                'required' => [
                    "require_once __DIR__.'/../user/log.php';",
                    "pmssRequireRelativeFiles(__DIR__, [",
                    "'users/filesystem.php'",
                    "'users/rutorrent.php'",
                    "'users/context.php'",
                    "'users/http.php'",
                    "'users/permissions.php'",
                    "'pmssUserConfigureHttp'",
                    "'pmssUserApplySkeletonFiles'",
                    "'pmssUserUpgradeRutorrent'",
                    "'pmssUserRefreshPermissions'",
                ],
                'forbidden' => [
                    'function pmssUserUpgrade'.'Rutorrent(' => 'users.php should stay thin and delegate ruTorrent maintenance',
                    'function pmssBuildUserContext(' => 'users.php should delegate context building to a domain module',
                    'function pmssUserConfigureHttp(' => 'users.php should delegate HTTP maintenance to a domain module',
                    'function pmssUserRefreshPermissions(' => 'users.php should delegate permission refresh to permissions.php',
                    'pmssEnsureLingerAndDocker($user)' => 'users.php should keep single-user refresh limited to environment handlers',
                    'Missing handler' => 'users.php should not keep a dead missing-handler warning branch once domain modules are required directly',
                ],
            ],
            'scripts/lib/update/users/rutorrent.php' => [
                'required' => ['rutorrentAccount.php', 'rutorrentAssets.php', 'rutorrentUpgrade.php', 'rutorrentCompatibility.php'],
            ],
            'scripts/lib/update/users/rutorrentUpgrade.php' => [
                'required' => ['function pmssUserUpgradeRutorrent('],
            ],
            'scripts/lib/update/users/rutorrentCompatibility.php' => [
                'required' => ['function pmssUserMaintainRutorrentPhpCompatibility('],
            ],
            'scripts/lib/update/users/rutorrentAssets.php' => [
                'required' => [
                    'function pmssUserUpdateThemes(',
                    'retrackers.dat',
                    'Creating ruTorrent RSS settings directory',
                ],
                'forbidden' => [
                    'function pmssUserMaintain'.'Retracker(' => 'rutorrentAssets.php should keep retracker cleanup inside pmssUserEnsurePlugins()',
                ],
            ],
            'scripts/lib/update/osRelease.php' => [
                'required' => ["pmssResolvePathFromEnv('PMSS_OS_RELEASE_PATH', '/etc/os-release')"],
                'forbidden' => [
                    'function pmssOsRelease'.'Path(' => 'osRelease.php should keep the os-release path lookup inline inside cache helpers',
                ],
            ],
            'scripts/lib/update/runtime/profile.php' => [
                'required' => [
                    "if (!is_array(\$GLOBALS['PMSS_PROFILE'] ?? null))",
                    "\$GLOBALS['PMSS_PROFILE'][] = \$entry;",
                ],
                'forbidden' => [
                    'function pmssInit'.'ProfileStore(' => 'runtime/profile.php should keep profile-store initialization inside pmssRecordProfile()',
                ],
            ],
            'scripts/lib/update/userMaintenance.php' => [
                'required' => [
                    'Synchronizing per-user htpasswd',
                    'Checking lighttpd instance',
                    "pmssCommandProfileRecord('updateUser '.\$userTrim, '', 'ERR', 1, \$userDuration, false, '',",
                    'Environment (HTTP/ruTorrent/permissions + linger/systemd/rootless Docker)',
                    "'users/docker.php'",
                    "'/scripts/cron/checkLighttpdInstances.php' => ['Lighttpd instance check', 'Checking lighttpd instance', [PMSS_CRON_LOCK_BUSY_EXIT]]",
                    "pmssUserLog(\$userTrim, '[WARN] update-step2 user maintenance aborted: '.\$reason);",
                    'pmssLogJson([',
                ],
                'forbidden' => array_merge([
                    'function pmssRunUser'.'PostCheck(' => 'userMaintenance.php should keep optional htpasswd/lighttpd checks inside pmssUpdateAllUsers()',
                    'function pmssBuild'.'UserMaintenanceProfile(' => 'userMaintenance.php should keep per-user profile payload assembly inside pmssUpdateAllUsers()',
                    "function_exists('pmssUpdateUserEnvironment')" => 'userMaintenance.php should not guard helpers that are required at file load time',
                    "function_exists('pmssLogJson')" => 'userMaintenance.php should log its JSON summary directly through the required logging runtime',
                    "function_exists('pmssUserDockerEnabled')" => 'userMaintenance.php should call the required Docker config helper directly',
                ], array_fill_keys([
                    "if (!function_exists('pmssRunAndLog'))",
                    "if (!function_exists('pmssUpdateAllUsers'))",
                    "if (!function_exists('pmssEnsureLingerAndDocker'))",
                    "if (!function_exists('pmssEnsureRootlessDockerInstalled'))",
                    "if (!function_exists('pmssEnsureDockerDependencies'))",
                ], 'userMaintenance.php should not keep dead self-guard wrappers once runtime callers use require_once')),
            ],
            'scripts/lib/update/users/maintenanceAccount.php' => [
                'required' => [
                    "pmssCommandProfileRecord('updateUser '.\$userTrim, '', \$lighttpdFailed ? 'ERR' : 'OK', \$lighttpdFailed ? 1 : 0, \$userDuration, false);",
                ],
                'ordered' => [[
                    'needles' => [
                        'if (!pmssUpdateUserEnvironment($userTrim, $rutorrentIndexSha, $environmentReason)) {',
                        'pmssEnsureLingerAndDocker($userTrim);',
                        'foreach ($postChecks as $helperPath => [, $label, $skipExitCodes])',
                    ],
                    'missingPrefix' => 'Missing user-maintenance phase: ',
                    'orderPrefix' => 'User-maintenance phase order changed at: ',
                ]],
            ],
            'scripts/lib/update/users/docker.php' => [
                'required' => [
                    "require_once dirname(__DIR__, 2).'/user/rootlessDockerConfig.php';",
                    "'dockerDependencies.php'",
                ],
                'forbidden' => [
                    'function pmssWrite'.'DockerDaemonConfig(' => 'daemon.json convergence should not grow a second local writer',
                    'pmssJsonEncodePretty($payload)' => 'docker.php should use the shared rootless Docker config writer',
                ],
            ],
            'scripts/lib/update/users/dockerDependencies.php' => ['required' => [
                "pmssUserRootlessDockerConfigConverge(\$user, \$home, (int) \$uinfo['uid'], (int) \$uinfo['gid']",
            ], 'forbidden' => [
                'function pmssWrite'.'DockerDaemonConfig(', 'pmssJsonEncodePretty($payload)',
            ]],
            'scripts/lib/update/repositorySonarr.php' => [
                'required' => [
                    "preg_match('/^[ \\t]*#/', \$line) === 1",
                    'signed-by=',
                ],
                'forbidden' => [
                    'function pmssSonarr'.'SourceLine(' => 'repositorySonarr.php should keep Sonarr source detection inside signed-by rewriting',
                ],
            ],
            'scripts/lib/update/users/context.php' => [
                'required' => [
                    'function pmssBuildUserContext(',
                    'www-disabled',
                ],
            ],
            'scripts/lib/update/users/http.php' => [
                'required' => [
                    'function pmssUserConfigureHttp(',
                    'HostHeaderValidation',
                ],
            ],
            'scripts/lib/update/users/permissions.php' => [
                'required' => [
                    'function pmssUserRefreshPermissions(',
                    'PMSS_USER_PERMISSIONS_TIMEOUT',
                    "'-c3'",
                ],
            ],
            'scripts/lib/update/distUpgrade.php' => [
                'required' => ['pmssEnsureBootDefaults('],
            ],
            'scripts/lib/update/distUpgrade/docker.php' => [
                'required' => [
                    'pmssEnsureRootlessDockerInstalled($user);',
                    'pmssEnsureDockerDependencies($user);',
                    "pmssUserLog(\$userTrim, '[SKIP] dist-upgrade: user appears suspended; skipping rootless Docker repair');",
                    "pmssUserLog(\$user, 'dist-upgrade: rootless Docker repair start');",
                ],
                'forbidden' => [
                    "function_exists('pmssEnsureBootDefaults')" => 'distUpgrade.php should call the required boot defaults helper directly',
                    'class_exists(\'users\')' => 'distUpgrade.php should not keep a dead users class guard once userMaintenance.php is required',
                    "function_exists('pmssEnsureRootlessDockerInstalled')" => 'distUpgrade.php should not keep dead rootless helper guards once userMaintenance.php is required',
                    "function_exists('pmssUserLog')" => 'distUpgrade.php should log through the required user logger directly',
                ],
            ],
        ]);
    }

    public function testStorageHealthFacadeDropsStandaloneExecModule(): void
    {
        $symbol = 'pmssStorageHealthExec'.'Capture';

        $this->assertTrue(!is_file($this->pmssRepoPath('scripts/lib/storageHealth/exec.php')), 'Expected one-call storageHealth/exec.php helper file to be removed');
        $this->pmssAssertRepoFileNotContainsString('scripts/lib/storageHealth.php', "'exec'", 'storageHealth.php should stop requiring the removed exec.php module');
        // The intermediate one-call wrapper was folded away too: probes now call the shared
        // pmssCommandCapture() directly. Pin that end state, not the retired wrapper name.
        foreach (['common.php', 'nvme.php', 'smart.php'] as $probeFile) {
            $this->pmssAssertRepoFileNotContainsString('scripts/lib/storageHealth/'.$probeFile, $symbol.'(', 'storageHealth/'.$probeFile.' should call pmssCommandCapture() directly, not the retired '.$symbol.'() wrapper');
        }
        $this->pmssAssertRepoFileContainsAllStrings('scripts/lib/storageHealth/common.php', ['pmssCommandCapture(']);
    }

    public function testResourceSnapshotCronOwnsSnapshotLoop(): void
    {
        $symbol = 'pmssResource'.'SnapshotRun';
        $this->assertTrue(!is_file($this->pmssRepoPath('scripts/lib/resources/snapshot.php')), 'Expected one-call resources snapshot library file to be removed');
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/cron/resourceSnapshot.php', [
            "require_once __DIR__.'/../lib/resources/log.php';",
            'const PMSS_RESOURCE_SNAPSHOT_LOG_DEFAULT',
            "pmssResourceStoredPayloadWindowMetrics(\$data, 'day')",
            "collectWindowResultsFromData(\$dataLines, ['day' => \$threshold])",
            "pmssRunCliEntrypoint(__FILE__, 'pmssResourceSnapshotRun');",
            'function '.$symbol.'(): int',
        ], ['new ResourceStatsAccumulator([\'day\' => $threshold])']);
    }

    public function testUserDomainModulesDoNotCrossRequireEachOther(): void
    {
        foreach (['context', 'http', 'filesystem', 'permissions', 'rutorrentAccount', 'rutorrentAssets', 'rutorrentUpgrade', 'rutorrentCompatibility', 'docker'] as $module) {
            $this->pmssAssertRepoFileNotContainsString(
                'scripts/lib/update/users/'.$module.'.php',
                "require_once __DIR__.'/",
                $module.'.php should not require sibling domain modules'
            );
        }
    }

}
