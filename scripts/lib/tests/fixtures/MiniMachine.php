<?php
namespace PMSS\Tests;

/**
 * One real command, run as root in a small machine of its own, and the exact list of what it did to that machine.
 *
 * The command runs in its own user, mount, pid and network namespace (unshare), inside a root directory the machine owns:
 * /usr, /bin, /sbin and /lib* are the host's, read-only; /etc, /var, /home, /root, /run, /tmp, /opt, /srv, /scripts and
 * /usr/local are the machine's own writable directories, and /home is a mount of its own (PMSS refuses to run without one); /proc is its own. No network. The repository's scripts/ and etc/
 * can be placed where an installation has them (/scripts, /etc/seedbox, /etc/skel). The tools that reach outside the machine
 * (apt-get, dpkg, systemctl, reboot ...) are stand-ins, mounted over the full path of the tool and put first in PATH; each call
 * is recorded. What the command changed is the difference between the machine's writable directories before and after.
 *
 * What it cannot see: one user id is mapped (root inside, the test's own user outside), so a second owner cannot exist and a
 * change of owner is only reported by difference(); a change of modification time alone is not listed; /proc and /sys
 * settings cannot be changed from a user namespace (a command that writes them needs the path as an argument, which the test
 * points into the machine); /sys has no kernel behind it here: it is a directory of the machine's own that a test fills with the files a
 * command reads and writes there.
 * A directory or file the command closed (mode 0000 ...) is opened for the look; it stays open after the run, so the test can read it and
 * the machine's directory can be removed, and is closed again when the next run starts.
 */
class MiniMachine
{
    /** Tools that reach outside the machine: calls are recorded and do nothing. */
    const STAND_INS = ['apt', 'apt-get', 'aptitude', 'apt-key', 'dpkg', 'dpkg-reconfigure', 'update-initramfs', 'systemctl', 'service',
        'reboot', 'shutdown', 'poweroff', 'curl', 'wget'];
    /** Top-level entries of the machine that are not scanned for changes. */
    const NOT_SCANNED = ['proc', 'dev', '.mini', 'usr', 'home'];

    /** @var string the machine's directory on the host */
    private $dir;
    /** @var string what the command sees as / */
    private $root;
    /** @var array<string, array{0:int,1:string}> tool name => [exit code, printed text] */
    private $tools = [];
    /** @var string[] host directories bound read-only into the machine, without the leading slash */
    private $readOnly = ['usr'];
    /** @var array<int, array{0:string,1:int}> what the last run's command closed and the look opened: [host path, its mode] */
    private $opened = [];

    /** Why a machine cannot be made here, or '' when it can (a test throws SkipTest with the text). */
    public static function unavailable(): string
    {
        static $answer = null;
        if ($answer !== null) {
            return $answer;
        }
        foreach (['unshare', 'mount', 'chroot', 'env', 'timeout', 'git', 'cp', 'sh'] as $tool) {
            if (self::tool($tool) === '') {
                return $answer = 'needs '.$tool;
            }
        }
        $probe = sys_get_temp_dir().'/pmss-mini-probe-'.bin2hex(random_bytes(4));
        @mkdir($probe, 0700, true);
        exec(escapeshellarg(self::tool('unshare')).' -Urmpnf '.escapeshellarg(self::tool('sh')).' -c '
            .escapeshellarg(escapeshellarg(self::tool('mount')).' --make-rprivate / && '.escapeshellarg(self::tool('mount')).' -t proc proc '.escapeshellarg($probe))
            .' </dev/null 2>&1', $lines, $rc);
        @rmdir($probe);
        return $answer = $rc === 0 ? '' : 'needs unprivileged user, mount, pid and network namespaces with a private proc ('.trim(implode(' ', $lines)).')';
    }

    /** Absolute path of a system tool, found without relying on the test account's PATH ('' when absent). */
    public static function tool(string $name): string
    {
        foreach (['/usr/bin', '/bin', '/usr/sbin', '/sbin'] as $directory) {
            if (is_file($directory.'/'.$name) && is_executable($directory.'/'.$name)) {
                return $directory.'/'.$name;
            }
        }
        return '';
    }

    /**
     * @param string  $dir      an empty directory on the host that holds the machine; the caller removes it
     * @param ?string $repoRoot repository whose scripts/ and etc/ are placed at /scripts and /etc, or null for a bare machine
     */
    public function __construct(string $dir, ?string $repoRoot = null)
    {
        $this->dir = rtrim($dir, '/');
        $this->root = $this->dir.'/root';
        foreach (['', '/etc', '/var', '/var/log', '/var/lib', '/var/tmp', '/home', '/root', '/run', '/tmp', '/opt', '/srv', '/proc', '/dev', '/sys', '/usr',
            '/.mini', '/.mini/bin'] as $sub) {
            $this->make($this->root.$sub, 0755);
        }
        $this->make($this->dir.'/usr-local', 0755);
        $this->make($this->dir.'/home', 0755);
        chmod($this->root.'/tmp', 01777);
        chmod($this->root.'/var/tmp', 01777);
        @symlink('../run', $this->root.'/var/run');
        foreach (['bin', 'sbin', 'lib', 'lib32', 'lib64', 'libx32'] as $name) {
            if (is_link('/'.$name)) {
                symlink((string) readlink('/'.$name), $this->root.'/'.$name);
            } elseif (is_dir('/'.$name)) {
                $this->make($this->root.'/'.$name, 0755);
                $this->readOnly[] = $name;
            }
        }
        foreach (['null', 'zero', 'full', 'random', 'urandom'] as $node) {
            touch($this->root.'/dev/'.$node);
        }
        foreach (['fd' => '/proc/self/fd', 'stdin' => '/proc/self/fd/0', 'stdout' => '/proc/self/fd/1', 'stderr' => '/proc/self/fd/2'] as $name => $target) {
            symlink($target, $this->root.'/dev/'.$name);
        }
        foreach (['ld.so.cache', 'ld.so.conf', 'ld.so.conf.d', 'alternatives', 'php'] as $entry) {
            if (file_exists('/etc/'.$entry)) {
                $this->shell('cp -a '.escapeshellarg('/etc/'.$entry).' '.escapeshellarg($this->root.'/etc/'.$entry));
            }
        }
        $this->put('/etc/passwd', "root:x:0:0:root:/root:/bin/sh\nnobody:x:65534:65534:nobody:/nonexistent:/usr/sbin/nologin\n");
        $this->put('/etc/group', "root:x:0:\nnogroup:x:65534:\n");
        $this->put('/etc/nsswitch.conf', "group: files\nhosts: files\npasswd: files\n");
        $this->put('/etc/os-release', "PRETTY_NAME=\"Debian GNU/Linux 12 (bookworm)\"\nNAME=\"Debian GNU/Linux\"\nVERSION_ID=\"12\"\nVERSION=\"12 (bookworm)\"\nVERSION_CODENAME=bookworm\nID=debian\n");
        $this->put('/etc/debian_version', "12.5\n");
        if ($repoRoot !== null) {
            $this->shell('cp -a '.escapeshellarg($repoRoot.'/scripts').' '.escapeshellarg($this->root.'/scripts'));
            $this->shell('cp -a '.escapeshellarg($repoRoot.'/etc/.').' '.escapeshellarg($this->root.'/etc/'));
        }
    }

    /** Make the machine answer for a tool as a stand-in does: print $out and exit with $rc. Every call is recorded. */
    public function standIn(string $tool, int $rc = 0, string $out = ''): void
    {
        $this->tools[$tool] = [$rc, $out];
    }

    /** Write a file into the machine (parents are made); a path in a read-only folder is refused. */
    public function put(string $path, string $content, int $mode = 0644): void
    {
        $host = $this->hostPath($path);
        $this->make(dirname($host), 0755);
        file_put_contents($host, $content);
        chmod($host, $mode);
    }

    public function mkdir(string $path, int $mode = 0755): void
    {
        $this->make($this->hostPath($path), $mode);
    }

    public function symlink(string $path, string $target): void
    {
        $host = $this->hostPath($path);
        $this->make(dirname($host), 0755);
        symlink($target, $host);
    }

    /** What the file in the machine holds now, or null when there is none. */
    public function read(string $path): ?string
    {
        $content = @file_get_contents($this->hostPath($path));
        return $content === false ? null : $content;
    }

    /** A git repository in the machine at $path holding $files (relative path => content), one commit on branch main. */
    public function gitSource(string $path, array $files): void
    {
        $host = $this->hostPath($path);
        foreach ($files as $name => $content) {
            $this->make(dirname($host.'/'.$name), 0755);
            file_put_contents($host.'/'.$name, $content);
        }
        $git = 'HOME='.escapeshellarg($this->dir).' GIT_CONFIG_NOSYSTEM=1 '.escapeshellarg(self::tool('git')).' -C '.escapeshellarg($host);
        $this->shell($git.' -c init.defaultBranch=main init -q && '.$git.' add -A && '.$git
            .' -c user.name=fixtur01 -c user.email=fixtur01@example.invalid -c commit.gpgsign=false commit -q -m fixture');
    }

    /**
     * Run one command in the machine and report what happened.
     *
     * @param string[]              $argv command and arguments; run as root with PATH, HOME=/root and the given environment only
     * @param array<string, string> $env  additional environment
     * @return array{rc:int, output:string, calls:array<int, string[]>, changes:string[]} exit code (124: timed out), stdout and stderr
     *     together, each stand-in call as [tool, argument ...], and the machine's changes as difference() lists them
     */
    public function run(array $argv, array $env = [], int $timeout = 120): array
    {
        $this->writeStandIns();
        @unlink($this->root.'/.mini/calls');
        $this->close();
        $before = $this->snapshot(false);
        $mount = escapeshellarg(self::tool('mount'));
        $steps = [$mount.' --make-rprivate /'];
        foreach ($this->readOnly as $name) {
            $steps[] = $mount.' --bind /'.$name.' '.escapeshellarg($this->root.'/'.$name);
            $steps[] = $mount.' -o remount,bind,ro '.escapeshellarg($this->root.'/'.$name);
        }
        foreach ($this->ownMounts() as $path => $host) {
            if (is_dir($path)) {
                $steps[] = $mount.' --bind '.escapeshellarg($host).' '.escapeshellarg($this->root.$path);
            }
        }
        $steps[] = $mount.' -t proc proc '.escapeshellarg($this->root.'/proc');
        foreach (['null', 'zero', 'full', 'random', 'urandom'] as $node) {
            $steps[] = $mount.' --bind /dev/'.$node.' '.escapeshellarg($this->root.'/dev/'.$node);
        }
        foreach ($this->standInTargets() as $target) {
            $steps[] = $mount.' --bind '.escapeshellarg($this->root.'/.mini/bin/'.basename($target)).' '.escapeshellarg($this->root.$target);
        }
        $environment = ['PATH' => '/.mini/bin:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin', 'HOME' => '/root', 'LC_ALL' => 'C', 'TERM' => 'dumb'];
        $words = [];
        foreach (array_merge($environment, $env) as $key => $value) {
            $words[] = escapeshellarg($key.'='.$value);
        }
        $steps[] = 'exec '.escapeshellarg(self::tool('chroot')).' '.escapeshellarg($this->root).' /usr/bin/timeout --kill-after=5s '.(int) $timeout
            .' /usr/bin/env -i '.implode(' ', $words).' '.implode(' ', array_map('escapeshellarg', $argv));
        $lines = [];
        $rc = 1;
        exec(escapeshellarg(self::tool('unshare')).' -Urmpnf --kill-child '.escapeshellarg(self::tool('sh')).' -c '.escapeshellarg(implode(' && ', $steps))
            .' </dev/null 2>&1', $lines, $rc);
        return ['rc' => $rc, 'output' => implode("\n", $lines), 'calls' => $this->recordedCalls(), 'changes' => self::difference($before, $this->snapshot(true))];
    }

    /**
     * The changes between two snapshots, one line each, ordered by path: "added /p", "removed /p" (a directory's path ends in /),
     * "content /p", "mode /p 0644 -> 0600", "owner /p 0:0 -> 5:5", "link /p a -> b", "type /p f -> d".
     *
     * @param array<string, array<string, mixed>> $before
     * @param array<string, array<string, mixed>> $after
     * @return string[]
     */
    public static function difference(array $before, array $after): array
    {
        $paths = array_keys($before + $after);
        sort($paths, SORT_STRING);
        $changes = [];
        foreach ($paths as $path) {
            $old = $before[$path] ?? null;
            $new = $after[$path] ?? null;
            if ($old === null || $new === null) {
                $entry = $old ?? $new;
                $changes[] = ($old === null ? 'added ' : 'removed ').$path.($entry['type'] === 'd' ? '/' : '');
                continue;
            }
            if ($old['type'] !== $new['type']) {
                $changes[] = 'type '.$path.' '.$old['type'].' -> '.$new['type'];
                continue;
            }
            if ($old['type'] === 'l' && $old['sum'] !== $new['sum']) {
                $changes[] = 'link '.$path.' '.$old['sum'].' -> '.$new['sum'];
            }
            if ($old['type'] === 'f' && $old['sum'] !== $new['sum']) {
                $changes[] = 'content '.$path;
            }
            if ($old['type'] !== 'l' && $old['mode'] !== $new['mode']) {
                $changes[] = sprintf('mode %s %04o -> %04o', $path, $old['mode'], $new['mode']);
            }
            if ($old['uid'] !== $new['uid'] || $old['gid'] !== $new['gid']) {
                $changes[] = 'owner '.$path.' '.$old['uid'].':'.$old['gid'].' -> '.$new['uid'].':'.$new['gid'];
            }
        }
        return $changes;
    }

    /** The host path of a machine path; the folders the machine only reads are refused. */
    private function hostPath(string $path): string
    {
        foreach ($this->ownMounts() as $mountPoint => $host) {
            if ($path === $mountPoint || strpos($path, $mountPoint.'/') === 0) {
                return $host.substr($path, strlen($mountPoint));
            }
        }
        $top = explode('/', ltrim($path, '/'))[0];
        if (in_array($top, array_merge($this->readOnly, ['proc', 'dev', '.mini']), true)) {
            throw new \InvalidArgumentException($path.' is in a folder the machine only reads');
        }
        return $this->root.'/'.ltrim($path, '/');
    }

    /** @return array<string, string> machine path => host directory of the places that are mounts of their own, in the order they are mounted */
    private function ownMounts(): array
    {
        return ['/usr/local' => $this->dir.'/usr-local', '/home' => $this->dir.'/home'];
    }

    /** The id of the test's own user ('u') or group ('g'): the one that is root inside the machine. */
    private static function ownId(string $kind): int
    {
        if ($kind === 'u') {
            return function_exists('posix_geteuid') ? posix_geteuid() : (int) trim((string) shell_exec('id -u'));
        }
        return function_exists('posix_getegid') ? posix_getegid() : (int) trim((string) shell_exec('id -g'));
    }

    private function make(string $path, int $mode): void
    {
        if (!is_dir($path) && !@mkdir($path, $mode, true)) {
            throw new \RuntimeException('cannot make '.$path);
        }
    }

    private function shell(string $command): void
    {
        exec($command.' 2>&1', $lines, $rc);
        if ($rc !== 0) {
            throw new \RuntimeException('machine set-up failed: '.$command.': '.implode(' ', $lines));
        }
    }

    /** One small script per stand-in, shared by every path it is mounted over: it records its call and answers as told. */
    private function writeStandIns(): void
    {
        foreach (self::STAND_INS as $name) {
            $this->tools += [$name => [0, '']];
        }
        foreach ($this->tools as $name => list($rc, $out)) {
            $script = "#!/bin/sh\n{ printf '%s' \"\${0##*/}\"; for a in \"\$@\"; do printf '\\t%s' \"\$a\"; done; printf '\\n'; } >> /.mini/calls\n"
                .($out === '' ? '' : 'printf \'%s\\n\' '.escapeshellarg($out)."\n").'exit '.$rc."\n";
            file_put_contents($this->root.'/.mini/bin/'.$name, $script);
            chmod($this->root.'/.mini/bin/'.$name, 0755);
        }
    }

    /** @return string[] machine paths of the real tools the stand-ins are mounted over (plain files only; a link leads to one of them) */
    private function standInTargets(): array
    {
        $targets = [];
        foreach (array_keys($this->tools) as $name) {
            foreach (['/usr/bin', '/usr/sbin', '/bin', '/sbin'] as $directory) {
                $real = is_file($directory.'/'.$name) && !is_link($directory.'/'.$name) ? realpath($directory.'/'.$name) : false;
                if ($real !== false && strpos($real, '/usr/') === 0) {
                    $targets[$real] = $real;
                }
            }
        }
        return array_values($targets);
    }

    /** @return array<int, string[]> */
    private function recordedCalls(): array
    {
        $calls = [];
        foreach (explode("\n", rtrim((string) @file_get_contents($this->root.'/.mini/calls'), "\n")) as $line) {
            if ($line !== '') {
                $calls[] = explode("\t", $line);
            }
        }
        return $calls;
    }

    /** @param bool $final the look after the run: what it had to open stays open (see close()) */
    private function snapshot(bool $final): array
    {
        $entries = [];
        $this->walk($this->root, '', $entries, array_merge(self::NOT_SCANNED, $this->readOnly), $final);
        foreach ($this->ownMounts() as $path => $host) {
            $this->walk($host, $path, $entries, [], $final);
        }
        return $entries;
    }

    /** Close again, children first, what the last run's command had closed: the next run starts from the state the command left. */
    private function close(): void
    {
        foreach ($this->opened as list($host, $mode)) {
            @chmod($host, $mode);
        }
        $this->opened = [];
    }

    /** @param array<string, array<string, mixed>> $entries @param string[] $skip */
    private function walk(string $host, string $path, array &$entries, array $skip, bool $final): void
    {
        foreach ((array) @scandir($host) as $name) {
            if ($name === '.' || $name === '..' || in_array($name, $skip, true)) {
                continue;
            }
            $stat = lstat($host.'/'.$name);
            if ($stat === false) {
                continue;
            }
            $type = ($stat['mode'] & 0170000) === 0120000 ? 'l' : (($stat['mode'] & 0170000) === 0040000 ? 'd' : (($stat['mode'] & 0170000) === 0100000 ? 'f' : 'o'));
            $mode = $stat['mode'] & 07777;
            // Root looks into everything; the test's user owns the entry, so it opens a closed one for the look.
            $closed = ($type === 'd' && ($mode & 0700) !== 0700) || ($type === 'f' && ($mode & 0400) === 0);
            if ($closed) {
                chmod($host.'/'.$name, $mode | ($type === 'd' ? 0700 : 0400));
            }
            $sum = $type === 'l' ? (string) readlink($host.'/'.$name) : ($type === 'f' ? (string) @sha1_file($host.'/'.$name) : '');
            $entries[$path.'/'.$name] = ['type' => $type, 'mode' => $mode, 'sum' => $sum,
                'uid' => $stat['uid'] === self::ownId('u') ? 0 : $stat['uid'], 'gid' => $stat['gid'] === self::ownId('g') ? 0 : $stat['gid']];
            if ($type === 'd') {
                $this->walk($host.'/'.$name, $path.'/'.$name, $entries, [], $final);
            }
            if ($closed && $final) {
                $this->opened[] = [$host.'/'.$name, $mode];
            } elseif ($closed) {
                chmod($host.'/'.$name, $mode);
            }
        }
    }
}
