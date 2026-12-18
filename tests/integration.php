<?php
// Run with wp eval-file on a disposable WordPress installation.
if (!defined('WP_CLI') || !WP_CLI || getenv('PIXELZWERG_TEST_SITE') !== '1') {
    exit(1);
}

function verify_pixelzwerg($condition, string $message): void {
    if (!$condition) {
        WP_CLI::error($message);
    }
    WP_CLI::success($message);
}

function convert_attachment(int $id): int {
    $offset = 0;
    $created = 0;
    do {
        $batch = Pixelzwerg\process_images($id, $offset, true);
        if ($batch['errors']) {
            WP_CLI::error(implode(', ', $batch['errors']));
        }
        $created += $batch['created'];
        $offset = $batch['next'];
    } while ($offset);
    return $created;
}

verify_pixelzwerg(!get_posts(['post_type' => 'attachment', 'post_status' => 'any']), 'Empty test library');
$uploads = wp_upload_dir();
$path = $uploads['path'] . '/pixelzwerg-test.png';
$image = imagecreatetruecolor(900, 600);
for ($x = 0; $x < 900; $x++) {
    imageline($image, $x, 0, $x, 599, ($x % 256) * 65536 + 32768);
}
imagepng($image, $path, 0);
$hash = hash_file('sha256', $path);
$id = wp_insert_attachment(['post_mime_type' => 'image/png', 'post_title' => 'Test', 'post_status' => 'inherit'], $path);
wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $path));
$config = Pixelzwerg\DEFAULTS;
$config['avif'] = Pixelzwerg\supported('avif');
update_option(Pixelzwerg\OPTION, $config);
$scan = Pixelzwerg\process_images($id, 0, false);
verify_pixelzwerg(!$scan['created'] && !$scan['errors'], 'Read-only scan');
$lock = Pixelzwerg\lock_source($path);
verify_pixelzwerg($lock && Pixelzwerg\process_images($id, 0, true)['errors'], 'Concurrent conversion blocked');
fclose($lock);

$deny = static function ($check, $post, $key) {
    return $key === Pixelzwerg\META ? false : $check;
};
add_filter('update_post_metadata', $deny, 10, 3);
$rejected = Pixelzwerg\process_images($id, 0, true);
remove_filter('update_post_metadata', $deny, 10);
$prefix = dirname($path) . '/pixelzwerg-*.';
verify_pixelzwerg($rejected['errors'] && glob($prefix . 'webp') === [] && glob($prefix . 'avif') === [], 'Metadata failure rolls back generated files');
verify_pixelzwerg(convert_attachment($id) > 0, 'Generate variants');
verify_pixelzwerg(convert_attachment($id) === 0, 'Reuse variants');
$config['serve'] = $config['backgrounds'] = true;
update_option(Pixelzwerg\OPTION, $config);
$url = wp_get_attachment_url($id);
$html = Pixelzwerg\pictures('<img class="wp-image-' . $id . '" src="' . $url . '">');
$css = Pixelzwerg\css_images('<div style="background-image:url(' . $url . ')"></div>');
$scan = Pixelzwerg\process_images($id, 0, false);
$stored = get_post_meta($id, Pixelzwerg\RESULT, true);
verify_pixelzwerg($stored['files'] > 3 && $stored['files'] === $scan['files'] && $stored['saved'] === $scan['saved'], 'Totals across batches');
foreach ($config['avif'] ? ['webp', 'avif'] : ['webp'] as $format) {
    $actual = array_sum(array_map('filesize', glob(dirname($path) . '/pixelzwerg-*.' . $format)));
    verify_pixelzwerg($actual > 0 && $actual === $scan[$format . '_bytes'], "$format storage");
    verify_pixelzwerg(str_contains($html, "image/$format") && str_contains($css, 'image-set(') && str_contains($css, ".$format"), "$format delivery");
}

$registry = get_post_meta($id, Pixelzwerg\META, true);
$format = $config['avif'] ? 'avif' : 'webp';
$variant = Pixelzwerg\variant_name($id, $path, $format, $config[$format . '_quality']);
$expected = dirname($url) . '/' . $variant;
$link = '<link rel="preload" as="image" type="image/png" media="(max-width: 767px)" href="' . wp_parse_url($url, PHP_URL_PATH) . '">';
$hero = '<body><div style="background-image:url(' . $url . ')"></div></body>';
$page = Pixelzwerg\css_images('<head>' . $link . '</head>' . $hero);
$tags = new WP_HTML_Tag_Processor($page);
verify_pixelzwerg($tags->next_tag('LINK') && $tags->get_attribute('href') === $expected
    && $tags->get_attribute('type') === "image/$format" && $tags->get_attribute('fetchpriority') === 'high'
    && $tags->get_attribute('media') === '(max-width: 767px)', 'Mobile preload matches the preferred background');
verify_pixelzwerg(Pixelzwerg\css_images($page) === $page, 'Repeated processing preserves the preload');
verify_pixelzwerg(str_contains(Pixelzwerg\background_image_set($url), $expected), 'Theme helper matches delivery');
foreach (['imagesrcset="example.png 1x"', 'crossorigin', 'data-pixelzwerg-ignore', 'integrity="test"'] as $attribute) {
    $special = str_replace('<link ', '<link ' . $attribute . ' ', $link);
    verify_pixelzwerg(str_contains(Pixelzwerg\css_images($special . $hero), $special), "Preserve $attribute");
}
$ignored = str_replace('<div ', '<div data-pixelzwerg-ignore ', $hero);
verify_pixelzwerg(Pixelzwerg\css_images($link . $ignored) === $link . $ignored, 'Ignored backgrounds retain their original hint');
$low = str_replace('<link ', '<link fetchpriority="low" ', $link);
verify_pixelzwerg(str_contains(Pixelzwerg\css_images($low . $hero), 'fetchpriority="low"'), 'Respect explicit priority');
if ($config['avif']) {
    $config['avif'] = false;
    update_option(Pixelzwerg\OPTION, $config);
    $webp = new WP_HTML_Tag_Processor(Pixelzwerg\css_images($link . $hero));
    verify_pixelzwerg($webp->next_tag('LINK') && $webp->get_attribute('type') === 'image/webp', 'WebP-only preload');
    $config['avif'] = true;
    update_option(Pixelzwerg\OPTION, $config);
}
$target = dirname($path) . '/' . array_key_first($registry);
unlink($target);
symlink($path, $target);
verify_pixelzwerg(Pixelzwerg\remove_variants($id)['errors'] && is_link($target), 'Skip symbolic links');
unlink($target);
verify_pixelzwerg(!Pixelzwerg\remove_variants($id)['errors'] && hash_file('sha256', $path) === $hash, 'Cleanup preserves the original');
verify_pixelzwerg(Pixelzwerg\css_images($link . $hero) === $link . $hero, 'Missing variants preserve the original preload');
verify_pixelzwerg(Pixelzwerg\bulk_control('start') === '', 'Schedule background processing');
Pixelzwerg\bulk_control('tick');
$job = get_option(Pixelzwerg\BULK_STATE);
verify_pixelzwerg($job['status'] === 'done' && $job['webp_bytes'] === $scan['webp_bytes'], 'Background totals');
wp_delete_attachment($id, true);
verify_pixelzwerg(!file_exists($target), 'Attachment deletion removes variants');
delete_option(Pixelzwerg\OPTION);
delete_option(Pixelzwerg\BULK_STATE);
