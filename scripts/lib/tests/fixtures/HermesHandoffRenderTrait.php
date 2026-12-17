<?php
namespace PMSS\Tests;

/** Renders the skeleton's Hermes handoff page for a fixed account name and returns what the browser would receive. */
trait HermesHandoffRenderTrait
{
    /**
     * @param array<string, string> $query the page's query string, such as ['ui' => 'pikkumies']
     * @return array{status:int, headers:array<int, string>, body:string, base:string, script:string}
     */
    protected function pmssRenderHermesHandoff(string $account, array $query = []): array
    {
        // header() and the account lookup are replaced in the page's namespace, so the page itself runs unchanged.
        $stubs = $this->pmssWriteFile($this->pmssMakeTempDir('pmss-hermes-handoff-').'/stubs.php', '<?php namespace HermesHandoffFixture; $GLOBALS["h"] = []; $GLOBALS["status"] = 200; '
            .'function header($line) { $GLOBALS["h"][] = $line; } function http_response_code($code = null) { if ($code !== null) { $GLOBALS["status"] = $code; } return $GLOBALS["status"]; } '
            .'function posix_geteuid() { return 1000; } function posix_getpwuid($uid) { return ["name" => \getenv("FIXTURE_ACCOUNT")]; }');
        $page = $this->pmssRunInlinePhpJson('require '.var_export($stubs, true).'; $_GET = json_decode(getenv("FIXTURE_QUERY"), true); ob_start(); '
            .$this->pmssInlinePhpLibraryInNamespace('etc/skel/www/hermesLogin.php', 'HermesHandoffFixture')
            .' echo json_encode(["status" => $GLOBALS["status"], "headers" => $GLOBALS["h"], "body" => ob_get_clean()]);',
            ['FIXTURE_ACCOUNT' => $account, 'FIXTURE_QUERY' => json_encode((object) $query)]);
        $parts = [];
        preg_match('~<body data-base="([^"]*)"><p>.*<script>(.*)</script></body>~s', $page['body'], $parts);
        return $page + ['base' => $parts[1] ?? '', 'script' => $parts[2] ?? ''];
    }
}
