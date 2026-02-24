=== Bulk Post Changes by URL ===
Contributors: jaserodley
Tags: bulk, posts, categories, tags, seo, noindex
Requires at least: 5.8
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Bulk delete, noindex, unpublish, and recategorize posts by URL. Supports category and tag URLs for delete/noindex.

== Description ==

This plugin adds a Tools page to process one URL per line and apply bulk actions:

* Delete posts/categories/tags
* Apply noindex to posts/categories/tags
* Unpublish posts (set to draft)
* Replace post categories

== Installation ==

1. Upload the `bulk-actions-by-url` folder to `/wp-content/plugins/`.
2. Activate the plugin through the WordPress Plugins menu.
3. Go to `Tools > Bulk Post Changes`.

== Frequently Asked Questions ==

= Can I use external URLs? =

No. Only URLs from the current site host are processed.

= Are deletes reversible? =

No. Delete operations are permanent.

== Changelog ==

= 1.5 =
* Improved admin UX with clearer action labels and confirmations.
* Preserved form values after submit.
* Added URL normalization and same-host validation.
* Added stronger per-item permission checks and clearer result messaging.
