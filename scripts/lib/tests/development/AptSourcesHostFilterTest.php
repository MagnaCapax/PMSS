<?php
/** ADR 0386: the sources.list copy used for one install attempt without a third-party source. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class AptSourcesHostFilterTest extends TestCase
{
    private const BOOKWORM = "deb http://deb.debian.org/debian bookworm main contrib non-free non-free-firmware\n"
        ."deb http://deb.debian.org/debian-security bookworm-security main contrib non-free non-free-firmware\n"
        ."# deb https://mediaarea.net/repo/deb/debian bookworm main\n"
        ."deb https://mediaarea.net/repo/deb/debian bookworm main\n"
        ."deb-src https://mediaarea.net/repo/deb/debian bookworm main\n";

    public function testDropsOnlyNonCommentLinesNamingTheHostAndKeepsTheRestByteForByte(): void
    {
        $this->assertSame([
            "deb http://deb.debian.org/debian bookworm main contrib non-free non-free-firmware\n"
            ."deb http://deb.debian.org/debian-security bookworm-security main contrib non-free non-free-firmware\n"
            ."# deb https://mediaarea.net/repo/deb/debian bookworm main\n",
        ], $this->filter([self::BOOKWORM]));
    }

    public function testKeepsCrlfLineEndsOptionsAndOtherHosts(): void
    {
        $in = "deb [arch=amd64] http://deb.debian.org/debian bookworm main\r\n"
            ."  deb [signed-by=/k.asc] https://mediaarea.net/repo/deb/debian bookworm main\r\n"
            ."deb https://notmediaarea.net.example/repo bookworm main\r\n"
            ."deb http://deb.debian.org/debian bookworm-backports main";
        $this->assertSame(["deb [arch=amd64] http://deb.debian.org/debian bookworm main\r\n"
            ."deb https://notmediaarea.net.example/repo bookworm main\r\n"
            ."deb http://deb.debian.org/debian bookworm-backports main"], $this->filter([$in]));
    }

    public function testRefusesUnchangedEmptyAndSourceOnlyLists(): void
    {
        $this->assertSame([null, null, null, null], $this->filter([
            "deb http://deb.debian.org/debian bookworm main\n",
            '',
            "deb https://mediaarea.net/repo/deb/debian bookworm main\n",
            "deb-src http://deb.debian.org/debian bookworm main\ndeb https://mediaarea.net/repo/deb/debian bookworm main\n",
        ]));
    }

    /** @return array<int, ?string> */
    private function filter(array $inputs): array
    {
        return $this->pmssRunInlinePhpJson('require_once '.var_export($this->pmssRepoPath('scripts/lib/update/aptSources.php'), true).';'
            .'echo json_encode(array_map(static function ($in) { return pmssAptSourcesWithoutHost($in, "mediaarea.net"); }, '
            .var_export($inputs, true).'));');
    }
}
