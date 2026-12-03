<?php

/**
 * erasedata list reader: decide whether a list file may drive deletion at all.
 *
 * A list holds one file path per line, then the torrent base path, the
 * multi-file flag and the delete mode. The writers flatten torrent-controlled
 * strings into that newline format, so the reader must not trust it: it
 * returns the parsed list only when the whole list verifies, and a reason
 * string otherwise. A refused list deletes nothing; the data stays on disk.
 *
 * Customer-tree file: it must not require anything outside the account (ADR 0016).
 */

/** True when a path has a ".." element, which the worker never accepts. */
function erasedataListPathHasDotDot($path)
{
	return(strpos($path.'/', '/../') !== false);
}

/**
 * Parse and verify one list file.
 *
 * @param string $item Path of the list file.
 * @return array|string array(files, base, multi, mode) when verified, else the refusal reason.
 */
function erasedataListGuardParse($item)
{
	$raw = @file_get_contents($item);
	if($raw === false)
		return('unreadable');
	$lines = explode("\n", $raw);
	if(end($lines) === '')
		array_pop($lines);
	foreach($lines as $line)
		if($line === '' || strpos($line, "\r") !== false)
			return('empty line or carriage return');
	$cnt = count($lines);
	if($cnt < 4)
		return('no file lines');
	if(!in_array($lines[$cnt-2], array('0', '1'), true) || !in_array($lines[$cnt-1], array('1', '2'), true))
		return('malformed tail');
	$base = $lines[$cnt-3];
	if($base[0] !== '/' || $base === '/' || erasedataListPathHasDotDot($base))
		return('unusable base path');
	$files = array_slice($lines, 0, $cnt-3);
	foreach($files as $file)
		if(($file !== $base && strpos($file, $base.'/') !== 0) || erasedataListPathHasDotDot($file))
			return('file line outside the base path');
	return(array('files'=>$files, 'base'=>$base, 'multi'=>intval($lines[$cnt-2]), 'mode'=>intval($lines[$cnt-1])));
}
