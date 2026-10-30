<?php
/**
 * Builds the data dictionary shipped inside the knowledge archive.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders README.md for the export archive.
 */
final class Caidel_Knowledge_Readme {

	/**
	 * Render the archive README.
	 *
	 * @param array $manifest Manifest data.
	 * @return string
	 */
	public static function render( array $manifest ) {
		$lines = array();

		$lines[] = '# CAIDEL knowledge export';
		$lines[] = '';
		$lines[] = 'Everything publicly readable on **' . $manifest['site']['name'] . '** (' . $manifest['site']['url'] . '), captured for retrieval.';
		$lines[] = '';
		$lines[] = '- Generated: `' . $manifest['generated_at'] . '` (UTC)';
		$lines[] = '- Schema version: `' . $manifest['schema_version'] . '`';
		$lines[] = '- WordPress `' . $manifest['environment']['wordpress'] . '`, WooCommerce `' . ( '' !== $manifest['environment']['woocommerce'] ? $manifest['environment']['woocommerce'] : 'not active' ) . '`';
		$lines[] = '- Locale: `' . $manifest['site']['locale'] . '`, timezone: `' . $manifest['site']['timezone'] . '`';
		$lines[] = '';
		$lines[] = 'Machine readable equivalents of everything below live in `manifest.json`. Its `files` array lists the data files only; `README.md` and `manifest.json` itself are not included there.';
		$lines[] = '';

		$lines[] = '## Conventions';
		$lines[] = '';
		$lines[] = '- **Encoding** is UTF-8 without a BOM everywhere.';
		$lines[] = '- **CSV** follows RFC 4180: comma separated, double quoted, quotes escaped by doubling, no backslash escapes. Fields may contain newlines.';
		$lines[] = '- **JSONL** files hold one JSON object per line.';
		$lines[] = '- **Markdown** files carry YAML front matter with the source URL and metadata, then the body text.';
		$lines[] = '- **Dates** are ISO 8601 with an offset (`DATE_ATOM`).';
		$lines[] = '- **Multi-value CSV cells** use ` \| ` as the separator; attribute cells use `Label: a \| b; Label2: c`.';
		$lines[] = '- **Booleans** in CSV are `yes` / `no`.';
		$lines[] = '- Every record that maps to a page carries the public `url`, so answers can cite a link.';
		$lines[] = '';

		$lines[] = '## Layout';
		$lines[] = '';
		$lines[] = '```';
		$lines[] = 'manifest.json              What is in this archive, plus counts and environment';
		$lines[] = 'README.md                  This file';
		$lines[] = '';
		$lines[] = 'site/site.json             Name, tagline, locale, timezone, front page, post types, sitemap';
		$lines[] = 'site/menus.json            Navigation menus (classic and block) with every item and URL';
		$lines[] = 'site/taxonomies.json       Non-catalogue taxonomies and all their terms';
		$lines[] = 'site/authors.json          Public author profiles';
		$lines[] = 'site/chrome.md             Header, footer and sidebar text shown on every page';
		$lines[] = 'site/urls.csv              Every public URL: pages, posts, archives, term archives';
		$lines[] = 'site/robots.txt            Crawl directives as a bot would receive them';
		$lines[] = 'site/llms.txt              Present only when the site publishes one';
		$lines[] = '';
		$lines[] = 'content/index.csv          One row per document: url, file, word count, page role';
		$lines[] = 'content/<post_type>/*.md   Full text, one file per page/post/custom post type entry';
		$lines[] = '';
		$lines[] = 'policies/policies.json     Detected page role -> category, title, url, file';
		$lines[] = 'policies/<type>.md         Legal and commercial policies: privacy, terms,';
		$lines[] = '                           returns, shipping, cookies, warranty, legal, payment';
		$lines[] = 'key-pages/<type>.md        Informational anchors: faq, about, contact, sizing';
		$lines[] = 'faq/faq.csv                Question, answer, source url';
		$lines[] = 'faq/faq.md                 The same pairs as prose';
		$lines[] = '';
		$lines[] = 'products/products.csv      One row per product AND per variation (flat)';
		$lines[] = 'products/products.jsonl    The same records with nested attributes and images';
		$lines[] = 'products/categories.csv    Category tree with descriptions and images';
		$lines[] = 'products/tags.csv          Product tags';
		$lines[] = 'products/brands.csv        Brand terms, when a brand taxonomy exists';
		$lines[] = 'products/attributes.csv    The full facet space: every global attribute and value';
		$lines[] = 'products/reviews.csv       Approved reviews with rating and verified flag';
		$lines[] = 'products/shipping-classes.csv';
		$lines[] = '';
		$lines[] = 'store/store-info.json      Address, currency, units, selling and shipping countries';
		$lines[] = 'store/shipping.json        Zones, regions, methods and their costs';
		$lines[] = 'store/payment.json         Enabled gateways as a shopper sees them';
		$lines[] = 'store/tax.json             Tax classes and rate tables';
		$lines[] = 'store/coupons.csv          Coupons (see the note below)';
		$lines[] = 'store/store.md             All of the above as prose, ready to chunk and embed';
		$lines[] = '';
		$lines[] = 'media/media.csv            Attachment URLs, alt text, captions and dimensions';
		$lines[] = 'structured-data/products.jsonl  schema.org Product objects, one per line';
		$lines[] = '```';
		$lines[] = '';

		$lines[] = '## products.csv';
		$lines[] = '';
		$lines[] = 'Products and their variations share one table. A variation row has `type = variation` and a `parent_id` pointing at its parent product; its `permalink` is the parent product page.';
		$lines[] = '';
		$lines[] = '| Column | Meaning |';
		$lines[] = '| --- | --- |';
		$lines[] = '| `id`, `parent_id`, `type` | WooCommerce IDs and product type (`simple`, `variable`, `variation`, `grouped`, `external`, …) |';
		$lines[] = '| `sku`, `gtin` | Store SKU and the global unique id (GTIN/EAN/UPC/ISBN) when set |';
		$lines[] = '| `catalog_visibility` | `visible`, `catalog`, `search` or `hidden`. Hidden products are reachable by URL but not listed |';
		$lines[] = '| `short_description`, `description` | Markdown, converted from the rendered HTML |';
		$lines[] = '| `category_paths` | Full ancestor path per category, e.g. `Apparel > Jackets` |';
		$lines[] = '| `price`, `regular_price`, `sale_price` | Raw stored values in `currency` |';
		$lines[] = '| `price_including_tax`, `price_excluding_tax` | Computed for the store base location |';
		$lines[] = '| `availability_text` | The stock phrase the storefront actually prints |';
		$lines[] = '| `attributes` | `Label: value \| value; Label: value` for the parent product |';
		$lines[] = '| `variation_attributes` | The exact combination this variation represents |';
		$lines[] = '| `default_attributes` | The pre-selected combination on a variable product page |';
		$lines[] = '| `other_taxonomies`, `custom_fields` | JSON objects; custom fields exclude keys starting with `_` |';
		$lines[] = '| `image_url`, `gallery_urls` | Absolute URLs. Alt text is in the matching `_alt` column |';
		$lines[] = '';
		$lines[] = 'Use `products.jsonl` when you need attribute term slugs and descriptions rather than flattened labels.';
		$lines[] = '';

		$lines[] = '## Coupons';
		$lines[] = '';
		$lines[] = 'A WooCommerce coupon has no "public" flag, so a coupon is treated as public only when its code appears somewhere in published site content (a page, a post or the store notice). The `advertised_on` column records where it was found.';

		if ( empty( $manifest['options']['include_private_coupons'] ) ) {
			$lines[] = '';
			$lines[] = 'Non-advertised coupons were **excluded** from this export. If any existed, `store/coupons-withheld.txt` records how many.';
		} else {
			$lines[] = '';
			$lines[] = 'Non-advertised coupons were **included** in this export because the option was enabled. Treat `publicly_advertised = no` rows as confidential.';
		}

		$lines[] = '';
		$lines[] = '## What is deliberately absent';
		$lines[] = '';
		$lines[] = '- Orders, customers, addresses, emails and any other personal data.';
		$lines[] = '- Drafts, pending, private and password protected content.';
		$lines[] = '- Admin-only settings, API keys and credentials.';
		$lines[] = '- Purchase notes and downloadable file URLs, which are only shown after purchase.';
		$lines[] = '';
		$lines[] = 'Cart, checkout and account pages are exported but marked `functional_page = yes` in `content/index.csv`, because their text is interface rather than knowledge.';
		$lines[] = '';

		$lines[] = '## Limitations of this build';
		$lines[] = '';

		foreach ( $manifest['limitations'] as $limitation ) {
			$lines[] = '- ' . $limitation;
		}

		$lines[] = '';
		$lines[] = '## Data files in this archive';
		$lines[] = '';
		$lines[] = '| File | Rows | Bytes |';
		$lines[] = '| --- | ---: | ---: |';

		foreach ( $manifest['files'] as $file ) {
			$lines[] = '| `' . $file['path'] . '` | ' . ( null === $file['rows'] ? '' : $file['rows'] ) . ' | ' . $file['bytes'] . ' |';
		}

		$lines[] = '';

		return implode( "\n", $lines ) . "\n";
	}
}
