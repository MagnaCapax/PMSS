<?php
/** Stable ruTorrent maintenance include; account, assets, upgrade and compatibility helpers.
 * @license GPL-3.0-only
 * @author PMSS Team
 */

foreach (['rutorrentAccount.php', 'rutorrentAssets.php', 'rutorrentUpgrade.php', 'rutorrentCompatibility.php', 'rutorrentCompression.php'] as $module) {
    require_once __DIR__.'/'.$module;
}
