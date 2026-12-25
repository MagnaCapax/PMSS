<?php
/** Ordered ruTorrent compatibility edits for existing account copies.
 * @license GPL-3.0-only
 * @author PMSS Team
 */

/**
 * Apply compatibility patches for legacy ruTorrent PHP files.
 *
 * @param array $ctx Per-user context from pmssBuildUserContext().
 */
function pmssUserMaintainRutorrentPhpCompatibility(array $ctx): void
{
    // Apply each legacy replacement in order, preserving per-patch writes.
    foreach (array_merge([
        ['php/settings.php', <<<'PHP'
		$tm = getdate();
		$startAt = mktime($tm["hours"],
PHP
        , <<<'PHP'
		$tm = getdate();
		$interval = (int)$interval;
		if($interval<1)
			$interval = 30;
		$startAt = mktime($tm["hours"],
PHP
        ],
        ['php/settings.php', '((integer)($tm["minutes"]/$interval))*$interval+$interval,', '((integer)($tm["minutes"]/((int)$interval)))*((int)$interval)+((int)$interval),'],
        ['php/Snoopy.class.inc', "\tvar \$accept\t\t\t=\t\"image/gif, image/x-xbitmap, image/jpeg, image/pjpeg, */*\";",
            "\tvar \$accept\t\t\t=\t\"text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8\";"],
        ['plugins/rss/action.php', 'ob_flush();', '@ob_flush();'],
        ['plugins/hddquota/action.php', 'return $field;', 'return (int) $field;'],
        // Named channels need a nonzero global rate; 327625 KiB/s stays below libtorrent's unchoke limit.
        // Bypass stale MAX_SPEED constants and heal copies zeroed by the earlier compatibility patch.
        ['plugins/throttle/throttle.php', 'new rXMLRPCCommand( "set_upload_rate", MAX_SPEED )', 'new rXMLRPCCommand( "set_upload_rate", 327625*1024 )'],
        ['plugins/throttle/throttle.php', 'new rXMLRPCCommand( "set_download_rate", MAX_SPEED )', 'new rXMLRPCCommand( "set_download_rate", 327625*1024 )'],
        ['plugins/throttle/throttle.php', 'new rXMLRPCCommand( "set_upload_rate", 0 )', 'new rXMLRPCCommand( "set_upload_rate", 327625*1024 )'],
        ['plugins/throttle/throttle.php', 'new rXMLRPCCommand( "set_download_rate", 0 )', 'new rXMLRPCCommand( "set_download_rate", 327625*1024 )'],
    ], pmssUserRutorrentRpcCompatibilityPatches(), [
        // On 0.16+, recover missing data through Force recheck; retain the legacy queue flags on 0.9.x.
        ['js/webui.js', 'this.perform("createqueued");',
            'this.perform(theWebUI.systemInfo.rTorrent.iVersion >= 0x1000 ? "recheck" : "createqueued");'],
        // The internal hasher is slow on large files. Keep custom creators and the fallback without mktorrent.
        // mktorrent is in every dpkg baseline and root cron demotes it to idle I/O.
        ['plugins/create/conf.php', "\$useExternal = false;\t\t// Valid choices:",
            "\$useExternal = is_executable('/usr/bin/mktorrent') ? 'mktorrent' : false;\t\t// Valid choices:"],
        // HTTP header names are case-insensitive; HTTP/2 lowercase headers must still inflate gzip.
        ['php/Snoopy.class.inc', 'preg_match("/Content-Encoding: gzip/", $currentHeader)', 'preg_match("/^Content-Encoding:\s*gzip/im", $currentHeader)'],
        ['php/Snoopy.class.inc', 'preg_match("/Content-Encoding: gzip/", $header)', 'preg_match("/^Content-Encoding:\s*gzip/im", $header)'],
        // Hide Save when the task console button is created; patched copies remain unchanged.
        ['plugins/spectrogram/init.js', 'plugin.markLoaded();', "$('.soxplay').hide();\n\t\tplugin.markLoaded();"],
        // Keep trusted scheduler setters outside the bundled plugin and leave the 0.9.x stub intact.
        ['plugins/scheduler/init.js', "\trTorrentStub.prototype.schignore = function()\n\t{", <<<'JS'
	rTorrentStub.prototype.schignore = function()
	{
		if(theWebUI.systemInfo.rTorrent.iVersion >= 0x1000)
		{
			var on = [], off = [];
			for(var i = 0; i < this.hashes.length; i++)
				(this.ss[i]=='' ? off : on).push(this.hashes[i]);
			this.mountPoint = "../rutorrentSchedulerIgnore.php";
			this.contentType = "application/x-www-form-urlencoded";
			this.dataType = "json";
			this.content = "on="+encodeURIComponent(on.join(','))+"&off="+encodeURIComponent(off.join(','));
			return;
		}
JS
        ],
        // Correct the multi-selection labels before routing its setter on every rTorrent version.
        ['plugins/history/init.js',
            "\t\t\t\t\t\t[ theUILang.turnNotifyOn, \"theWebUI.setPushbullet('1')\" ],\n"
                ."\t\t\t\t\t \t[ theUILang.turnNotifyOff, \"theWebUI.setPushbullet('')\" ]",
            "\t\t\t\t\t\t[ theUILang.turnNotifyOn, \"theWebUI.setPushbullet('')\" ],\n"
                ."\t\t\t\t\t \t[ theUILang.turnNotifyOff, \"theWebUI.setPushbullet('1')\" ]"],
        ['plugins/history/init.js', <<<'JS'
		for( var i = 0; i < this.hashes.length; i++ )
		{
			var cmd = new rXMLRPCCommand( "d.set_custom" );
			cmd.addParameter( "string", this.hashes[i] );
			cmd.addParameter( "string", 'x-pushbullet' );
			cmd.addParameter( "string", this.vs[i] );
			this.commands.push( cmd );
		}
JS
        , <<<'JS'
		this.mountPoint = "../rutorrentHistoryNotify.php";
		this.contentType = "application/x-www-form-urlencoded";
		this.dataType = "json";
		this.content = "v="+encodeURIComponent(this.vs[0])+"&hashes="+encodeURIComponent(this.hashes.join(','));
JS
        ],
        // Disable the dead default checker; preserve accounts that chose another provider.
        ['plugins/check_port/conf.php', '$useWebsite = "yougetsignal";', '$useWebsite = false;'],
    ], pmssUserRutorrentJsonEncodePatches(), pmssUserRutorrentEraseDataActionPatches()) as [$path, $legacy, $patched]) {
        pmssUserRutorrentRpcCompatibilityPatch($ctx['home'].'/www/rutorrent/'.$path, $legacy, $patched);
    }
}


/**
 * Return the edit that keeps ruTorrent's JSON reply from becoming an empty body.
 *
 * A torrent name no encoder pass can repair (a UTF-16 surrogate pair written as two 3-byte sequences)
 * made safe_json_encode() return false, and the list and history views then failed to parse.
 * This is not part of the RPC trust catalog (ADR 0196), so its snapshot stays untouched.
 *
 * @return array<int, array{0:string,1:string,2:string}> Exact legacy-to-skeleton edit.
 */
function pmssUserRutorrentJsonEncodePatches(): array
{
    $legacy = "\t\$encoded = json_encode(\$value);\n"
        ."\treturn(!function_exists('json_last_error') || json_last_error()==JSON_ERROR_NONE ? \$encoded : json_encode(utf8ize(\$value)));\n";
    $patched = "\t\$encoded = json_encode(\$value);\n"
        ."\tif(!function_exists('json_last_error') || json_last_error()==JSON_ERROR_NONE)\n\t\treturn(\$encoded);\n"
        ."\t\$value = utf8ize(\$value);\n\t\$encoded = json_encode(\$value);\n"
        ."\t// A UTF-16 surrogate pair written as two 3-byte sequences (CESU-8) looks well-formed to utf8ize() and\n"
        ."\t// still fails; substitute it so the response is never an empty body.\n"
        ."\treturn(\$encoded===false ? json_encode(\$value, JSON_INVALID_UTF8_SUBSTITUTE) : \$encoded);\n";
    return [['php/util.php', $legacy, $patched]];
}
