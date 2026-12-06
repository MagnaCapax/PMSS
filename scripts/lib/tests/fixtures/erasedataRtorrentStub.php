<?php
/**
 * Stand-in for ruTorrent's php/xmlrpc.php in the erasedata worker tests: no socket, no rTorrent.
 *
 * ERASEDATA_RPC holds a JSON list with one answer per request, in order. An answer is the flat
 * value list rTorrent would return, or {"fault": true} for a request that fails. Once the list
 * runs out every request answers with an empty list, which is an rTorrent with nothing loaded.
 *
 * @license GPL-3.0-only
 */

/** The test names stand for themselves; ruTorrent's version mapping is not under test. */
function getCmd($name)
{
	return $name;
}

class rXMLRPCCommand
{
	public $command;
	public $params;

	public function __construct($command, $params = null)
	{
		$this->command = $command;
		$this->params = $params;
	}
}

class rXMLRPCRequest
{
	public $important = true;
	public $val = array();

	public function __construct($command = null)
	{
	}

	public function addCommand($command)
	{
	}

	/** Shift the next scripted answer; the worker must have switched RPC fault dumps off. */
	public function success()
	{
		static $answers = null;
		if($answers === null)
		{
			$answers = json_decode((string) getenv('ERASEDATA_RPC'), true);
			$answers = is_array($answers) ? $answers : array();
		}
		if($this->important)
			throw new RuntimeException('RPC fault logging must be disabled');
		$answer = array_shift($answers);
		if(is_array($answer) && isset($answer['fault']))
			return(false);
		$this->val = is_array($answer) ? $answer : array();
		return(true);
	}
}
