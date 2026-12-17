<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/** How the updater reads the exit status of its second phase: 129 to 192 is 128 plus a signal; 255 is a PHP failure, not signal 127. */
final class UpdateStep2ExitClassTest extends TestCase
{
    public function testExitStatusesAreClassifiedAsSignalOrFailure(): void
    {
        $statuses = [1, 2, 127, 128, 129, 137, 143, 192, 193, 254, 255];
        $classes = json_decode($this->pmssRunRepoInlinePhpRequire('scripts/lib/tests/common/updateBootstrapShim.php',
            'echo json_encode(array_map("pmssUpdateStep2ExitClassify", '.var_export($statuses, true).'));'), true);
        $this->assertSame(array_combine($statuses, [
            ['class' => 'exit_code'], ['class' => 'exit_code'], ['class' => 'exit_code'], ['class' => 'exit_code'],
            ['class' => 'signal', 'signal' => 1, 'signal_name' => ''], ['class' => 'signal', 'signal' => 9, 'signal_name' => 'SIGKILL'],
            ['class' => 'signal', 'signal' => 15, 'signal_name' => 'SIGTERM'], ['class' => 'signal', 'signal' => 64, 'signal_name' => ''],
            ['class' => 'exit_code'], ['class' => 'exit_code'], ['class' => 'general_error'],
        ]), array_combine($statuses, $classes));
    }
}
