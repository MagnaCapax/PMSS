#!/usr/bin/env php
<?php
/**
 * Read-only account integrity report: a second uid 0, system uids with a /home home, passwd/home/database drift,
 * repeated service start failures and failed su attempts over the last 24 hours (ADR 0356).
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/../lib/users.php';
require_once __DIR__.'/../lib/cli/optionParser.php';
require_once __DIR__.'/../lib/log.php';
require_once __DIR__.'/../lib/accountIntegrity/report.php';

$usage = "Usage: accountIntegrity.php [--json]\n"
    ."  --json  Print the report as one line of JSON (schema 1, docs/contracts.md).\n"
    ."Read-only; bounded reads; root is needed to read auth.log in full.\n";
if (($parsed = pmssParseCliTokensOrHelp(pmssCliArgv($argv ?? null), $usage)) === null) exit(0);

$report = pmssAccountIntegrityReport();

if (pmssCliOptionPresent($parsed, 'json')) {
    exit(pmssJsonEmitPayload($report, 'Failed to encode account integrity JSON.', JSON_UNESCAPED_SLASHES));
}

echo pmssAccountIntegrityRenderText($report);
