<?php
/** Fixed external-client methods; never trust namespace prefixes. @license GPL-3.0-only */

/** Explicit read-only getters used by torrent automation and torrent/file/peer lists. */
function pmssRutorrentRpcGetter(string $method): bool
{
    static $getters = [
        'system.hostname', 'system.client_version', 'system.api_version', 'system.time',
        'system.time_seconds', 'system.time_usec', 'system.pid', 'system.cwd', 'system.library_version',
        'system.listMethods', 'system.methodHelp', 'system.methodSignature',
        'd.hash', 'd.name', 'd.base_path', 'd.base_filename', 'd.directory', 'd.size_bytes', 'd.size_chunks',
        'd.chunk_size', 'd.bytes_done', 'd.completed_chunks', 'd.left_bytes', 'd.ratio', 'd.state',
        'd.complete', 'd.is_active', 'd.is_open', 'd.is_multi_file', 'd.is_private', 'd.is_hash_checking',
        'd.is_hash_checked', 'd.hashing', 'd.chunks_hashed', 'd.message', 'd.priority', 'd.creation_date',
        'd.timestamp.started', 'd.timestamp.finished', 'd.state_changed', 'd.tied_to_file',
        'd.custom', 'd.custom1', 'd.custom2', 'd.custom3', 'd.custom4', 'd.custom5',
        'd.down.rate', 'd.down.total', 'd.up.rate', 'd.up.total', 'd.free_diskspace', 'd.skip.total',
        'd.peers_connected', 'd.peers_complete', 'd.peers_accounted', 'd.peers_not_connected',
        'd.tracker_size', 'd.tracker_focus', 'd.connection_current', 'd.connection_leech', 'd.connection_seed',
        't.url', 't.type', 't.is_enabled', 't.is_open', 't.group', 't.normal_interval', 't.min_interval',
        't.scrape_complete', 't.scrape_incomplete', 't.scrape_downloaded', 't.scrape_time_last',
        't.success_counter', 't.failed_counter', 't.activity_time_last',
        'f.path', 'f.path_components', 'f.frozen_path', 'f.size_bytes', 'f.size_chunks', 'f.completed_chunks',
        'f.priority', 'f.is_created', 'f.is_open', 'f.offset', 'f.range_first', 'f.range_second',
        'p.id', 'p.id_html', 'p.address', 'p.port', 'p.client_version', 'p.completed_percent',
        'p.is_incoming', 'p.is_encrypted', 'p.is_snubbed', 'p.down_rate', 'p.down_total',
        'p.up_rate', 'p.up_total', 'p.peer_rate', 'p.peer_total',
    ];
    return in_array($method, $getters, true);
}

/** Check every nested call before allowing the entire request; mutate only parsed load values. */
function pmssRutorrentRpcCallAllowed(string $method, array &$params, string $home): bool
{
    // This also excludes execute2/execute.*, try_import, Lua and command-definition APIs.
    if (preg_match('/execute|import/i', $method)) return false;
    if ($method === 'system.multicall') {
        if (count($params) !== 1 || $params[0][0] !== 'array' || !$params[0][1]) return false;
        foreach ($params[0][1] as &$call) {
            if ($call[0] !== 'struct' || array_keys($call[1]) !== ['methodName', 'params']
                || $call[1]['methodName'][0] !== 'string' || $call[1]['params'][0] !== 'array') return false;
            $name = $call[1]['methodName'][1];
            // Nested multicalls are unnecessary for these clients and introduce parser ambiguity.
            if ($name === 'system.multicall'
                || !pmssRutorrentRpcCallAllowed($name, $call[1]['params'][1], $home)) return false;
        }
        return true;
    }
    if (in_array($method, ['load.start', 'load.normal', 'load.raw_start', 'load.raw', 'load.verbose',
        'load.start_verbose', 'load.raw_verbose', 'load.raw_start_verbose'], true)) {
        if (count($params) < 2 || $params[0] !== ['string', '']
            || !in_array($params[1][0], strpos($method, 'load.raw') === 0 ? ['string', 'base64'] : ['string'], true)) return false;
        foreach ($params as $index => $param) {
            if ($index < 2) continue; // The torrent source is data, not an rTorrent command.
            if ($param[0] !== 'string') return false;
            $quoted = pmssRutorrentRpcLoadCommand($param[1], $home);
            if ($quoted === null) return false;
            $params[$index] = ['string', $quoted];
        }
        return true;
    }
    if (in_array($method, ['d.multicall', 'd.multicall2', 't.multicall', 'f.multicall', 'p.multicall'], true)) {
        if (count($params) < 3) return false;
        foreach ($params as $index => $param) {
            if ($param[0] !== 'string') return false;
            if ($index < 2) continue;
            // These wrappers execute command strings: only argument-free fixed getters qualify.
            if (substr($param[1], -1) !== '=' || !pmssRutorrentRpcGetter(substr($param[1], 0, -1))) return false;
        }
        return true;
    }
    if (!pmssRutorrentRpcGetter($method)) return false;
    foreach ($params as $param) {
        if (!in_array($param[0], ['string', 'int', 'i4', 'i8'], true)) return false;
    }
    return true;
}
