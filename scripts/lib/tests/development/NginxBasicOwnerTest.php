<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/nginxConfig/userConfigsGenerate.php';
require_once dirname(__DIR__, 2).'/nginxConfig/basicOwner.php';

/** Per-account nginx locations accept only the account's own Basic login. */
class NginxBasicOwnerTest extends TestCase
{
    protected function pmssTempDirFixtureArguments(): array { return ['tempDir', 'pmss-nginx-basic-owner-']; }

    /** The guard conditions of the proxied locations, exactly as written in the template. */
    private function templateConditions(): array
    {
        $template = $this->pmssReadRepoFile('etc/seedbox/config/template.nginx-user');
        // One-line blocks ("{ return 404; }") end on their own line; the others end at a "}" in column 0.
        preg_match_all('/^location ([^{\n]+)\{( [^\n]* \}$|\n.*?^\})/ms', $template, $blocks, PREG_SET_ORDER);
        $statuses = [
            '^~ /user-##username/hermes/' => 401, '^~ /user-##username/pikkumies/' => 401,
            '^~ /user-##username/pikkumies-hermes/' => 401, '/user-##username/' => 401,
            '/public-##username/' => 403, '/~##username/' => 403,
            '/webdav-##username/' => 401, '/deluge-##username/' => 401,
        ];
        $conditions = [];
        foreach ($blocks as $block) {
            if (strpos($block[2], 'proxy_pass ') === false) {
                continue;
            }
            $this->assertSame(1, preg_match('/if \(\$http_authorization ~ "([^"]+)"\) \{\s*return (\d+);\s*\}/', $block[2], $m), trim($block[1]).' must check the Basic login');
            $this->assertSame($statuses[trim($block[1])] ?? null, (int) $m[2], trim($block[1]).' uses its own refusal status');
            $this->assertTrue(strpos($block[2], $m[0]) < strpos($block[2], 'proxy_pass '), trim($block[1]).' must refuse before proxying');
            $conditions[trim($block[1])] = $m[1];
        }
        $this->assertSame(8, count($conditions), 'user, its three web UIs, public, ~, webdav and deluge locations carry the guard');

        return $conditions;
    }

    /** True when nginx would refuse this Authorization value on $user's locations. */
    private function refused(string $condition, string $user, string $authorization): bool
    {
        // nginx keeps "\+" in a quoted string as is, so the quoted text is the PCRE itself.
        $regex = str_replace('##basicOwner', pmssNginxBasicOwnerPattern($user), $condition);
        $result = preg_match('#'.$regex.'#', $authorization);
        $this->assertTrue($result !== false, 'pattern must compile: '.$regex);

        return $result === 1;
    }

    private static function basic(string $name, string $password, string $scheme = 'Basic'): string
    {
        return $scheme.' '.base64_encode($name.':'.$password);
    }

    public function testOwnAndAgentLoginsPassForAnyPassword(): void
    {
        $passwords = ['', 'p', 'pw', 'pwd', 'a:b', "\xff\x00\x80", 'Ünïcödé ✓', str_repeat('x', 200)];
        foreach ($this->templateConditions() as $location => $condition) {
            foreach (['a', 'ab', 'abc', 'abcd', 'abcde', 'qatst', 'user1', 'z9z9z9z9'] as $user) {
                foreach ($passwords as $password) {
                    $this->assertFalse($this->refused($condition, $user, self::basic($user, $password)), "$location: $user must pass");
                    $this->assertFalse($this->refused($condition, $user, self::basic(pmssAgentWebLoginName($user), $password)), "$location: agent login of $user must pass");
                    $this->assertFalse($this->refused($condition, $user, self::basic($user, $password, 'basic')), "$location: scheme is case-insensitive");
                    $this->assertFalse($this->refused($condition, $user, 'Basic  '.base64_encode($user.':'.$password)), "$location: extra spaces still pass for $user");
                }
            }
        }
    }

    public function testOtherLoginsAreRefusedIncludingPrefixNeighbours(): void
    {
        $pairs = [['a', 'ab'], ['ab', 'a'], ['ab', 'abc'], ['abc', 'ab'], ['abc', 'abcd'], ['abcd', 'abc'],
            ['abcde', 'abcdf'], ['qatst', 'qatsu'], ['user1', 'user2'], ['user1', 'user'], ['b', 'a']];
        foreach ($this->templateConditions() as $location => $condition) {
            foreach ($pairs as [$owner, $other]) {
                foreach (['', 'p', 'pw', 'secret'] as $password) {
                    $this->assertTrue($this->refused($condition, $owner, self::basic($other, $password)), "$location: $other must be refused on $owner");
                    $this->assertTrue($this->refused($condition, $owner, 'Basic  '.base64_encode($other.':'.$password)), "$location: extra spaces do not hide $other");
                }
                $this->assertTrue($this->refused($condition, $owner, self::basic(pmssAgentWebLoginName($other), 'x')), "$location: the agent login of the account named $other is not accepted on $owner");
            }
            $this->assertTrue($this->refused($condition, 'abc', 'Basic '), "$location: an empty Basic token is refused");
        }
    }

    public function testOtherSchemesAndNoHeaderAreUntouched(): void
    {
        foreach ($this->templateConditions() as $location => $condition) {
            foreach (['', 'Bearer abc.def', 'MediaBrowser Token="0123"', 'Digest username="b"', 'Basicx '.base64_encode('b:x')] as $authorization) {
                $this->assertFalse($this->refused($condition, 'abc', $authorization), "$location: '$authorization' is not a Basic credential that starts with a different login name");
            }
        }
    }

    public function testGeneratorSubstitutesThePatternForActiveAccounts(): void
    {
        $home = $this->tempDir.'/home/bsctst';
        $this->pmssWriteFile($home.'/.rtorrent.rc', '');
        $this->pmssWriteFile($home.'/.lighttpd.conf', '');
        $this->pmssWriteFile($this->tempDir.'/ports/lighttpd-bsctst', '15000');
        mkdir($this->tempDir.'/users', 0755, true);
        $ctx = ['homeBase' => $this->tempDir.'/home', 'runtimePortDir' => $this->tempDir.'/ports',
            'nginxUsersDir' => $this->tempDir.'/users', 'subdomainConfigDir' => $this->tempDir.'/conf.d',
            'subdomainEnabled' => false, 'suspendedTemplate' => 'suspended ##username',
            'userTemplate' => $this->pmssReadRepoFile('etc/seedbox/config/template.nginx-user')];
        $this->assertSame(PMSS_NGINX_USER_CONFIG_GENERATED, \pmssCreateNginxConfigGenerateUser('bsctst', $ctx, true));
        $rendered = file_get_contents($this->tempDir.'/users/bsctst');
        $this->assertStringNotContainsString('##', $rendered);
        $this->assertSame(8, substr_count($rendered, '(?!'.pmssNginxBasicOwnerPattern('bsctst').')'));
    }
}
