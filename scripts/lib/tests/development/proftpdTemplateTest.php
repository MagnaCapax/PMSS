<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class ProftpdTemplateTest extends TestCase
{
    public function testTemplateRemovesDeprecatedMultilineRfc2228Directive(): void
    {
        $this->pmssAssertRepoFileNotContainsString('etc/seedbox/config/template.proftpd', 'MultilineRFC2228', 'Deprecated MultilineRFC2228 directive should not be present');
    }

    public function testTemplateForcesDefaultAddressToAvoidHostnameResolution(): void
    {
        $this->assertMatches('/^DefaultAddress\s+0\.0\.0\.0$/m', $this->pmssReadRepoFile('etc/seedbox/config/template.proftpd'), 'DefaultAddress 0.0.0.0 should be present to avoid hostname/IP resolution failures');
    }

    /** Only uncommented lines count as directives, so the template must carry exactly one and it must be off. */
    public function testTemplateRefusesDataConnectionsFromAnotherAddress(): void
    {
        $values = [];
        foreach (explode("\n", $this->pmssReadRepoFile('etc/seedbox/config/template.proftpd')) as $line) {
            if (preg_match('/^\s*AllowForeignAddress\s+(\S+)\s*$/i', $line, $match) === 1) $values[] = strtolower($match[1]);
        }
        $this->assertSame(['off'], $values, 'exactly one uncommented AllowForeignAddress directive, set to off');
        // The renderer only substitutes placeholders: it must not add a competing directive.
        $this->pmssAssertRepoFileNotContainsString('scripts/util/ftpConfig.php', 'AllowForeignAddress', 'ftpConfig.php must not override the template value');
    }

    public function testTemplateStillContainsServerNamePlaceholder(): void
    {
        $this->pmssAssertRepoFileContainsAllStrings('etc/seedbox/config/template.proftpd', [
            'ServerName' => 'ServerName directive should remain present',
            '%SERVERNAME%' => 'ServerName placeholder must remain present for template substitution',
        ]);
    }

}
