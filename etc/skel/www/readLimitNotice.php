<?php
/**
 * Customer read-limit row and notice (ADR 0232).
 *
 * Reads only ~/.readLimit, which pairs the latest applied limit with the previous sample.
 * A missing, malformed or stale file shows nothing.
 *
 * @license GPL-3.0-only
 */
if (!function_exists('pmssReadLimitStatusRead')) {
    /** @return array{limit:int,held:bool,updated:int,sample?:array,budget?:bool}|null */
    function pmssReadLimitStatusRead($path = '../.readLimit', $now = null)
    {
        $now = $now === null ? time() : (int) $now;
        if (!is_file($path) || is_link($path) || @filesize($path) > 4096) return null;
        $raw = @file_get_contents($path, false, null, 0, 4097);
        if (!is_string($raw) || strlen($raw) > 4096) return null;
        $data = json_decode($raw, true);
        if (!is_array($data) || !is_int($data['read_limit'] ?? null) || !is_bool($data['held'] ?? null)
            || !is_int($data['updated'] ?? null) || $data['read_limit'] <= 0) return null;
        // The cycle runs every five minutes; a status three cycles old is no longer the current limit.
        if ($data['updated'] > $now + 60 || $data['updated'] < $now - 900) return null;
        $status = array('limit' => $data['read_limit'], 'held' => $data['held'], 'updated' => $data['updated']);
        // Older hosts omit the sample. Bad optional data must never hide the applied cap.
        $sample = $data['sample'] ?? null;
        $rate = $sample['rate'] ?? null;
        if (is_int($sample['limit'] ?? null) && $sample['limit'] > 0 && is_bool($sample['held'] ?? null)
            && is_int($sample['seconds'] ?? null) && $sample['seconds'] >= 60 && $sample['seconds'] <= 900
            && (is_float($rate) || is_int($rate)) && $rate >= 0 && $rate <= PHP_INT_MAX / $sample['seconds']) {
            $status['sample'] = $sample;
        }
        if (($data['reason'] ?? null) === 'monthly-budget') $status['budget'] = true;
        return $status;
    }
}

if (!function_exists('pmssReadLimitHtmlBuild')) {
    /** The current limit as a neutral row; a held account also gets the reason its reads wait. */
    function pmssReadLimitHtmlBuild($status)
    {
        if (!is_array($status)) return '';
        $limit = htmlspecialchars(number_format((int) $status['limit']), ENT_QUOTES, 'UTF-8');
        if (!empty($status['budget'])) {
            return '<div class="pmss-raid-notice pmss-storage-status-neutral pmss-read-limit"><strong>Disk read limit</strong>'
                .'<p>Your account is over its monthly disk I/O budget, so it can make up to '.$limit.' disk reads per second.</p>'
                .'<p>The limit stays at least 3 days and is lifted once your last 7 days of disk use, scaled to 30 days, is back within the budget. Writes are not limited.</p></div>';
        }
        $text = '<strong>Disk read limit</strong>'
            .'<p>While the shared disk is busy, your account can make up to '.$limit.' small disk reads per second.</p>'
            .'<p>This limit follows how busy the shared disk is and is recalculated every few minutes.</p>';
        if (!empty($status['sample']['held']) && $status['sample']['limit'] < $status['limit']) {
            $text .= '<p>Read demand was high relative to your previous limit of '
                .number_format($status['sample']['limit']).' per second. Your limit has since increased.</p>';
        } elseif ($status['held']) {
            $text .= '<p>Read demand was high during the last interval. '
                .'Downloads and file access can feel slower until the disk is less busy or your reading slows.</p>';
        }
        return '<div class="pmss-raid-notice pmss-storage-status-neutral pmss-read-limit">'.$text.'</div>';
    }
}
