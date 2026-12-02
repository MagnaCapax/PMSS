<?php
/** Verify interrupted Autobrr startup classification in etc/skel/install-media-stack.sh. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class MediaStackAutobrrRecoveryTest extends TestCase
{
    public function testOnlyReadableUninitializedDatabasesResumeWithoutRemovingFiles(): void
    {
        $source = $this->pmssReadRepoFile('etc/skel/install-media-stack.sh');
        foreach (['absent-migrations', 'empty-migrations', 'recorded', 'unreadable', 'query-failed',
            'users-table', 'multiple', 'existing', 'save-failed'] as $mode) {
            $home = $this->pmssMakeTempDir('pmss-autobrr-recovery-');
            foreach (['autobrr.db', 'autobrr.db-wal', 'autobrr.db-shm'] as $file) {
                $this->pmssWriteRelativeFile($home, 'config/'.$file, 'retained fixture bytes');
            }
            $this->pmssWriteExecutableFile($home.'/.bin/autobrr/autobrrctl',
                "#!/usr/bin/env bash\ncat >/dev/null\n[[ -f \"\$HOME/saved\" ]] || exit 1\necho created >>\"\$HOME/trace\"\n");
            $shell = "#!/usr/bin/env bash\nset -euo pipefail\nexport HOME=".escapeshellarg($home)
                ."\nMODE=".escapeshellarg($mode)."\n"
                .$this->pmssExtractShellFunction($source, 'autobrr_auth_seed')."\n";
            $shell .= <<<'BASH'
PMSS_MEDIA_STACK_SEED_PRIVATE=1 MEDIA_STACK_AUTH_USERNAME=fixtur01 MEDIA_STACK_APP_START_WAIT=600
AUTOBRR_BASE_URL=/public-fixtur01/autobrr/
log_info() { :; }; log_warn() { :; }; log_err() { :; }; log_ok() { :; }
media_stack_credentials_value() { echo fixture-secret; }
media_stack_session_kill_owned() { :; }
tmux() { echo migrated >>"$HOME/trace"; }
media_stack_wait_http_ok() { [[ "$2" == 600 ]] || return 1; echo waited >>"$HOME/trace"; }
autobrr_user_count() {
    [[ ! -f "$HOME/saved" ]] || { echo 1; return; }
    case "$MODE" in existing) echo 1 ;; multiple) echo 2 ;; *) return 1 ;; esac
}
sqlite3() {
    [[ "$1" == -readonly && "$2" == "$HOME/config/autobrr.db" ]] || return 1
    case "$3" in
    *sqlite_master*)
        case "$MODE" in
        unreadable) return 1 ;;
        users-table) echo users ;;
        absent-migrations|save-failed) : ;;
        *) echo schema_migrations ;;
        esac ;;
    *schema_migrations*)
        case "$MODE" in recorded) echo 1 ;; query-failed) return 1 ;; *) echo 0 ;; esac ;;
    *) return 1 ;;
    esac
}
media_stack_credentials_app_write() {
    [[ "$*" == 'autobrr fixtur01 fixture-secret' && "$MODE" != save-failed ]] || return 1
    touch "$HOME/saved"; echo saved >>"$HOME/trace"
}
if autobrr_auth_seed "$HOME/config" fixture-secret 23000; then echo rc:0; else echo rc:1; fi
BASH;
            $output = $this->pmssRunShellHarness($shell);
            $resume = in_array($mode, ['absent-migrations', 'empty-migrations'], true);
            $this->assertSame($resume || $mode === 'existing' ? 'rc:0' : 'rc:1', trim($output), $mode);
            $trace = is_file($home.'/trace') ? file_get_contents($home.'/trace') : '';
            if ($resume) $this->assertSame("migrated\nwaited\nsaved\ncreated\n", $trace);
            elseif ($mode === 'save-failed') $this->assertSame("migrated\nwaited\n", $trace);
            else $this->assertSame('', $trace, $mode);
            foreach (['autobrr.db', 'autobrr.db-wal', 'autobrr.db-shm'] as $file) {
                $this->assertSame('retained fixture bytes', file_get_contents($home.'/config/'.$file));
            }
        }
    }
}
