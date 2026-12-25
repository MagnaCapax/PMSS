<?php
/** Build the kernel module allowlist from census rows and read it back with the helper's own reader. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 4).'/scripts/dev/kernelModuleAllowlistGenerate.php';

class KernelModuleAllowlistGenerateTest extends TestCase
{
    /** One census row, reduced to the fields the generator reads. */
    private function row(string $kernel, array $modules, bool $complete = true): string
    {
        return json_encode(['fqdn' => 'host.example', 'complete' => $complete, 'k' => ['uname' => $kernel], 'modules' => array_map(static function (string $m): array { return [$m, 1000, 0, []]; }, $modules)]);
    }

    /** Parse generated text with the reader the helper uses; the warnings must stay empty. */
    private function allowed(string $text): array
    {
        $path = $this->pmssWriteTempFile('allow', $text);
        chmod($path, 0644);
        $warn = [];
        $sets = \pmssKmodListRead($path, $warn);
        $this->assertSame([], $warn, 'the generated list has no line the reader skips');
        return array_keys($sets['allow']);
    }

    public function testListIsTheCensusUnionMinusTheRegistryDenySetPlusTheRuntimeSet(): void
    {
        $census = \pmssKmodGenCensus($this->row('6.1.0-54-amd64', ['ext4', 'tls', 'bonding', 'esp4', 'nf-nat', 'xt_MASQUERADE', '8021q'])."\n"
            .$this->row('7.3.4-zabbly+', ['nf_nat', 'algif_aead', 'igb', 'xfrm_interface'])."\n");
        $this->assertSame(2, $census['hosts']);
        $list = $this->allowed(\pmssKmodGenRender($census, '2026-12-25'));
        foreach (['ext4', 'nf_nat', 'xt_MASQUERADE', '8021q', 'igb'] as $module) $this->assertTrue(in_array($module, $list, true), $module.' is listed');
        foreach (['tls', 'bonding', 'esp4', 'algif_aead', 'xfrm_interface', 'nf-nat'] as $module) $this->assertFalse(in_array($module, $list, true), $module.' is not listed');
        foreach (['wireguard', 'fuse', 'raid1', 'quota_v2', 'xt_owner', 'sch_htb'] as $module) $this->assertTrue(in_array($module, $list, true), $module.' comes from the runtime set');
        $this->assertSame(count($list), count(array_unique($list)), 'every module is listed once');
    }

    public function testIncompleteMalformedAndHostileRowsAddNothing(): void
    {
        $text = $this->row('7.3.4-zabbly+', ['ext4'])."\nnot json\n".$this->row('7.3.4-zabbly+', ['ghost_mod'], false)."\n{\"complete\":true,\"modules\":\"x\"}\n"
            .$this->row('7.3.4-zabbly+', ["evil\n+tls", 'a;b', str_repeat('m', 65), 'ok_mod'])."\n";
        $census = \pmssKmodGenCensus($text);
        $this->assertSame(2, $census['hosts']);
        $this->assertSame(1, $census['skipped']);
        $this->assertSame(2, $census['bad']);
        $list = $this->allowed(\pmssKmodGenRender($census, '2026-12-25'));
        $this->assertTrue(in_array('ok_mod', $list, true));
        foreach (['ghost_mod', 'tls', 'a;b'] as $module) $this->assertFalse(in_array($module, $list, true), $module);
    }

    public function testOutputDoesNotDependOnRowOrder(): void
    {
        $rows = [$this->row('6.1.0-54-amd64', ['b_mod', 'a_mod']), $this->row('7.3.4-zabbly+', ['c_mod', 'a_mod'])];
        $this->assertSame(\pmssKmodGenRender(\pmssKmodGenCensus(implode("\n", $rows)), 'd'), \pmssKmodGenRender(\pmssKmodGenCensus(implode("\n", array_reverse($rows))), 'd'));
    }

    public function testCommandLineWritesTheListAndRefusesAnEmptyCensus(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-kmod-gen-');
        $this->pmssWriteFile($dir.'/census.jsonl', $this->row('7.3.4-zabbly+', ['ext4', 'tls'])."\n");
        $script = escapeshellarg(PHP_BINARY).' '.escapeshellarg(dirname(__DIR__, 4).'/scripts/dev/kernelModuleAllowlistGenerate.php');
        exec($script.' --census='.escapeshellarg($dir.'/census.jsonl').' --out='.escapeshellarg($dir.'/out.allow').' --date=2026-12-25 2>&1', $out, $rc);
        $this->assertSame(0, $rc);
        $this->assertStringContainsString('1 hosts, 2 census modules', implode("\n", $out));
        $this->assertTrue(in_array('ext4', $this->allowed((string) file_get_contents($dir.'/out.allow')), true));
        $this->pmssWriteFile($dir.'/empty.jsonl', $this->row('7.3.4-zabbly+', ['ext4'], false)."\n");
        exec($script.' --census='.escapeshellarg($dir.'/empty.jsonl').' --out='.escapeshellarg($dir.'/none.allow').' 2>&1', $out2, $rc2);
        $this->assertSame(1, $rc2);
        $this->assertFalse(is_file($dir.'/none.allow'), 'no list is written from a census with no complete host');
        exec($script.' 2>&1', $out3, $rc3);
        $this->assertSame(64, $rc3);
    }

    public function testShippedTemplateIsReadableAndKeepsTheBlockedModulesOutAndTheRunningOnesIn(): void
    {
        $template = dirname(__DIR__, 4).'/etc/seedbox/config/template.kernel-modules.allow';
        $list = $this->allowed((string) file_get_contents($template));
        foreach (array_keys(\pmssKmodGenDeny()) as $module) $this->assertFalse(in_array($module, $list, true), $module.' is blocked on purpose');
        foreach (['ext4', 'md_mod', 'raid1', 'raid456', 'raid10', 'linear', 'loop', 'fuse', 'tun', 'wireguard', 'quota_v2', 'xt_owner', 'ipt_owner', 'tcp_bbr', 'bfq', 'ifb', 'sch_htb', 'cls_u32', 'veth', 'bridge', 'overlay', 'nf_tables', 'igb', 'ixgbe', 'megaraid_sas', 'hpsa', 'nvme_core'] as $module) {
            $this->assertTrue(in_array($module, $list, true), $module.' must stay loadable');
        }
    }
}
