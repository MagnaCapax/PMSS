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
 * Owners: the command is root, the test's own user outside. A test that needs files of other owners calls owner() (see there), and the
 * machine then maps a second range of ids; without that one id exists and a second owner cannot. The look at the machine is made inside
 * the namespace, so ids are the ones the command sees. What it cannot see: a change of modification time alone is not listed; /proc
 * settings cannot be changed from a user namespace (a command that writes them needs the path as an argument, which the test points into
 * the machine); /sys has no kernel behind it here: it is a directory of the machine's own that a test fills with the files a command reads
 * and writes there. A directory or file the command closed (mode 0000 ...) is opened for the look; it stays open after the run, so the
 * test can read it and the machine's directory can be removed, and it is closed again when the next run starts.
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
    /** @var array<string, array{0:int,1:int}> host path => [uid, gid] that the next run gives it (see owner()) */
    private $owners = [];
    /** @var bool whether the command's root is a mount of its own, entered with pivot_root instead of chroot (see ownRootMount()) */
    private $pivot = false;
    /** @var array<string, string> path below /proc => what the command reads there (see procFile()) */
    private $procFiles = [];
    /** @var array<string, string> tool name => shell body that answers for it (see standInScript()) */
    private $scripts = [];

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
        foreach (['ld.so.cache', 'ld.so.conf', 'ld.so.conf.d', 'alternatives', 'php', 'pam.d', 'login.defs'] as $entry) {
            if (file_exists('/etc/'.$entry)) {
                $this->shell('cp -a '.escapeshellarg('/etc/'.$entry).' '.escapeshellarg($this->root.'/etc/'.$entry));
            }
        }
        $this->put('/etc/security/limits.conf', "# no limits in the machine\n");
        $this->put('/etc/passwd', "root:x:0:0:root:/root:/bin/sh\nnobody:x:65534:65534:nobody:/nonexistent:/usr/sbin/nologin\n");
        $this->put('/etc/group', "root:x:0:\nnogroup:x:65534:\n");
        $this->put('/etc/nsswitch.conf', "group: files\nhosts: files\npasswd: files\n");
        $this->put('/etc/os-release', "PRETTY_NAME=\"Debian GNU/Linux 12 (bookworm)\"\nNAME=\"Debian GNU/Linux\"\nVERSION_ID=\"12\"\nVERSION=\"12 (bookworm)\"\nVERSION_CODENAME=bookworm\nID=debian\n");
        $this->put('/etc/debian_version', "12.5\n");
        if ($repoRoot !== null) {
            $this->shell('cp -a '.escapeshellarg($repoRoot.'/scripts').' '.escapeshellarg($this->root.'/scripts'));
            $this->shell('cp -a '.escapeshellarg($repoRoot.'/etc/.').' '.escapeshellarg($this->root.'/etc/'));
            // An installation's scripts and skeleton are readable by every account, whatever the modes of the checkout were.
            $this->shell('chmod -R a+rX '.escapeshellarg($this->root.'/scripts').' '.escapeshellarg($this->root.'/etc'));
        }
    }

    /**
     * Let the command see the machine's root as a mount of its own, as a real host has (a command that lists the mounts and makes each of them
     * read-only then finds "/"), and enter it with pivot_root instead of chroot. A process in a chroot cannot create a user namespace, so a
     * command that does (an account's own namespace for rsync) needs this. Everything else is the same as without it.
     */
    public function ownRootMount(): void
    {
        foreach (['pivot_root', 'umount'] as $tool) {
            if (self::tool($tool) === '') {
                throw new \RuntimeException('needs '.$tool);
            }
        }
        $this->pivot = true;
    }

    /**
     * Let the command read a file below /proc with the given content. On kernels before 6.x a root that is not the host's root cannot read
     * the mode-0600 settings such as /proc/sys/fs/protected_symlinks (permission denied), though a real host's root can; the command's own
     * check of such a setting then fails in the machine only. The file is a stand-in for the reading; the kernel's own setting still decides
     * what the kernel does.
     */
    public function procFile(string $path, string $content): void
    {
        if (strpos($path, '/proc/') !== 0 || strpos($path, '..') !== false) {
            throw new \InvalidArgumentException($path.' is not below /proc');
        }
        $this->procFiles[$path] = $content;
    }

    /** Make the machine answer for a tool as a stand-in does: print $out and exit with $rc. Every call is recorded. */
    public function standIn(string $tool, int $rc = 0, string $out = ''): void
    {
        $this->tools[$tool] = [$rc, $out];
    }

    /**
     * Make the machine answer for a tool with a shell script of the test's own, for a tool whose answer depends on its arguments (a downloader
     * asked for several addresses). The call is recorded first, as for any stand-in; the body runs after it with the call's arguments.
     */
    public function standInScript(string $tool, string $body): void
    {
        $this->scripts[$tool] = $body;
        $this->tools += [$tool => [0, '']];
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
     * Give a path in the machine another owner than root. It takes effect at the start of the next run, in a user namespace that maps
     * a second range of ids (newuidmap, newgidmap and the test user's /etc/subuid and /etc/subgid range), so the command, the list of
     * changes and the owner column see real owners. After each run the files belong to the test's user again, so a test can read them
     * and the machine can be removed; the owners are put back at the start of the next run. Test with ownersUnavailable() first.
     */
    public function owner(string $path, int $uid, int $gid, bool $recursive = false): void
    {
        $reason = self::ownersUnavailable();
        if ($reason !== '') {
            throw new \RuntimeException('second owners are not available here: '.$reason);
        }
        $host = $this->hostPath($path);
        $this->owners[$host] = [$uid, $gid];
        if ($recursive && is_dir($host)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($host, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $entry) {
                $this->owners[$entry->getPathname()] = [$uid, $gid];
            }
        }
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
        // Every account may append to the record: a stand-in is also called by commands that run as an account.
        @unlink($this->root.'/.mini/calls');
        touch($this->root.'/.mini/calls');
        chmod($this->root.'/.mini/calls', 0666);
        $mount = escapeshellarg(self::tool('mount'));
        $steps = [$mount.' --make-rprivate /'];
        if ($this->pivot) {
            $steps[] = $mount.' --bind '.escapeshellarg($this->root).' '.escapeshellarg($this->root);
        }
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
        $this->make($this->dir.'/procfiles', 0755);
        foreach (array_keys($this->procFiles) as $number => $path) {
            file_put_contents($this->dir.'/procfiles/'.$number, $this->procFiles[$path]);
            $steps[] = $mount.' --bind '.escapeshellarg($this->dir.'/procfiles/'.$number).' '.escapeshellarg($this->root.$path);
        }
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
        $command = '/usr/bin/timeout --kill-after=5s '.(int) $timeout.' /usr/bin/env -i '.implode(' ', $words).' '.implode(' ', array_map('escapeshellarg', $argv));
        $steps[] = $this->pivot
            ? 'cd '.escapeshellarg($this->root).' && '.escapeshellarg(self::tool('pivot_root')).' . . && '.escapeshellarg(self::tool('umount')).' -l . && exec '.$command
            : 'exec '.escapeshellarg(self::tool('chroot')).' '.escapeshellarg($this->root).' '.$command;
        $job = ['root' => $this->root, 'dir' => $this->dir, 'readOnly' => $this->readOnly, 'mounts' => $this->ownMounts(), 'opened' => $this->opened,
            'owners' => $this->owners, 'before' => $this->dir.'/before.json', 'after' => $this->dir.'/after.json'];
        file_put_contents($this->dir.'/job.json', json_encode($job));
        $look = function (string $phase): string {
            return escapeshellarg(PHP_BINARY).' -r '.escapeshellarg('require_once '.var_export(__FILE__, true).'; \\'.__CLASS__.'::'.$phase.'('.var_export($this->dir.'/job.json', true).');');
        };
        $out = $this->dir.'/command.out';
        $session = $look('before').' && '.escapeshellarg(self::tool('unshare')).' -mpnf --kill-child '.escapeshellarg(self::tool('sh')).' -c '
            .escapeshellarg(implode(' && ', $steps)).' </dev/null >'.escapeshellarg($out).' 2>&1; echo $? > '.escapeshellarg($this->dir.'/command.rc').'; '.$look('after');
        $mapped = array_filter($this->owners, static function (array $ids): bool { return $ids !== [0, 0]; }) !== [];
        $log = self::session($session, $mapped);
        $before = json_decode((string) @file_get_contents($job['before']), true);
        $after = json_decode((string) @file_get_contents($job['after']), true);
        if (!is_array($before) || !is_array($after)) {
            throw new \RuntimeException('the machine could not be looked at: '.$log);
        }
        $this->opened = $after['opened'];
        $this->owners = $after['left'];
        return ['rc' => (int) trim((string) @file_get_contents($this->dir.'/command.rc')), 'output' => rtrim((string) @file_get_contents($out), "\n"),
            'calls' => $this->recordedCalls(), 'changes' => self::difference($before['entries'], $after['entries'])];
    }

    /**
     * An account of the machine: its lines in /etc/passwd, /etc/group and /etc/shadow (the password is a dummy). The home directory is
     * not made; a test that wants one fills it with put() and then gives it to the account with owner().
     */
    public function account(string $name, int $uid): void
    {
        $shadow = $this->read('/etc/shadow') ?? "root:*:19000:0:99999:7:::\n";
        $this->put('/etc/passwd', (string) $this->read('/etc/passwd')."$name:x:$uid:$uid::/home/$name:/bin/bash\n");
        $this->put('/etc/group', (string) $this->read('/etc/group')."$name:x:$uid:\n");
        $this->put('/etc/shadow', $shadow."$name:\$6\$dummysalt\$dummyhash$uid:19000:0:99999:7:::\n", 0640);
    }

    /** Why second owners are not available here, or '' when they are (a test throws SkipTest with the text). */
    public static function ownersUnavailable(): string
    {
        static $answer = null;
        if ($answer !== null) {
            return $answer;
        }
        if (($reason = self::unavailable()) !== '') {
            return $answer = $reason;
        }
        foreach (['newuidmap', 'newgidmap'] as $tool) {
            if (self::tool($tool) === '') {
                return $answer = 'needs '.$tool;
            }
        }
        if (self::subordinateStart('/etc/subuid') === null || self::subordinateStart('/etc/subgid') === null) {
            return $answer = 'needs a range of 65535 ids for the test user in /etc/subuid and /etc/subgid';
        }
        $log = self::session('d=$(mktemp -d) && touch $d/f && chown 1:1 $d/f && rm -rf $d && echo mapped', true);
        return $answer = strpos($log, 'mapped') !== false ? '' : 'the second range of ids could not be mapped ('.trim($log).')';
    }

    /** First id of the test user's subordinate range in /etc/subuid or /etc/subgid with 65535 ids or more, or null. */
    private static function subordinateStart(string $file): ?int
    {
        $name = function_exists('posix_getpwuid') ? (string) (posix_getpwuid(posix_geteuid())['name'] ?? '') : '';
        foreach ((array) @file($file, FILE_IGNORE_NEW_LINES) as $line) {
            $fields = explode(':', $line);
            if (count($fields) === 3 && ($fields[0] === $name || $fields[0] === (string) posix_geteuid()) && (int) $fields[2] >= 65535) {
                return (int) $fields[1];
            }
        }
        return null;
    }

    /**
     * Run a shell script as root in a user namespace of its own and return what it printed. With $mapped the namespace also maps ids 1 to
     * 65535 onto the test user's subordinate range, so files can have other owners inside it.
     */
    private static function session(string $script, bool $mapped): string
    {
        $unshare = escapeshellarg(self::tool('unshare'));
        $sh = escapeshellarg(self::tool('sh'));
        if (!$mapped) {
            exec($unshare.' -Urf --kill-child '.$sh.' -c '.escapeshellarg($script).' </dev/null 2>&1', $lines);
            return implode("\n", $lines);
        }
        $process = proc_open('exec '.$unshare.' -Uf --kill-child '.$sh.' -c '.escapeshellarg('read hold; '.$script).' 2>&1', [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            return 'cannot start unshare';
        }
        $pid = (int) proc_get_status($process)['pid'];
        $mine = (string) readlink('/proc/self/ns/user');
        for ($wait = 0; $wait < 250 && (string) @readlink('/proc/'.$pid.'/ns/user') === $mine; $wait++) {
            usleep(20000);
        }
        $failed = '';
        foreach (['newuidmap' => [posix_geteuid(), self::subordinateStart('/etc/subuid')], 'newgidmap' => [posix_getegid(), self::subordinateStart('/etc/subgid')]] as $tool => [$id, $start]) {
            $lines = [];
            exec(escapeshellarg(self::tool($tool)).' '.$pid.' 0 '.$id.' 1 1 '.(int) $start.' 65535 2>&1', $lines, $rc);
            $failed .= $rc === 0 ? '' : $tool.' failed: '.implode(' ', $lines);
        }
        fwrite($pipes[0], "go\n");
        fclose($pipes[0]);
        $log = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);
        return $failed.$log;
    }

    /**
     * Step one of a run, inside the namespace: put the closed entries back as they were, give the paths their owners, and look at the
     * machine. The look is written to the job's "before" file.
     */
    public static function before(string $jobFile): void
    {
        $job = json_decode((string) file_get_contents($jobFile), true);
        foreach ($job['opened'] as list($host, $mode)) {
            @chmod($host, $mode);
        }
        foreach ($job['owners'] as $host => list($uid, $gid)) {
            @lchown($host, (int) $uid);
            @lchgrp($host, (int) $gid);
        }
        $opened = $left = [];
        file_put_contents($job['before'], json_encode(['entries' => self::look($job, false, $opened, $left)]));
    }

    /**
     * Last step of a run, inside the namespace: look at the machine again, open what the command closed, and hand every file back to the
     * test's user (root inside), remembering the owners it had. The look is written to the job's "after" file.
     */
    public static function after(string $jobFile): void
    {
        $job = json_decode((string) file_get_contents($jobFile), true);
        $opened = $left = [];
        $entries = self::look($job, true, $opened, $left);
        foreach ($left as $host => list($uid, $gid)) {
            @lchown($host, 0);
            @lchgrp($host, 0);
        }
        file_put_contents($job['after'], json_encode(['entries' => $entries, 'opened' => $opened, 'left' => $left]));
    }

    /**
     * The changes between two snapshots, one line each, ordered by path: "added /p", "removed /p" (a directory's path ends in /; an owner other than root follows, as 1001:1001),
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
                $owner = $entry['uid'] === 0 && $entry['gid'] === 0 ? '' : ' '.$entry['uid'].':'.$entry['gid'];
                $changes[] = ($old === null ? 'added ' : 'removed ').$path.($entry['type'] === 'd' ? '/' : '').$owner;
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
                .(isset($this->scripts[$name]) ? $this->scripts[$name]."\n" : ($out === '' ? '' : 'printf \'%s\\n\' '.escapeshellarg($out)."\n").'exit '.$rc."\n");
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

    /**
     * One look at the machine's own places (its root directory without the mounted folders, and the directories mounted into it), as the
     * ids and modes the command sees. A final look opens what the command closed (and leaves it open) and notes every owner other than root.
     *
     * @param array<string, mixed> $job
     * @param array<int, array{0:string,1:int}> $opened
     * @param array<string, array{0:int,1:int}> $left
     * @return array<string, array<string, mixed>>
     */
    private static function look(array $job, bool $final, array &$opened, array &$left): array
    {
        $entries = [];
        self::walk($job['root'], '', $entries, array_merge(self::NOT_SCANNED, $job['readOnly']), $final, $opened, $left);
        foreach ($job['mounts'] as $path => $host) {
            self::walk($host, $path, $entries, [], $final, $opened, $left);
        }
        return $entries;
    }

    /**
     * @param array<string, array<string, mixed>> $entries
     * @param string[] $skip
     * @param array<int, array{0:string,1:int}> $opened
     * @param array<string, array{0:int,1:int}> $left
     */
    private static function walk(string $host, string $path, array &$entries, array $skip, bool $final, array &$opened, array &$left): void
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
            // Root looks into everything; a closed entry is opened for the look and, in the final look, left open.
            $closed = ($type === 'd' && ($mode & 0700) !== 0700) || ($type === 'f' && ($mode & 0400) === 0);
            if ($closed) {
                chmod($host.'/'.$name, $mode | ($type === 'd' ? 0700 : 0400));
            }
            $sum = $type === 'l' ? (string) readlink($host.'/'.$name) : ($type === 'f' ? (string) @sha1_file($host.'/'.$name) : '');
            $entries[$path.'/'.$name] = ['type' => $type, 'mode' => $mode, 'sum' => $sum, 'uid' => $stat['uid'], 'gid' => $stat['gid']];
            if ($final && ($stat['uid'] !== 0 || $stat['gid'] !== 0)) {
                $left[$host.'/'.$name] = [$stat['uid'], $stat['gid']];
            }
            if ($type === 'd') {
                self::walk($host.'/'.$name, $path.'/'.$name, $entries, [], $final, $opened, $left);
            }
            if ($closed && $final) {
                $opened[] = [$host.'/'.$name, $mode];
            } elseif ($closed) {
                chmod($host.'/'.$name, $mode);
            }
        }
    }
}
