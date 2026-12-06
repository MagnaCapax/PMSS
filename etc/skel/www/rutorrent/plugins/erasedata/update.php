<?php

if( count( $argv ) > 1 )
	$_SERVER['REMOTE_USER'] = $argv[1];

require_once( dirname(__FILE__)."/../../php/util.php" );
require_once( dirname(__FILE__)."/../../php/xmlrpc.php" );
require_once( dirname(__FILE__)."/listGuard.php" );
require_once( dirname(__FILE__)."/shared.php" );
eval(getPluginConf('erasedata'));

// The scheduler runs as the account. Never send its diagnostics to a shared /tmp log.
$account = posix_getpwuid(posix_geteuid());
$accountHome = $account ? realpath($account['dir']) : false;
if(!$accountHome || posix_geteuid() == 0)
	exit(1);
$log_file = $accountHome.'/.rutorrent.errors.log';
if(is_link($log_file) || (file_exists($log_file) && !is_file($log_file)))
	exit(1);
assert(isset($log_file) && strpos($log_file, $accountHome.'/') === 0);

function eLog( $str )
{
	global $erasedebug_enabled;
	if($erasedebug_enabled)
		toLog( "erasedata: ".$str );
}

function sortByLevel( $a, $b )
{
	return( strrpos($b,"/")-strrpos($a,"/") );
}

/**
 * Log one outcome line per list. A list that stays queued is tried again every pass (15 s), so
 * its line is written when the state first appears or changes, never on every pass. The marker
 * ends in .noted, not .list, so the scan below never takes it for a list.
 */
function erasedataReportOutcome($item, $outcome, $done)
{
	$marker = $item.'.noted';
	if($done)
		@unlink($marker);
	elseif(@file_get_contents($marker) === $outcome)
		return;
	else
		@file_put_contents($marker, $outcome);
	toLog('erasedata: '.$outcome);
}

/**
 * Work through one queued list. Returns true when the list is finished (removed, refused or
 * withdrawn) and false when it must stay queued and the pass must stop. $outcome carries the
 * one log line for the list.
 */
function parseOneItem($item)
{
	global $enableForceDeletion, $downloads, $sizes, $outcome;
	eLog('*** Parse item '.$item);
	// The list is torrent-influenced text: verify all of it first, delete nothing on doubt.
	$list = erasedataListGuardParse($item);
	if(!is_array($list))
	{
		$outcome = 'refused list '.basename($item).': '.$list;
		return(true);
	}
	// From here a file is removed only when rTorrent confirms that no other loaded download uses it.
	$outcome = basename($item).' deferred; cannot tell which files are still used';
	if($downloads === false)
		$downloads = erasedataLoadedDownloads();
	if($downloads === null)
		return(false);
	// A queued removal may have been cancelled by loading the same hash again.
	if(isset($downloads[strtoupper(pathinfo($item, PATHINFO_FILENAME))]))
	{
		$outcome = basename($item).' withdrawn; download is loaded again, data kept';
		return(true);
	}
	$is_multi = $list['multi'];
	$base_path = $list['base'];
	$lines = $list['files'];
	$kept = erasedataClaimedFiles($lines, $downloads, $sizes);
	if($kept === null)
		return(false);
	// A forced directory delete would take the kept files and any loaded download below the base with it.
	$force_delete = ($list['mode'] == 2) && $enableForceDeletion &&
		!$kept && !erasedataDownloadsUnder($base_path, $downloads);
	$dirs = array();
	$failed = 0;
	if( !$force_delete || !$is_multi )
	{
		foreach( $lines as $file )
		{
			if(isset($kept[$file]))
				eLog('Keep file another loaded download uses '.$file);
			elseif(@lstat($file) === false)
				eLog('File already gone '.$file);
			elseif(@unlink($file))
				eLog('Successfully delete file '.$file);
			else
			{
				$failed++;
				eLog('FAIL Delete file '.$file);
			}
			if($is_multi)
			{
				$dir = $base_path;
				$file = substr($file, strlen($base_path)+1);
				$pieces = explode('/', $file);
				for( $i=0; $i<count($pieces)-1; $i++)
				{
					$dir.='/';
					$dir.=$pieces[$i];
					$dirs[] = $dir;
				}
			}
		}
	}
	if($is_multi)
	{
		if($force_delete)
		{
			if(@deleteDir($base_path))
				eLog('Successfully forced delete dir '.$base_path);
			else
			{
				$failed++;
				eLog('FAIL force delete dir '.$base_path);
			}
		}
		else
		{
			$dirs = array_unique($dirs);
			usort( $dirs, "sortByLevel" );
			foreach( $dirs as $dir )
				if(@rmdir($dir))
					eLog('Successfully delete dir '.$dir);
				else
					eLog('FAIL delete dir '.$dir);
			if(@rmdir($base_path))
				eLog('Successfully delete dir '.$base_path);
			else
				eLog('FAIL delete dir '.$base_path);
		}
	}
	$outcome = basename($item).' done; kept '.count($kept).' shared file(s)'.
		($failed ? '; '.$failed.' not removed' : '');
	return(true);
}

define('MAX_DURATION_OF_CHECK',3600);

// Release a reserve before logging an OOM; the active list is never discarded on a fatal error.
$fatalReserve = str_repeat(' ', 65536);
$activeList = null;
register_shutdown_function(function () use (&$fatalReserve, &$activeList) {
	$fatalReserve = null;
	$error = error_get_last();
	if($activeList !== null && $error && in_array($error['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR)))
		toLog('erasedata: '.basename($activeList).' deferred; worker stopped with a fatal error');
});

$listPath = getSettingsPath()."/erasedata";
$lock = $listPath.'/scheduler.lock';
if(!is_file($lock) || (time()-filemtime($lock)>MAX_DURATION_OF_CHECK))
{
	touch($lock);
       	$list = array();
	if($handle = @opendir($listPath))
	{
	        while(false !== ($file = readdir($handle)))
		{
			$fname = $listPath.'/'.$file;
			if($file != "." && $file != ".." && is_file($fname) && (pathinfo($file,PATHINFO_EXTENSION)=="list") )
				$list[] = $fname;
		}
		closedir($handle);
	}
	// rTorrent is asked once per pass, and only when a verified list needs the answer.
	$downloads = false;
	$sizes = null;
	foreach( $list as $item )
	{
		$activeList = $item;
		$done = parseOneItem($item);
		if($done && !@unlink($item))
		{
			$done = false;
			$outcome = basename($item).' deferred; could not retire list';
		}
		erasedataReportOutcome($item, $outcome, $done);
		$activeList = null;
		// A list that cannot be decided stays queued and ends the pass; nothing is deleted on doubt.
		if(!$done)
			break;
	}
	unlink($lock);
}
else
	eLog('Busy, wait for next time.');

function deleteDir($dir)
{
	if(empty($dir))
		return(false);
	$entry = @lstat($dir);
	if($entry === false)
		return(true);
	// lstat distinguishes the link itself; recursive deletion never follows its target.
	if(($entry['mode'] & 0170000) != 0040000)
		return(@unlink($dir));
	$handle = @opendir($dir);
	if($handle === false)
		return(false);
	$ok = true;
	while(false !== ($file = readdir($handle)))
	{
		if($file !== '.' && $file !== '..' && !deleteDir($dir.'/'.$file))
			$ok = false;
	}
	closedir($handle);
	return($ok && @rmdir($dir));
}
