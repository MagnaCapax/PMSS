<?php
/** The links the media-stack apps store about each other follow an app's base URL when it moves (etc/skel/bin/mediaStackLinks.sh). */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class MediaStackLinksTest extends TestCase
{
    private const OLD = '/public-fixtur01';
    private const NEW = '/user-fixtur01/apps';

    /** Run $sql against database $db with the sqlite3 CLI; the CLI is the tool the installer uses, so a host without it skips. */
    private function sql(string $db, string $sql): string
    {
        $result = $this->pmssExecShellCommand('sqlite3 -batch '.escapeshellarg($db).' '.escapeshellarg($sql));
        $this->assertSame(0, $result['rc'], $result['output']);

        return trim($result['output']);
    }

    /** A home with the app databases laid out as a real install writes them (tables and columns read from one on 2026-12-25). */
    private function home(): string
    {
        if (trim((string) shell_exec('command -v sqlite3 2>/dev/null')) === '') {
            throw new SkipTest('sqlite3 CLI unavailable');
        }
        $home = $this->pmssMakeTempDir('pmss-media-links-home-');
        $servarr = 'CREATE TABLE "%s" ("Id" INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT, "Name" TEXT NOT NULL UNIQUE, "Implementation" TEXT NOT NULL, "Settings" TEXT, "ConfigContract" TEXT);';
        $clients = 'CREATE TABLE "DownloadClients" ("Id" INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT, "Enable" INTEGER NOT NULL, "Name" TEXT NOT NULL, "Implementation" TEXT NOT NULL, "Settings" TEXT NOT NULL, "ConfigContract" TEXT NOT NULL);';
        $ports = ['sonarr' => 18989, 'radarr' => 17878, 'prowlarr' => 19696];
        foreach ($ports as $app => $port) {
            $this->pmssWriteRelativeFile($home, ".config/$app/config.xml", "<Config>\n  <Port>$port</Port>\n  <UrlBase>".self::NEW."/$app</UrlBase>\n</Config>\n");
        }
        $this->pmssWriteRelativeFile($home, '.config/sabnzbd/sabnzbd.ini', "[misc]\nport = 18080\nurl_base = ".self::NEW."/sabnzbd\n");
        $this->pmssWriteRelativeFile($home, '.config/autobrr/config.toml', "port = 17474\nbaseUrl = \"".self::NEW."/autobrr/\"\n");
        $json = static function (array $fields): string {
            return json_encode($fields, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        };
        // Prowlarr: the applications it seeded (pretty-printed JSON, as the app stores it), one the account set up against another host.
        $prowlarr = $home.'/.config/prowlarr/prowlarr.db';
        $this->sql($prowlarr, sprintf($servarr, 'Applications').sprintf($servarr, 'Indexers'));
        $rows = [
            ['Radarr', $json(['prowlarrUrl' => 'http://127.0.0.1:19696'.self::OLD.'/prowlarr', 'baseUrl' => 'http://127.0.0.1:17878'.self::OLD.'/radarr', 'apiKey' => 'k1'])],
            ['Sonarr', $json(['prowlarrUrl' => 'http://localhost:19696'.self::OLD.'/prowlarr', 'baseUrl' => 'http://127.0.0.1:18989'.self::OLD.'/sonarr', 'apiKey' => 'k2'])],
            ['Remote', $json(['prowlarrUrl' => 'http://127.0.0.1:19696'.self::OLD.'/prowlarr', 'baseUrl' => 'https://sonarr.example.net'.self::OLD.'/sonarr', 'apiKey' => 'k3'])],
            ['OtherPort', $json(['baseUrl' => 'http://127.0.0.1:18990'.self::OLD.'/sonarr', 'apiKey' => 'k4'])],
            ['OtherPath', $json(['baseUrl' => 'http://127.0.0.1:18989'.self::OLD.'/sonarr-extra/x', 'apiKey' => 'k5'])],
            ['NotJson', 'free text http://127.0.0.1:18989'.self::OLD.'/sonarr'."\n".'{broken'],
        ];
        foreach ($rows as [$name, $settings]) {
            $this->sql($prowlarr, "INSERT INTO Applications (Name, Implementation, Settings, ConfigContract) VALUES ('$name', '$name', '".str_replace("'", "''", $settings)."', 'x');");
        }
        // Sonarr: an indexer Prowlarr synced, download clients holding the base as host and urlBase.
        $sonarr = $home.'/.config/sonarr/sonarr.db';
        $this->sql($sonarr, sprintf($servarr, 'Indexers').$clients);
        $indexers = [
            ['Synced', $json(['baseUrl' => 'http://127.0.0.1:19696'.self::OLD.'/prowlarr/1/', 'apiPath' => '/api', 'apiKey' => 'k6'])],
            ['Compact', '{"baseUrl":"http://localhost:19696'.self::OLD.'/prowlarr/2/","apiKey":"k7"}'],
            ['External', $json(['baseUrl' => 'https://indexer.example.net'.self::OLD.'/prowlarr/3/'])],
        ];
        foreach ($indexers as [$name, $settings]) {
            $this->sql($sonarr, "INSERT INTO Indexers (Name, Implementation, Settings, ConfigContract) VALUES ('$name', 'Torznab', '".str_replace("'", "''", $settings)."', 'x');");
        }
        $clientRows = [
            ['Pretty', $json(['host' => '127.0.0.1', 'port' => 18080, 'useSsl' => false, 'urlBase' => self::OLD.'/sabnzbd', 'apiKey' => 'k8'])],
            ['Compact', '{"host":"localhost","port":18080,"urlBase":"'.self::OLD.'/sabnzbd","apiKey":"k9"}'],
            ['RemoteHost', $json(['host' => 'seedbox.example.net', 'port' => 18080, 'urlBase' => self::OLD.'/sabnzbd'])],
            ['OtherPort', $json(['host' => '127.0.0.1', 'port' => 8080, 'urlBase' => self::OLD.'/sabnzbd'])],
            ['OtherBase', $json(['host' => '127.0.0.1', 'port' => 18080, 'urlBase' => '/my/sabnzbd'])],
        ];
        foreach ($clientRows as [$name, $settings]) {
            $this->sql($sonarr, "INSERT INTO DownloadClients (Enable, Name, Implementation, Settings, ConfigContract) VALUES (1, '$name', 'Sabnzbd', '".str_replace("'", "''", $settings)."', 'x');");
        }
        // Radarr has none; Autobrr keeps its clients in a table of its own.
        $this->sql($home.'/.config/radarr/radarr.db', sprintf($servarr, 'Indexers'));
        $autobrr = $home.'/.config/autobrr/autobrr.db';
        $this->sql($autobrr, 'CREATE TABLE client (id INTEGER PRIMARY KEY, name TEXT NOT NULL, enabled BOOLEAN, type TEXT, host TEXT NOT NULL, port INTEGER, tls BOOLEAN, tls_skip_verify BOOLEAN, username TEXT, password TEXT, settings JSON);'
            ."INSERT INTO client (name, enabled, type, host) VALUES ('own sonarr', 1, 'SONARR', 'http://127.0.0.1:18989".self::OLD."/sonarr');"
            ."INSERT INTO client (name, enabled, type, host) VALUES ('their sonarr', 1, 'SONARR', 'https://sonarr.example.net".self::OLD."/sonarr');"
            ."INSERT INTO client (name, enabled, type, host) VALUES ('with slash', 1, 'SONARR', 'http://localhost:18989".self::OLD."/sonarr/');"
            ."INSERT INTO client (name, enabled, type, host) VALUES ('lookalike', 1, 'SONARR', 'http://127.0.0.1:18989".self::OLD."/sonarr-two');"
            .'CREATE TABLE feed (id INTEGER PRIMARY KEY, name TEXT, url TEXT);CREATE TABLE list (id INTEGER PRIMARY KEY, name TEXT NOT NULL, url TEXT);CREATE TABLE action (id INTEGER PRIMARY KEY, name TEXT, webhook_host TEXT);'
            ."INSERT INTO feed (name, url) VALUES ('own prowlarr', 'http://127.0.0.1:19696".self::OLD."/prowlarr/1/api?t=search');"
            ."INSERT INTO feed (name, url) VALUES ('tracker', 'https://tracker.example.net/torznab/api');"
            ."INSERT INTO list (name, url) VALUES ('own radarr list', 'http://localhost:17878".self::OLD."/radarr/api/v3/movie');"
            ."INSERT INTO action (name, webhook_host) VALUES ('own sonarr hook', 'http://127.0.0.1:18989".self::OLD."/sonarr/api/v3/command');");

        return $home;
    }

    /**
     * Run the helper's converge for $apps in $home with stand-ins for the installer's own functions; $running names the apps with a session.
     * The output lists the stop and start calls in the order they happened, then the exit code.
     */
    private function converge(string $home, array $apps, array $running = [], string $prelude = ''): string
    {
        $installer = $this->pmssReadRepoFile('etc/skel/install-media-stack.sh');
        $script = implode("\n", [
            '#!/usr/bin/env bash', 'set -Eeuo pipefail',
            'HOME='.escapeshellarg($home), 'MEDIA_STACK_APP_BASE='.self::NEW, 'MEDIA_STACK_PUBLIC_BASE='.self::OLD,
            'JELLYFIN_CONFIG_DIR="$HOME/.config/jellyfin/config"',
            'log_ok() { echo "OK:$*"; }; log_warn() { echo "WARN:$*"; }',
            $this->pmssExtractShellFunctions($installer, ['existing_port_from_xml_tag', 'existing_port_from_ini']),
            'media_stack_session_owned() { case " '.implode(' ', $running).' " in *" $1 "*) return 0 ;; esac; return 1; }',
            'media_stack_session_kill_owned() { echo "stop $1"; }',
            'media_stack_start_stopped() { echo "start $START_APP"; }',
            $prelude,
            'source '.escapeshellarg($this->pmssRepoPath('etc/skel/bin/mediaStackLinks.sh')),
            'rc=0; media_stack_links_converge '.implode(' ', array_map('escapeshellarg', $apps)).' || rc=$?',
            'echo "rc=$rc"', '',
        ]);

        return $this->pmssRunShellHarness($script);
    }

    private function settings(string $db, string $table, string $name): string
    {
        return $this->sql($db, "SELECT Settings FROM $table WHERE Name = '$name'");
    }

    public function testLoopbackLinksOfTheMovedAppsFollowAndNothingElseChanges(): void
    {
        $home = $this->home();
        $prowlarr = $home.'/.config/prowlarr/prowlarr.db';
        $sonarr = $home.'/.config/sonarr/sonarr.db';
        $before = [md5($this->settings($prowlarr, 'Applications', 'OtherPort')),
            md5($this->settings($prowlarr, 'Applications', 'OtherPath')), md5($this->settings($prowlarr, 'Applications', 'NotJson'))];

        $output = $this->converge($home, ['sonarr', 'radarr', 'prowlarr', 'sabnzbd', 'autobrr']);
        $this->assertStringContainsString('rc=0', $output);
        $this->assertStringNotContainsString('WARN', $output);

        // Prowlarr's applications: both loopback hosts, the app's own port, both keys of the row.
        $radarr = json_decode($this->settings($prowlarr, 'Applications', 'Radarr'), true);
        $this->assertSame('http://127.0.0.1:19696'.self::NEW.'/prowlarr', $radarr['prowlarrUrl']);
        $this->assertSame('http://127.0.0.1:17878'.self::NEW.'/radarr', $radarr['baseUrl']);
        $this->assertSame('k1', $radarr['apiKey']);
        $sonarrApp = json_decode($this->settings($prowlarr, 'Applications', 'Sonarr'), true);
        $this->assertSame('http://localhost:19696'.self::NEW.'/prowlarr', $sonarrApp['prowlarrUrl']);
        $this->assertSame('http://127.0.0.1:18989'.self::NEW.'/sonarr', $sonarrApp['baseUrl']);
        // The indexers Prowlarr synced into Sonarr end in a slash after the indexer id.
        $this->assertSame('http://127.0.0.1:19696'.self::NEW.'/prowlarr/1/', json_decode($this->settings($sonarr, 'Indexers', 'Synced'), true)['baseUrl']);
        $this->assertSame('{"baseUrl":"http://localhost:19696'.self::NEW.'/prowlarr/2/","apiKey":"k7"}', $this->settings($sonarr, 'Indexers', 'Compact'));
        // A download client holds the base as urlBase beside host and port; both JSON spellings move.
        $this->assertSame(self::NEW.'/sabnzbd', json_decode($this->settings($sonarr, 'DownloadClients', 'Pretty'), true)['urlBase']);
        $this->assertSame('{"host":"localhost","port":18080,"urlBase":"'.self::NEW.'/sabnzbd","apiKey":"k9"}', $this->settings($sonarr, 'DownloadClients', 'Compact'));
        // Autobrr's client host is a URL.
        $this->assertSame('http://127.0.0.1:18989'.self::NEW.'/sonarr', $this->sql($home.'/.config/autobrr/autobrr.db', "SELECT host FROM client WHERE name = 'own sonarr'"));

        // Everything the account pointed elsewhere stays byte for byte.
        $this->assertSame($before, [md5($this->settings($prowlarr, 'Applications', 'OtherPort')),
            md5($this->settings($prowlarr, 'Applications', 'OtherPath')), md5($this->settings($prowlarr, 'Applications', 'NotJson'))]);
        $remote = json_decode($this->settings($prowlarr, 'Applications', 'Remote'), true);
        $this->assertSame('http://127.0.0.1:19696'.self::NEW.'/prowlarr', $remote['prowlarrUrl'], 'a loopback value in a row that also names another host moves; the other host value stays');
        $this->assertSame('https://sonarr.example.net'.self::OLD.'/sonarr', $remote['baseUrl']);
        $this->assertSame('https://indexer.example.net'.self::OLD.'/prowlarr/3/', json_decode($this->settings($sonarr, 'Indexers', 'External'), true)['baseUrl']);
        foreach (['RemoteHost' => self::OLD.'/sabnzbd', 'OtherPort' => self::OLD.'/sabnzbd', 'OtherBase' => '/my/sabnzbd'] as $name => $urlBase) {
            $this->assertSame($urlBase, json_decode($this->settings($sonarr, 'DownloadClients', $name), true)['urlBase'], $name.' keeps its urlBase');
        }
        $this->assertSame('https://sonarr.example.net'.self::OLD.'/sonarr', $this->sql($home.'/.config/autobrr/autobrr.db', "SELECT host FROM client WHERE name = 'their sonarr'"));
        $this->assertSame('http://localhost:18989'.self::NEW.'/sonarr/', $this->sql($home.'/.config/autobrr/autobrr.db', "SELECT host FROM client WHERE name = 'with slash'"), 'the rest of the path after the app base is kept');
        $this->assertSame('http://127.0.0.1:18989'.self::OLD.'/sonarr-two', $this->sql($home.'/.config/autobrr/autobrr.db', "SELECT host FROM client WHERE name = 'lookalike'"), 'another path that only starts like the app base stays');
        $autobrr = $home.'/.config/autobrr/autobrr.db';
        $this->assertSame('http://127.0.0.1:19696'.self::NEW.'/prowlarr/1/api?t=search', $this->sql($autobrr, "SELECT url FROM feed WHERE name = 'own prowlarr'"), 'a feed on the Prowlarr Torznab address follows');
        $this->assertSame('https://tracker.example.net/torznab/api', $this->sql($autobrr, "SELECT url FROM feed WHERE name = 'tracker'"));
        $this->assertSame('http://localhost:17878'.self::NEW.'/radarr/api/v3/movie', $this->sql($autobrr, "SELECT url FROM list"));
        $this->assertSame('http://127.0.0.1:18989'.self::NEW.'/sonarr/api/v3/command', $this->sql($autobrr, "SELECT webhook_host FROM action"));
    }

    public function testEachEditedDatabaseKeepsOneCopyOfItsEarlierState(): void
    {
        $home = $this->home();
        $prowlarr = $home.'/.config/prowlarr/prowlarr.db';
        $originalRow = $this->settings($prowlarr, 'Applications', 'Sonarr');
        $this->converge($home, ['sonarr', 'prowlarr', 'autobrr']);
        foreach (['prowlarr/prowlarr', 'sonarr/sonarr', 'autobrr/autobrr'] as $path) {
            $this->assertTrue(is_file($home.'/.config/'.$path.'.db.pmss-links.bak'), $path);
            $this->assertSame(0600, fileperms($home.'/.config/'.$path.'.db.pmss-links.bak') & 0777);
        }
        $this->assertSame($originalRow, $this->settings($prowlarr.'.pmss-links.bak', 'Applications', 'Sonarr'), 'the copy holds the state before the edit');
        $this->assertFalse(file_exists($home.'/.config/radarr/radarr.db.pmss-links.bak'), 'a database with nothing to move is not copied');
        $this->assertSame("own sonarr\nhttp://127.0.0.1:18989".self::OLD."/sonarr", $this->sql($home.'/.config/autobrr/autobrr.db.pmss-links.bak', "SELECT name || char(10) || host FROM client WHERE type = 'SONARR' AND name = 'own sonarr'"), 'the Autobrr copy holds the state before the edit');
    }

    public function testASecondRunChangesNothingAndStopsNothing(): void
    {
        $home = $this->home();
        $this->converge($home, ['sonarr', 'radarr', 'prowlarr', 'sabnzbd', 'autobrr'], ['prowlarr', 'sonarr']);
        $sums = array_map('md5_file', glob($home.'/.config/*/*.db*'));
        $copy = (string) file_get_contents($home.'/.config/prowlarr/prowlarr.db.pmss-links.bak');
        $output = $this->converge($home, ['sonarr', 'radarr', 'prowlarr', 'sabnzbd', 'autobrr'], ['prowlarr', 'sonarr']);
        $this->assertSame("rc=0", trim($output), 'nothing is stopped or started and nothing is logged when no link is left to move');
        $this->assertSame($sums, array_map('md5_file', glob($home.'/.config/*/*.db*')));
        $this->assertSame($copy, (string) file_get_contents($home.'/.config/prowlarr/prowlarr.db.pmss-links.bak'), 'the first copy is kept');
    }

    public function testARunningAppIsStoppedForTheEditAndStartedAgainAndOthersAreLeftAlone(): void
    {
        $home = $this->home();
        $output = $this->converge($home, ['sonarr', 'radarr', 'prowlarr', 'sabnzbd', 'autobrr'], ['prowlarr', 'sonarr', 'radarr', 'autobrr']);
        $calls = array_values(array_filter(explode("\n", $output), static function ($line) { return preg_match('/^(stop|start) /', $line) === 1; }));
        $this->assertSame(['stop prowlarr', 'start prowlarr', 'stop sonarr', 'start sonarr', 'stop autobrr', 'start autobrr'], $calls,
            'a running app whose database holds a link is stopped, edited, started; radarr has none and keeps running');
    }

    public function testAnAppThatDidNotMoveKeepsTheLinksToIt(): void
    {
        $home = $this->home();
        $this->converge($home, ['prowlarr']);
        $radarr = json_decode($this->settings($home.'/.config/prowlarr/prowlarr.db', 'Applications', 'Radarr'), true);
        $this->assertSame('http://127.0.0.1:19696'.self::NEW.'/prowlarr', $radarr['prowlarrUrl'], 'the link to the app that moved follows');
        $this->assertSame('http://127.0.0.1:17878'.self::OLD.'/radarr', $radarr['baseUrl'], 'the link to an app that stayed is not touched');
        $this->assertSame(self::OLD.'/sabnzbd', json_decode($this->settings($home.'/.config/sonarr/sonarr.db', 'DownloadClients', 'Pretty'), true)['urlBase']);
    }

    public function testADatabaseThatCannotBeReadIsReportedAndTheOthersStillMove(): void
    {
        $home = $this->home();
        $this->pmssWriteRelativeFile($home, '.config/sonarr/sonarr.db', 'this is not a database file at all');
        $output = $this->converge($home, ['sonarr', 'radarr', 'prowlarr']);
        $this->assertStringContainsString('WARN:Could not read the stored app links of sonarr', $output);
        $this->assertStringContainsString('rc=1', $output, 'the caller leaves the account due for the next update');
        $this->assertSame('http://127.0.0.1:19696'.self::NEW.'/prowlarr', json_decode($this->settings($home.'/.config/prowlarr/prowlarr.db', 'Applications', 'Radarr'), true)['prowlarrUrl']);
        $this->assertSame('this is not a database file at all', (string) file_get_contents($home.'/.config/sonarr/sonarr.db'), 'an unreadable database is left alone');
    }

    public function testACopyThatCannotBeCompletedLeavesTheDatabaseAndNoCopyBehind(): void
    {
        $home = $this->home();
        $prowlarr = $home.'/.config/prowlarr/prowlarr.db';
        $before = md5_file($prowlarr);
        $output = $this->converge($home, ['prowlarr'], [], 'sqlite3() { local a; for a in "$@"; do [[ "$a" == .backup* ]] && { echo "disk full" >&2; return 1; }; done; command sqlite3 "$@"; }');
        $this->assertStringContainsString('WARN:Could not move the stored app links of prowlarr', $output);
        $this->assertStringContainsString('rc=1', $output);
        $this->assertSame($before, md5_file($prowlarr), 'no edit without a complete copy');
        $this->assertSame([], glob($home.'/.config/prowlarr/*.pmss-links.bak*'), 'no copy, partial or final, is left to be mistaken for the kept one');
        // The next run, with the copy working, moves the links.
        $this->assertStringContainsString('rc=0', $this->converge($home, ['prowlarr']));
        $this->assertSame('http://127.0.0.1:17878'.self::OLD.'/radarr', json_decode($this->settings($prowlarr, 'Applications', 'Radarr'), true)['baseUrl'], 'radarr did not move in this run');
        $this->assertSame('http://127.0.0.1:19696'.self::NEW.'/prowlarr', json_decode($this->settings($prowlarr, 'Applications', 'Radarr'), true)['prowlarrUrl']);
    }

    public function testNoInstalledAppMeansNothingToDo(): void
    {
        $home = $this->pmssMakeTempDir('pmss-media-links-empty-');
        $this->assertSame('rc=0', trim($this->converge($home, ['sonarr', 'radarr', 'prowlarr', 'sabnzbd', 'autobrr', 'jellyfin'])));
        $this->assertSame(['.', '..'], scandir($home));
    }
}
