<?php
namespace Pixelzwerg;

defined('ABSPATH') || exit;

const BULK_STATE = 'pixelzwerg_bulk_state';
const BULK_HOOK = 'pixelzwerg_bulk_tick';

add_filter('cron_schedules', static function ($schedules) {
    $schedules['pixelzwerg_minute'] = ['interval' => 60, 'display' => __('Pixelzwerg · Every minute', 'pixelzwerg')];
    return $schedules;
});
add_action(BULK_HOOK, static function () {
    bulk_control('tick');
});

function bulk_save(array $state): void {
    $state['updated'] = time();
    update_option(BULK_STATE, $state, false);
    if ($state['status'] !== 'running') {
        wp_unschedule_hook(BULK_HOOK);
    }
}

// One worker per site. The database releases its advisory lock even after a PHP timeout.
function bulk_control(string $command): string {
    global $wpdb;
    $key = 'pixelzwerg_' . md5(DB_NAME . ':' . $wpdb->prefix);
    $wait = $command === 'tick' ? 0 : 15;
    if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $key, $wait)) !== 1) {
        return __('Could not lock the job. Try again later.', 'pixelzwerg');
    }
    try {
        wp_cache_delete(BULK_STATE, 'options');
        $state = get_option(BULK_STATE, []);
        $running = ($state['status'] ?? '') === 'running';
        if ($command === 'tick') {
            if ($running) {
                bulk_tick($state);
            } else {
                wp_unschedule_hook(BULK_HOOK);
            }
        } elseif ($command === 'pause' && $running) {
            $state['status'] = 'paused';
            bulk_save($state);
        } elseif ($command === 'cancel' && ($state['status'] ?? '') === 'paused') {
            wp_unschedule_hook(BULK_HOOK);
            delete_option(BULK_STATE);
        } elseif ($command === 'start' || $command === 'resume') {
            if (get_transient(CLEANUP)) {
                return __('Cleanup in progress. Try again later.', 'pixelzwerg');
            }
            if ($running || ($command === 'resume') !== (($state['status'] ?? '') === 'paused')) {
                return __('Status changed. Please refresh.', 'pixelzwerg');
            }
            if ($command === 'start') {
                $row = $wpdb->get_row("SELECT COUNT(*) AS total, MAX(ID) AS last_id FROM $wpdb->posts
                    WHERE post_type='attachment' AND post_status='inherit' AND post_mime_type IN ('image/jpeg','image/png')");
                if (!$row || !$row->total) {
                    return __('No JPEG or PNG images found.', 'pixelzwerg');
                }
                $state = [
                    'config' => settings(), 'total' => (int) $row->total, 'last_id' => (int) $row->last_id,
                    'cursor' => 0, 'offset' => 0, 'completed' => 0, 'files' => 0, 'created' => 0,
                    'errors' => 0, 'saved' => 0, 'bytes' => 0, 'ready' => 0, 'skipped' => 0,
                ];
            }
            $cfg = $state['config'];
            if (!($cfg['webp'] && supported('webp')) && !($cfg['avif'] && supported('avif'))) {
                return __('No selected encoder is available.', 'pixelzwerg');
            }
            $state['status'] = 'running';
            $state['notice'] = '';
            $state['attempts'] = 0;
            if (!wp_next_scheduled(BULK_HOOK) && !wp_schedule_event(time(), 'pixelzwerg_minute', BULK_HOOK)) {
                return __('WP-Cron could not schedule the job.', 'pixelzwerg');
            }
            bulk_save($state);
        }
        return '';
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $key));
    }
}

function bulk_tick(array $state): void {
    global $wpdb;
    $until = microtime(true) + 10;
    do {
        $id = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT ID FROM $wpdb->posts WHERE ID > %d AND ID <= %d AND post_type='attachment'
             AND post_status='inherit' AND post_mime_type IN ('image/jpeg','image/png') ORDER BY ID LIMIT 1",
            $state['cursor'], $state['last_id']
        ));
        if (!$id) {
            $state['status'] = $wpdb->last_error ? 'paused' : 'done';
            $state['notice'] = $wpdb->last_error ? __('Error reading the Media Library.', 'pixelzwerg') : '';
            break;
        }
        if ($state['attempts'] >= 3) {
            $state['status'] = 'paused';
            $state['notice'] = "#$id – " . __('Repeated interruptions. Check the server log.', 'pixelzwerg');
            break;
        }
        // Persist the attempt before encoding. A terminated request retries this same slice.
        $state['attempts']++;
        bulk_save($state);
        // A partially processed attachment may have been deleted during a pause.
        $offset = $id === $state['cursor'] + 1 ? $state['offset'] : 0;
        $batch = process_images($id, $offset, true, false, $state['config']);
        $state['attempts'] = 0;
        $state['offset'] = $batch['next'];
        $state['cursor'] = $batch['next'] ? $id - 1 : $id;
        $state['completed'] += $batch['next'] ? 0 : 1;
        foreach (['files', 'created', 'saved', 'bytes', 'ready', 'skipped', 'webp_bytes', 'avif_bytes'] as $key) {
            $state[$key] = ($state[$key] ?? 0) + ($batch[$key] ?? 0);
        }
        $state['errors'] += count($batch['errors']);
        if ($batch['errors']) {
            $state['notice'] = end($batch['errors']);
        }
        $limit = wp_convert_hr_to_bytes(ini_get('memory_limit'));
    } while (microtime(true) < $until && ($limit <= 0 || memory_get_usage(true) < $limit * 0.6));
    bulk_save($state);
}
