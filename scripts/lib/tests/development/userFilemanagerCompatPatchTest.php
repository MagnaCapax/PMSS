<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update.php';
require_once dirname(__DIR__, 2).'/update/users.php';

class UserFilemanagerCompatPatchTest extends TestCase
{
    private $homeRoot;
    private $skelDir;
    private $user;

    protected function setUp(): void
    {
        $this->homeRoot = $this->pmssMakeTempDir('pmss-user-filemanager-home-');
        $this->skelDir = $this->pmssMakeTempDir('pmss-user-filemanager-skel-');
        $this->user = 'user'.bin2hex(random_bytes(2));

        $this->pmssEnsureDir($this->homeRoot.'/'.$this->user, 0755);
        $this->pmssEnsureDir($this->skelDir.'/www', 0755);

        $this->pmssTrackEnvOverrides([
            'PMSS_HOME_DIR' => $this->homeRoot,
            'PMSS_SKEL_DIR' => $this->skelDir,
        ]);
    }

    public function testApplySkeletonFilesPatchesCopiedFilemanager(): void
    {
        // The original download lines, as they were before any row touched an account copy.
        $original = str_replace('@ob_flush();', 'ob_flush();', \pmssUserFilemanagerDownloadRows()[1]['legacy']);
        $this->pmssWriteRelativeFile($this->skelDir, 'www/filemanager.php', <<<'PHP'
before
        ob_flush();
    if (strstr($_SERVER['HTTP_USER_AGENT'], "MSIE")) {
        $fileName = preg_replace('/\./', '%2e', $fileName, substr_count($fileName, '.') - 1);
        header("Content-Disposition: $contentDisposition;filename=\"$fileName\"");
    } else {
        header("Content-Disposition: $contentDisposition;filename=\"$fileName\"");
    }
https://ajax.googleapis.com/ajax/libs/jquery/3.5.1/jquery.slim.min.js
https://ajax.googleapis.com/ajax/libs/jquery/3.5.1/jquery.min.js
https://cdn.datatables.net/1.10.21/js/jquery.dataTables.min.js
after

PHP
.$original."\n");

        \pmssUserApplySkeletonFiles($this->pmssUserHomeContext($this->homeRoot, $this->user));

        $content = (string) file_get_contents($this->pmssUserHomePath($this->homeRoot, $this->user, 'www/filemanager.php'));
        $this->assertStringContainsAndOmitsStrings(
            ['        @ob_flush();', 'header("Content-Disposition: $contentDisposition;filename=\\"$fileName\\"");',
                \pmssUserFilemanagerDownloadRows()[0]['patched'],
                'https://ajax.googleapis.com/ajax/libs/jquery/3.7.1/jquery.slim.min.js',
                'https://ajax.googleapis.com/ajax/libs/jquery/3.7.1/jquery.min.js',
                'https://cdn.datatables.net/2.0.8/js/dataTables.min.js'],
            ["\n        ob_flush();\n", 'strstr($_SERVER[\'HTTP_USER_AGENT\'], "MSIE")', 'bytes $range$size2/$size'], $content);
    }

    public function testApplySkeletonFilesLeavesPatchedFilemanagerUntouched(): void
    {
        $expected = <<<'PHP'
before
        @ob_flush();
    header("Content-Disposition: $contentDisposition;filename=\"$fileName\"");
        header("Content-Range: bytes $first-$last/$size");
https://ajax.googleapis.com/ajax/libs/jquery/3.7.1/jquery.slim.min.js
https://ajax.googleapis.com/ajax/libs/jquery/3.7.1/jquery.min.js
https://cdn.datatables.net/2.0.8/js/dataTables.min.js
after
PHP;
        $this->pmssWriteRelativeFile($this->skelDir, 'www/filemanager.php', $expected);

        \pmssUserApplySkeletonFiles($this->pmssUserHomeContext($this->homeRoot, $this->user));

        $this->assertEquals($expected, (string) file_get_contents($this->pmssUserHomePath($this->homeRoot, $this->user, 'www/filemanager.php')));
    }

    public function testApplySkeletonFilesSkipsMissingFilemanagerSource(): void
    {
        \pmssUserApplySkeletonFiles($this->pmssUserHomeContext($this->homeRoot, $this->user));
        $this->assertTrue(!file_exists($this->pmssUserHomePath($this->homeRoot, $this->user, 'www/filemanager.php')));
    }

    public function testApplySkeletonFilesSkipsSymlinkedFilemanagerTarget(): void
    {
        $this->pmssWriteRelativeFile($this->skelDir, 'www/filemanager.php', "before\n        ob_flush();\nafter\n");

        $target = $this->pmssMakeTempPhpPath('pmss-user-filemanager-', 'patch-symlink-target');
        $link = $this->pmssUserHomePath($this->homeRoot, $this->user, 'www/filemanager.php');
        $this->pmssCreateSymlinkedFileOrSkip($target, $link, "before\n        ob_flush();\nafter\n");

        \pmssUserApplySkeletonFiles($this->pmssUserHomeContext($this->homeRoot, $this->user));

        $this->assertEquals("before\n        ob_flush();\nafter\n", (string) file_get_contents($target));
    }

}
