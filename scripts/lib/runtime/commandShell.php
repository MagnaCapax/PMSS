<?php
/** Shell command construction; loaded by environment.php. @license GPL-3.0-only */

function pmssCommandArgvShellQuote(array $argv): string { return implode(' ', array_map(static function ($arg): string { return escapeshellarg((string) $arg); }, $argv)); }

/**
 * Build a shell-safe argv-style command string from a program and arguments.
 */
function pmssBuildCommand(string $program, array $args = []): string
{
    return escapeshellcmd($program).(empty($args) ? '' : ' '.pmssCommandArgvShellQuote($args));
}

function pmssBuildUserShellCommand(string $username, string $command, string $shell = ''): string { return $shell === '' ? 'su '.escapeshellarg($username).' -c '.escapeshellarg($command) : 'su -s '.escapeshellarg($shell).' -c '.escapeshellarg($command).' '.escapeshellarg($username); }

/**
 * Root launches account work without inherited env or a controlling TTY. Standard input stays the caller's
 * pipe because pmssAccountPathRun streams file content over it, so neither </dev/null nor --pty is used;
 * setsid leaves the account process without a controlling terminal.
 */
function pmssAccountPathShellCommand(int $effectiveUid, int $accountUid, string $username, string $command): string
{
    return $effectiveUid === $accountUid
        ? 'sh -c '.escapeshellarg($command)
        : 'env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin setsid runuser -u '.escapeshellarg($username)
            .' -- sh -c '.escapeshellarg($command);
}

/** Stage stdin with EXIT cleanup, byte count and caller-formatted octal mode; callers append publication guards. */
function pmssShellStdinStageCommand(string $template, int $length, string $mode): string {
    return 'tmp=$(mktemp -- '.escapeshellarg($template).') || exit 1; '
        .'trap \'rm -f -- "$tmp"\' EXIT; '
        .'cat > "$tmp" && test "$(wc -c < "$tmp")" -eq '.$length.' && chmod '.$mode.' -- "$tmp"';
}

/** Avoid su's logind session; isolate the operator TTY and environment from the account process. */
function pmssBuildUserShellNoPamCommand(string $username, string $command): string
{
    static $supportsPty = null;
    if ($supportsPty === null) {
        $help = @shell_exec('runuser --help 2>&1');
        $supportsPty = is_string($help) && strpos($help, '--pty') !== false;
        error_log('PMSS no-PAM runuser mode: '.($supportsPty ? 'pty' : 'setsid'));
    }
    $runner = $supportsPty ? 'runuser --pty' : 'setsid runuser';
    return 'env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin '.$runner.' -u '.escapeshellarg($username).' -- sh -c '.escapeshellarg($command).' </dev/null';
}
