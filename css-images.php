<?php
namespace Pixelzwerg;

defined('ABSPATH') || exit;

// Wait for Autoptimize to finish replacing inline URLs with lazySizes placeholders.
add_action('template_redirect', static function () {
    if (!settings()['backgrounds'] || is_admin() || is_feed() || is_embed() || wp_doing_ajax()
        || wp_is_json_request() || is_customize_preview()) {
        return;
    }
    if (in_array('autoptimizeMain::end_buffering', ob_list_handlers(), true)) {
        add_filter('autoptimize_html_after_minify', static fn($html) => css_images($html, true), 30);
        add_action('wp_head', __NAMESPACE__ . '\lazy_background_listener', 1);
    } elseif (function_exists('wp_start_template_enhancement_output_buffer')) {
        add_filter('wp_template_enhancement_output_buffer', __NAMESPACE__ . '\css_images', 30, 1);
    } else {
        add_filter('the_content', __NAMESPACE__ . '\css_images', 100, 1);
        add_filter('do_shortcode_tag', __NAMESPACE__ . '\css_images', 100, 1);
    }
}, PHP_INT_MAX);

function lazy_background_listener(): void {
    // Capture before lazySizes starts its own Image request for the original.
    wp_print_inline_script_tag(<<<'JS'
window.addEventListener('lazybeforeunveil',function(event){
    var el=event.target, value=el.getAttribute && el.getAttribute('data-pixelzwerg-bg');
    if(!value || !el.hasAttribute('data-bg') || event.defaultPrevented ||
       !window.CSS || !CSS.supports('background-image',value)) return;
    var current=el.style.backgroundImage;
    var changed=current.replace(/^url\(["']?data:image\/svg\+xml[^)]*\)/i,function(){return value;});
    if(current===changed || !CSS.supports('background-image',changed)) return;
    el.style.setProperty('background-image',changed,el.style.getPropertyPriority('background-image'));
    el.removeAttribute('data-bg');
    el.removeAttribute('data-pixelzwerg-bg');
},true);
JS, ['id' => 'pixelzwerg-lazy-bg', 'data-noptimize' => '1']);
}

// Accept simple local image URLs only. Signed URLs, data URIs and CSS escapes stay untouched.
const CSS_URL = '~\burl\(\s*(["\']?)([^\s"\'()\\\\<>?#;,]+?\.(?:jpe?g|png))\1\s*\)~i';

// Themes can use the same verified variants for a background defined in a stylesheet.
function background_image_set(string $url): string {
    if (!settings()['backgrounds'] || !preg_match('~\.(?:jpe?g|png)$~iD', $url)) {
        return '';
    }
    return css_sources([$url])[$url] ?? '';
}

function css_sources(array $urls, array &$preferred = []): array {
    global $wpdb;
    $base = trailingslashit(wp_get_upload_dir()['baseurl']);
    $prefix = wp_parse_url($base, PHP_URL_PATH);
    $lookup = [];
    foreach (array_unique($urls) as $url) {
        if (!preg_match('~^(?:https?://|/)[\pL\pN._%:/+-]+$~uD', $url)) {
            continue;
        }
        $absolute = $prefix && str_starts_with($url, $prefix) ? $base . substr($url, strlen($prefix)) : $url;
        if (!str_starts_with($absolute, $base)) {
            continue;
        }
        $relative = rawurldecode(substr($absolute, strlen($base)));
        if (str_contains($relative, '..') || str_contains($relative, '\\') || str_contains($relative, "\0")) {
            continue;
        }
        $lookup[$relative][$url] = $absolute;
        if (preg_match('~^(.+)-\d+x\d+(\.(?:jpe?g|png))$~iD', $relative, $m)) {
            foreach (['', '-scaled', '-rotated'] as $suffix) {
                $lookup[$m[1] . $suffix . $m[2]][$url] = $absolute;
            }
        }
    }
    $sets = [];
    $cfg = settings();
    // Batch the metadata query instead of searching the library for each tile.
    foreach (array_chunk(array_keys($lookup), 200) as $paths) {
        $placeholders = implode(',', array_fill(0, count($paths), '%s'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT post_id, meta_value FROM $wpdb->postmeta
             WHERE meta_key='_wp_attached_file' AND meta_value IN ($placeholders)", $paths
        ));
        if (!$rows) {
            continue;
        }
        $ids = array_column($rows, 'post_id');
        _prime_post_caches($ids, false, false);
        update_meta_cache('post', $ids);
        foreach ($rows as $row) {
            $id = (int) $row->post_id;
            $registry = get_post_meta($id, META, true);
            if (!$registry || !is_array($registry)) {
                continue;
            }
            $files = sources($id);
            foreach ($lookup[$row->meta_value] ?? [] as $url => $absolute) {
                $options = [];
                foreach (['avif', 'webp'] as $format) {
                    if ($cfg[$format]) {
                        $src = source_set([[$absolute, '']], $id, $files, $registry, $format, $cfg);
                        if ($src !== '') {
                            if (!$options) {
                                $preferred[$url] = [$src, 'image/' . $format];
                            }
                            $options[] = 'url("' . $src . '") type("image/' . $format . '")';
                        }
                    }
                }
                if ($options) {
                    $options[] = 'url("' . $url . '") type("image/' . (preg_match('/\.png$/i', $url) ? 'png' : 'jpeg') . '")';
                    $sets[$url] = 'image-set(' . implode(', ', $options) . ')';
                }
            }
        }
    }
    return $sets;
}

function css_declarations(string $css, array $sets, array &$used = []): string {
    // Preserve strings and comments, including semicolons and braces inside them.
    $parts = preg_split(<<<'REGEX'
~(?:/\*.*?\*/|"(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*')(*SKIP)(*F)|([;{}])~s
REGEX, $css, -1, PREG_SPLIT_DELIM_CAPTURE);
    if (!$parts) {
        return $css;
    }
    foreach ($parts as $index => $declaration) {
        if (!preg_match('/^\s*background(?:-image)?\s*:/i', $declaration)
            || stripos($declaration, 'image-set(') !== false || str_contains($declaration, '/*')
            || str_contains($declaration, '\\') || stripos($declaration, 'data:') !== false
            || (($parts[$index + 1] ?? '') === ';' && stripos($parts[$index + 2] ?? '', 'image-set(') !== false)) {
            continue;
        }
        $matches = [];
        $new = preg_replace_callback(CSS_URL, static function ($match) use ($sets, &$matches) {
            $url = $match[2];
            if (!isset($sets[$url])) {
                return $match[0];
            }
            $matches[$url] = true;
            return $sets[$url];
        }, $declaration);
        if ($new !== null && $new !== $declaration) {
            $used += $matches;
            // Keep a complete fallback declaration, including gradients, position and !important.
            $parts[$index] .= ';' . $new;
        }
    }
    return implode('', $parts);
}

// Only rewrite simple hints for backgrounds that actually received image-set().
// A single typed preload lets browsers without that codec skip the hint.
function background_preloads(string $html, array $variants): string {
    if (!$variants || stripos($html, 'preload') === false) {
        return $html;
    }
    $base = wp_parse_url(home_url('/'));
    if (!isset($base['scheme'], $base['host'])) {
        return $html;
    }
    $origin = $base['scheme'] . '://' . $base['host'] . (isset($base['port']) ? ':' . $base['port'] : '');
    $lookup = [];
    foreach ($variants as $url => $variant) {
        $lookup[str_starts_with($url, '/') ? $origin . $url : $url] = $variant;
    }
    $tags = new \WP_HTML_Tag_Processor($html);
    $prioritized = false;
    while ($tags->next_tag()) {
        if ($tags->get_tag() === 'BODY') {
            break;
        }
        if ($tags->get_tag() !== 'LINK'
            || strtolower(trim((string) $tags->get_attribute('rel'))) !== 'preload'
            || strtolower((string) $tags->get_attribute('as')) !== 'image'
            || $tags->get_attribute('data-pixelzwerg-ignore') !== null
            || $tags->get_attribute('imagesrcset') !== null || $tags->get_attribute('imagesizes') !== null
            || $tags->get_attribute('crossorigin') !== null || $tags->get_attribute('integrity') !== null
            || $tags->get_attribute('onload') !== null) {
            continue;
        }
        $href = (string) $tags->get_attribute('href');
        $url = str_starts_with($href, '/') ? $origin . $href : $href;
        if (!isset($lookup[$url])) {
            continue;
        }
        [$src, $type] = $lookup[$url];
        $tags->set_attribute('href', $src);
        $tags->set_attribute('type', $type);
        $priority = strtolower((string) $tags->get_attribute('fetchpriority'));
        if (!$prioritized && $priority === '') {
            $tags->set_attribute('fetchpriority', 'high');
            $priority = 'high';
        }
        $prioritized = $prioritized || $priority === 'high';
    }
    return $tags->get_updated_html();
}

function css_images($html, bool $autoptimize = false) {
    if (!is_string($html) || stripos($html, 'background') === false || !settings()['backgrounds']) {
        return $html;
    }
    $tags = new \WP_HTML_Tag_Processor($html);
    $urls = [];
    $targets = [];
    $index = 0;
    while ($tags->next_tag()) {
        $index++;
        if ($tags->get_attribute('data-pixelzwerg-ignore') !== null) {
            continue;
        }
        $lazy = $tags->get_attribute('data-bg');
        $block = $tags->get_tag() === 'STYLE';
        if ($block && (!method_exists($tags, 'set_modifiable_text') || $tags->get_attribute('nonce') !== null)) {
            continue;
        }
        $css = $block ? $tags->get_modifiable_text() : $tags->get_attribute('style');
        if (!is_string($css) || stripos($css, 'background') === false) {
            continue;
        }
        if ($lazy !== null) {
            if ($autoptimize && is_string($lazy) && $tags->has_class('lazyload')
                && str_contains($css, 'data:image/svg+xml') && preg_match('~\.(jpe?g|png)$~iD', $lazy)) {
                $urls[] = $lazy;
                $targets[$index] = ['lazy', $lazy];
            }
        } elseif (preg_match_all(CSS_URL, $css, $matches)) {
            array_push($urls, ...$matches[2]);
            $targets[$index] = [$block ? 'block' : 'inline', $css];
        }
    }
    $preferred = [];
    if (!$urls || !($sets = css_sources($urls, $preferred))) {
        return $html;
    }
    $used = [];
    $tags = new \WP_HTML_Tag_Processor($html);
    $index = 0;
    while ($tags->next_tag()) {
        $index++;
        if (!isset($targets[$index])) {
            continue;
        }
        [$type, $value] = $targets[$index];
        if ($type === 'lazy') {
            if (isset($sets[$value])) {
                $tags->set_attribute('data-pixelzwerg-bg', $sets[$value]);
            }
            continue;
        }
        $matches = [];
        $changed = css_declarations($value, $sets, $matches);
        if ($changed !== $value) {
            if ($type === 'block') {
                if (!$tags->set_modifiable_text($changed)) {
                    continue;
                }
            } else {
                $tags->set_attribute('style', $changed);
            }
            $used += $matches;
        }
    }
    return background_preloads($tags->get_updated_html(), array_intersect_key($preferred, $used));
}
