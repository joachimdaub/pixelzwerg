<?php
namespace Pixelzwerg;

defined('ABSPATH') || exit;

// A responsive source must have a complete set. Never mix files from different media.
function source_set(array $candidates, int $id, array $files, array $registry, string $format, array $cfg): string {
    $uploads = wp_get_upload_dir();
    $base = trailingslashit($uploads['baseurl']);
    $set = [];
    foreach ($candidates as [$url, $descriptor]) {
        if (!str_starts_with($url, $base) || strpbrk($url, '?#') !== false) {
            return '';
        }
        $relative = rawurldecode(substr($url, strlen($base)));
        $file = $files[wp_basename($relative)] ?? '';
        if (!$file || wp_normalize_path($file) !== wp_normalize_path(trailingslashit(realpath($uploads['basedir'])) . $relative)
            || !is_readable($file) || !is_file($file)) {
            return '';
        }
        $name = variant_name($id, $file, $format, $cfg[$format . '_quality']);
        $path = dirname($file) . '/' . $name;
        if (empty($registry[$name]) || !is_file($path) || !is_readable($path) || is_link($path)
            || filesize($path) !== $registry[$name] || $registry[$name] * 100 > filesize($file) * (100 - $cfg['saving'])) {
            return '';
        }
        $set[] = substr($url, 0, strrpos($url, '/') + 1) . $name . $descriptor;
    }
    return implode(', ', $set);
}

function pictures($html, int $default_id = 0) {
    if (!is_string($html) || is_admin() || is_feed() || (defined('REST_REQUEST') && REST_REQUEST)
        || stripos($html, '<img') === false || !settings()['serve']) {
        return $html;
    }
    $cfg = settings();
    $parts = wp_html_split($html);
    if (!$parts) {
        return $html;
    }
    $skip = '';
    $media = [];
    foreach ($parts as $index => $tag) {
        if ($skip) {
            if (preg_match('~^</' . $skip . '\s*>~i', $tag)) {
                $skip = '';
            }
            continue;
        }
        if (preg_match('~^<(picture|script|style|textarea|template|noscript|svg|iframe)\b~i', $tag, $match)) {
            $skip = $match[1];
            continue;
        }
        if (!preg_match('~^<img\s~i', $tag)) {
            continue;
        }
        $img = new \WP_HTML_Tag_Processor($tag);
        if (!$img->next_tag('IMG') || $img->get_attribute('data-src') !== null
            || $img->get_attribute('data-srcset') !== null || $img->get_attribute('data-pixelzwerg-ignore') !== null) {
            continue;
        }
        $id = preg_match('/\bwp-image-(\d+)\b/', (string) $img->get_attribute('class'), $m) ? (int) $m[1] : $default_id;
        if (!$id) {
            continue;
        }
        if (!isset($media[$id])) {
            $registry = get_post_meta($id, META, true);
            $media[$id] = is_array($registry) && $registry ? [sources($id), $registry] : [];
        }
        if (!$media[$id]) {
            continue;
        }
        [$files, $registry] = $media[$id];
        $src = (string) $img->get_attribute('src');
        if (empty($files[wp_basename($src)]) || !str_starts_with($src, trailingslashit(wp_get_upload_dir()['baseurl']))) {
            continue;
        }
        $srcset = (string) $img->get_attribute('srcset');
        $candidates = [];
        foreach (explode(',', $srcset ?: $src) as $entry) {
            if (!preg_match('~^([^\s,]+)(\s+(?:\d+w|[\d.]+x))?$~D', trim($entry), $m)) {
                continue 2;
            }
            $candidates[] = [$m[1], $m[2] ?? ''];
        }
        $sizes = (string) $img->get_attribute('sizes');
        $priority = $img->get_attribute('fetchpriority') === 'high' || $img->get_attribute('loading') === 'eager'
            || $img->has_class('skip-lazy') || $img->get_attribute('data-no-lazy') !== null;
        $sources = '';
        foreach (['avif', 'webp'] as $format) {
            if (!$cfg[$format]) {
                continue;
            }
            $set = source_set($candidates, $id, $files, $registry, $format, $cfg);
            if ($set !== '') {
                $sources .= '<source type="image/' . $format . '"' . ($priority ? ' class="skip-lazy"' : '')
                    . ' srcset="' . esc_attr($set) . '"' . ($sizes ? ' sizes="' . esc_attr($sizes) . '"' : '') . '>';
            }
        }
        if ($sources) {
            $parts[$index] = '<picture class="pixelzwerg">' . $sources . $tag . '</picture>';
        }
    }
    return implode('', $parts);
}
