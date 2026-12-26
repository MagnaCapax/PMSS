# Rootless Docker Basics

PMSS provisions rootless Docker for each account so you can run containers without `sudo` once your per-user daemon is running. On current hosts the daemon is managed in **non-systemd rootless mode** (via `dockerd-rootless.sh`) and kept alive by platform tooling; most users only need the standard Docker CLI:

```
docker ps         # running containers
docker images     # downloaded images
docker pull IMG   # fetch image
docker run IMG    # run container
```

Rootless Docker is started automatically when needed (by update-time hooks and cron watchdogs). If `docker ps` reports a socket error, wait a minute for the watchdog to kick in or contact support rather than trying to run `dockerd-rootless.sh` manually.

The installed `~/.config/systemd/user/docker.service` is retained for the documented
customer start path ([ADR 0066](./adr/0066-rootless-docker-unit-masked-not-deleted.md)).
The watchdog starts Docker independently of that unit: use `docker` directly for
normal operations, and do **not** use `systemctl --user start docker.service` or
`systemctl --user restart docker.service` while the watchdog's daemon is running,
since a second daemon can collide with it.

To ensure Docker commands talk to the correct daemon, the `DOCKER_HOST` environment variable is set in your `~/.bashrc`:

```
export DOCKER_HOST=unix:///run/user/$(id -u)/docker.sock
```

Pull images and run containers normally:

```
docker pull lscr.io/linuxserver/wireguard:latest
```

A helper script `docker-install-wireguard.sh` resides in `~/bin` for quick setup of the
linuxserver.io Wireguard container. Invoke it with an optional port:

```
docker-install-wireguard.sh 51820
```

For the common LinuxServer.io media stack, PMSS also ships `docker-install-lsio`
in `~/bin`. It supports `jellyfin`, `qbittorrent`, `radarr`, `sonarr`,
`prowlarr`, `mariadb`, and `phpmyadmin`, keeps their mounts under `~/`, joins
them to a shared `pmss-media` network, and starts them with
`--restart unless-stopped` so the existing rootless Docker watchdog can bring
them back with the daemon. Every preset binds to `127.0.0.1` by default;
other accounts on the same host may still reach that loopback address, so
configure application authentication as well. The MariaDB helper writes separate
service credentials to `~/docker/mariadb/pmss-credentials.env` on first install:

```
docker-install-lsio qbittorrent
docker-install-lsio radarr
docker-install-lsio sonarr 18989
docker-install-lsio mariadb
docker-install-lsio phpmyadmin 18082
```

The legacy `linuxserverInstall.sh` name remains as a compatibility wrapper for
existing users, but new examples and support guidance should prefer
`docker-install-lsio`.

## Host a WordPress blog

1. Open **Configure → WordPress**. The card shows your service permalink with `/blog/` added.
   Use a service address, never a round-robin cluster address.
2. If HTTPS is missing, use **HTTPS for your public folder → Request certificate** first.
   The service name will appear permanently in Certificate Transparency logs. Wait until
   the address opens without a certificate warning. Installing a blog never requests a certificate.
3. Enter your **PMSS account password** and click **Install WordPress and publish**.
   The site is public, including the default sample post. Anyone can copy the content.
   You can leave Configure while the first images download.
4. Back in the card, enter your PMSS password and choose **Show initial password**.
   Open **WordPress admin**, sign in as `blogowner` with **that separate password**,
   and replace it under **Users → Profile**. Set the site title, administrator email
   and user email. The initial address is `owner@example.invalid`. Set up authenticated
   SMTP before relying on confirmation or recovery mail. The card only knows the initial password.
5. Publish under **Posts → Add New**. Test the post link in a private window.
   The default link format is `/blog/post-name/`. Manage core, themes and plugins from
   the WordPress dashboard. Remove unused plugins and keep the rest updated.

The installer needs rootless Docker with the Compose plugin, about 1 GiB of free disk space and about 15,000 free files in
your file quota (`quota -s` shows how many you have). The three images and the blog's volumes add about 14,000 files. An
account over its soft file limit gets a grace period and then can no longer create files, so Docker and the blog would stop
working. Configure checks the room first, before it downloads anything, and tells you how many free files the account has.
It leaves existing MariaDB containers, media apps and public files alone. It refuses a
pre-existing `~/www/public/blog`, a conflicting proxy fragment or an occupied URL.
A separate database and persistent volumes belong to this blog. Nothing listens on a new host port.

### Operate and back up the blog

Over SSH as the customer, run the following commands in `~/.pmss-wordpress`.
The private `.env` identifies the project and stores its database passwords.
Do not paste it, `admin`, a Compose configuration dump or a full Docker inspection into a ticket.

```sh
cd ~/.pmss-wordpress
docker compose ps
docker compose logs --tail=30 db wordpress web
docker compose stop
docker compose start
```

For a backup, pause writes. Save the SQL, the complete site (including uploads and salts)
and the project files together. The panel's torrent configuration backup excludes the blog.

```sh
(
set -eu
umask 077
cd ~/.pmss-wordpress
backup=$(mktemp -d "$HOME/blog-backup.XXXXXXXX")
docker compose stop web
trap 'docker compose start web' EXIT
docker compose exec -T db sh -c 'MYSQL_PWD="$MARIADB_PASSWORD" mariadb-dump -uwordpress --single-transaction wordpress' > "$backup/blog.sql"
docker compose exec -T wordpress tar -C /var/www/html -czf - blog > "$backup/site.tar.gz"
cp .env compose.yaml nginx.conf bootstrap.php "$backup/"
docker compose start web
trap - EXIT
printf "Backup directory %s\n" "$backup"
)
```

Keep an off-server copy. Test a restore in an isolated account with the same project files
and an empty `socket/` directory. Start just `db` and `wordpress`, wait for initialization,
import the SQL with `docker compose exec -T db sh -c 'MYSQL_PWD="$MARIADB_PASSWORD" mariadb -uwordpress wordpress' < blog.sql`,
and unpack with `docker compose exec -T wordpress tar -C /var/www/html -xzf - < site.tar.gz`.
Check ownership and the configured public name before starting `web`.
For image updates after backup, run `docker compose pull && docker compose up -d`,
then `docker compose restart web`. Updating images does not upgrade the copy of WordPress in the volume.

### Use a custom domain

Keep the same `/blog/` path. Point your domain at your own HTTPS reverse proxy.
For example, place this in its nginx TLS server block. Replace both occurrences
of `SERVICE.mcx.fi` with the service name shown in Configure.

```nginx
location /blog/ {
    proxy_pass https://SERVICE.mcx.fi;
    proxy_set_header Host SERVICE.mcx.fi;
    proxy_ssl_server_name on;
    proxy_ssl_verify on;
    proxy_ssl_trusted_certificate /etc/ssl/certs/ca-certificates.crt;
}
```

Verify that the proxy reaches WordPress. Then change only `BLOG_HOST` in
`~/.pmss-wordpress/.env` to the external hostname, e.g. `news.example.org`,
without a scheme, port or path. Run `docker compose up -d && docker compose restart web`
from that directory. This changes the canonical site and admin URLs. The panel still links
to the origin. Bookmark the new address. Existing absolute links in content may need a
serialization-aware replacement after backup. To revert, restore the service name and
repeat the Compose commands. Keep the service certificate active for the upstream TLS hop.

### Troubleshoot or withdraw publication

- No address or Docker unavailable — contact support. Check quotas with `quota -s`.
- "WordPress needs about 15,000 free files in your file quota": nothing was installed. The account's file limit (the second
  pair of columns in `quota -s`) leaves less room than the blog's images and volumes need. Remove files you no longer need
  (`docker system prune` frees unused images and containers), then click Install again.
- HTTPS unavailable — verify the certificate for this exact service. Never sign in through an insecure warning.
- A retry retains the database, volumes and credentials. If the MariaDB log reports interrupted
  initialization, preserve the files and ask support to check the database before another attempt.
- The blog stays down after a power loss or a killed container, and `docker compose logs web` ends with
  `bind() to unix:/run/pmss/blog.sock failed (Address in use)`: nginx leaves its socket file behind after an
  unclean stop. The shipped `compose.yaml` clears it when `web` starts. To free a blog that has the earlier file,
  run `rm ~/.pmss-wordpress/socket/blog.sock` and `docker compose restart web`.
- Uploads over 2 MB fail with "exceeds the upload_max_filesize directive": the WordPress image sets no PHP limit.
  The shipped `compose.yaml` sets 64 MB, the size nginx accepts.
- A blog installed earlier keeps its own copy of `compose.yaml` and gets neither change by itself. After a backup,
  compare `diff ~/.pmss-wordpress/compose.yaml ~/bin/wordpress/compose.yaml`. If it shows only the added
  `command:` lines and their comments, copy the shipped file over it and run `docker compose up -d` in
  `~/.pmss-wordpress`. This recreates `wordpress` and `web` (a few seconds offline) and keeps the database
  and site volumes.
- To unpublish, stop the stack, move only `~/.lighttpd/custom.d/wordpress.conf` out of
  `custom.d`, and restart your account web server from the panel. Keep the project and
  volumes for recovery. **Never use `docker compose down -v` on a blog you want to keep.**
  Removing the route cannot retract copies that visitors or search engines already made.

## Storage drivers on PMSS

On PMSS, rootless Docker prefers overlay-style drivers so containers stay fast and space-efficient:

- Cgroup v2 hosts: PMSS seeds `~/.config/docker/daemon.json` with `"exec-opts": ["native.cgroupdriver=cgroupfs"]` so first-start rootless Docker avoids the transient systemd scope permission failure seen on unified cgroup hosts.
- Debian 10/11: when `fuse-overlayfs` is available, PMSS writes `~/.config/docker/daemon.json` with `"storage-driver": "fuse-overlayfs"` and disables Docker's containerd image store via `"features": {"containerd-snapshotter": false}` so Docker honours the classic graphdriver on kernels without native rootless overlay support.
- Debian 12+: when no driver is configured yet and `fuse-overlayfs` is available, PMSS writes `~/.config/docker/daemon.json` with `"storage-driver": "fuse-overlayfs"`. This is the default and recommended mode for rootless Docker on PMSS.
- Custom drivers: if `daemon.json` already contains `storage-driver` (for example `overlay2` or `vfs`), PMSS leaves it untouched and logs that it is reusing the existing configuration. `vfs` is supported but slow and space-heavy, and should generally be considered a last resort.

`fuse-overlayfs` is in the PMSS dpkg baseline (Debian 11/12/13), so every regular update reinstalls it if it is ever removed — notably by the recurring fuse2/fuse3 apt cascade (`apt-get install fuse …` pulls bare `fuse` v2, which conflicts with and evicts `fuse3` + `fuse-overlayfs`; see GH #464/#643). This makes rootless Docker's storage driver self-heal without manual intervention. Dist-upgrades also install it best-effort. Debian 10 (buster, EOL) is not baselined for it because availability in the archived buster repos is not guaranteed.

If you ever need to change the driver, edit `~/.config/docker/daemon.json` and restart Docker. On PMSS the daemon is normally managed for you; reach out to support if you believe a driver change is required so they can coordinate it with platform tooling.

## Bridge MTU

Rootless Docker reaches the network through a user-space stack (normally slirp4netns) whose link inside your account's network namespace has MTU 65520. PMSS adds one key to an existing `~/.config/docker/daemon.json` so networks you create match it, which makes container transfers several times faster (ADR 0204):

```json
"default-network-opts": {"bridge": {"com.docker.network.driver.mtu": "65520"}}
```

- It applies to networks created after Docker's next start, such as compose networks. Docker restarts on a reboot, when you restart it, or when an update changes the Docker packages.
- Networks that already exist keep their MTU until you recreate them (`docker compose down && docker compose up -d`).
- The default bridge (`docker run` without `--network`) stays at 1500, so containers you already run there keep their MTU. To raise it as well, add `"mtu": 65520` yourself.
- Ordinary traffic leaves the server at the normal packet size.
- The key is only added when the server runs Docker 24 or later, the first version that uses it.

To keep 1500 for every new network, set the value yourself: `"com.docker.network.driver.mtu": "1500"`. PMSS keeps values you set. Deleting the key does not work, because the next maintenance run adds it again.

### VPN and tunnel containers

WireGuard and similar containers size their tunnel from the container's interface (WireGuard uses its MTU minus 80). On a 65520 network, large tunnel packets would leave the server as IP fragments, which many networks drop. Keep such a container on a network at 1500:

- `docker run`: create the network once, then attach the container to it:

  ```sh
  docker network create --opt com.docker.network.driver.mtu=1500 vpn
  docker run --network vpn ...
  ```

- compose: set the MTU on the stack's network, so it is 1500 again whenever the stack comes back up:

  ```yaml
  networks:
    default:
      driver_opts:
        com.docker.network.driver.mtu: "1500"
  ```

`docker-install-wireguard.sh` already does this with its own `wireguard` network, and stops with a message if a `wireguard` network exists at another MTU. Containers on the default bridge are unaffected.

Tunnel-container throughput is bounded by your account's single slirp4netns relay,
shared by all your containers. On Debian 12 this relay has been observed running
as one thread (see the [upstream relay loop](https://github.com/rootless-containers/slirp4netns/blob/v1.2.0/slirp4netns.c#L351-L390));
adding tunnel containers shares that same relay CPU capacity. The
[host-managed WireGuard](./wireguard.md) service (`wg-quick@wg0`) uses a host kernel
interface, separate from your account's rootless Docker network.

If PMSS finds an empty object such as `"log-opts": {}` in your `daemon.json`, it leaves the file unchanged and logs a warning, since rewriting it would turn `{}` into `[]` and Docker would refuse to start. Remove the empty entry to let PMSS update the file.

## Additional tools

If you need docker-compose, download the latest binary into `~/bin` and make it executable. The helper script `docker-install-wireguard.sh` defaults to a random port if none is supplied and prints the chosen port.

The default skeleton under `/etc/skel` provides a `~/bin/docker-install-wireguard.sh` helper and appends `~/bin` (and `~/.bin` when present) to `PATH` via `~/.bashrc` after system paths, so new accounts have the script available immediately after provisioning.

For operators, per-user Docker can be controlled via:

```
/scripts/util/userDocker.php USER {start|stop|restart|status}
```

This helper **defaults to starting `dockerd-rootless.sh` directly** (non-systemd rootless mode) once it has confirmed no rootless Docker process is running. Systemd user units are treated as advisory for start, while `stop` and `restart` pass the user's runtime directory to the user bus, fall back to a user-scoped process stop on failure, and verify that Docker is no longer running before reporting success. When `dockerEnabled=false`, the stop path also disables the user unit. Actions are logged to `/var/log/pmss/users/<username>.log` (and mirrored into `/var/log/pmss/users.log`/`.jsonl` when available).

On cgroup v2 hosts, `userDocker.php start` also backfills the same `daemon.json` override for older accounts that were provisioned before the skeleton shipped it.

## Troubleshooting

After an account move, containers with a bind mount of the Docker socket may
still reference the previous numeric UID in `/run/user/<uid>/docker.sock`.
On a failed transferred-container start, PMSS reports how many requested
containers bind another account's runtime directory and gives the current
runtime directory. Recreate affected containers with the current socket path;
PMSS leaves container definitions intact. Diagnostics contain counts, without
container IDs or customer-chosen paths, as required by ADR 0072.

If `docker ps` fails with a socket error like:

```
failed to connect to the docker API at unix:///run/user/UID/docker.sock
```

check your account's daemon processes without relying on the systemd user manager:

```
ps -u "$(id -u)" -o pid,cmd | grep '[d]ockerd'
```

Operators can check the process, unit-file and socket observations with:

```
/scripts/util/userDocker.php USER status
```

`systemctl --user status docker.service` and `journalctl --user -u docker.service`
describe the unit-managed daemon only. An inactive unit or `No journal files were
found` does not mean the watchdog's daemon is down: it runs outside the unit and
its stdout/stderr are discarded by the launcher. Ask support to inspect watchdog
activity in `/var/log/pmss/rootlessDocker.log` and per-account lifecycle actions in
`/var/log/pmss/users/<username>.log`.

If the daemon's processes are alive but `docker ps` still cannot connect to the
socket (a "wedged" daemon), do **not** `systemctl --user restart docker` — that
collides with the watchdog's running daemon. Instead stop your own docker
processes and let the platform watchdog start a fresh daemon within five minutes.

Do not stop at `pkill -KILL` on the daemon. A killed daemon cannot stop your containers, so their
processes keep running without it, each below a `containerd-shim`, and they keep their database
locks. The fresh daemon then starts a second copy of every container: a MariaDB container logs
`Can't lock aria control file ... error: 11` and the blog answers with an error until the old
processes are gone. This block asks the daemon to stop first, which stops your containers cleanly,
kills only what is still there after half a minute, and then stops the containers' leftover
processes. Everything it names belongs to your own account. It takes about a minute:

```bash
(
# 1. Ask the daemon to stop: it stops your containers first, then exits.
old=$(pgrep -d ' ' -x -u "$(id -u)" 'dockerd|rootlesskit')
pkill -x -u "$(id -u)" rootlesskit
sleep 30
# 2. What is still running of that daemon after half a minute is wedged: kill it.
for p in $old; do
    case "$(ps -o comm= -p "$p" 2>/dev/null)" in dockerd|rootlesskit) kill -KILL "$p" ;; esac
done
sleep 2
# 3. With the daemon gone, stop the containers it could not stop. Skip this if the
#    watchdog has already started a new dockerd of yours.
if pgrep -x -u "$(id -u)" dockerd >/dev/null; then
    echo "a new dockerd is running already: try docker ps before you stop anything else"
else
    shims=$(pgrep -d, -x -u "$(id -u)" containerd-shim)
    if [ -n "$shims" ]; then
        pkill -TERM -P "$shims"
        sleep 15
        pkill -KILL -P "$shims"
        kill -KILL ${shims//,/ } 2>/dev/null
    fi
fi
)
```

After the watchdog has started the new daemon (`docker ps` answers again), bring your containers back
with `docker compose up -d` in each project directory. Containers with a restart policy come back by themselves.

See the [rootless Docker limitations](https://docs.docker.com/engine/security/rootless/#known-limitations) for details.

### Locked out of your own directory after running a container

If a container's entrypoint `chown`s its data to a non-zero internal UID/GID
(the common LinuxServer.io default when `PUID`/`PGID` are left unset — see
[`docs/linuxserver.io.md`](./linuxserver.io.md) section 2.1), the affected
path ends up owned by a namespace-remapped UID on the host that is not you.
Depending on what got chowned, this can go beyond "can't delete a file" —
if the chown reached the bind-mounted directory itself, you can lose even
`ls`/read access to it, with a permission-denied error that makes it look
broken rather than just differently owned.

Running the same container again does not help, because its root (UID 0)
still maps back to you — the problem is only ever a *different*, non-zero
UID. Fix it with the bundled helper, which starts a disposable container as
UID 0 (which always maps back to your own account) against the affected
path:

```
docker-reclaim-ownership ~/docker/jellyfin/config
```

This hands ownership of the path, and everything under it, back to you. It
does not touch anything outside the path you give it. Afterwards, re-run the
container with `PUID=0`/`PGID=0` (or use `docker-install-lsio`, which already
sets them) so it does not happen again.

For a deeper guide to running linuxserver.io application containers on PMSS, see
[`docs/linuxserver.io.md`](./linuxserver.io.md). For the host-managed WireGuard
VPN service (recommended default), see [`docs/wireguard.md`](./wireguard.md);
the linuxserver.io WireGuard container is optional and runs under your own
account with Docker.

## Running your own stack alongside the managed defaults

A shared seedbox gives you an interactive shell as your own user, rootless
Docker, and your own web space &mdash; but not root. The default services (the
torrent client, your control panel, the host VPN endpoint) are managed for you
and kept alive automatically, so they are not yours to switch off system-wide.
That is by design, and it does not get in the way of a container stack: the
managed defaults are small and idle when unused, and your containers run
alongside them.

- **You cannot permanently disable a managed default from your account.** If you
  stop one, it is brought back automatically. Rather than fight it, just leave
  an unused default idle &mdash; it costs almost nothing.
- **Reach your own apps without exposing them.** Bind an app to `127.0.0.1` and
  reach it over an SSH tunnel or WireGuard; the transport is already encrypted,
  so the app needs no certificate and there is no port to negotiate with other
  tenants. See [`Docker on PMSS`](https://wiki.pulsedmedia.com/index.php/Docker_on_PMSS)
  for the full pattern.
- **Direct-published ports are not guaranteed reachable from outside.** Whether a
  `-p`-published port is reachable from the public internet depends on host
  firewalling &mdash; confirm it from an external network before relying on it.
- **Clean up your own content freely, leave the plumbing alone.** Your data and
  anything you create is yours to remove; the account&rsquo;s managed files are
  restored on the next update if removed, so deleting them is harmless but
  pointless.
