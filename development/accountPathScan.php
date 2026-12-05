#!/usr/bin/env php
<?php
/** Read-only standalone entrypoint for the normal-suite account-path ratchet. */
require_once dirname(__DIR__).'/scripts/lib/tests/development/accountPathRatchet/repository.php';

use function PMSS\Tests\AccountPathRatchet\baseline;
use function PMSS\Tests\AccountPathRatchet\repositoryFindings;
use function PMSS\Tests\AccountPathRatchet\unreviewed;

if (array_diff(array_slice($argv, 1), ['--negative-control']) !== []) {
    fwrite(STDERR, "Usage: php development/accountPathScan.php [--negative-control]\n");
    exit(2);
}
$root = dirname(__DIR__);
$debt = baseline((string) file_get_contents($root.'/scripts/lib/tests/development/accountPathOperations.baseline.tsv'));
$findings = repositoryFindings($root, in_array('--negative-control', $argv, true));
$new = unreviewed($findings, $debt);
foreach ($new as $finding) {
    fwrite(STDOUT, $finding['file'].':'.$finding['line'].' '.$finding['function'].' '.$finding['operation']."\n");
}
fwrite(STDOUT, 'Account-path ratchet: '.count($findings).' operations, '.count($new)." unreviewed\n");
exit($new === [] ? 0 : 1);
