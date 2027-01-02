<?php
namespace PMSS\Tests;
require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update/systemPrep.php';

class DbusPolicyHardeningTest extends TestCase
{
    protected function setUp(): void
    {
        // Strict test mode keeps all service reloads and tmpfiles applies hermetic.
        $this->pmssTrackEnvOverrides($this->pmssTestModeEnv(), true);
    }

    /** Install the complete policy set and return each artifact body by basename. */
    private function installDisclosureArtifacts(): array
    {
        $dbusDir = $this->pmssMakeTempDir('pmss-dbus-policy-', 0700);
        $tmpfilesDir = $this->pmssMakeTempDir('pmss-tmpfiles-', 0700);
        $logindDir = $this->pmssMakeTempDir('pmss-logind-', 0700);
        $this->pmssTrackEnvOverrides([
            'PMSS_DBUS_SYSTEM_POLICY_DIR' => $dbusDir,
            'PMSS_TMPFILES_DIR' => $tmpfilesDir,
            'PMSS_LOGIND_DROPIN_DIR' => $logindDir,
        ], true);

        \pmssEnsureSystemdDbusDisclosureHardening(self::pmssMakeCallbacks(['log' => null])['log']);

        $bodies = [];
        foreach ([$dbusDir, $tmpfilesDir, $logindDir] as $dir) {
            foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $basename) {
                $body = @file_get_contents($dir.'/'.$basename);
                $this->assertTrue(is_string($body), 'artifact installed: '.$basename);
                $bodies[$basename] = (string) $body;
            }
        }
        return $bodies;
    }

    public function testDisclosureHardeningArtifactSnapshot(): void
    {
        $bodies = $this->installDisclosureArtifacts();
        foreach (['10-pmss-systemd1-restrict.conf', '10-pmss-login1-restrict.conf', 'pmss-run-systemd-users.conf',
            'pmss-run-systemd-sessions.conf', 'pmss-run-systemd-transient.conf', '10-pmss-run-directory-mode.conf',
            'pmss-linger-directory.conf', '10-pmss-linger-directory-mode.conf'] as $name) {
            $this->assertTrue(isset($bodies[$name]), 'artifact installed: '.$name);
        }

        // systemd1: one default-context policy that closes the destination and its signals. Later rules win, so the two
        // exceptions an account's own user manager needs come after their deny.
        $this->assertSame([
            ['deny', ['send_destination' => 'org.freedesktop.systemd1']],
            ['allow', ['send_destination' => 'org.freedesktop.systemd1', 'send_interface' => 'org.freedesktop.systemd1.Manager',
                'send_member' => 'AttachProcessesToUnit']],
            ['deny', ['receive_sender' => 'org.freedesktop.systemd1', 'receive_type' => 'signal']],
            ['allow', ['receive_sender' => 'org.freedesktop.systemd1', 'receive_interface' => 'org.freedesktop.systemd1.Agent',
                'receive_member' => 'Released', 'receive_type' => 'signal']],
        ], $this->policyRules($bodies['10-pmss-systemd1-restrict.conf']));

        // login1: the whole destination is denied first, then only the two self-queries are allowed back.
        $login = $this->policyRules($bodies['10-pmss-login1-restrict.conf']);
        $this->assertSame(['deny', ['send_destination' => 'org.freedesktop.login1']], $login[0]);
        $allowed = [];
        foreach (array_slice($login, 1) as [$tag, $attributes]) {
            $this->assertSame('allow', $tag);
            $this->assertSame('org.freedesktop.login1', $attributes['send_destination'] ?? null);
            $allowed[] = $attributes['send_member'] ?? '';
        }
        sort($allowed);
        $this->assertSame(['GetSessionByPID', 'GetUserByPID'], $allowed, 'only the self-queries are allowed back');
        $this->assertStringContainsString('RuntimeDirectoryMode=0750', $bodies['10-pmss-run-directory-mode.conf']);
    }

    /** The rules of the single default-context policy of a bus configuration, as [element, attributes] pairs. */
    private function policyRules(string $xml): array
    {
        $previous = libxml_use_internal_errors(true);
        $document = new \DOMDocument();
        $loaded = $document->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $this->assertTrue($loaded, 'policy is well-formed XML');
        $policies = $document->getElementsByTagName('policy');
        $this->assertSame(1, $policies->length, 'one policy per file');
        $this->assertSame('default', $policies->item(0)->getAttribute('context'), 'the policy applies to every non-root caller');
        $rules = [];
        foreach ($policies->item(0)->childNodes as $node) {
            if (!$node instanceof \DOMElement) continue;
            $attributes = [];
            foreach ($node->attributes as $attribute) $attributes[$attribute->name] = $attribute->value;
            $rules[] = [$node->tagName, $attributes];
        }
        return $rules;
    }
    public function testLoginPolicyDeniesDestinationButPreservesSelfQueries(): void
    {
        $xml = $this->installDisclosureArtifacts()['10-pmss-login1-restrict.conf'];
        $this->assertStringContainsAllStrings(['<policy context="default">', '<deny send_destination="org.freedesktop.login1"/>'], $xml);

        foreach (['GetSessionByPID', 'GetUserByPID'] as $member) {
            $this->assertStringContainsString('send_member="'.$member.'"/>', $xml, 'preserves self-query '.$member);
        }
        foreach (['Introspectable', 'Properties', 'ListSessions', 'GetSession"'] as $member) {
            $this->assertStringNotContainsString('send_member="'.$member, $xml, 'does not re-allow '.$member);
        }
        $this->assertStringNotContainsString('user="root"', $xml, 'does not touch root policy');
    }

    public function testSystemdPolicyDeniesWholeDestinationAndLeavesRoot(): void
    {
        $xml = $this->installDisclosureArtifacts()['10-pmss-systemd1-restrict.conf'];
        $this->assertStringContainsString('<deny send_destination="org.freedesktop.systemd1"/>', $xml);
        // No lookup, listing or property read is allowed back: any of them can name another account's unit.
        foreach (['GetUnit', 'GetUnitByPID', 'GetAll', 'Get', 'ListUnits', 'Subscribe'] as $member) {
            $this->assertStringNotContainsString('send_member="'.$member.'"', $xml, 'does not re-allow '.$member);
        }
        $this->assertStringNotContainsString('org.freedesktop.DBus.', $xml, 'no generic interface is re-allowed');
        $this->assertStringNotContainsString('user="root"', $xml, 'does not touch root policy');
    }

    public function testOnlyAnAnsweredCallMarksTheBusRuleAsNotInEffect(): void
    {
        $before = $GLOBALS['PMSS_ACCESS_RULES_LOADED'] ?? null;
        try {
            foreach (["sh -c 'echo Call failed: Access denied; exit 1'" => [null, ''],
                "sh -c 'echo Failed to connect to bus; exit 1'" => [null, '[WARN] Could not check'],
                "sh -c 'echo s 252'" => [false, '[ERROR] The service manager bus rule is not in effect']] as $command => [$flag, $message]) {
                unset($GLOBALS['PMSS_ACCESS_RULES_LOADED']);
                $logged = [];
                \pmssSystemdManagerRuleCheck($this->pmssMakeArrayLogger($logged), $command);
                $this->assertSame($flag, $GLOBALS['PMSS_ACCESS_RULES_LOADED'] ?? null, $command);
                $this->assertSame($message === '' ? 0 : 1, count($logged), $command);
                if ($message !== '') $this->assertStringContainsString($message, $logged[0]);
            }
        } finally {
            if ($before === null) unset($GLOBALS['PMSS_ACCESS_RULES_LOADED']); else $GLOBALS['PMSS_ACCESS_RULES_LOADED'] = $before;
        }
    }

    public function testManagedDbusPoliciesAreWellFormedXml(): void
    {
        $bodies = $this->installDisclosureArtifacts();
        foreach (['10-pmss-login1-restrict.conf', '10-pmss-systemd1-restrict.conf'] as $basename) {
            $previous = libxml_use_internal_errors(true);
            $document = new \DOMDocument();
            $ok = $document->loadXML($bodies[$basename], LIBXML_NONET);
            $errors = libxml_get_errors();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            $detail = '';
            foreach ($errors as $error) {
                $detail .= ' '.trim($error->message);
            }
            $this->assertTrue($ok, $basename.' is well-formed XML;'.$detail);
        }
    }

    public function testTmpfilesPoliciesRestrictRuntimeDirectories(): void
    {
        $bodies = $this->installDisclosureArtifacts();
        foreach (['users', 'sessions', 'transient'] as $leaf) {
            $body = $bodies['pmss-run-systemd-'.$leaf.'.conf'];
            $this->assertStringContainsString('d /run/systemd/'.$leaf.' 0750 root root', $body);
            $this->assertStringContainsAndOmitsStrings([], ['0644', '0755'], $body);
        }
    }

    public function testUsersDirectoryStaysReadableForDbus(): void
    {
        $bodies = $this->installDisclosureArtifacts();
        $lines = array_values(array_filter(explode("\n", $bodies['pmss-run-systemd-users.conf']), static function (string $line): bool {
            return $line !== '' && $line[0] !== '#';
        }));
        $this->assertSame([
            'd /run/systemd/users 0750 root root -',
            'a+ /run/systemd/users - - - - group:messagebus:r-x',
        ], $lines);
        $this->assertStringNotContainsString('messagebus', $bodies['pmss-run-systemd-sessions.conf']);
    }

    public function testLingerFlagsAreTraversableButNeverListable(): void
    {
        // Flags are named after accounts; logind resets its state directory mode on start, so both layers are needed.
        $bodies = $this->installDisclosureArtifacts();
        $rules = static function (string $body): array {
            return array_values(array_filter(explode("\n", $body), static function (string $line): bool {
                return $line !== '' && $line[0] !== '#';
            }));
        };
        $this->assertSame(['d /var/lib/systemd/linger 0751 root root -'], $rules($bodies['pmss-linger-directory.conf']));
        $this->assertSame(['[Service]', 'StateDirectoryMode=0751'], $rules($bodies['10-pmss-linger-directory-mode.conf']));
    }

    public function testCompletePolicyInstallIsIdempotent(): void
    {
        $this->installDisclosureArtifacts();

        $secondRun = [];
        \pmssEnsureSystemdDbusDisclosureHardening($this->pmssMakeArrayLogger($secondRun));
        foreach (['systemd1 D-Bus access policy', 'logind D-Bus enumeration policy', '/run/systemd/users tmpfiles policy', '/run/systemd/sessions tmpfiles policy', '/run/systemd/transient tmpfiles policy', 'logind runtime directory mode drop-in', '/var/lib/systemd/linger tmpfiles policy', 'logind linger directory mode drop-in'] as $label) {
            $this->pmssAssertMessagesContain($secondRun, $label.' already present and up to date', 'idempotent skip: '.$label);
        }
    }

    public function testLogindDropinKeepsModeAndRepairsTheAclBeforeEveryStart(): void
    {
        $body = $this->installDisclosureArtifacts()['10-pmss-run-directory-mode.conf'];
        $lines = array_values(array_filter(explode("\n", $body), static function (string $line): bool {
            return $line !== '' && $line[0] !== '#';
        }));
        $this->assertSame([
            '[Service]',
            'RuntimeDirectoryMode=0750',
            'ExecStartPre=-/bin/systemd-tmpfiles --create /etc/tmpfiles.d/pmss-run-systemd-users.conf',
        ], $lines);
    }

    public function testLogindDropinIsNotInstalledWithoutTheUsersPolicy(): void
    {
        // Negative control: 0750 without the messagebus ACL stops logind from starting, so the drop-in needs the users policy.
        $root = $this->pmssMakeTempDir('pmss-nopolicy-', 0700);
        file_put_contents($root.'/blocker', 'a file where the tmpfiles directory would be created');
        $logindDir = $root.'/logind.service.d';
        mkdir($logindDir, 0700);
        $this->pmssTrackEnvOverrides([
            'PMSS_DBUS_SYSTEM_POLICY_DIR' => $this->pmssMakeTempDir('pmss-dbus-policy-', 0700),
            'PMSS_TMPFILES_DIR' => $root.'/blocker/tmpfiles.d',
            'PMSS_LOGIND_DROPIN_DIR' => $logindDir,
        ], true);

        $messages = [];
        \pmssEnsureSystemdDbusDisclosureHardening($this->pmssMakeArrayLogger($messages));

        $this->assertSame(['10-pmss-linger-directory-mode.conf'], array_values(array_diff(scandir($logindDir) ?: [], ['.', '..'])),
            'no runtime mode drop-in without the users policy; the linger drop-in does not depend on it');
        $this->pmssAssertMessagesContain($messages, 'Skipping logind runtime directory mode drop-in', 'skip is logged');
    }
}
