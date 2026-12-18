<?php
namespace Pixelzwerg;

defined('ABSPATH') || exit;

add_action('admin_menu', static function () {
    $screen = add_media_page('Pixelzwerg', 'Pixelzwerg', 'manage_options', 'pixelzwerg', __NAMESPACE__ . '\page');
    add_action('load-' . $screen, static function () {
        wp_enqueue_media();
        wp_enqueue_script('pixelzwerg', plugins_url('admin.js', __FILE__), ['media-editor', 'wp-i18n'], '1.7.0', true);
        wp_set_script_translations('pixelzwerg', 'pixelzwerg', __DIR__ . '/languages');
        wp_enqueue_style('pixelzwerg', plugins_url('admin.css', __FILE__), [], '1.7.0');
    });
});

add_filter('manage_media_columns', static function ($columns) {
    $columns['pixelzwerg'] = 'Pixelzwerg';
    return $columns;
});

add_action('manage_media_custom_column', static function ($column, $id) {
    if ($column !== 'pixelzwerg') {
        return;
    }
    if (!in_array(get_post_mime_type($id), ['image/jpeg', 'image/png'], true)) {
        echo '–';
        return;
    }
    $result = get_post_meta($id, RESULT, true);
    if (is_array($result) && empty($result['complete'])) {
        echo esc_html__('Incomplete', 'pixelzwerg');
        return;
    }
    $optimized = $result === '' ? (bool) get_post_meta($id, META, true) : !empty($result['ready']);
    $errors = get_post_meta($id, '_pixelzwerg_errors', true);
    if ($optimized) {
        echo $errors ? esc_html__('Optimized with errors', 'pixelzwerg') : esc_html__('Optimized', 'pixelzwerg');
    } elseif ($errors) {
        echo esc_html__('Error', 'pixelzwerg');
    } else {
        echo $result === '' ? esc_html__('Not checked', 'pixelzwerg') : esc_html__('Skipped', 'pixelzwerg');
    }
    $sizes = variant_storage((array) get_post_meta($id, META, true));
    if (!isset($result['files']) && !array_sum($sizes)) {
        return;
    }
    echo '<details><summary>' . esc_html__('Details', 'pixelzwerg') . '</summary>';
    if (isset($result['files'])) {
        echo esc_html__('Files with a smaller copy', 'pixelzwerg') . ' ' . (int) $result['ready'] . '/' . (int) $result['files'] . '<br>';
        echo esc_html__('Potential transfer savings', 'pixelzwerg') . ' ' . esc_html(size_format($result['saved'], 1)) . '<br>';
    }
    foreach (['webp_bytes' => 'WebP', 'avif_bytes' => 'AVIF'] as $key => $label) {
        if ($sizes[$key]) {
            echo esc_html($label . ' ' . size_format($sizes[$key], 1)) . '<br>';
        }
    }
    echo '</details>';
}, 10, 2);

function require_admin_post(): void {
    if (sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
        wp_send_json_error(__('POST required', 'pixelzwerg'), 405);
    }
    if (!current_user_can('manage_options')) {
        wp_send_json_error(__('Access denied', 'pixelzwerg'), 403);
    }
}

add_action('wp_ajax_pixelzwerg_cleanup', static function () {
    require_admin_post();
    check_ajax_referer(CLEANUP);
    $cfg = settings();
    if ($cfg['auto'] || $cfg['serve'] || $cfg['backgrounds']) {
        wp_send_json_error(__('Disable automatic processing and both delivery options, save and clear caches first.', 'pixelzwerg'));
    }
    $state = get_option(BULK_STATE, []);
    if (in_array($state['status'] ?? '', ['running', 'paused'], true)) {
        wp_send_json_error(__('Finish the background job or pause and discard it first.', 'pixelzwerg'));
    }
    global $wpdb;
    $cursor = absint($_POST['cursor'] ?? 0);
    set_transient(CLEANUP, true, 60);
    $ids = $wpdb->get_col($wpdb->prepare(
        "SELECT DISTINCT p.ID FROM $wpdb->posts p JOIN $wpdb->postmeta m ON p.ID = m.post_id
         WHERE p.post_type = 'attachment' AND p.ID > %d AND m.meta_key IN (%s, %s, %s)
         ORDER BY p.ID LIMIT 10", $cursor, META, RESULT, '_pixelzwerg_errors'
    ));
    if ($wpdb->last_error) {
        wp_send_json_error(__('Could not read the Media Library.', 'pixelzwerg'));
    }
    $deleted = 0;
    $errors = [];
    foreach ($ids as $id) {
        $result = remove_variants((int) $id);
        $deleted += $result['deleted'];
        array_push($errors, ...$result['errors']);
        $cursor = (int) $id;
    }
    if (!$ids) {
        if (($state['status'] ?? '') === 'done') {
            delete_option(BULK_STATE);
        }
        delete_transient(CLEANUP);
    }
    wp_send_json_success(['cursor' => $cursor, 'deleted' => $deleted, 'errors' => $errors, 'done' => !$ids]);
});

add_action('admin_init', static function () {
    register_setting(OPTION, OPTION, [
        'default' => DEFAULTS,
        'sanitize_callback' => static function ($input) {
            $out = [];
            foreach (DEFAULTS as $key => $default) {
                if (is_bool($default)) {
                    $out[$key] = !empty($input[$key]);
                } else {
                    $value = (int) ($input[$key] ?? $default);
                    $out[$key] = $key === 'saving' ? max(0, min(90, $value)) : max(1, min(100, $value));
                }
            }
            if (!$out['auto']) {
                wp_unschedule_hook(JOB);
            }
            return $out;
        },
    ]);
});

add_action('wp_ajax_pixelzwerg_background', static function () {
    require_admin_post();
    check_ajax_referer('pixelzwerg_batch');
    $command = sanitize_key(wp_unslash($_POST['command'] ?? 'status'));
    if (in_array($command, ['start', 'pause', 'resume', 'cancel'], true)) {
        $error = bulk_control($command);
        if ($error) {
            wp_send_json_error($error);
        }
    }
    $state = get_option(BULK_STATE, []);
    $state['scheduled'] = (bool) wp_next_scheduled(BULK_HOOK);
    $state['date'] = empty($state['updated']) ? '' : wp_date(get_option('date_format') . ' ' . get_option('time_format'), $state['updated']);
    wp_send_json_success($state);
});

add_action('wp_ajax_pixelzwerg_batch', static function () {
    require_admin_post();
    check_ajax_referer('pixelzwerg_batch');
    global $wpdb;
    $cursor = absint($_POST['cursor'] ?? 0);
    $offset = absint($_POST['offset'] ?? 0);
    $write = sanitize_key(wp_unslash($_POST['mode'] ?? '')) === 'convert';
    if ($write && (get_option(BULK_STATE, [])['status'] ?? '') === 'running') {
        wp_send_json_error(__('Pause the background job first.', 'pixelzwerg'));
    }
    if ($write && !(settings()['webp'] && supported('webp')) && !(settings()['avif'] && supported('avif'))) {
        wp_send_json_error(__('Select an available format and save your settings first.', 'pixelzwerg'));
    }
    $single = absint($_POST['single'] ?? 0);
    $ids = $wpdb->get_col($wpdb->prepare(
        "SELECT ID FROM $wpdb->posts WHERE ID > %d AND (%d = 0 OR ID = %d) AND post_type='attachment'
        AND post_status='inherit' AND post_mime_type IN ('image/jpeg','image/png') ORDER BY ID LIMIT %d",
        $cursor, $single, $single, $write ? 1 : 20
    ));
    if ($wpdb->last_error) {
        wp_send_json_error(__('Could not read the Media Library.', 'pixelzwerg'));
    }
    if (!$ids) {
        wp_send_json_success(['done' => true]);
    }
    $result = ['errors' => [], 'urls' => [], 'completed' => 0];
    foreach ($ids as $id) {
        $batch = process_images((int) $id, $offset, $write, $single > 0);
        foreach ($batch as $key => $value) {
            if (is_array($value)) {
                $result[$key] = array_merge($result[$key], $value);
            } else {
                $result[$key] = ($result[$key] ?? 0) + $value;
            }
        }
        if (!$batch['next']) {
            $result['completed']++;
        }
    }
    $result['cursor'] = $result['next'] ? $id - 1 : $id;
    wp_send_json_success($result);
});

function page(): void {
    global $wpdb;
    $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM $wpdb->posts WHERE post_type='attachment'
        AND post_status='inherit' AND post_mime_type IN ('image/jpeg','image/png')");
    $cfg = settings();
    $error_ids = get_posts(['post_type' => 'attachment', 'post_status' => 'inherit', 'numberposts' => 10,
        'fields' => 'ids', 'meta_key' => '_pixelzwerg_errors', 'orderby' => 'ID']);
    $check = static function ($key, $text) use ($cfg) {
        printf('<label><input type="checkbox" name="%s[%s]" value="1" %s> %s</label>',
            esc_attr(OPTION), esc_attr($key), checked($cfg[$key], true, false), esc_html($text));
    };
    $number = static function ($key, $text) use ($cfg) {
        printf('<label>%s <input class="small-text" type="number" min="%d" max="%d" name="%s[%s]" value="%d"> %%</label>',
            esc_html($text), $key === 'saving' ? 0 : 1, $key === 'saving' ? 90 : 100, esc_attr(OPTION), esc_attr($key), (int) $cfg[$key]);
    };
    ?>
    <div class="wrap" id="pixelzwerg">
        <h1>
            <img src="<?php echo esc_url(plugins_url('assets/pixelzwerg.png', __FILE__)); ?>" width="48" height="48" alt="">
            Pixelzwerg
            <small><?php echo esc_html(number_format_i18n($count)); ?> <?php esc_html_e('JPEG and PNG images', 'pixelzwerg'); ?></small>
        </h1>
        <?php settings_errors(); ?>
        <div class="pz-grid">
            <section>
                <h2><?php esc_html_e('Media Library', 'pixelzwerg'); ?></h2>
                <p><?php esc_html_e('Scan to check your library without creating files. Test one image to create and preview its variants.', 'pixelzwerg'); ?></p>
                <div class="pz-buttons">
                    <button class="button button-primary" id="pz-scan"><?php esc_html_e('Scan library', 'pixelzwerg'); ?></button>
                    <button class="button" id="pz-single"><?php esc_html_e('Test one image', 'pixelzwerg'); ?></button>
                    <button class="button" id="pz-write" aria-describedby="pz-tab-hint"><?php esc_html_e('Optimize entire library', 'pixelzwerg'); ?></button>
                    <button class="button" id="pz-stop" disabled><?php esc_html_e('Pause', 'pixelzwerg'); ?></button>
                </div>
                <p class="description" id="pz-tab-hint"><?php esc_html_e('Save settings before starting. Keep this tab open during processing.', 'pixelzwerg'); ?></p>
                <progress id="pz-progress" value="0" max="<?php echo esc_attr(max(1, $count)); ?>"
                    data-count="<?php echo esc_attr($count); ?>" data-nonce="<?php echo esc_attr(wp_create_nonce('pixelzwerg_batch')); ?>"
                    aria-label="<?php esc_attr_e('Processed items', 'pixelzwerg'); ?>"></progress>
                <p id="pz-status" role="status"></p>
                <dl class="pz-stats">
                    <?php foreach ([
                        'saved' => __('Potential transfer savings', 'pixelzwerg'),
                        'bytes' => __('Source size', 'pixelzwerg'),
                        'webp_bytes' => __('Registered WebP storage', 'pixelzwerg'),
                        'avif_bytes' => __('Registered AVIF storage', 'pixelzwerg'),
                        'files' => __('Image files incl. thumbnails', 'pixelzwerg'),
                        'ready' => __('With a smaller copy', 'pixelzwerg'),
                        'created' => __('New variants', 'pixelzwerg'),
                        'skipped' => __('Skipped variants', 'pixelzwerg'),
                    ] as $key => $label) : ?>
                        <div><dt><?php echo esc_html($label); ?></dt><dd id="pz-<?php echo esc_attr($key); ?>">–</dd></div>
                    <?php endforeach; ?>
                </dl>
                <p class="description"><?php esc_html_e('Savings compare each file with its smallest eligible copy. Storage includes registered copies from earlier quality settings.', 'pixelzwerg'); ?></p>
                <p id="pz-check" role="status"></p>
                <ul id="pz-errors"></ul>
            </section>
            <section class="pz-background">
                <h2><?php esc_html_e('Background optimization', 'pixelzwerg'); ?></h2>
                <p><?php esc_html_e('WP-Cron uses the settings saved at the start of the job. You can close this tab.', 'pixelzwerg'); ?></p>
                <progress id="pz-bg-progress" max="1" value="0" aria-label="<?php esc_attr_e('Background processing', 'pixelzwerg'); ?>"></progress>
                <p id="pz-bg-status" role="status"><?php esc_html_e('Loading status…', 'pixelzwerg'); ?></p>
                <p id="pz-bg-details"></p>
                <p id="pz-bg-notice" role="alert"></p>
                <div class="pz-buttons">
                    <button type="button" class="button button-primary" id="pz-bg-action" disabled><?php esc_html_e('Start', 'pixelzwerg'); ?></button>
                    <button type="button" class="button" id="pz-bg-cancel" hidden><?php esc_html_e('Discard job', 'pixelzwerg'); ?></button>
                    <button type="button" class="button" id="pz-bg-refresh"><?php esc_html_e('Refresh', 'pixelzwerg'); ?></button>
                </div>
                <?php if ($error_ids) : ?>
                    <details><summary><?php esc_html_e('Recent conversion errors', 'pixelzwerg'); ?></summary>
                    <?php foreach ($error_ids as $id) : ?>
                        <p><?php echo esc_html(implode(' · ', (array) get_post_meta($id, '_pixelzwerg_errors', true))); ?></p>
                    <?php endforeach; ?>
                    </details>
                <?php endif; ?>
            </section>
            <form method="post" action="options.php">
                <?php settings_fields(OPTION); ?>
                <h2><?php esc_html_e('Formats and quality', 'pixelzwerg'); ?></h2>
                <?php foreach (['webp' => 'WebP', 'avif' => 'AVIF'] as $format => $label) : ?>
                    <div class="pz-options">
                        <?php $check($format, $label); $number($format . '_quality', __('Quality', 'pixelzwerg')); ?>
                    </div>
                    <p class="description"><?php echo supported($format) ? esc_html(__('Write test passed', 'pixelzwerg') . ' · ' . str_replace('WP_Image_Editor_', '', encoder($format))) : esc_html__('No encoder available', 'pixelzwerg'); ?></p>
                <?php endforeach; ?>
                <div class="pz-options"><?php $number('saving', __('Minimum savings', 'pixelzwerg')); ?></div>
                <h2><?php esc_html_e('Automation and delivery', 'pixelzwerg'); ?></h2>
                <p><?php $check('auto', __('Process new uploads with WP-Cron', 'pixelzwerg')); ?></p>
                <p><?php $check('serve', __('Serve variants using <picture>', 'pixelzwerg')); ?></p>
                <p><?php $check('backgrounds', __('Optimize backgrounds with image-set()', 'pixelzwerg')); ?></p>
                <p class="description"><?php esc_html_e('Applies to local images in inline styles and supported style blocks.', 'pixelzwerg'); ?></p>
                <p class="description"><?php esc_html_e('Test delivery first. Clear page and CDN caches after changes.', 'pixelzwerg'); ?></p>
                <div class="pz-options"><?php $check('jpeg', __('Set quality for new JPEG sizes', 'pixelzwerg')); $number('jpeg_quality', __('Quality', 'pixelzwerg')); ?></div>
                <?php submit_button(__('Save settings', 'pixelzwerg')); ?>
            </form>
            <details class="pz-maintenance">
                <summary><?php esc_html_e('Remove variants', 'pixelzwerg'); ?></summary>
                <p><?php esc_html_e('Disable automatic processing and both delivery options, save your settings and clear page and CDN caches first.', 'pixelzwerg'); ?></p>
                <p><?php esc_html_e('Cleanup removes all registered Pixelzwerg variants and resets their status. Originals and WordPress thumbnails are preserved.', 'pixelzwerg'); ?></p>
                <button type="button" class="button" id="pz-cleanup" data-nonce="<?php echo esc_attr(wp_create_nonce(CLEANUP)); ?>"><?php esc_html_e('Delete all Pixelzwerg variants', 'pixelzwerg'); ?></button>
                <p id="pz-cleanup-status" role="status"></p>
                <ul id="pz-cleanup-errors"></ul>
            </details>
        </div>
    </div>
    <?php
}
