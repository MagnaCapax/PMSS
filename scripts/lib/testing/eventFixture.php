<?php
/** Record marked fixture events through child shutdown. @license GPL-3.0-only */
namespace PMSS\Testing\EventFixture;
$GLOBALS['events'] = [];
register_shutdown_function(static function () { echo "\n@@EVENTS@@".json_encode($GLOBALS['events'])."\n"; });
/** Append the event kind and ordered payload without changing caller-owned values. */
function ev(string $kind, ...$data): void { $GLOBALS['events'][] = array_merge([$kind], $data); }
