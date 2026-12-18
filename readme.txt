=== Pixelzwerg – Image Optimization ===
Tags: image optimization, webp, avif, media library, compression
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.7.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

Optimize images locally with WebP and AVIF. No data sent to external services, no ads and no paid Pro tier.

== Description ==

Pixelzwerg processes images on your own server without sending data to external services. Every feature is free. There are no ads or paid upgrades.

Pixelzwerg uses GD or Imagick to optimize locally stored JPEG and PNG images, including WordPress thumbnails. Choose a quality level for each format and the minimum size reduction required to keep a copy.

Try a single image, process your library in batches or schedule new uploads through WP-Cron. Background jobs require MySQL or MariaDB advisory locks. Delivery through picture elements and CSS image-set() can be enabled separately.

The settings screen is available in English and German. Conversion takes place on your server and requires additional disk space. The plugin keeps the original images.

== Installation ==

1. Upload the plugin ZIP in Plugins > Add New Plugin and activate Pixelzwerg.
2. Open Media > Pixelzwerg and check the available encoders.
3. Use "Test one image" to test one image before processing the library.
4. Enable delivery, clear your page cache and check the results while logged out.

== Frequently Asked Questions ==

= Why does the first scan show zero savings? =

The scan compares source files with existing optimized copies. Run a conversion to create those copies.

= How do I remove generated images? =

Disable delivery and automatic processing, save your settings and clear page and CDN caches. Finish or discard any background job. Use "Delete all Pixelzwerg variants" and confirm. Keep the tab open until cleanup finishes.

== Changelog ==

= 1.7.0 =
* Match simple image preloads to optimized CSS backgrounds and preserve mobile media conditions.
* Added a theme helper for backgrounds defined in external stylesheets.

= 1.6.0 =
* Clarified local processing and pricing in the plugin description.
* Added automated integration tests and a visual guide to the GitHub project.

= 1.5.0 =
* Added English and German translations, progress percentages and separate storage totals for WebP and AVIF.
* Added per-image details in the Media Library list view.

= 1.4.0 =
* Added stricter checks for admin requests, local paths and generated files.
* Handle failures when saving variant metadata.

= 1.3.0 =
* Added batch cleanup and a status column in the Media Library.
