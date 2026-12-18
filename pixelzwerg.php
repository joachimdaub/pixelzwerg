<?php
/**
 * Plugin Name: Pixelzwerg – Image Optimization
 * Plugin URI: https://github.com/joachimdaub/pixelzwerg
 * Description: Optimize images locally with WebP and AVIF. Pixelzwerg sends no data to external services, shows no ads and includes every feature for free. No paid Pro tier.
 * Version: 1.7.0
 * Author: Joachim Daub
 * Author URI: https://github.com/joachimdaub
 * Requires PHP: 8.1
 * Requires at least: 6.5
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * Text Domain: pixelzwerg
 * Domain Path: /languages
 * Update URI: https://github.com/joachimdaub/pixelzwerg
 */
namespace Pixelzwerg;

defined('ABSPATH') || exit;

const OPTION = 'pixelzwerg_settings';
const META = '_pixelzwerg_variants';
const RESULT = '_pixelzwerg_result';
const CLEANUP = 'pixelzwerg_cleanup';
const JOB = 'pixelzwerg_convert';
const DEFAULTS = [
    'webp' => true, 'avif' => false, 'webp_quality' => 82, 'avif_quality' => 60,
    'saving' => 5, 'auto' => false, 'serve' => false, 'backgrounds' => false,
    'jpeg' => false, 'jpeg_quality' => 85,
];

add_action('init', static function () {
    load_plugin_textdomain('pixelzwerg', false, dirname(plugin_basename(__FILE__)) . '/languages');
});

function settings(): array {
    return array_replace(DEFAULTS, (array) get_option(OPTION, []));
}

require_once __DIR__ . '/images.php';
require_once __DIR__ . '/background.php';
require_once __DIR__ . '/delivery.php';
require_once __DIR__ . '/css-images.php';
if (is_admin()) {
    require_once __DIR__ . '/admin.php';
}

// Only affect JPEGs that WordPress itself is already re-encoding.
add_filter('wp_editor_set_quality', static function ($quality, $mime) {
    if ($mime === 'image/jpeg' && settings()['jpeg']) {
        return settings()['jpeg_quality'];
    }
    return $quality;
}, 20, 2);

add_filter('wp_generate_attachment_metadata', static function ($metadata, $id) {
    if (settings()['auto'] && in_array(get_post_mime_type($id), ['image/jpeg', 'image/png'], true)) {
        $args = [(int) $id, 0];
        if (!wp_next_scheduled(JOB, $args)) {
            wp_schedule_single_event(time() + 10, JOB, $args);
        }
    }
    return $metadata;
}, 20, 2);

add_action(JOB, static function ($id, $offset) {
    if (!settings()['auto'] || get_post_type($id) !== 'attachment') {
        return;
    }
    $batch = process_images((int) $id, (int) $offset, true);
    if ($batch['next']) {
        wp_schedule_single_event(time() + 10, JOB, [(int) $id, $batch['next']]);
    }
}, 10, 2);

register_deactivation_hook(__FILE__, static function () {
    wp_unschedule_hook(JOB);
    wp_unschedule_hook(BULK_HOOK);
    bulk_control('pause');
});

add_action('delete_attachment', __NAMESPACE__ . '\remove_variants');
add_filter('the_content', __NAMESPACE__ . '\pictures', 99);
add_filter('post_thumbnail_html', static function ($html, $post, $id) {
    return pictures($html, (int) $id);
}, 99, 3);
add_filter('do_shortcode_tag', static function ($html, $tag) {
    // Limit this to gallery shortcodes. Other plugins can register their own.
    $tags = apply_filters('pixelzwerg_gallery_shortcodes', ['gallery', 'av_horizontal_gallery']);
    return in_array($tag, $tags, true) ? pictures($html) : $html;
}, 99, 2);
