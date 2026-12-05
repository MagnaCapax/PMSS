<?php
/** Inert scanner negative control. Never include or execute this fixture. */
function accountPathBareChownFixture(string $homeDir): void
{
    chown($homeDir.'/planted-link', 'root');
}
