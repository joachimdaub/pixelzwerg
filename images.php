<?php
namespace Pixelzwerg;

defined('ABSPATH') || exit;

// ImageMagick may list AVIF even if its encoder is missing. Test actual bytes.
function encoder(string $format): ?string {
    static $tested = [];
    if (array_key_exists($format, $tested)) {
        return $tested[$format];
    }
    $mime = 'image/' . $format;
    if (!wp_image_editor_supports(['mime_type' => $mime])) {
        return $tested[$format] = null;
    }
    foreach (['WP_Image_Editor_Imagick', 'WP_Image_Editor_GD'] as $class) {
        try {
            if (!$class::test() || !$class::supports_mime_type($mime)) {
                continue;
            }
            if ($class === 'WP_Image_Editor_Imagick') {
                $image = new \Imagick();
                $image->newImage(16, 16, 'white');
                $image->setImageFormat($format);
                $data = $image->getImageBlob();
            } else {
                $image = imagecreatetruecolor(16, 16);
                ob_start();
                try {
                    $format === 'webp' ? imagewebp($image) : imageavif($image);
                    $data = ob_get_contents();
                } finally {
                    ob_end_clean();
                }
            }
            if ($data && (@getimagesizefromstring($data)['mime'] ?? '') === $mime) {
                return $tested[$format] = $class;
            }
        } catch (\Throwable $e) {
            continue;
        }
    }
    return $tested[$format] = null;
}

function supported(string $format): bool {
    return encoder($format) !== null;
}

// Only local, registered media files, never a path supplied by a browser.
function sources(int $id): array {
    $meta = wp_get_attachment_metadata($id, true);
    $main = get_attached_file($id, true);
    if (!$main || empty($meta['file']) || !in_array(get_post_mime_type($id), ['image/jpeg', 'image/png'], true)) {
        return [];
    }
    $uploads = wp_get_upload_dir();
    if (!empty($uploads['error']) || empty($uploads['basedir'])) {
        return [];
    }
    $base = realpath($uploads['basedir']);
    $dir = realpath(dirname($main));
    if (!$base || dirname($base) === $base || !$dir || !str_starts_with(trailingslashit($dir), trailingslashit($base))) {
        return [];
    }
    $names = array_merge([wp_basename($main)], array_column((array) ($meta['sizes'] ?? []), 'file'));
    $files = [];
    foreach ($names as $name) {
        if (!is_string($name) || strpbrk($name, "/\\:\0") !== false || !preg_match('/\.(jpe?g|png)$/iD', $name)) {
            continue;
        }
        $file = $dir . DIRECTORY_SEPARATOR . $name;
        if (!is_link($file)) {
            $files[$name] = $file;
        }
    }
    return $files;
}

function variant_name(int $id, string $file, string $format, int $quality): string {
    $key = implode('|', [$id, wp_basename($file), filesize($file), filemtime($file), $quality]);
    return 'pixelzwerg-' . substr(hash('sha256', $key), 0, 24) . '.' . $format;
}

// Hold the returned stream for the whole operation. A filesystem abstraction
// cannot supply the shared local file descriptor required by flock().
function lock_source(string $file) {
    $stream = @fopen($file, 'rb');
    return $stream && flock($stream, LOCK_EX | LOCK_NB) ? $stream : false;
}

function remove_variants(int $id): array {
    $result = ['deleted' => 0, 'errors' => []];
    $registry = get_post_meta($id, META, true);
    if (!$registry) {
        delete_post_meta($id, RESULT);
        delete_post_meta($id, '_pixelzwerg_errors');
        return $result;
    }
    $files = sources($id);
    if (!$files || !is_array($registry) || !is_readable(dirname(reset($files)))) {
        $result['errors'][] = "#$id – " . __('Could not locate variants.', 'pixelzwerg');
        return $result;
    }
    $source = reset($files);
    $dir = dirname($source);
    if (is_file($source)) {
        $lock = lock_source($source);
        if (!$lock) {
            $result['errors'][] = "#$id – " . __('Media item locked. Please try again.', 'pixelzwerg');
            return $result;
        }
    }
    $remaining = $registry;
    foreach ($registry as $name => $size) {
        if (!preg_match('/^pixelzwerg-[a-f0-9]{24}\.(webp|avif)$/D', $name)) {
            continue;
        }
        $path = $dir . '/' . $name;
        if (is_link($path)) {
            continue;
        }
        if (file_exists($path)) {
            if (!is_file($path) || filesize($path) !== $size) {
                continue;
            }
            wp_delete_file_from_directory($path, $dir);
            clearstatcache(true, $path);
            if (file_exists($path)) {
                continue;
            }
            $result['deleted']++;
        }
        unset($remaining[$name]);
    }
    if ($remaining) {
        update_post_meta($id, META, $remaining, $registry);
        $result['errors'][] = "#$id – " . __('Failed to remove variants', 'pixelzwerg') . ' ' . count($remaining);
    } else {
        if (!delete_post_meta($id, META, $registry) && get_post_meta($id, META, true)) {
            $result['errors'][] = "#$id – " . __('Could not reset the variant list.', 'pixelzwerg');
            return $result;
        }
        delete_post_meta($id, RESULT);
        delete_post_meta($id, '_pixelzwerg_errors');
    }
    return $result;
}

// Encode next to the destination and publish only a complete, verified file.
function encode(string $file, string $target, string $format, int $quality, int $saving): string {
    $info = wp_getimagesize($file);
    if (!$info || !in_array($info['mime'], ['image/jpeg', 'image/png'], true)) {
        return __('Invalid image', 'pixelzwerg');
    }
    $pixels = $info[0] * $info[1];
    $limit = wp_convert_hr_to_bytes(ini_get('memory_limit'));
    if ($pixels > 20000000 || ($limit > 0 && memory_get_usage(true) + $pixels * 12 + 16777216 > $limit)) {
        return __('Image exceeds the memory budget', 'pixelzwerg');
    }
    if ($info['mime'] === 'image/png') {
        // Animated PNG must not be flattened into a single frame.
        $header = file_get_contents($file, false, null, 0, 65536);
        if ($header === false || str_contains($header, 'acTL') || !str_contains($header, 'IDAT')) {
            return __('Animated or unrecognized PNG', 'pixelzwerg');
        }
    }
    if ($info['mime'] === 'image/jpeg' && function_exists('exif_read_data')) {
        $exif = @exif_read_data($file, 'IFD0');
        if (($exif['Orientation'] ?? 1) > 1) {
            return 'skip'; // Keep orientation-sensitive sources unchanged.
        }
    }
    $mime = 'image/' . $format;
    $tmp = dirname($target) . '/pixelzwerg-tmp-' . wp_generate_uuid4() . '.' . $format;
    $keep_format = static function ($map, $filename) use ($tmp, $mime) {
        if ($filename === $tmp) {
            unset($map[$mime]);
        }
        return $map;
    };
    $filter = static fn($value, $type) => $type === $mime ? $quality : $value;
    add_filter('image_editor_output_format', $keep_format, PHP_INT_MAX, 2);
    add_filter('wp_editor_set_quality', $filter, 100, 2);
    try {
        $class = encoder($format);
        if ($class === 'WP_Image_Editor_GD' && $info['mime'] === 'image/png') {
            // WordPress thumbnails can be indexed PNGs. GD's AVIF encoder requires true color.
            $editor = new class($file) extends \WP_Image_Editor_GD {
                public function load() {
                    $loaded = parent::load();
                    if (!is_wp_error($loaded) && !imageistruecolor($this->image)) {
                        imagepalettetotruecolor($this->image);
                        imagesavealpha($this->image, true);
                    }
                    return $loaded;
                }
            };
        } else {
            $editor = new $class($file);
        }
        $loaded = $editor->load();
        if (is_wp_error($loaded)) {
            return $loaded->get_error_message();
        }
        $result = $editor->save($tmp, $mime);
        unset($editor);
        if (is_wp_error($result)) {
            return $result->get_error_message();
        }
        $out = is_file($tmp) ? wp_getimagesize($tmp) : false;
        if (!$out || $out['mime'] !== $mime || $out[0] !== $info[0] || $out[1] !== $info[1]) {
            return __('Could not verify the output file', 'pixelzwerg');
        }
        if (filesize($tmp) >= filesize($file) || filesize($tmp) * 100 > filesize($file) * (100 - $saving)) {
            return 'skip';
        }
        if (is_link($target) || file_exists($target) || !rename($tmp, $target)) {
            return __('Could not save the destination file', 'pixelzwerg');
        }
        return 'ok';
    } catch (\Throwable $e) {
        return $e->getMessage();
    } finally {
        remove_filter('image_editor_output_format', $keep_format, PHP_INT_MAX);
        remove_filter('wp_editor_set_quality', $filter, 100);
        if (is_file($tmp)) {
            wp_delete_file($tmp);
        }
    }
}

function variant_storage(array $registry): array {
    $sizes = ['webp_bytes' => 0, 'avif_bytes' => 0];
    foreach ($registry as $name => $bytes) {
        if (preg_match('/^pixelzwerg-[a-f0-9]{24}\.(webp|avif)$/D', $name, $match) && is_int($bytes)) {
            $sizes[$match[1] . '_bytes'] += $bytes;
        }
    }
    return $sizes;
}

function process_images(int $id, int $offset, bool $write, bool $preview = false, ?array $config = null): array {
    $stats = ['next' => 0, 'files' => 0, 'bytes' => 0, 'ready' => 0, 'created' => 0,
        'saved' => 0, 'skipped' => 0, 'errors' => []];
    $files = sources($id);
    if (!$files) {
        $stats['errors'][] = "#$id – " . __('No local image data available', 'pixelzwerg');
        return $stats;
    }
    // Serialise cron and manual conversions of the same attachment.
    // PHP releases this local handle on return, including error paths.
    if ($write) {
        if (get_transient(CLEANUP)) {
            $stats['errors'][] = "#$id – " . __('Cleanup in progress.', 'pixelzwerg');
            return $stats;
        }
        $lock = lock_source(reset($files));
        if (!$lock) {
            $stats['errors'][] = "#$id – " . __('Source unavailable or already being processed', 'pixelzwerg');
            return $stats;
        }
    }
    $cfg = $config ?? settings();
    $formats = array_filter(['webp', 'avif'], static fn($f) => $cfg[$f] && (!$write || supported($f)));
    $registry = (array) (get_post_meta($id, META, true) ?: []);
    $start = microtime(true);
    foreach (array_slice($files, $offset, null, true) as $name => $file) {
        $offset++;
        $stats['files']++;
        if (!is_file($file) || !is_readable($file) || !filesize($file)) {
            $stats['errors'][] = "#$id – $name: " . __('Missing or unreadable file', 'pixelzwerg');
            continue;
        }
        $original = $best = filesize($file);
        $stats['bytes'] += $original;
        foreach ($formats as $format) {
            $quality = $cfg[$format . '_quality'];
            $key = variant_name($id, $file, $format, $quality);
            $target = dirname($file) . '/' . $key;
            if ($preview) {
                $uploads = wp_get_upload_dir();
                $relative = substr(wp_normalize_path($target), strlen(wp_normalize_path(realpath($uploads['basedir']))) + 1);
                $url = trailingslashit($uploads['baseurl']) . implode('/', array_map('rawurlencode', explode('/', $relative)));
            }
            if (is_link($target)) {
                $stats['errors'][] = "#$id – $name ($format): " . __('Symbolic link at destination.', 'pixelzwerg');
                continue;
            }
            if (isset($registry[$key]) && is_file($target) && filesize($target) === $registry[$key]) {
                if ($registry[$key] * 100 <= $original * (100 - $cfg['saving'])) {
                    $best = min($best, $registry[$key]);
                    if ($preview) {
                        $stats['urls'][] = $url;
                    }
                }
                continue;
            }
            if (!$write) {
                continue;
            }
            $result = encode($file, $target, $format, $quality, $cfg['saving']);
            if ($result === 'ok') {
                $registry[$key] = filesize($target);
                if (!update_post_meta($id, META, $registry) && get_post_meta($id, META, true) !== $registry) {
                    unset($registry[$key]);
                    wp_delete_file_from_directory($target, dirname($file));
                    $stats['errors'][] = "#$id – $name ($format): " . __('Could not save the variant list.', 'pixelzwerg');
                    continue;
                }
                $best = min($best, $registry[$key]);
                $stats['created']++;
                if ($preview) {
                    $stats['urls'][] = $url;
                }
            } elseif ($result === 'skip') {
                $stats['skipped']++;
            } else {
                $stats['errors'][] = "#$id – $name ($format): $result";
            }
        }
        if ($best < $original) {
            $stats['ready']++;
            $stats['saved'] += $original - $best;
        }
        if ($write && $offset < count($files) && ($stats['files'] >= 3 || microtime(true) - $start >= 4)) {
            $stats['next'] = $offset;
            break;
        }
    }
    // Count registered storage once per attachment, including earlier quality settings.
    if (!$stats['next']) {
        $stats += variant_storage($registry);
    }
    if ($write) {
        $first = $offset === $stats['files'];
        $errors = $first ? [] : (array) (get_post_meta($id, '_pixelzwerg_errors', true) ?: []);
        $previous = $first ? [] : get_post_meta($id, RESULT, true);
        $ready = ($previous['ready'] ?? 0) + $stats['ready'];
        if ($formats) {
            update_post_meta($id, RESULT, [
                'ready' => $ready, 'complete' => !$stats['next'], 'files' => $offset,
                'bytes' => ($previous['bytes'] ?? 0) + $stats['bytes'],
                'saved' => ($previous['saved'] ?? 0) + $stats['saved'],
            ]);
        }
        $errors = array_merge($errors, $stats['errors']);
        if ($errors) {
            update_post_meta($id, '_pixelzwerg_errors', array_slice($errors, -20));
        } else {
            delete_post_meta($id, '_pixelzwerg_errors');
        }
    }
    return $stats;
}
