<?php
/** Share system-status evidence fixture dependencies and fault catalogs. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/TextContainerTestCase.php';
require_once __DIR__.'/../systemStatus.php';
require_once __DIR__.'/inputFixture.php';
require_once __DIR__.'/processFailureFixture.php';

/** Keep probe callbacks, input matrices and complete report expectations in each suite. */
abstract class SystemStatusTestCase extends TextContainerTestCase
{
}
