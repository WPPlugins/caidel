<?php
/**
 * Site level extraction: identity, navigation, taxonomies, widgets and URLs.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exports the structural knowledge that frames the rest of the corpus.
 */
final class Caidel_Knowledge_Site {

	/**
	 * Export every site level dataset.
	 *
	 * @param Caidel_Knowledge_Writer $writer Export writer.
	 */
	public function export( Caidel_Knowledge_Writer $writer ) {
		$writer->add_json( 'site/site.json', $this->identity() );
		$writer->add_json( 'site/menus.json', $this->menus() );
		$writer->add_json( 'site/taxonomies.json', $this->taxonomies() );
		$writer->add_json( 'site/authors.json', $this->authors() );
		$writer->add_string( 'site/chrome.md', $this->chrome_markdown() );
		$writer->add_string( 'site/robots.txt', $this->robots_txt() );

		$this->export_urls( $writer );
		$this->export_llms_txt( $writer );
	}

	/**
	 * Core facts about the site.
	 *
	 * @return array
	 */
	public function identity() {
		$front_page_id = (int) get_option( 'page_on_front' );
		$posts_page_id = (int) get_option( 'page_for_posts' );

		return array(
			'name'                  => Caidel_Html_To_Markdown::decode( get_bloginfo( 'name' ) ),
			'tagline'               => Caidel_Html_To_Markdown::decode( get_bloginfo( 'description' ) ),
			'home_url'              => home_url( '/' ),
			'site_url'              => site_url( '/' ),
			'language'              => get_bloginfo( 'language' ),
			'locale'                => get_locale(),
			'charset'               => get_bloginfo( 'charset' ),
			'timezone'              => wp_timezone_string(),
			'date_format'           => get_option( 'date_format' ),
			'time_format'           => get_option( 'time_format' ),
			'search_url'            => home_url( '/?s={query}' ),
			'feed_url'              => get_feed_link(),
			'sitemap_url'           => $this->sitemap_url(),
			'front_page'            => array(
				'shows' => 'page' === get_option( 'show_on_front' ) ? 'page' : 'posts',
				'url'   => $front_page_id ? get_permalink( $front_page_id ) : home_url( '/' ),
			),
			'blog_page_url'         => $posts_page_id ? get_permalink( $posts_page_id ) : '',
			'search_engine_visible' => (bool) get_option( 'blog_public' ),
			'theme'                 => array(
				'name'        => wp_get_theme()->get( 'Name' ),
				'version'     => wp_get_theme()->get( 'Version' ),
				'block_theme' => function_exists( 'wp_is_block_theme' ) && wp_is_block_theme(),
			),
			'post_types'            => $this->public_post_types(),
		);
	}

	/**
	 * Public post types with their archive URLs.
	 *
	 * @return array
	 */
	private function public_post_types() {
		$types = array();

		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $post_type ) {
			$types[ $post_type->name ] = array(
				'label'       => $post_type->label,
				'archive_url' => $post_type->has_archive ? (string) get_post_type_archive_link( $post_type->name ) : '',
				'count'       => (int) wp_count_posts( $post_type->name )->publish,
			);
		}

		return $types;
	}

	/**
	 * Navigation menus, classic and block based.
	 *
	 * @return array
	 */
	private function menus() {
		$locations = get_nav_menu_locations();
		$menus     = array();

		foreach ( wp_get_nav_menus() as $menu ) {
			$assigned = array_keys(
				array_filter(
					$locations,
					static function ( $id ) use ( $menu ) {
						return (int) $id === (int) $menu->term_id;
					}
				)
			);

			$items = array();

			foreach ( (array) wp_get_nav_menu_items( $menu->term_id ) as $item ) {
				$items[] = array(
					'id'          => $item->ID,
					'title'       => Caidel_Html_To_Markdown::decode( $item->title ),
					'url'         => $item->url,
					'description' => $item->description,
					'parent_id'   => (int) $item->menu_item_parent,
					'order'       => (int) $item->menu_order,
					'type'        => $item->type,
					'object'      => $item->object,
				);
			}

			$menus[] = array(
				'name'      => $menu->name,
				'slug'      => $menu->slug,
				'locations' => $assigned,
				'items'     => $items,
			);
		}

		foreach ( $this->block_navigations() as $navigation ) {
			$menus[] = $navigation;
		}

		return $menus;
	}

	/**
	 * Navigation stored as block theme navigation posts.
	 *
	 * @return array
	 */
	private function block_navigations() {
		$navigations = array();

		if ( ! post_type_exists( 'wp_navigation' ) ) {
			return $navigations;
		}

		$posts = get_posts(
			array(
				'post_type'      => 'wp_navigation',
				'post_status'    => 'publish',
				'posts_per_page' => 20,
			)
		);

		foreach ( $posts as $post ) {
			$html  = do_blocks( $post->post_content );
			$items = array();

			if ( preg_match_all( '#<a[^>]+href=["\']([^"\']+)["\'][^>]*>(.*?)</a>#is', $html, $matches, PREG_SET_ORDER ) ) {
				foreach ( $matches as $match ) {
					$items[] = array(
						'title' => trim( wp_strip_all_tags( $match[2] ) ),
						'url'   => $match[1],
					);
				}
			}

			$navigations[] = array(
				'name'      => Caidel_Html_To_Markdown::decode( $post->post_title ),
				'slug'      => $post->post_name,
				'locations' => array( 'block-navigation' ),
				'items'     => $items,
			);
		}

		return $navigations;
	}

	/**
	 * Public taxonomies outside the product catalogue, with all their terms.
	 *
	 * @return array
	 */
	private function taxonomies() {
		$skip     = array( 'product_cat', 'product_tag', 'product_shipping_class', 'product_type', 'product_visibility' );
		$exported = array();

		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $taxonomy ) {
			if ( in_array( $taxonomy->name, $skip, true ) || 0 === strpos( $taxonomy->name, 'pa_' ) ) {
				continue;
			}

			if ( in_array( $taxonomy->name, Caidel_Knowledge_Products::brand_taxonomies(), true ) ) {
				continue;
			}

			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy->name,
					'hide_empty' => false,
				)
			);

			if ( is_wp_error( $terms ) || empty( $terms ) ) {
				continue;
			}

			$rows = array();

			foreach ( $terms as $term ) {
				$rows[] = array(
					'id'          => $term->term_id,
					'name'        => Caidel_Html_To_Markdown::decode( $term->name ),
					'slug'        => $term->slug,
					'parent_id'   => $term->parent,
					'description' => Caidel_Html_To_Markdown::convert( $term->description ),
					'count'       => $term->count,
					'url'         => get_term_link( $term ),
				);
			}

			$exported[ $taxonomy->name ] = array(
				'label'        => $taxonomy->label,
				'hierarchical' => $taxonomy->hierarchical,
				'applies_to'   => $taxonomy->object_type,
				'terms'        => $rows,
			);
		}

		return $exported;
	}

	/**
	 * Public author profiles.
	 *
	 * @return array
	 */
	private function authors() {
		$authors = array();

		$users = get_users(
			array(
				'capability'          => 'edit_posts',
				'has_published_posts' => true,
			)
		);

		foreach ( $users as $user ) {
			$authors[] = array(
				'name'        => Caidel_Html_To_Markdown::decode( $user->display_name ),
				'slug'        => $user->user_nicename,
				'description' => Caidel_Html_To_Markdown::to_text( get_user_meta( $user->ID, 'description', true ) ),
				'url'         => get_author_posts_url( $user->ID ),
				'website'     => $user->user_url,
			);
		}

		return $authors;
	}

	/**
	 * Header, footer and sidebar text, which usually carries contact details,
	 * opening hours and trust claims that appear on every page.
	 *
	 * @return string
	 */
	private function chrome_markdown() {
		$sections = array( '# Site-wide header, footer and sidebar content' );
		$seen     = array();

		$areas = array();

		foreach ( $this->widget_areas() as $name => $html ) {
			$areas[ $name ] = $html;
		}

		foreach ( $this->template_parts() as $name => $html ) {
			$areas[ 'Template part: ' . $name ] = $html;
		}

		foreach ( $areas as $name => $html ) {
			$markdown = Caidel_Html_To_Markdown::convert( $html );

			if ( '' === $markdown ) {
				continue;
			}

			// Block themes register several near identical header/footer
			// variants; keep only the first copy of each body of text.
			$fingerprint = md5( $markdown );

			if ( isset( $seen[ $fingerprint ] ) ) {
				continue;
			}

			$seen[ $fingerprint ] = true;
			$sections[]           = "\n## " . $name . "\n\n" . $markdown;
		}

		return implode( "\n", $sections ) . "\n";
	}

	/**
	 * Rendered contents of every registered widget area.
	 *
	 * @return array
	 */
	private function widget_areas() {
		global $wp_registered_sidebars;

		$areas = array();

		if ( ! is_array( $wp_registered_sidebars ) ) {
			return $areas;
		}

		foreach ( $wp_registered_sidebars as $id => $sidebar ) {
			if ( ! is_active_sidebar( $id ) ) {
				continue;
			}

			ob_start();

			try {
				dynamic_sidebar( $id );
			} catch ( Throwable $error ) {
				ob_end_clean();
				continue;
			}

			$html = (string) ob_get_clean();

			if ( '' !== trim( $html ) ) {
				$areas[ isset( $sidebar['name'] ) ? $sidebar['name'] : $id ] = $html;
			}
		}

		return $areas;
	}

	/**
	 * Rendered block theme template parts such as the header and footer.
	 *
	 * @return array
	 */
	private function template_parts() {
		$parts = array();

		if ( ! function_exists( 'get_block_templates' ) || ! function_exists( 'wp_is_block_theme' ) || ! wp_is_block_theme() ) {
			return $parts;
		}

		foreach ( get_block_templates( array(), 'wp_template_part' ) as $template ) {
			if ( empty( $template->content ) ) {
				continue;
			}

			$parts[ $template->title ? $template->title : $template->slug ] = do_blocks( $template->content );
		}

		return $parts;
	}

	/**
	 * Every public URL on the site.
	 *
	 * @param Caidel_Knowledge_Writer $writer Export writer.
	 */
	private function export_urls( Caidel_Knowledge_Writer $writer ) {
		$writer->open_csv( 'site/urls.csv', array( 'url', 'type', 'title', 'modified_at' ) );

		$writer->write_csv_row( 'site/urls.csv', array( home_url( '/' ), 'home', Caidel_Html_To_Markdown::decode( get_bloginfo( 'name' ) ), '' ) );

		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $post_type ) {
			if ( 'attachment' === $post_type->name ) {
				continue;
			}

			if ( $post_type->has_archive ) {
				$writer->write_csv_row( 'site/urls.csv', array( get_post_type_archive_link( $post_type->name ), 'archive', $post_type->label, '' ) );
			}

			$paged = 1;

			do {
				$posts = get_posts(
					array(
						'post_type'      => $post_type->name,
						'post_status'    => 'publish',
						'posts_per_page' => 100,
						'paged'          => $paged,
						'orderby'        => 'ID',
						'order'          => 'ASC',
					)
				);

				foreach ( $posts as $post ) {
					if ( '' !== $post->post_password ) {
						continue;
					}

					$writer->write_csv_row(
						'site/urls.csv',
						array( get_permalink( $post ), $post_type->name, Caidel_Html_To_Markdown::decode( get_the_title( $post ) ), mysql2date( DATE_ATOM, $post->post_modified_gmt ) )
					);
				}

				++$paged;
				$found = count( $posts );
			} while ( 100 === $found );
		}

		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $taxonomy ) {
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy->name,
					'hide_empty' => true,
				)
			);

			if ( is_wp_error( $terms ) ) {
				continue;
			}

			foreach ( $terms as $term ) {
				$writer->write_csv_row( 'site/urls.csv', array( get_term_link( $term ), 'term:' . $taxonomy->name, Caidel_Html_To_Markdown::decode( $term->name ), '' ) );
			}
		}
	}

	/**
	 * Copy llms.txt when the site publishes one.
	 *
	 * @param Caidel_Knowledge_Writer $writer Export writer.
	 */
	private function export_llms_txt( Caidel_Knowledge_Writer $writer ) {
		$path = trailingslashit( ABSPATH ) . 'llms.txt';

		if ( ! file_exists( $path ) || ! is_readable( $path ) ) {
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$contents = file_get_contents( $path );

		if ( false !== $contents ) {
			$writer->add_string( 'site/llms.txt', $contents );
		}
	}

	/**
	 * The robots.txt a crawler would receive.
	 *
	 * @return string
	 */
	private function robots_txt() {
		$path = trailingslashit( ABSPATH ) . 'robots.txt';

		if ( file_exists( $path ) && is_readable( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$contents = file_get_contents( $path );

			if ( false !== $contents ) {
				return $contents;
			}
		}

		$public = get_option( 'blog_public' );
		$output = "User-agent: *\n";

		if ( $public ) {
			$site_url = wp_parse_url( site_url() );
			$path     = ( ! empty( $site_url['path'] ) ) ? $site_url['path'] : '';

			$output .= "Disallow: $path/wp-admin/\n";
			$output .= "Allow: $path/wp-admin/admin-ajax.php\n";
		} else {
			$output .= "Disallow: /\n";
		}

		return (string) apply_filters( 'robots_txt', $output, $public );
	}

	/**
	 * URL of the XML sitemap index, when one is available.
	 *
	 * @return string
	 */
	private function sitemap_url() {
		if ( function_exists( 'wp_sitemaps_get_server' ) ) {
			$server = wp_sitemaps_get_server();

			if ( $server && $server->sitemaps_enabled() ) {
				return (string) $server->index->get_index_url();
			}
		}

		return '';
	}
}
