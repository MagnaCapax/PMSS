<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/MiniMachineCaseTrait.php';

/**
 * The real changePw.php on a machine with two accounts: the named account's system password and web password change to the same hash
 * and the other account's do not; a refused request changes nothing. chpasswd and the account files are the machine's own.
 */
class ChangePasswordMachineTest extends TestCase
{
    use MiniMachineCaseTrait;

    const NEW_PASSWORD = 'dummy-new-password-1';

    private function machine(): MiniMachine
    {
        $m = $this->miniMachine();
        foreach (['fixtur01' => 1001, 'fixtur02' => 1002] as $name => $uid) {
            $m->account($name, $uid);
            $m->put('/home/'.$name.'/.lighttpd/.htpasswd', $name.':'.password_hash('dummy-old-password-'.$uid, PASSWORD_BCRYPT)."\nextra:dummyhash\n", 0640);
            $m->put('/home/'.$name.'/data/payload', 'payload');
            $m->put('/home/'.$name.'/.lighttpd/pikkumies-socket', bin2hex(random_bytes(32)).'='.time()."\n", 0600);
            $m->owner('/home/'.$name, $uid, $uid, true);
        }
        $m->mkdir('/var/log/pmss');
        $m->mkdir('/var/lib/pmss');
        return $m;
    }

    /** The /etc/shadow line of an account, or ''. */
    private function shadowLine(MiniMachine $m, string $name): string
    {
        foreach (explode("\n", (string) $m->read('/etc/shadow')) as $line) {
            if (strpos($line, $name.':') === 0) {
                return $line;
            }
        }
        return '';
    }

    /** The hash field of a line "name:hash:...". */
    private function hashOf(string $line): string
    {
        return explode(':', $line)[1] ?? '';
    }

    public function testChangePasswordSetsBothPasswordsOfTheNamedAccountOnly(): void
    {
        $m = $this->machine();
        $other = [$this->shadowLine($m, 'fixtur02'), $m->read('/home/fixtur02/.lighttpd/.htpasswd'), $this->shadowLine($m, 'root')];
        $before = $this->shadowLine($m, 'fixtur01');
        $otherSocket = $m->read('/home/fixtur02/.lighttpd/pikkumies-socket');
        $this->assertTrue(is_string($otherSocket) && $otherSocket !== '');
        $run = $m->run(['php', '/scripts/changePw.php', 'fixtur01', self::NEW_PASSWORD]);
        $this->assertSame(0, $run['rc'], 'exit code: '.$run['output']);
        $this->assertStringContainsString('fixtur01', $run['output'], 'the command did not reach its end');
        $this->assertStringContainsString(self::NEW_PASSWORD, $run['output'], 'the new credential is not shown to the operator');
        $hash = $this->hashOf($this->shadowLine($m, 'fixtur01'));
        $this->assertTrue($this->shadowLine($m, 'fixtur01') !== $before && password_verify(self::NEW_PASSWORD, $hash), 'the system hash does not verify the new credential');
        $htpasswd = (string) $m->read('/home/fixtur01/.lighttpd/.htpasswd');
        $this->assertStringContainsString('fixtur01:'.$hash."\n", $htpasswd, 'the web hash differs from the system hash');
        $this->assertStringContainsString("extra:dummyhash\n", $htpasswd, 'another entry of the file was lost');
        $this->assertSame($other, [$this->shadowLine($m, 'fixtur02'), $m->read('/home/fixtur02/.lighttpd/.htpasswd'), $this->shadowLine($m, 'root')], 'another account changed');
        $this->assertSame('payload', $m->read('/home/fixtur01/data/payload'));
        $this->assertSame(null, $m->read('/home/fixtur01/.lighttpd/pikkumies-socket'), 'password change revokes socket admission');
        $this->assertTrue(in_array('removed /home/fixtur01/.lighttpd/pikkumies-socket 1001:1001', $run['changes'], true), 'the record was removed, not merely made unreadable');
        $this->assertSame($otherSocket, $m->read('/home/fixtur02/.lighttpd/pikkumies-socket'), 'another account keeps its exact socket record');
        $this->assertSame([], $this->touching($run['changes'], 'fixtur02'), 'the other account\'s files changed');
    }

    public function testChangePasswordGeneratesAPasswordAndTheJsonlFormReportsBothResults(): void
    {
        $m = $this->machine();
        $run = $m->run(['php', '/scripts/changePw.php', '--jsonl', 'fixtur02', '']);
        $this->assertSame(0, $run['rc'], 'exit code: '.$run['output']);
        $lines = explode("\n", $run['output']);
        $payload = json_decode((string) end($lines), true);
        $this->assertTrue(is_array($payload), 'no JSON result: '.$run['output']);
        $this->assertSame(['fixtur02', 0, 0], [$payload['username'], $payload['passwd_rc'], $payload['htpasswd_rc']]);
        $this->assertMatches('/^.{9,14}$/', (string) $payload['new_credential'], 'a generated credential has 9 to 14 characters');
        $this->assertStringNotContainsString('*******', $run['output'], 'the JSON form also prints the text form');
        $hash = $this->hashOf($this->shadowLine($m, 'fixtur02'));
        $this->assertTrue(password_verify($payload['new_credential'], $hash), 'the generated credential does not verify against the system hash');
        $this->assertStringContainsString('fixtur02:'.$hash."\n", (string) $m->read('/home/fixtur02/.lighttpd/.htpasswd'));
    }

    public function testRefusedRequestsChangeNothing(): void
    {
        $m = $this->machine();
        $files = [$this->shadowLine($m, 'fixtur01'), $m->read('/home/fixtur01/.lighttpd/.htpasswd'), $this->shadowLine($m, 'fixtur02'), $m->read('/home/fixtur02/.lighttpd/.htpasswd')];
        // No password line on stdin: an error, not a generated password.
        $noInput = $m->run(['php', '/scripts/changePw.php', '--password-stdin', 'fixtur01']);
        $this->assertSame(1, $noInput['rc'], 'missing input: '.$noInput['output']);
        $this->assertStringContainsString('Password input is unavailable', $noInput['output']);
        // An account that is not on the machine, and a name that is not an account name at all. Both end with a message; the exit code is
        // not checked here: the command ends them with die(), so the code is 0 (scripts/lib/user/userFilesystem.php, requireCliUserHome).
        $unknown = $m->run(['php', '/scripts/changePw.php', 'ghost', self::NEW_PASSWORD]);
        $this->assertStringContainsString('USER NOT FOUND', $unknown['output'], 'an unknown account was not refused: '.$unknown['output']);
        $invalid = $m->run(['php', '/scripts/changePw.php', '../fixtur02', self::NEW_PASSWORD]);
        $this->assertStringContainsString('Invalid username', $invalid['output'], 'an invalid name was not refused: '.$invalid['output']);
        $this->assertSame([], array_values(array_filter(array_merge($noInput['changes'], $unknown['changes'], $invalid['changes']), static function (string $change): bool {
            return strpos($change, '/etc/shadow') !== false || strpos($change, '.htpasswd') !== false;
        })), 'a refused request changed the password files');
        $this->assertSame($files, [$this->shadowLine($m, 'fixtur01'), $m->read('/home/fixtur01/.lighttpd/.htpasswd'), $this->shadowLine($m, 'fixtur02'), $m->read('/home/fixtur02/.lighttpd/.htpasswd')]);
    }
}
