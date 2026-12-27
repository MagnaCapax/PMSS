<?php
/** User lifecycle audit context and JSON/text projection.
 * @license GPL-3.0-only
 */

require_once __DIR__.'/../runtime/config.php';
pmssConstantDefaultsDefine(['PMSS_USER_LOG_TEXT' => '/var/log/pmss/users.log', 'PMSS_USER_LOG_JSON' => '/var/log/pmss/users.jsonl']);

/**
 * Return argv with the words that carry a credential replaced by [REDACTED].
 *
 * An audit row keeps the shape of the call, never the credential. Words masked: the value of --password,
 * --passwd, --secret and --token (inline or as the next word); addUser.php and changePw.php take the account
 * credential as their second positional word, recreateUser.php as argv[4]. addUser.php skips only declared
 * option values, including dashed values, as pmssParseCliTokens() does; its option list is the parser's own,
 * pmssAddUserCliLongOptions(), which addUser.php has loaded before it writes a row.
 *
 * @param array<int,mixed> $argv
 * @return array<int,mixed>
 */
function pmssUserAuditArgvRedact(array $argv): array
{
    $script = basename((string) ($argv[0] ?? ''));
    $words = 0;
    $taken = false;
    $secretNext = false;
    $optionsEnded = false;
    $valueOptions = $script === 'addUser.php' && function_exists('pmssAddUserCliLongOptions') ? pmssAddUserCliLongOptions() : [];
    foreach ($argv as $i => $token) {
        if ($i === 0 || !is_string($token)) {
            continue;
        }
        $owned = $taken;
        $taken = false;
        if ($i === 4 && $script === 'recreateUser.php') {
            $argv[$i] = '[REDACTED]';
            continue;
        }
        if ($script === 'changePw.php') {
            // These three are the only options changePw.php reads; every other word, even one starting with "-", is an argument.
            if (!$optionsEnded && in_array($token, array('--', '--jsonl', '--password-stdin'), true)) {
                $optionsEnded = $token === '--';
                continue;
            }
            if (++$words === 2) {
                $argv[$i] = '[REDACTED]';
            }
            continue;
        }
        if ($script === 'addUser.php') {
            if ($owned !== false) {
                if ($owned === 'password') $argv[$i] = '[REDACTED]';
                $secretNext = false;
                continue;
            }
            if ($token !== '' && $token[0] === '-' && $token !== '-') {
                $option = substr($token, 2);
                $taken = strncmp($token, '--', 2) === 0 && in_array($option, $valueOptions, true)
                    && isset($argv[$i + 1]) && $argv[$i + 1] !== '' ? $option : false;
            } elseif (++$words === 2) {
                $argv[$i] = '[REDACTED]';
            }
        }
        if ($secretNext) {
            $secretNext = false;
            $argv[$i] = '[REDACTED]';
            continue;
        }
        if (preg_match('/^--(?:password|passwd|secret|token)(=|\z)/', $token, $match) === 1) {
            if ($match[1] === '=') {
                $argv[$i] = substr($token, 0, (int) strpos($token, '=') + 1).'[REDACTED]';
            } else {
                // addUser's declared password value is handled above; an empty next word stays positional.
                $secretNext = $script !== 'addUser.php' || $token !== '--password';
            }
            continue;
        }
    }
    return $argv;
}

/**
 * Build a shared context payload for user lifecycle audit logging.
 */
function pmssUserBaseContext(string $action, string $phase, string $username, array $extra = array()): array
{
    $operatorUid  = function_exists('posix_geteuid') ? @posix_geteuid() : null;
    $operatorName = getenv('SUDO_USER') ?: getenv('USER') ?: null;
    if ($operatorUid !== null && function_exists('posix_getpwuid')) {
        $pw = @posix_getpwuid($operatorUid);
        if (($pw['name'] ?? '') !== '') {
            $operatorName = $operatorName ?: $pw['name'];
        }
    }

    return array_merge(array(
        'event'              => 'user_'.$action,
        'action'             => $action,
        'phase'              => $phase,
        'username'           => $username,
        'operator_user'      => $operatorName,
        'operator_uid'       => $operatorUid,
        'host'               => function_exists('gethostname') ? @gethostname() : php_uname('n'),
        'ssh_connection'     => getenv('SSH_CONNECTION') ?: null,
        'ssh_client'         => getenv('SSH_CLIENT') ?: null,
        'sudo_user'          => getenv('SUDO_USER') ?: null,
        'pmss_correlation_id'=> getenv('PMSS_CORRELATION_ID') ?: null,
        'argv'               => pmssUserAuditArgvRedact($GLOBALS['argv'] ?? array()),
    ), $extra);
}

/**
 * Write a structured user lifecycle event from action/phase fields.
 */
function pmssUserLifecycleContextLog(string $action, string $phase, string $username, array $extra = array()): void
{
    pmssUserWriteLogs(pmssUserBaseContext($action, $phase, $username, $extra));
}

/**
 * Write a structured user lifecycle event with shared status/message fields.
 */
function pmssUserLifecycleContextLogStatusMessage(string $action, string $phase, string $username, string $status, string $message, array $extra = array()): void
{
    pmssUserLifecycleContextLog($action, $phase, $username,
        array_merge(array('status' => $status, 'message' => $message), $extra));
}

/**
 * Write the common lifecycle info payload for actions scoped to a home dir.
 */
function pmssUserLifecycleContextLogHomeInfo(string $action, string $phase, string $username, string $homeDir): void
{
    pmssUserLifecycleContextLog($action, $phase, $username, array('status' => 'INFO', 'home_dir' => $homeDir));
}

/**
 * Write a user lifecycle audit record to both JSON and human-readable logs.
 */
function pmssUserWriteLogs(array $payload): void
{
    if (!pmssUserLogAllowed()) {
        return;
    }
    if (!isset($payload['ts'])) {
        $payload['ts'] = date('c');
    }

    // JSON line for programmatic consumption
    pmssJsonLineAppend(PMSS_USER_LOG_JSON, $payload);

    // Text line for operators
    $status  = pmssLogScalarText($payload['status'] ?? 'INFO');
    $action  = pmssLogScalarText($payload['action'] ?? 'unknown');
    $phase   = pmssLogScalarText($payload['phase'] ?? 'unknown');
    $user    = pmssLogScalarText($payload['username'] ?? '');
    $message = isset($payload['message']) ? ' msg='.pmssLogScalarText($payload['message']) : '';
    $step    = isset($payload['step']) ? ' step='.pmssLogScalarText($payload['step']) : '';

    $text = 'user='.$user.' action='.$action.' phase='.$phase.' status='.$status.$step.$message;
    pmssLogAppendTimestampedLine(PMSS_USER_LOG_TEXT, $text);
}
