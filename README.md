![Pixelzwerg](.github/assets/banner.png)

Pixelzwerg creates smaller WebP and AVIF copies of JPEG and PNG images in the WordPress Media Library. It keeps your originals and processes images on your own server.

**Pixelzwerg sends no data to external services.** There are no ads or paid Pro features. Every feature is included for free.

## Features

- Analyze your Media Library and estimate potential bandwidth savings from existing variants.
- Test one image or optimize the entire library in a browser tab or through a resumable background job.
- Set WebP and AVIF quality and specify how much smaller a variant must be before Pixelzwerg keeps it.
- Serve variants for supported content images, featured images, and galleries using responsive `<picture>` markup.
- Optimize supported CSS background images with `image-set()`.
- Optionally process new uploads through WP-Cron and set the quality WordPress uses when it re-encodes JPEGs.

## Screenshots

![Optimization results, storage by format and delivery settings](.github/assets/dashboard.png)

![Per-image savings and storage in the Media Library](.github/assets/media-library.png)

## Requirements

- WordPress 6.5 or later and PHP 8.1 or later.
- GD or Imagick with encoding support for WebP, AVIF, or both.
- A writable local uploads directory with enough free space for the generated files.
- Working WP-Cron for background jobs and automatic processing of new uploads. Background jobs also require MySQL or MariaDB with `GET_LOCK()` support.

## Installation

1. Download the `pixelzwerg-<version>.zip` plugin package from [GitHub Releases](https://github.com/joachimdaub/pixelzwerg/releases).
2. In WordPress, go to **Plugins → Add New Plugin → Upload Plugin** and upload the ZIP. For a manual installation, copy the extracted `pixelzwerg` folder into `wp-content/plugins/`.
3. Activate **Pixelzwerg – Image Optimization** and go to **Media → Pixelzwerg**.

## Getting started

Pixelzwerg uses your WordPress profile language. English and German (de_DE) are included.

1. Check which encoders passed the write test and choose **Scan library** to scan the library. The scan creates no files. The savings estimate is zero until variants exist.
2. Save your format settings, then choose **Test one image** to generate variants for one image and check whether your browser can load them. WebP starts at 82% quality with a 5% minimum size reduction. AVIF is optional.
3. Choose **Optimize entire library** and keep the tab open until processing finishes. To close the tab while processing continues, choose **Start in background** instead.
4. Enable **Serve variants using `<picture>`** when you are ready to serve the new variants. Clear your page cache and check the affected pages while logged out. You can enable CSS background image optimization separately with **Optimize backgrounds with image-set()**.

Front-end delivery, CSS background optimization, automatic processing of new uploads, and JPEG quality adjustments are off by default.

## Frequently asked questions

### How can I see which images were optimized?

Switch the Media Library to list view. The Pixelzwerg column shows the last conversion result for each JPEG or PNG. **Optimized** means at least one size had a smaller variant. **Skipped** means the completed run found no qualifying variant. **Incomplete** marks an unfinished conversion. Errors are shown separately. For images processed before version 1.3, the column uses the existing variant records. Images without a recorded result or variant appear as **Not checked**. Open **Details** to see registered storage by format. After conversion with version 1.5 or later, the details also show the number of sizes with a smaller copy and potential transfer savings. A scan alone does not record a conversion result.

### How do I remove generated variants?

Disable automatic upload processing and both delivery options, save your settings, and clear page and CDN caches. Finish any background job or pause and discard it. Under **Media → Pixelzwerg**, select **Delete all Pixelzwerg variants** and confirm. Keep the tab open while Pixelzwerg removes registered copies in batches and clears their status. This includes earlier quality settings. Originals and WordPress thumbnails are preserved. If interrupted, start cleanup again to process the remaining records.

### Which images can Pixelzwerg optimize?

Pixelzwerg processes locally stored JPEG and PNG attachments and their registered intermediate sizes. It skips recognized animated PNGs and images that exceed 20 megapixels or the available memory budget. Remote storage and private downloads are outside the plugin's supported use cases.

### Where are the generated files stored?

The dashboard reports storage from registered file sizes, including older quality settings. Each WebP or AVIF variant is saved next to its source in the uploads directory. Pixelzwerg reuses compatible variants. It removes registered variants when their attachment is permanently deleted while the plugin is active.

### Why isn't an optimized image showing on my site?

Check that delivery is enabled, the active format and quality match the generated variants, and the page cache has been refreshed. Pixelzwerg adds a responsive source only when every candidate for that format is available. It keeps the original `<img>` in the markup for browser format fallback. If the browser selects a variant and the server fails to deliver it, the browser may display a broken image.

### Which CSS background images are supported?

Pixelzwerg handles simple local upload URLs in inline styles. Embedded `<style>` blocks can also be processed on WordPress 6.7 and later, where the page's rendering path makes them available to the plugin. External stylesheets, signed URLs, and background images set by arbitrary JavaScript are outside that scope.

### What happens when I deactivate Pixelzwerg?

WordPress stops applying Pixelzwerg's delivery changes and scheduled tasks are cleared. Settings and generated files remain available. Clear any affected page or CDN caches to restore the original markup. You can manually resume a paused background job after reactivating the plugin.

### Can I switch from an earlier installation under a different plugin name?

Deactivate the earlier plugin before activating Pixelzwerg. Reapply your settings and generate new variants in Pixelzwerg. The earlier installation's files remain in the uploads directory.

### How are background preloads handled?

With background optimization enabled, Pixelzwerg matches existing image preloads to CSS backgrounds that received an `image-set()` in the same HTML response. It selects one available format (AVIF first, then WebP), sets its MIME type and preserves media queries. The first matching hint gets high priority if it has no explicit priority. A browser without support for that format can skip the preload and select a supported image from the CSS.

Use a simple `<link rel="preload" as="image" href="…">` for the main visible background. Set `fetchpriority="high"` on the intended LCP hint. This requires full-page processing through WordPress template buffering or Autoptimize. Responsive preload lists, lazy placeholders, HTTP headers and hints marked `data-pixelzwerg-ignore` are left untouched. Clear page and CDN caches after updating.

## Developer integration

For a background in an external stylesheet, the theme can add a matching inline override. Use the same selector, media conditions and cascade priority as the original rule. This example uses the current post's featured image. The helper returns an empty string when background delivery is off or no eligible copy exists.

```php
add_action('wp_enqueue_scripts', static function () {
    if (!is_singular() || !function_exists('Pixelzwerg\\background_image_set')) {
        return;
    }
    $url = get_the_post_thumbnail_url(get_queried_object_id(), 'full');
    $set = $url ? Pixelzwerg\background_image_set($url) : '';
    if ($set !== '') {
        wp_add_inline_style('theme-style', '.hero { background-image: ' . $set . '; }');
    }
}, 20);
```

Replace `theme-style` with the registered stylesheet handle and `.hero` with your theme's selector.

- Add `data-pixelzwerg-ignore` to an image or an element with a background image to exclude it from optimization of the rendered markup.
- Use the `pixelzwerg_gallery_shortcodes` filter to add gallery shortcodes to front-end delivery. The built-in list contains `gallery` and `av_horizontal_gallery`.
- Use `Pixelzwerg\pictures($html, $attachment_id)` to apply picture markup to HTML from a custom template.

## Building a release

Pixelzwerg releases are distributed as installable ZIP files on GitHub. To build the same package from a checkout, run `python tools/build_release.py` with Python 3.8 or later. The script writes `dist/pixelzwerg-<version>.zip`. The GitHub workflow installs that ZIP and runs the integration tests against WordPress 6.5 and the latest stable version.

## Author

Pixelzwerg is developed by [Joachim Daub](https://github.com/joachimdaub).

## License

Pixelzwerg is licensed under the [GNU General Public License, version 2 or later](LICENSE).
