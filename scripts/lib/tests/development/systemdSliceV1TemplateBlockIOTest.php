<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update/systemPrep.php';

class SystemdSliceV1TemplateBlockIOTest extends TestCase
{
    /** The template shipped for cgroup v1 hosts turns block I/O accounting on in the drop-in every account slice inherits. */
    public function testV1TemplateIncludesBlockIOAccounting(): void
    {
        $out = $this->pmssSystemdSliceRender([
            'mode' => 'v1',
            'v1Template' => (string) file_get_contents($this->pmssRepoPath('etc/seedbox/config/template.cgroup.user-slice.v1.conf')),
            'totalMemMiB' => 4096,
        ]);
        $this->assertStringContainsString('BlockIOAccounting=yes', $out, 'v1 template lost BlockIOAccounting');
        $this->assertStringNotContainsString('%%', $out, 'every placeholder of the shipped template is filled');
    }
}
