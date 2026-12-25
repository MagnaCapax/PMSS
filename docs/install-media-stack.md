# PMSS User‑Local Media Stack Installer (etc/skel/install-media-stack.sh)

This script installs a self‑contained media stack in each user’s home under `~/.bin` with per‑user configs under `~/.config`. It is designed for shared seedbox environments to be safe by default, easy to operate (aliases + tmux), and largely self‑healing.

It installs:
- Radarr, Sonarr, Prowlarr (Servarr apps; .NET)
- Jellyfin (server; .NET)
- SABnzbd (Python + venv)
- Cloudplow (Python + venv)
- Autobrr (release-tracked single binary)

All apps bind to `127.0.0.1` and are reverse‑proxied by per‑user lighttpd. Browsers open them at `https://<host>/user-<user>/apps/<app>/` (panel login, then the app's own login); API clients keep `https://<host>/public-<user>/<app>/`, which is mapped onto the same app.

An install made before this layout keeps the public path as its base URL. `bash ~/install-media-stack.sh --move-app-paths` moves it without downloading anything: base URLs that still hold the value PMSS wrote are changed, the lighttpd fragment is rewritten, and the apps that run and the account's lighttpd are restarted. Base URLs the account set itself are left alone. The PMSS update runs this move as each account that has the PMSS media-stack routes (the root-owned installer fed on stdin), so existing installs move on their own; an account whose move fails is retried on the next update.

## Key Properties
- Self‑update is opt‑in via `--self-update` (default off): every invocation path — SSH, the web panel, and a piped one‑liner install — runs the copy it already has, which `update.php` keeps current with the installed PMSS version. Behaviour no longer depends on whether stdin is a TTY, so the web panel and an interactive SSH run behave identically.
- Monolithic but structured: single file with small helpers for clarity and reuse.
- Idempotent: re‑runs converge to the same state; dry‑run exists for verification.
- Safe defaults: localhost binding; randomized high ports; aliases to launch in `tmux`.
- Memory pre-flight: accounts below 1000 MiB are warned and must use `--force` from SSH.
- Uninstall path: `--uninstall` stops verified media-stack sessions, removes PMSS-managed app/config and runtime-status paths, and backs up/strips managed shell aliases.
- Servarr update policy: Radarr, Sonarr, and Prowlarr select `Script` updates without supplying an update script and disable automatic updates. Manual updates report an undefined-script error before launching the built-in updater; rerun this installer to update safely.
- App-level authentication: the installer generates per-app passwords, configures auth before the public proxy is restarted, and writes credentials to `~/.media-stack-credentials.txt` with mode `600`.
- Logging: colored console output and log tee to `~/.install-media-stack.log`.
- Jellyfin temporary files: every managed launch and the generated `jellyfin` alias create `~/.config/jellyfin/data/tmp` and export it as `TMPDIR`, keeping trickplay scratch inside the account's home quota instead of sharing `/tmp/jellyfin`. Directory creation must succeed before Jellyfin starts. Reruns refresh the marked alias block and upgrade exact previously shipped aliases outside it while preserving unmarked custom aliases. Already-running sessions need a restart through the updated installer; this does not clean the shared `/tmp/jellyfin` directory.

Jellyfin's [startup options](https://github.com/jellyfin/jellyfin/blob/v10.10.7/Jellyfin.Server/StartupOptions.cs) do not include `--tempdir`; [.NET on Unix reads `TMPDIR` for `Path.GetTempPath()`](https://github.com/dotnet/runtime/blob/main/src/libraries/System.Private.CoreLib/src/System/IO/Path.Unix.cs).

## Web Panel Wrapper

The Apps row and Welcome tile show **Managed by you** (`self-run`) for a custom
Autobrr proxy route without `~/.bin/autobrr/autobrr`. Open remains available,
but Start, Stop, Restart, Show log and Secure are absent, even with a stop marker.
The panel makes no running or stopped claim for that copy; any **No login set**
warning remains. An installer copy whose binary exists keeps its normal state
and controls (ADR 0094).

- The welcome page can launch the installer without SSH for the first run.
- The wrapper intentionally stops at first-install scope: once `~/.bin` or Jellyfin data already exist, reruns should happen over SSH so operators can review existing state and any Jellyfin data-loss prompt before proceeding.
- The wrapper uses the same installer path: credentials are generated during install and are available in `~/.media-stack-credentials.txt`.

Panel helper extraction requires coordinated delivery under
[ADR 0022](adr/0022-guiv-delivered-customer-files-must-be-self-contained.md).
Before splitting `www/userMediaStackPanel.php`, establish that each new helper
is on the external retrieval allowlist and reaches accounts before its caller.
The skeleton manifest alone cannot establish that ordering. The updater's
`pmssUserMediaStackPanelDeliveryCheck()` currently verifies only `mediaStack.php`
and `userMediaStackPanel.php`; a split must extend readback and delivery tests
to every required sibling. The prerequisite is tracked in [docs/TODO.md](TODO.md).

A future split must also characterize the existing eager start, recovery and
secure-action gate probes and their first-failure message precedence. Installed
app detection accepts any catalog marker, whereas secure-action prerequisites
require every marker; the Servarr recipes also retain their catalog order.
The 2026-12-20 architectural recheck ranked tracked runtime files beyond recent
commits and inspected statistics, CLI, network, rTorrent configuration and MOTD
modules before this 767-line panel. In `update/users/panelCompatibility.php`,
the delivery check still enumerates exactly the two files above. Neither that
readback nor this survey establishes external allowlisting or dependency-first
delivery for new helpers. The architectural-issue stop applies before a split;
this does not rule out other simplification opportunities. Runtime LOC delta:
0; concepts delta: 0; no behavior lock added; the simplification goal remains
unmet. Only this record changed. Cooling-period and protected harness files are
untouched; whitespace review applies, with test execution left to the testing VM/CI.

## Jellyfin Media Library Path

PMSS keeps `/home` non-listable for tenant privacy. Jellyfin can traverse to
`/home`, but its folder picker cannot list the user directories below it.
Clicking `home` can therefore show a blank list, and accepting `/home` creates
a library that scans nothing.

When adding Jellyfin libraries, type the complete media path into the folder
field instead of selecting `/home`; for the usual layout, use:

```text
/home/<user>/data
```

For support checks, a `.mblink` containing exactly `/home` indicates this
misconfiguration. Jellyfin logs it as `Library folder "/home" is inaccessible
or empty, skipping`.

## Compatibility Matrix
- Debian 12 (bookworm): uses latest Servarr download/update endpoints + .NET 8.
- Debian 11 (bullseye) and Debian 10 (buster): .NET 8 supported; Radarr GLIBC fallback:
  - If GLIBC < 2.33 on x64, Radarr is pinned to `v5.10.4.9218` linux‑core build to avoid sqlite/GLIBC loader errors. This matches observed errors like `GLIBC_2.33 not found`, `e_sqlite3.so missing` from newer Radarr builds.

Note: Jellyfin requires FFmpeg 4.4+ for startup. The script uses distro ffmpeg when it meets that floor, or an explicit `--jellyfin-ffmpeg` path when provided. On Debian 11 and other hosts with older or missing ffmpeg, Jellyfin is skipped with instructions to install a user-local static build under `~/.bin` and rerun with that flag. Hardware-transcoding tuning remains an explicit, opt-in workflow; see `docs/hardware-transcoding.md`.

On amd64 CPUs without SSE4.1, each Jellyfin install stages the Linux x64
`libe_sqlite3.so` from [SQLitePCLRaw.lib.e_sqlite3 2.1.14](https://www.nuget.org/packages/SQLitePCLRaw.lib.e_sqlite3/2.1.14)
to avoid the [bundled SQLite SIGILL regression](https://github.com/ericsink/SQLitePCL.raw/issues/652).
Mandatory SHA256 pins for both the NuGet package and extracted library were
calculated from the official NuGet download on 2026-12-10. Verification happens
before the existing-config prompt or any managed-path reset; the verified
library replaces the bundled one immediately after Jellyfin extraction.
Missing `unzip`/`sha256sum`, download failure or extraction failure skips only
Jellyfin and preserves its existing files. Either hash mismatch aborts the
installer, per [ADR 0277](adr/0277-media-stack-archive-checksum-policy.md).
Private home-directory staging is cleaned on exit, including a declined reset
or prompt EOF. Dry runs describe the replacement without downloading it.
Other architectures and CPUs advertising SSE4.1 retain the bundled library.

## Prerequisites
- `ss` (from iproute2), `curl` or `wget`, `tar`, `tmux`
- Python 3 with `venv` module for SABnzbd/Cloudplow
- .NET 8 ASP.NET runtime is installed to `~/.bin/dotnet` by this script

## Endpoints Used
- Sonarr v4: `https://services.sonarr.tv/v1/download/<branch>/latest?version=4&os=linux&runtime=netcore&arch=<x64|arm64|arm>`
- Radarr: `https://radarr.servarr.com/v1/update/<branch>/updatefile?os=linux&arch=<arch>` (default branch: `master`)
  - If GLIBC < 2.33 and x64: pin `https://github.com/Radarr/Radarr/releases/download/v5.10.4.9218/Radarr.master.5.10.4.9218.linux-core-x64.tar.gz`
- Prowlarr: `https://prowlarr.servarr.com/v1/update/<branch>/updatefile?os=linux&runtime=netcore&arch=<arch>` (default branch: `master`)
- Jellyfin: `https://repo.jellyfin.org/files/server/linux/latest-stable/<arch>/` (scraped for latest tarball), or explicit override
- SABnzbd: latest GitHub release `-src` asset
- Autobrr: latest GitHub release Linux tarball for the detected architecture
- ASP.NET: `https://builds.dotnet.microsoft.com/dotnet/release-metadata/8.0/releases.json`; selects the latest 8.0 release's Linux runtime URL and SHA512 for x64, arm64, or arm. Missing or invalid metadata aborts installation; the runtime must match the published SHA512 before extraction.

App URLs may be overridden via CLI flags (below). The script verifies each URL in dry‑run/verify‑only mode. These modes resolve runtime metadata but do not download or hash the runtime archive.

Metadata lookup failures name the app and report the curl exit code and HTTP
status, or the wget exit code, alongside the client's stderr diagnostics. Failed
transfers never supply partial metadata to parsers. A SABnzbd release response
without a `-src` asset reports the missing asset separately from a transport error.

## Download Integrity

Downloaded archives are checked against `~/.install-checksums.sha256`. When an
API URL has a generic basename such as `latest` or `updatefile`, the installer
uses the final response's `Content-Disposition` filename, or the last redirect's
filename, from the actual download. If no safe archive filename is available,
it falls back to the original URL basename. Explicit archive identifiers and
URLs that already name an archive keep their existing lookup behavior.

A known SHA256 mismatch always aborts before extraction. By default, missing
pins remain allowed for new upstream releases; every skipped verification is
listed once at exit, including after a later installation failure. Passing
`--strict-checksums` rejects an archive without a pin unless mandatory upstream
SHA512 verification covers it (currently the ASP.NET runtime). Strict mode is
off by default and does not turn dry-run endpoint checks into archive downloads.
It can stop after earlier applications have been installed; it is not a rollback
mode. This policy covers the installer's archive downloads, not Git or pip.
See [ADR 0277](adr/0277-media-stack-archive-checksum-policy.md).

## Installing the Installer

- Run locally (uses the installed copy):
  - `bash install-media-stack.sh`
- Or run the latest from GitHub (if the file isn’t present yet):
  - `wget -qO - https://raw.githubusercontent.com/MagnaCapax/PMSS/refs/heads/main/etc/skel/install-media-stack.sh | bash`
  
To fetch and re‑exec the latest installer from GitHub before installing:
  - `bash install-media-stack.sh --self-update`

## CLI
Run `install-media-stack.sh --help` for the latest usage. Full options:

- Common
  - `--self-update`        Fetch and re‑exec the latest installer from GitHub first (default off)
  - `--skip-update`        No‑op kept for compatibility (self‑update is already off by default)
  - `--dry-run`            Verify URLs and show actions; do not change the system
  - `--strict-checksums`   Require SHA256 pins or mandatory upstream SHA512 for downloaded archives (default off)
  - `--verify-only`        Only verify URLs (alias to `--dry-run`) and exit early
  - `--force`              Continue below the 1000 MiB account-memory guard
  - `--start-stopped`      Start installed apps whose tmux sessions are absent, then exit
  - `--secure-app=APP`     Apply PMSS default auth to one installed app, then exit
  - `--uninstall`          Remove the PMSS-managed media stack from this account

- Sonarr
  - `--sonarr-url=URL`     Use exact URL
  - `--sonarr-branch=BR`   Override branch (default: `main`)
  - `--sonarr-version=4`   Override major version (default: `4`)

- Radarr
  - `--radarr-url=URL`     Use exact URL
  - `--radarr-branch=BR`   Override branch (default: `master`; stable)
  - `--radarr-version=TAG` Version tag (e.g., `v5.10.4.9218`) – x64 convenience
  - `--radarr-pin=TAG`     Alias for `--radarr-version`

- Prowlarr
  - `--prowlarr-url=URL`   Use exact URL
  - `--prowlarr-branch=BR` Override branch (default: `master`; stable)

- Autobrr
  - `--autobrr-url=URL`    Use exact URL instead of the latest GitHub release asset

- Jellyfin
  - `--jellyfin-url=URL`   Use exact URL for server tarball
  - `--jellyfin-ffmpeg=PATH` Write EncoderAppPath to Jellyfin encoding.xml (e.g., `/home/<user>/.bin/ffmpeg`) and skip automatic fallback selection

- SABnzbd
  - `--sab-url=URL`        Use exact URL of the `-src` archive
  - `--sab-version=TAG`    Advisory override for logging only

### Examples

- Install latest from GitHub without cloning:
  - `wget -qO - https://raw.githubusercontent.com/MagnaCapax/PMSS/refs/heads/main/etc/skel/install-media-stack.sh | bash`

- Dry‑run (URL checks only):
  - `bash install-media-stack.sh --verify-only`
- Start stopped apps without reinstalling:
  - `bash install-media-stack.sh --start-stopped`
- Secure one installed app without reinstalling:
  - `bash install-media-stack.sh --secure-app=radarr`

- Pin Radarr on Debian 11 x64:
  - `bash install-media-stack.sh --radarr-pin=v5.10.4.9218`

- Override all URLs explicitly:
  - `bash install-media-stack.sh \
      --sonarr-url=https://services.sonarr.tv/.../Sonarr.main.linux-x64.tar.gz \
      --radarr-url=https://radarr.servarr.com/.../Radarr.linux-x64.tar.gz \
      --prowlarr-url=https://prowlarr.servarr.com/.../Prowlarr.linux-x64.tar.gz \
      --jellyfin-url=https://repo.jellyfin.org/files/server/linux/latest-stable/amd64/jellyfin_10.X.Y-amd64.tar.gz \
      --sab-url=https://github.com/sabnzbd/sabnzbd/releases/download/X.Y.Z/SABnzbd-X.Y.Z-src.tar.gz`

## Behavior by Stage
1) Self‑update (opt‑in)
- With `--self-update`, downloads the latest script from GitHub and re‑executes it (passing `--skip-update` to the re‑exec to avoid a loop). Off by default; otherwise the local copy, kept current by `update.php`, is used.

2) Dependency checks
- Verifies `ss` exists; errors out if missing.

3) Architecture detection
- Maps Debian `dpkg --print-architecture` to Servarr/Jellyfin arch triplets.

4) Endpoint resolution
- Resolves URLs for all components. In `--dry-run` or `--verify-only`, performs HEAD checks and prints status, then continues (`--verify-only` may exit early in the future; currently both modes do not modify the system).

5) Install steps
- Cloudplow (venv + pip requirements)
- SABnzbd (venv + pip requirements)
- Autobrr (release-tracked binary and per-user config)
- Radarr, Prowlarr, Sonarr (download and extract into `~/.bin/<Name>`)
- .NET 8 ASP.NET runtime (download to `~/.bin/dotnet`, exports PATH/DOTNET_ROOT in `~/.bashrc.custom` after system paths)
- Jellyfin (download/extract to `~/.bin/jellyfin`) only when system ffmpeg is 4.4+ or `--jellyfin-ffmpeg=PATH` is supplied

6) Configuration
- Writes Servarr XML configs in `~/.config/<app>/config.xml` with randomized ports, localhost bind, URL base `/user-<user>/apps/<app>`, `UpdateMechanism=Script`, and `UpdateAutomatically=False` (Refs #920). The authentication API requires a transient `BuiltIn` value when no script path exists, so the installer re-applies `Script` after stopping the authentication-seed process. With no `UpdateScriptPath` configured, manual updates can download, extract into a temporary sandbox, and back up app data, but stop before launching the updater that can remove the shared `.NET` host. `External` is reset by unpackaged apps on startup. This policy takes effect on install/reinstall, is customer-editable, and does not replace a customer-supplied update script; rerun this installer for Servarr updates.
- Jellyfin writes `~/.config/jellyfin/network.xml` likewise.
- SABnzbd writes `~/.config/sabnzbd/sabnzbd.ini`, sets `[misc]` username/password, and keeps `inet_exposure = 4` so the proxied WebUI remains reachable.
- Fresh SABnzbd configs use `~/data/usenet/complete` for completed downloads and `~/data/usenet/incomplete` for temporary downloads; the installer creates both folders. Reruns preserve existing folders, language, categories and news servers, including configs created before these defaults.
- SABnzbd starts with English selected and the web host already configured. On first visit, confirm the language and enter your own Usenet provider's news-server details; no subscription is supplied. The installer prints this first-run reminder. The upstream wizard remains available until a server is configured.
- Upstream SABnzbd 5.1.3 supplies `*` (default), `movies`, `tv`, `audio` and `software` categories with no folder overrides, so jobs in these categories land under the completed-download folder. Use `movies` for Radarr and `tv` for Sonarr when configuring their download clients; no separate category folders are needed. Existing category overrides remain customer-controlled. Verified against upstream [category defaults](https://github.com/sabnzbd/sabnzbd/blob/5.1.3/sabnzbd/config.py), [completed-path resolution](https://github.com/sabnzbd/sabnzbd/blob/5.1.3/sabnzbd/postproc.py), and [wizard flow](https://github.com/sabnzbd/sabnzbd/blob/5.1.3/sabnzbd/interface.py). The installer still resolves the latest source release unless an archive URL is supplied.
- Autobrr writes `~/.config/autobrr/config.toml`, binds to `127.0.0.1`, sets a session secret when absent, creates the initial admin user with `autobrrctl`, and mounts its UI, API, and session cookie at `/user-<user>/apps/autobrr/`. Existing config values remain customer-controlled; the installer start commands set this base path in Autobrr's environment.
- Radarr, Sonarr, and Prowlarr are seeded through their local host-config API on temporary loopback ports, then returned to their assigned ports with Forms auth enabled.
- Fresh Radarr databases also get `~/data/Movies` created and registered as a root folder, during that same private start after authentication verification. Existing databases and nonempty root-folder lists are preserved, including customer-deleted defaults on reruns. PMSS updates deliver `~/bin/mediaStackRadarr.sh`; a missing helper or failed API request warns without blocking secured startup. If setup fails, add the folder manually in Settings > Media Management; reruns do not reset an existing database.
- Radarr's **Use Hardlinks instead of Copy** already defaults to enabled in both the Debian 10/11 pin [v5.10.4.9218](https://github.com/Radarr/Radarr/blob/v5.10.4.9218/src/NzbDrone.Core/Configuration/ConfigService.cs) and the reviewed stable [v7.0.3.10918](https://github.com/Radarr/Radarr/blob/v7.0.3.10918/src/NzbDrone.Core/Configuration/ConfigService.cs). The installer leaves it unchanged. Hardlinks require downloads and the movie root on the same filesystem; upstream can fall back to copying when linking fails.
- Download-client seeding remains dependent on [#1213](https://github.com/MagnaCapax/PMSS/issues/1213): the account's rTorrent 0.16.x RPC path rejects external-client commands. The installer does not change RPC trust, switch torrent versions, or enable another torrent daemon. Configure a working download client manually once that dependency is resolved. Jellyfin libraries are not seeded by this change: add a Movies library pointing to `~/data/Movies` so imported films are visible. These client and library steps remain outstanding for #1313.
- After protected apps start, Prowlarr adds missing Radarr/Sonarr applications with **Full Sync**, using the same account's loopback ports, URL bases and generated API keys. The running Prowlarr's application schema supplies category defaults; its normal save validation checks both directions. Existing applications (including renamed or disabled links) are preserved. Unavailable apps, unsupported schemas and failed saves produce a warning without aborting installation; rerun to retry missing links. PMSS updates deliver the account-local `~/bin/mediaStackProwlarr.sh` helper; a standalone installer on an older account warns if the helper is missing.
- Prowlarr indexers remain empty: add your own tracker/indexer accounts. Indexers sync only to applications supporting their categories. Download clients remain customer-configured: [Prowlarr needs a download client only for direct searches](https://github.com/Servarr/Wiki/blob/master/prowlarr/quick-start-guide.md#download-clients-prowlarr-searches); application searches use Radarr/Sonarr's own clients.
- Jellyfin is started on a temporary loopback port so the startup wizard can create and verify the admin account before the public proxy is restarted.
- Credentials are written to `~/.media-stack-credentials.txt` with mode `600` and echoed in the final summary.

7) Aliases
- Regenerates the marked media-stack tmux alias block in `~/.bashrc.custom` on every full run, so existing accounts receive current launch commands, including Autobrr. Regenerates the Jellyfin block only when Jellyfin installation is enabled; a skipped Jellyfin keeps its existing alias. The .NET/PATH block and lines outside the selected blocks are preserved. Edits inside replaced blocks survive in a unique adjacent `.pmss-media-stack.*.bak` backup, including across rapid reruns. Dry runs leave the file untouched.
- Sources `~/.bashrc` with `set +u` so `~/.bashrc.custom` takes effect (and to avoid aborts when nounset is active in a user’s shell configs).

8) Reverse proxy
- Writes the PMSS-managed media-stack proxy fragment to `~/.lighttpd/custom.d/media-stack.conf` with one route per app at `/user-<user>/apps/<app>` (behind the panel login, which is removed before the app; Jellyfin keeps its own `Authorization` scheme, so its route skips the lighttpd panel login and nginx asks for it before serving a page) and one at `/app` (from `/public-<user>/<app>`) mapped to `/user-<user>/apps/<app>`; exact bare-path trailing-slash redirects cover both.
- Failed full reruns reconcile existing fragment routes with valid ports saved in app configs, including on explicit download failure or prompt EOF. Untouched apps retain their configured ports; reservation markers do not drive this recovery. Replacement is atomic and preserves fragment permissions; the lighttpd watchdog activates changed routes. The original failure status and checksum summary remain intact. This does not restore removed app binaries or handle an uncatchable process termination. Dry runs leave routes untouched.
- Publishes Jellyfin whenever its installed DLL or `~/.config/jellyfin` directory exists, matching the watchdog's install markers. Skipping Jellyfin installation (for example, when FFmpeg is too old) preserves its proxy route and panel tab; an account without either marker gets no Jellyfin route.
- On first rerun after older installer versions, legacy PMSS-managed `~/.lighttpd/custom` content is migrated out of the user-controlled include so custom rules are preserved.

9) Launch
- Starts each app under a tmux session (skipped in `--dry-run`).
- `--start-stopped` is a separate one-shot recovery path: it skips downloads and installation, preserves live sessions, and launches only missing sessions through the installer-managed aliases. With `PMSS_MEDIA_STACK_START_APPS=a,b` in its environment it starts only the named apps (a set but empty list starts none); the host's boot relaunch uses this.
- Boot relaunch (ADR 0302): the root watchdog (`scripts/cron/mediaStackInstancesCheck.php`) runs `--start-stopped` once per boot for each observed, non-suspended, non-moved account, as that account inside its `user-<uid>.slice`, detached from the watchdog. It starts the apps that were not `failed` (and not turned off) in the account's last pre-restart status, after a per-account delay of up to 300 s. The record (`relaunch` in `~/.media-stack-status.json`) is written before the launch, so an app that crashes afterwards stays down and shows as failed. Deploying onto a running host relaunches nothing. A home installer copy without the `--start-stopped` mode is never run.
- Session control verifies the sole tmux pane's launch command against the installed app directory. Existing installer sessions keep their names and remain manageable; an unrelated same-named customer session is neither reported as running nor stopped. Such a collision prevents starting that app until the customer frees the name.

The operator watchdog retains its `scripts/lib/mediaStackWatchdog.php` include
and publication-before-launch controller. `mediaStackWatchdogObserve.php` owns
app discovery, session observation and snapshot projection; `mediaStackBootPlan.php`
owns boot selection and one shared relaunch-result projection, loaded through
`mediaStackBootRelaunch.php`. Disabled and observed apps share one snapshot row
projection. Public helpers, record key order, probe order, command bytes and
the ADR 0302 relaunch policy are preserved. `MediaStackObservationCharacterizationTest`
and `MediaStackBootPlanCharacterizationTest` lock full records and acquisition
order against both the original and split includes. Tests run on the testing
machine; devbox verification checks changed-file PHP syntax only.

The operator observer rejects empty or NUL-containing home paths before discovery
probes, and NUL-containing pane output before launch-command matching. Session
captures require an integer zero exit status and string stdout; missing or
malformed evidence retains the existing not-running result. Valid discovery and
command order, injected-probe behavior and boot relaunch policy remain unchanged.
`MediaStackObservationInputSafetyTest` intercepts filesystem and command probes;
execution stays on testing machines.

App discovery requires native `true` from either the configuration-directory or
binary-file probe. Malformed results cannot certify installation; a valid binary
still qualifies when directory evidence is unavailable. Native boolean results,
definition order and directory-before-binary short-circuiting stay unchanged.
`MediaStackDiscoveryEvidenceSafetyTest` covers these boundaries and probe faults
without account files; execution belongs on the testing machine.

Watchdog failure counters saturate at `PHP_INT_MAX` so a saved counter at the
integer ceiling stays usable by transition logging and JSON publication. Ordinary
increments, negative-count clamping, running/disabled resets and failure thresholds
retain their behavior. `MediaStackObservationCharacterizationTest` covers these
boundaries without account files or live processes on the testing machine.

10) Logging
- All output is colored for terminals and appended to `~/.install-media-stack.log`.

### Cloudplow first-run defaults

Fresh installs adapt the [pinned upstream defaults](https://github.com/l3uddz/cloudplow/blob/4a4e9cf7579ce4ba91761c12ad1bc88ae2707f8c/utils/config.py)
before publishing `~/.config/cloudplow/config.json` with mode `600`:

- `core.rclone_config_path` is the absolute account path to `~/.config/rclone/rclone.conf`.
- `core.rclone_binary_path` is `rclone`, resolved through the account's `PATH`.
- `remotes.google.upload_folder` is the absolute account path to `~/data`.
- The sample remote's `upload_remote`, `hidden_remote`, and `sync_remote` are empty.
- `uploader`, `hidden`, and `syncer` are empty objects. The upstream hidden-folder
  path is removed; no upload, cleanup, or sync job is enabled.

The Cloudplow tmux session starts idle: with these empty sections, its
[scheduler](https://github.com/l3uddz/cloudplow/blob/4a4e9cf7579ce4ba91761c12ad1bc88ae2707f8c/cloudplow.py)
has no transfer jobs to run, even if rclone already has remotes. Logs and cache
stay in `~/.config/cloudplow/`. Existing configs are preserved byte for byte on
reruns, including configs created before these defaults.

To enable uploads, run `rclone config --config "$HOME/.config/rclone/rclone.conf"`
and create your own remote. Edit Cloudplow's `config.json`: set
`remotes.google.upload_remote` to your destination (for example,
`archive:Media` for an rclone remote named `archive`), confirm the source folder,
and add this entry under `uploader`, using the same Cloudplow key `google`:

```json
"google": {
    "can_be_throttled": false,
    "check_interval": 30,
    "max_size_gb": 200,
    "size_excludes": ["downloads/*"],
    "opened_excludes": [],
    "exclude_open_files": true,
    "schedule": {"enabled": false, "allowed_from": "04:00", "allowed_until": "08:00"}
}
```

`google` is only Cloudplow's example key; the destination chooses the rclone
remote. The inherited `rclone_command` is `move`: uploaded files leave the local
source. Review the source and destination before enabling the uploader. Set
`core.dry_run` to `true` for the first check. Restart through
`bash ~/install-media-stack.sh --stop-app=cloudplow`, then
`bash ~/install-media-stack.sh --start-app=cloudplow` to load changes.

## Dry‑Run and Verify‑Only
- `--dry-run` checks each URL (`curl -I` or `wget --spider`), prints the actions that would be taken, and skips any filesystem or process changes.
- `--verify-only` is an alias that implies `--dry-run`. The script remains side‑effect‑free in both modes.

## GLIBC and Radarr
- Newer Radarr releases ship sqlite binaries that require `GLIBC_2.33+`. On Debian 10/11, this causes loader failures. The script detects GLIBC and pins x64 Radarr to `v5.10.4.9218` linux‑core on older systems. Use `--radarr-version=` or `--radarr-pin=` to override.

## Operations & Safety
- The script preserves unrelated `~/.bin` contents on reruns and refreshes only PMSS-managed media-stack paths in place.
- The full stack is not suitable for very small shared-hosting memory budgets. If the detected account cgroup limit is below 1000 MiB, the installer warns and aborts unless run interactively with confirmation or explicitly with `--force`. The welcome-page wrapper surfaces the same warning and does not force installs from the browser.
- The script prompts before removing existing Jellyfin state because stale config can hang reruns and the deletion is destructive. Declining skips Jellyfin for that run, preserves its state, and continues installing the other apps and shared .NET runtime. Accepting keeps that state until the Jellyfin replacement has downloaded and extracted, then resets the config immediately before rebuilding it.
- The welcome panel exposes the same one-shot `--start-stopped` recovery. A host restart relaunches the stopped apps once (see Launch); the panel control remains for apps that stay down. Automatic crash-loop restarts stay disabled: review the app log before retrying a repeatedly failing app.
- Media-stack ports are still chosen locally from `10000-65000`; they are not yet registered with `scripts/util/portManager.php`.
- All app binds are `127.0.0.1`. Exposure to the Internet is not supported without proper SSL/reverse proxy hardening.
- Conflicts with global `/opt` installs may occur; this is a per‑user stack by design.

## Uninstall
Run from SSH:

- `bash install-media-stack.sh --uninstall`
- Add `--dry-run` to preview the cleanup without removing files.

The uninstall mode stops the media-stack `tmux` sessions, removes only the PMSS-managed app directories under `~/.bin`, removes the matching config directories under `~/.config`, removes `~/.lighttpd/custom.d/media-stack.conf`, clears the installer log and watchdog status snapshot, and backs up `~/.bashrc.custom` before stripping the installer-managed alias/PATH blocks. Credentials and unrelated files under `~/.bin` or `~/.config` remain untouched.

An app started without the installer's `--data` path keeps its data in its own default folder, `~/.config/Radarr`, `~/.config/Sonarr` or `~/.config/Prowlarr` (capitalized). The installer never created those folders, so uninstall does not remove them; when one exists as a real directory it prints a notice naming it and the command that removes it. Dry runs print the notice too. Uninstall stops only the app processes the installer runs from `~/.bin` (ADR 0379), so a copy you started separately keeps running: stop any copy of the app that still uses the folder before removing it.

It also strips the uninstalled web apps' URL blocks from regular `custom.d/*.conf`
fragments, including `custom-migrated.conf`, recognizing the panel's bare, public,
and user app paths. Fragment files, permissions, and unrelated rules remain;
symlinks are skipped.
Ambiguous or unbalanced blocks leave the entire fragment unchanged, report a
warning, and stop uninstall before it reports completion. Dry runs preview this
cleanup without rewriting fragments.

## Troubleshooting
- Before uninstalling, check `~/.install-media-stack.log` for a full run transcript.
- Use `--dry-run` to verify endpoint reachability and planned actions.
- If the installer reports a low memory limit, use a larger plan for the full stack. `--force` is available for deliberate SSH-only installs, but throttling can make rtorrent and the panel unresponsive on small accounts.
- Use `--uninstall` to remove a user-local media stack that was installed on an unsuitable account.
- If Servarr apps fail to start on Debian 11 due to sqlite/GLIBC errors, confirm Radarr pinning occurred or pass `--radarr-version=v5.10.4.9218`.
- If Jellyfin is skipped or exits immediately with an FFmpeg validation error, verify `~/.config/jellyfin/config/encoding.xml` has an `EncoderAppPath` pointing to a usable FFmpeg 4.4+ binary. On Debian 11, install a user-local static build under `~/.bin/ffmpeg` and rerun with `--jellyfin-ffmpeg=$HOME/.bin/ffmpeg`. Follow `docs/hardware-transcoding.md` for driver and acceleration troubleshooting.

## FFmpeg Options (Userland)

Jellyfin depends on ffmpeg for startup and transcoding. On older distros, the packaged ffmpeg may be too old for Jellyfin 10.9+ or may lack codecs/hardware support you want. The installer does not download ffmpeg for you; install it explicitly in userspace and rerun with `--jellyfin-ffmpeg=PATH` when the distro package is below 4.4:

- Static builds (recommended first):
  - BtbN FFmpeg-Builds: actively maintained, widely used. Download a `linux-64-gpl` archive and place `ffmpeg` under `~/.bin`.
  - John Van Sickle static ffmpeg: long-running static provider; often used on older hosts. Download the `amd64 static` tarball.
  - eugeneware/ffmpeg-static: primarily shipped for Node environments; fine for development but not a typical Jellyfin deployment source.

Steps (example with BtbN):
1) Ensure your user bin exists: `mkdir -p ~/.bin`
2) Download and extract a static ffmpeg build to `~/.bin/ffmpeg` and `chmod +x ~/.bin/ffmpeg`.
3) The installer appends `~/.bin` to your PATH in `~/.bashrc.custom` after system paths and writes Jellyfin's `EncoderAppPath` in `encoding.xml` when it receives an explicit user-local ffmpeg path. You can also set it in Jellyfin (Dashboard -> Playback) to `/home/<user>/.bin/ffmpeg`.

Hardware acceleration:
- VAAPI/NVENC need matching user-accessible driver libraries. If you place libs under `~/.local/lib` or `~/.bin/lib`, export `LD_LIBRARY_PATH=$HOME/.local/lib:$HOME/.bin/lib:$LD_LIBRARY_PATH` before launching Jellyfin (the installer already sets DOTNET env; you can extend it in `~/.bashrc.custom`).

Compiling from source (advanced):
- Build libraries to `~/.local`, then configure ffmpeg with:
  - `./configure --prefix=$HOME/.local --extra-cflags="-I$HOME/.local/include" --extra-ldflags="-L$HOME/.local/lib" --pkg-config-flags="--static" --enable-gpl --enable-version3 --enable-libx264 --enable-libx265 --enable-libvpx --enable-libopus --enable-libdav1d`
  - Add `--enable-nonfree --enable-libfdk-aac` only if you accept nonfree licensing.
- This path offers the most flexibility but is complex; static builds are usually sufficient.

Notes:
- *ARR apps don’t require ffmpeg; only Jellyfin uses it.
- The installer does not manage ffmpeg binaries. Codec selection, GPU libraries, hardware acceleration, and static-binary updates remain explicit user choices.
- You can pass `--jellyfin-ffmpeg=/home/<user>/.bin/ffmpeg` to set Jellyfin's encoder path automatically in your user config and bypass fallback selection.

## Alternative: Docker Rootless (Not Recommended for Shared Hosting)

Docker rootless mode allows running containers without root privileges. While this sounds appealing for shared hosting, testing has shown significant issues on PMSS infrastructure.

### Why Docker Rootless Doesn't Work Well on PMSS

1. **cgroup Delegation Issues (mitigated for PMSS-managed accounts)**: PMSS production hosts are pinned to cgroup v1, and PMSS seeds the rootless Docker `cgroupfs` driver for new accounts. Existing accounts are reconciled by `userDocker.php` on start/restart when the cgroup-v2 path applies, so the previously reported cgroup-v2 "Permission denied" startup failure is not expected on a converged PMSS host.

2. **Higher Resource Usage**: Docker daemon alone uses ~180 MB. Combined with container isolation overhead, memory usage is 20-30% higher than native installs.

3. **System Configuration Required**: Docker rootless requires root-level setup (subuid/subgid, linger, cgroup delegation) that shared hosting users cannot perform.

4. **Reliability**: Containers often get stuck in "Created" or "Dead" states on PMSS servers.

### Resource Comparison

| Metric | Native Install | Docker Rootless |
|--------|----------------|-----------------|
| Memory (full stack) | ~900 MB | ~1.1+ GB |
| Disk usage | ~500 MB | ~2.5 GB (images) |
| Setup complexity | Low (single script) | High |
| Admin intervention | None | Required |
| Reliability on PMSS | High | Low |

### If You Still Want to Try Docker

For dedicated/baremetal servers where an admin can configure the system, Docker rootless setup requires:

```bash
# Admin steps (as root):
apt install docker-ce docker-ce-rootless-extras
echo "<username>:100000:65536" >> /etc/subuid
echo "<username>:100000:65536" >> /etc/subgid
loginctl enable-linger <username>

# Create cgroup delegation override
mkdir -p /etc/systemd/system/user@.service.d/
cat > /etc/systemd/system/user@.service.d/delegate.conf << EOF
[Service]
Delegate=cpu cpuset io memory pids
EOF
systemctl daemon-reload
```

```bash
# User steps (as the target user):
dockerd-rootless-setuptool.sh install
export DOCKER_HOST=unix:///run/user/$(id -u)/docker.sock

# PMSS-managed accounts receive this setting automatically; retain this for
# self-managed dedicated/baremetal servers where PMSS does not manage the account:
mkdir -p ~/.config/docker
echo '{"exec-opts":["native.cgroupdriver=cgroupfs"]}' > ~/.config/docker/daemon.json
systemctl --user restart docker.service

# Then use docker-compose with LinuxServer.io containers
docker compose up -d
```

**Recommendation**: Use the native `install-media-stack.sh` for PMSS shared hosting. Reserve Docker for environments where you control system configuration.

## Security Model

All media stack applications bind to `127.0.0.1` only and are reverse-proxied through the user's lighttpd instance: browser UIs under `/user-<username>/apps/<app>/` (panel login first) and API clients under `/public-<username>/<app>/`.
Generated lighttpd proxy fragments enable HTTP upgrade forwarding so WebSocket-capable apps can keep live connections through the same per-user proxy path.
The per-user lighttpd config blocks URL paths starting with `/jellyfin/System/Restart` or `/jellyfin/System/Shutdown` (case-insensitive) before proxying, including the same routes under Jellyfin's `/emby` and `/mediabrowser` aliases. The rule is part of the lighttpd template, so a PMSS update writes it into existing accounts' configs. To restart Jellyfin, the account owner runs `install-media-stack.sh --stop-app=jellyfin` and then `--start-app=jellyfin`.

The `/public-<username>/` path is **intentionally unauthenticated** at the proxy level — it exists for web hosting, file sharing, and public-facing services; browsers open the apps under `/user-<username>/apps/<app>/` instead. App-level authentication is configured by the installer for newly installed media-stack apps.

| Application | Auth on Install | User Action Required |
|-------------|----------------|---------------------|
| Jellyfin | Admin user created through the startup API | Use credentials from `~/.media-stack-credentials.txt` |
| Radarr | Forms auth enabled through the local host-config API | Use credentials from `~/.media-stack-credentials.txt` |
| Sonarr | Forms auth enabled through the local host-config API | Use credentials from `~/.media-stack-credentials.txt` |
| Prowlarr | Forms auth enabled through the local host-config API | Use credentials from `~/.media-stack-credentials.txt` |
| SABnzbd | `[misc]` username/password configured; `inet_exposure = 4` preserved | Use credentials from `~/.media-stack-credentials.txt` |
| Autobrr | Admin user created with `autobrrctl create-user` | Use credentials from `~/.media-stack-credentials.txt` |

If the installer detects existing app auth on a rerun, it preserves it rather than overwriting the password. If the original generated credential file is missing and the existing password cannot be recovered safely, the installer warns instead of claiming a new password was set.

First-run Jellyfin, Autobrr and Servarr login setup runs with the app and all
seeding requests inside one private network namespace (`unshare --user
--map-root-user --net`, loopback enabled), using a separate temporary tmux
server. If user/network namespaces or the required tools are unavailable,
setup stops with a clear message; it never seeds on the shared loopback.
Already-configured apps skip this step. Autobrr requires the existing sqlite3
tool to read its user count without modifying the database.

After setup, Autobrr must have exactly one user and Jellyfin's authenticated
user list must contain exactly the expected administrator. A mismatch stops
installation and asks the customer to reinstall; user databases and config are
retained. Jellyfin records pending verification before completing its wizard,
so a failed count/login check cannot become an already-configured skip on a
later run. Its pending marker remains on failure. The login response is captured
in an owner-only temporary file for token verification; failures report the last
HTTP status received (000 when no response arrives). See ADR 0144 for the process
boundary and verification basis.

The welcome-page media stack panel also reads each installed app's local auth config and shows it as **Protected** or **Exposed**. For exposed PMSS-managed apps, the panel's **Secure this app** action delegates to `install-media-stack.sh --secure-app=<app>` as the customer user and writes any generated app credential to `~/.media-stack-credentials.txt`.

Additional security measures:
- Randomized ports per user (not security, but obscurity layer)
- HTTPS via lighttpd TLS termination
- No root privileges during install
- Downloaded archives verified with SHA256 checksums
- Security warning printed at install completion

## Rationale (Design Notes)
- Monolithic script to simplify distribution and self‑update while staying easy to audit.
- Small helper functions (`fetch`, `extract_tgz`, logging) to avoid repetition but keep control flow straightforward.
- URL overrides allow quick remediation when upstream endpoints change.
- Dry‑run and verify‑only reduce operational risk by enabling a no‑change validation path.

## Examples
- Default install:
  - `bash install-media-stack.sh`
- Fetch the latest installer from GitHub first:
  - `bash install-media-stack.sh --self-update`
- Dry‑run/verify only:
  - `bash install-media-stack.sh --dry-run`
  - `bash install-media-stack.sh --verify-only`
- Pin Radarr version on Debian 11 (x64):
  - `bash install-media-stack.sh --radarr-pin=v5.10.4.9218`
- Fully explicit URLs:
  - `bash install-media-stack.sh --sonarr-url=.../Sonarr.tar.gz --radarr-url=.../Radarr.tar.gz --prowlarr-url=.../Prowlarr.tar.gz --jellyfin-url=.../jellyfin_10.X.Y-amd64.tar.gz --sab-url=.../SABnzbd-x.y.z-src.tar.gz`
