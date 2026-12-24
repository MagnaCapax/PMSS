<?php
/** Shared customer action endpoint for catalogued secured toggle apps. */
require_once __DIR__.'/scriptsInc.php';
pmssFrontendPostActionRequired();
$catalog = require __DIR__.'/toggleAppCatalog.php';
$app = $pmssToggleAppId ?? ($_GET['app'] ?? '');
if (!is_string($app) || !isset($catalog[$app])) {
    http_response_code(404);
    exit;
}
require_once __DIR__.'/toggleAppRuntime.php';
$row = $catalog[$app];
// A Bearer-token app needs the panel session login, which needs lighttpd's Lua module (ADR 0111): refuse to turn it on where
// the module is missing instead of leaving the app answering 403. Nothing is written, and the route stays behind the login.
if (pmssFrontendActionRequest() === 'start' && pmssToggleAppNeedsServerUpdate($row, $pmssToggleAppModulePaths ?? null)) {
    http_response_code(409);
    header('Content-Type: application/json');
    echo json_encode(array('message' => $row['label'].' needs a server update first: it signs in through a component this server does not have yet. Turn it on again after the server has been updated.'));
    exit;
}
pmssFrontendToggleAction('../'.$row['enable'], static function () use ($app, $row): void {
    pmssToggleAppStateWrite($app, is_file('../'.$row['securedMarker']) ? 'stopped' : 'not secured', dirname(__DIR__));
}, static function () use ($app): void {
    pmssCustomerNativeStop(pmssCustomerManagedAppDefinitions()[$app]['binaries']);
    pmssToggleAppStateWrite($app, 'stopped', dirname(__DIR__));
}, static function () use ($app): void {
    pmssCustomerNativeStop(pmssCustomerManagedAppDefinitions()[$app]['binaries']);
    pmssToggleAppRestartSignal($app, dirname(__DIR__));
});
