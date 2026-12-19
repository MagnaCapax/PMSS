<?php
/** Isolate every registry dispatcher surface from the testing host. */
namespace PMSS\Tests;

trait KernelHardeningFixtureTrait
{
    /** Supply private output paths and fixture roots for configuration, sysfs and module metadata. */
    private function kernelHardeningEnv(string $dir, string $lsmod = "Module Size Used by\n", string $config = "CONFIG_CRYPTO_USER_API_AEAD=m\n"): array
    {
        return [
            'PMSS_DRY_RUN' => '0', 'PMSS_KERNEL_HARDENING_ROOT' => $dir.'/host',
            'PMSS_ALGIF_MODPROBE_PATH' => $dir.'/modprobe.d/pmss-algif-blacklist.conf',
            'PMSS_ALGIF_KERNEL_CONFIG_PATH' => $this->pmssWriteTempFile('algif-config', $config),
            'PMSS_DIRTYFRAG_MODPROBE_PATH' => $dir.'/modprobe.d/dirtyfrag.conf',
            'PMSS_DIRTYFRAG_FLAG_PATH' => $dir.'/runtime/dirtyfrag-modules-loaded',
            'PMSS_DIRTYFRAG_KERNEL_CONFIG_PATH' => $this->pmssWriteTempFile('dirtyfrag-config', "CONFIG_INET_ESP=m\n"),
            'PMSS_DIRTYWRAP_MODPROBE_PATH' => $dir.'/modprobe.d/dirtywrap.conf',
            'PMSS_DIRTYWRAP_FLAG_PATH' => $dir.'/runtime/dirtywrap-modules-loaded',
            'PMSS_DIRTYWRAP_KERNEL_CONFIG_PATH' => $this->pmssWriteTempFile('tls-config', "CONFIG_TLS=m\n"),
            'PMSS_LSMOD_OUTPUT_PATH' => $this->pmssWriteTempFile('lsmod', $lsmod),
        ];
    }
    /**
     * @return array<string, array{name:string,path:string,body:string,skip:string}>
     */
    private function dispatcherCases(string $dir): array
    {
        return [
            'copyfail' => [
                'name' => 'copyfail',
                'path' => $dir.'/modprobe.d/pmss-algif-blacklist.conf',
                'body' => \pmssAlgifAeadBlacklistBody(),
                'skip' => 'Copy Fail algif_aead blacklist already up to date',
            ],
            'dirtyfrag' => [
                'name' => 'dirtyfrag',
                'path' => $dir.'/modprobe.d/dirtyfrag.conf',
                'body' => \pmssDirtyFragBlacklistBody(),
                'skip' => 'Dirty Frag blacklist already up to date',
            ],
            'dirtywrap' => [
                'name' => 'dirtywrap', 'path' => $dir.'/modprobe.d/dirtywrap.conf',
                'body' => \pmssModprobeBlacklistBody(\PMSS_KERNEL_HARDENING['dirtywrap']),
                'skip' => 'Dirty Wrap autoload block already up to date',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function dispatcherEnv(string $dir, string $lsmodOutput, string $kernelConfig): array
    {
        return $this->kernelHardeningEnv($dir, $lsmodOutput, $kernelConfig);
    }
}
