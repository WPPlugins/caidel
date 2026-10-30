<?php
/**
 * The merchant's rules for the assistant: instructions and private policies.
 *
 * Stored as a non-public post type rather than in the settings option. A rule
 * is text a person wrote and may be asked to account for, so it wants what
 * posts already give — an author, a modified date, revisions — and none of what
 * a post type normally brings: no menu, no editor, no REST route, no archive.
 * The Agents screen is its only interface.
 *
 * Two kinds, one shape. An *instruction* is a direction to the advice model —
 * "always ask about skin type before recommending a serum" — read into the
 * prompt at answer time and, for the global one, published to external agents.
 * A *policy* is private guidance — the returns exception, the note on which
 * supplier is slow — indexed so the model can read it and never returned by a
 * public route or cited to a shopper. docs/agents/ carries the design; this
 * carries the caps, the storage and the wire record.
 *
 * Scope is stored explicitly as `all`, `none` or `categories`. An empty list of
 * categories could mean "everywhere" or "paused", and a rule that reads
 * either way is exactly the rule the spec forbids.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Storage, validation and the sync record for agent rules.
 */
final class Caidel_Agent_Rules {

	/**
	 * Post type holding every rule.
	 */
	const POST_TYPE = 'caidel_rule';

	/**
	 * Nonce action for the Agents screen.
	 */
	const NONCE = 'caidel_rules';

	/**
	 * Meta: `instruction`, `policy` or `preference`.
	 */
	const TYPE_META = '_caidel_rule_type';

	/**
	 * Meta: `all`, `none` or `categories`.
	 */
	const SCOPE_META = '_caidel_scope';

	/**
	 * Meta: product category term ids the rule is scoped to.
	 */
	const TERMS_META = '_caidel_scope_terms';

	/**
	 * Meta keys a ranking preference adds to the rule post.
	 *
	 * A preference is structured, never prose (decision D-5): which property
	 * it favours, how strongly, and — for the category control — which
	 * categories. The post content stays empty; `scope` and `terms` say when
	 * it applies, exactly as for an instruction.
	 */
	const CONTROL_META  = '_caidel_pref_control';
	const STRENGTH_META = '_caidel_pref_strength';
	const TARGETS_META  = '_caidel_pref_targets';

	/**
	 * The four things a preference can favour, and what each moves by.
	 *
	 * The backend moves a matching product up 1, 3 or 5 places for light,
	 * medium or strong, never past a clearly better match, and never adds a
	 * product (decision D-6). The numbers are the backend's; the plugin only
	 * names them so the screen can say what "strong" means.
	 */
	const CONTROLS  = array( 'bundles', 'on_sale', 'category', 'in_stock' );
	const STRENGTHS = array( 'light', 'medium', 'strong' );

	/**
	 * Preferences a shop may hold. Enough for a season; few enough that the
	 * combined allowance stays explainable.
	 */
	const MAX_PREFERENCES = 10;

	/**
	 * Characters allowed in the global instruction.
	 *
	 * From prefill share, not the deadline: this plus two category instructions
	 * is ~250 tokens against a ~300-token prompt. The backend truncates again
	 * at the same lengths, so a record that bypassed this screen cannot inflate
	 * the prompt.
	 */
	const GLOBAL_CHARS = 400;

	/**
	 * Characters allowed in a category-scoped instruction.
	 */
	const CATEGORY_CHARS = 300;

	/**
	 * Characters allowed in one private policy.
	 */
	const POLICY_CHARS = 12000;

	/**
	 * Private policies a shop may hold.
	 */
	const MAX_POLICIES = 20;

	/**
	 * Register the post type, the AJAX handlers and the delete hooks.
	 */
	public static function register() {
		add_action( 'init', array( __CLASS__, 'register_post_type' ) );
		add_action( 'wp_ajax_caidel_rule_save', array( __CLASS__, 'ajax_save_rule' ) );
		add_action( 'wp_ajax_caidel_rule_delete', array( __CLASS__, 'ajax_delete_rule' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'on_before_delete' ), 10, 1 );
	}

	/**
	 * The post type: invisible everywhere except this plugin's own screen.
	 */
	public static function register_post_type() {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array(
					'name'          => __( 'Agent rules', 'caidel' ),
					'singular_name' => __( 'Agent rule', 'caidel' ),
				),
				'public'              => false,
				'show_ui'             => false,
				'show_in_menu'        => false,
				'show_in_rest'        => false,
				'exclude_from_search' => true,
				'publicly_queryable'  => false,
				'query_var'           => false,
				'rewrite'             => false,
				'has_archive'         => false,
				'can_export'          => true,
				'delete_with_user'    => false,
				'supports'            => array( 'title', 'editor', 'author', 'revisions' ),
				'capability_type'     => 'post',
				'map_meta_cap'        => true,
			)
		);
	}

	/**
	 * Published rules of one kind, in the merchant's order.
	 *
	 * @param string $type `instruction`, `policy` or `preference`.
	 * @return WP_Post[]
	 */
	public static function all( $type ) {
		$posts = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => array(
					'menu_order' => 'ASC',
					'ID'         => 'ASC',
				),
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Bounded by MAX_POLICIES and the one-global rule; this is the only query on the type.
				'meta_query'     => array(
					array(
						'key'   => self::TYPE_META,
						'value' => in_array( $type, array( 'instruction', 'policy', 'preference' ), true ) ? $type : 'instruction',
					),
				),
			)
		);

		return is_array( $posts ) ? $posts : array();
	}

	/**
	 * The one published instruction that applies everywhere, or an empty string.
	 *
	 * This is the text llms.txt and the MCP initialize result publish. Per-category
	 * instructions are prompt-only: they have no home in a shop-level document.
	 *
	 * @return string
	 */
	public static function global_instruction() {
		foreach ( self::all( 'instruction' ) as $post ) {
			if ( 'all' === self::scope_of( $post->ID ) ) {
				return mb_substr( trim( (string) $post->post_content ), 0, self::GLOBAL_CHARS );
			}
		}

		return '';
	}

	/**
	 * A rule's kind.
	 *
	 * @param int $post_id Post id.
	 * @return string `instruction`, `policy`, `preference` or empty.
	 */
	public static function type_of( $post_id ) {
		$type = (string) get_post_meta( $post_id, self::TYPE_META, true );

		return in_array( $type, array( 'instruction', 'policy', 'preference' ), true ) ? $type : '';
	}

	/**
	 * A preference's control, strength and target categories.
	 *
	 * @param int $post_id Post id.
	 * @return array `control`, `strength`, `targets`.
	 */
	public static function preference_of( $post_id ) {
		$control  = (string) get_post_meta( $post_id, self::CONTROL_META, true );
		$strength = (string) get_post_meta( $post_id, self::STRENGTH_META, true );
		$targets  = get_post_meta( $post_id, self::TARGETS_META, true );

		return array(
			'control'  => in_array( $control, self::CONTROLS, true ) ? $control : '',
			'strength' => in_array( $strength, self::STRENGTHS, true ) ? $strength : 'medium',
			'targets'  => is_array( $targets ) ? array_values( array_filter( array_map( 'absint', $targets ) ) ) : array(),
		);
	}

	/**
	 * What a control is called on the screen and in the assistant's disclosure.
	 *
	 * @param string $control Control key.
	 * @return string
	 */
	public static function control_label( $control ) {
		$labels = array(
			'bundles'  => __( 'Bundles and sets first', 'caidel' ),
			'on_sale'  => __( 'Products on sale first', 'caidel' ),
			'category' => __( 'A category first', 'caidel' ),
			'in_stock' => __( 'In-stock products first', 'caidel' ),
		);

		return isset( $labels[ $control ] ) ? $labels[ $control ] : (string) $control;
	}

	/**
	 * What a strength means, in places.
	 *
	 * @param string $strength Strength key.
	 * @return string
	 */
	public static function strength_label( $strength ) {
		$labels = array(
			'light'  => __( 'Light — a nudge', 'caidel' ),
			'medium' => __( 'Medium — a clear lean', 'caidel' ),
			'strong' => __( 'Strong — as far as it can go', 'caidel' ),
		);

		return isset( $labels[ $strength ] ) ? $labels[ $strength ] : (string) $strength;
	}

	/**
	 * A rule's scope, defaulting to paused rather than to everywhere.
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	public static function scope_of( $post_id ) {
		$scope = (string) get_post_meta( $post_id, self::SCOPE_META, true );

		return in_array( $scope, array( 'all', 'none', 'categories' ), true ) ? $scope : 'none';
	}

	/**
	 * Category term ids a rule is scoped to.
	 *
	 * @param int $post_id Post id.
	 * @return int[]
	 */
	public static function terms_of( $post_id ) {
		$terms = get_post_meta( $post_id, self::TERMS_META, true );

		return is_array( $terms ) ? array_values( array_filter( array_map( 'absint', $terms ) ) ) : array();
	}

	/**
	 * The record the sync channel sends for a rule.
	 *
	 * Text for an instruction, body for a policy; scope and category ids for
	 * both, with paths alongside for a human reading the corpus. No URL and no
	 * policy type on purpose — a policy with a URL is something the backend
	 * could cite, and a policy type would put it through the public-page rules.
	 *
	 * @param WP_Post $post Rule.
	 * @return array|null Null when the post is not a published rule.
	 */
	public static function record( $post ) {
		if ( ! $post instanceof WP_Post || self::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status ) {
			return null;
		}

		$type = self::type_of( $post->ID );

		if ( '' === $type ) {
			return null;
		}

		$record = array(
			'title'          => get_the_title( $post ),
			'scope'          => self::scope_of( $post->ID ),
			'category_ids'   => self::terms_of( $post->ID ),
			'category_paths' => self::term_paths( self::terms_of( $post->ID ) ),
			'priority'       => (int) $post->menu_order,
			'updated_at'     => mysql2date( DATE_ATOM, $post->post_modified_gmt, false ),
			'updated_by'     => self::editor_name( $post ),
		);

		$text = trim( (string) $post->post_content );

		if ( 'preference' === $type ) {
			$preference = self::preference_of( $post->ID );

			if ( '' === $preference['control'] ) {
				return null;
			}

			$record['control']      = $preference['control'];
			$record['strength']     = $preference['strength'];
			$record['target_ids']   = $preference['targets'];
			$record['target_paths'] = self::term_paths( $preference['targets'] );
		} elseif ( 'instruction' === $type ) {
			$record['text'] = $text;
		} else {
			$record['body'] = $text;
		}

		return $record;
	}

	/**
	 * Validate a submitted rule against the caps.
	 *
	 * Refuses rather than truncates. A merchant who pasted 450 characters should
	 * be told, not have their last sentence dropped silently and find out from
	 * the assistant's behaviour.
	 *
	 * @param array  $input      Raw fields: title, text, scope, terms, priority;
	 *                           control, strength, targets for a preference.
	 * @param string $type       `instruction`, `policy` or `preference`.
	 * @param int    $exclude_id The rule being edited, so it does not count against itself.
	 * @return array|WP_Error Clean fields, or why not.
	 */
	public static function sanitize( array $input, $type, $exclude_id = 0 ) {
		$text  = isset( $input['text'] ) ? trim( self::plain( $input['text'] ) ) : '';
		$scope = isset( $input['scope'] ) ? (string) $input['scope'] : 'none';
		$terms = isset( $input['terms'] ) && is_array( $input['terms'] ) ? array_values( array_filter( array_map( 'absint', $input['terms'] ) ) ) : array();
		$title = isset( $input['title'] ) ? sanitize_text_field( wp_unslash( $input['title'] ) ) : '';

		if ( ! in_array( $scope, array( 'all', 'none', 'categories' ), true ) ) {
			return new WP_Error( 'caidel_rule_scope', __( 'Choose where this applies: everywhere, nowhere, or selected categories.', 'caidel' ) );
		}

		if ( 'preference' === $type ) {
			return self::sanitize_preference( $input, $scope, $terms, $title, $exclude_id );
		}

		if ( 'categories' === $scope ) {
			$terms = array_values(
				array_filter(
					$terms,
					static function ( $term_id ) {
						return term_exists( $term_id, 'product_cat' );
					}
				)
			);

			if ( ! $terms ) {
				return new WP_Error( 'caidel_rule_terms', __( 'Pick at least one category, or choose "Everywhere".', 'caidel' ) );
			}
		} else {
			$terms = array();
		}

		if ( '' === $text ) {
			return new WP_Error( 'caidel_rule_empty', __( 'Write something first.', 'caidel' ) );
		}

		$length = mb_strlen( $text );

		if ( 'instruction' === $type ) {
			$cap = 'categories' === $scope ? self::CATEGORY_CHARS : self::GLOBAL_CHARS;

			if ( $length > $cap ) {
				return new WP_Error(
					'caidel_rule_length',
					sprintf(
						/* translators: 1: characters allowed, 2: characters written. */
						__( 'An instruction can be at most %1$d characters here; this one is %2$d. Shorter instructions are followed more reliably.', 'caidel' ),
						$cap,
						$length
					)
				);
			}

			if ( 'all' === $scope ) {
				foreach ( self::all( 'instruction' ) as $other ) {
					if ( (int) $other->ID !== (int) $exclude_id && 'all' === self::scope_of( $other->ID ) ) {
						return new WP_Error( 'caidel_rule_global', __( 'There is already an instruction that applies everywhere. Edit that one, or scope this one to categories.', 'caidel' ) );
					}
				}
			}

			$title = '' === $title ? mb_substr( $text, 0, 60 ) : $title;
		} else {
			if ( $length > self::POLICY_CHARS ) {
				return new WP_Error(
					'caidel_rule_length',
					sprintf(
						/* translators: 1: characters allowed, 2: characters written. */
						__( 'A policy can be at most %1$d characters; this one is %2$d. Split it, or keep the part the assistant needs.', 'caidel' ),
						self::POLICY_CHARS,
						$length
					)
				);
			}

			if ( '' === $title ) {
				return new WP_Error( 'caidel_rule_title', __( 'Give the policy a label so you can find it again.', 'caidel' ) );
			}

			$others = 0;

			foreach ( self::all( 'policy' ) as $other ) {
				if ( (int) $other->ID !== (int) $exclude_id ) {
					++$others;
				}
			}

			if ( $others >= self::MAX_POLICIES ) {
				return new WP_Error(
					'caidel_rule_count',
					sprintf(
						/* translators: %d: policies allowed. */
						__( 'Up to %d private policies can be held. Delete or merge one first.', 'caidel' ),
						self::MAX_POLICIES
					)
				);
			}
		}

		return array(
			'title'    => $title,
			'text'     => $text,
			'scope'    => $scope,
			'terms'    => $terms,
			'priority' => isset( $input['priority'] ) ? max( 0, min( 999, (int) $input['priority'] ) ) : 0,
		);
	}

	/**
	 * Validate a ranking preference.
	 *
	 * No text at all: the whole point of a preference is that it is a
	 * property and a strength, not a sentence. The title is written for the
	 * merchant when they leave it blank, from the control and the categories.
	 *
	 * @param array  $input      Raw fields.
	 * @param string $scope      Validated scope.
	 * @param int[]  $terms      Scope categories as submitted.
	 * @param string $title      Sanitised title.
	 * @param int    $exclude_id The rule being edited.
	 * @return array|WP_Error
	 */
	private static function sanitize_preference( array $input, $scope, array $terms, $title, $exclude_id ) {
		$control  = isset( $input['control'] ) ? sanitize_key( (string) $input['control'] ) : '';
		$strength = isset( $input['strength'] ) ? sanitize_key( (string) $input['strength'] ) : 'medium';
		$targets  = isset( $input['targets'] ) && is_array( $input['targets'] ) ? array_values( array_filter( array_map( 'absint', $input['targets'] ) ) ) : array();

		if ( ! in_array( $control, self::CONTROLS, true ) ) {
			return new WP_Error( 'caidel_rule_control', __( 'Choose what to favour: bundles, products on sale, a category, or in-stock products.', 'caidel' ) );
		}

		if ( ! in_array( $strength, self::STRENGTHS, true ) ) {
			$strength = 'medium';
		}

		$exists = static function ( $term_id ) {
			return term_exists( $term_id, 'product_cat' );
		};

		if ( 'category' === $control ) {
			$targets = array_values( array_filter( $targets, $exists ) );

			if ( ! $targets ) {
				return new WP_Error( 'caidel_rule_targets', __( 'Pick the category to favour.', 'caidel' ) );
			}
		} else {
			$targets = array();
		}

		if ( 'categories' === $scope ) {
			$terms = array_values( array_filter( $terms, $exists ) );

			if ( ! $terms ) {
				return new WP_Error( 'caidel_rule_terms', __( 'Pick at least one category, or choose "Everywhere".', 'caidel' ) );
			}
		} else {
			$terms = array();
		}

		$others = 0;

		foreach ( self::all( 'preference' ) as $other ) {
			if ( (int) $other->ID !== (int) $exclude_id ) {
				++$others;
			}
		}

		if ( $others >= self::MAX_PREFERENCES ) {
			return new WP_Error(
				'caidel_rule_count',
				sprintf(
					/* translators: %d: preferences allowed. */
					__( 'Up to %d ranking preferences can be held. Delete or merge one first.', 'caidel' ),
					self::MAX_PREFERENCES
				)
			);
		}

		if ( '' === $title ) {
			$title = self::control_label( $control );

			if ( 'category' === $control ) {
				$paths = self::term_paths( $targets );
				$title = $paths ? sprintf(
					/* translators: %s: category names. */
					__( '%s first', 'caidel' ),
					implode( ', ', $paths )
				) : $title;
			}
		}

		return array(
			'title'    => $title,
			'text'     => '',
			'scope'    => $scope,
			'terms'    => $terms,
			'priority' => isset( $input['priority'] ) ? max( 0, min( 999, (int) $input['priority'] ) ) : 0,
			'control'  => $control,
			'strength' => $strength,
			'targets'  => $targets,
		);
	}

	/**
	 * Save a rule from the Agents screen.
	 */
	public static function ajax_save_rule() {
		check_ajax_referer( self::NONCE, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'caidel' ) ), 403 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by check_ajax_referer() above.
		$type    = isset( $_POST['rule_type'] ) ? sanitize_key( wp_unslash( $_POST['rule_type'] ) ) : 'instruction';
		$type    = in_array( $type, array( 'instruction', 'policy', 'preference' ), true ) ? $type : 'instruction';
		$rule_id = isset( $_POST['rule_id'] ) ? absint( $_POST['rule_id'] ) : 0;
		$input   = array(
			'title'    => isset( $_POST['title'] ) ? (string) $_POST['title'] : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitize() handles it.
			'text'     => isset( $_POST['text'] ) ? (string) $_POST['text'] : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitize() handles it.
			'scope'    => isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : 'none',
			'terms'    => isset( $_POST['terms'] ) && is_array( $_POST['terms'] ) ? array_map( 'absint', wp_unslash( $_POST['terms'] ) ) : array(),
			'priority' => isset( $_POST['priority'] ) ? (int) $_POST['priority'] : 0,
			'control'  => isset( $_POST['control'] ) ? sanitize_key( wp_unslash( $_POST['control'] ) ) : '',
			'strength' => isset( $_POST['strength'] ) ? sanitize_key( wp_unslash( $_POST['strength'] ) ) : 'medium',
			'targets'  => isset( $_POST['targets'] ) && is_array( $_POST['targets'] ) ? array_map( 'absint', wp_unslash( $_POST['targets'] ) ) : array(),
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( $rule_id && ( self::POST_TYPE !== get_post_type( $rule_id ) || self::type_of( $rule_id ) !== $type ) ) {
			wp_send_json_error( array( 'message' => __( 'That rule no longer exists.', 'caidel' ) ) );
		}

		$clean = self::sanitize( $input, $type, $rule_id );

		if ( is_wp_error( $clean ) ) {
			wp_send_json_error( array( 'message' => $clean->get_error_message() ) );
		}

		$saved = self::persist( $rule_id, $type, $clean );

		if ( is_wp_error( $saved ) ) {
			wp_send_json_error( array( 'message' => $saved->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				'id'      => $saved,
				'message' => Caidel_Sync_Signup::is_connected()
					? __( 'Saved. It reaches the assistant on the next sync run, usually within the hour.', 'caidel' )
					: __( 'Saved. It will be sent when this shop is connected to CAIDEL.', 'caidel' ),
			)
		);
	}

	/**
	 * Delete a rule from the Agents screen.
	 */
	public static function ajax_delete_rule() {
		check_ajax_referer( self::NONCE, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'caidel' ) ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by check_ajax_referer() above.
		$rule_id = isset( $_POST['rule_id'] ) ? absint( $_POST['rule_id'] ) : 0;
		$removed = self::remove( $rule_id );

		if ( is_wp_error( $removed ) ) {
			wp_send_json_error( array( 'message' => $removed->get_error_message() ) );
		}

		wp_send_json_success( array( 'message' => __( 'Deleted. The assistant stops using it on the next sync run.', 'caidel' ) ) );
	}

	/**
	 * Remove a rule, from the screen or the admin REST route.
	 *
	 * @param int $rule_id Post id.
	 * @return true|WP_Error
	 */
	public static function remove( $rule_id ) {
		$rule_id = absint( $rule_id );

		if ( ! $rule_id || self::POST_TYPE !== get_post_type( $rule_id ) ) {
			return new WP_Error( 'caidel_rule_missing', __( 'That rule no longer exists.', 'caidel' ) );
		}

		$type = self::type_of( $rule_id );

		// Queued before the row goes, because a delete never reads the post and
		// the kind is meta on it. Trash rather than delete: the post stays
		// recoverable, which is the audit trail instructions.md asks for.
		if ( '' !== $type ) {
			Caidel_Sync_Outbox::queue( $type, $rule_id, 'delete' );
		}

		if ( ! wp_trash_post( $rule_id ) ) {
			return new WP_Error( 'caidel_rule_delete', __( 'Could not delete that rule.', 'caidel' ) );
		}

		delete_transient( 'caidel_rules_global' );

		return true;
	}

	/**
	 * A rule is being removed for good, by any route.
	 *
	 * Meta is still readable here; after this hook it is not.
	 *
	 * @param int $post_id Post id.
	 */
	public static function on_before_delete( $post_id ) {
		if ( self::POST_TYPE !== get_post_type( $post_id ) ) {
			return;
		}

		$type = self::type_of( $post_id );

		if ( '' !== $type ) {
			Caidel_Sync_Outbox::queue( $type, absint( $post_id ), 'delete' );
		}
	}

	/**
	 * Remove every rule. Called from uninstall.php.
	 */
	public static function uninstall() {
		$ids = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);

		foreach ( is_array( $ids ) ? $ids : array() as $post_id ) {
			wp_delete_post( (int) $post_id, true );
		}
	}

	/**
	 * Write a validated rule and queue it.
	 *
	 * Public so the admin REST route shares it with the screen; `sanitize()`
	 * is the only way to a `$clean` array either way.
	 *
	 * @param int    $rule_id Existing rule, or 0.
	 * @param string $type    `instruction`, `policy` or `preference`.
	 * @param array  $clean   Output of sanitize().
	 * @return int|WP_Error Post id.
	 */
	public static function persist( $rule_id, $type, array $clean ) {
		$data = array(
			'post_type'    => self::POST_TYPE,
			'post_status'  => 'publish',
			'post_title'   => $clean['title'],
			'post_content' => $clean['text'],
			'menu_order'   => $clean['priority'],
		);

		if ( $rule_id ) {
			$data['ID'] = $rule_id;
			$saved      = wp_update_post( wp_slash( $data ), true );
		} else {
			$data['post_author'] = get_current_user_id();
			$saved               = wp_insert_post( wp_slash( $data ), true );
		}

		if ( is_wp_error( $saved ) || ! $saved ) {
			return is_wp_error( $saved ) ? $saved : new WP_Error( 'caidel_rule_save', __( 'Could not save that rule.', 'caidel' ) );
		}

		update_post_meta( $saved, self::TYPE_META, $type );
		update_post_meta( $saved, self::SCOPE_META, $clean['scope'] );
		update_post_meta( $saved, self::TERMS_META, $clean['terms'] );

		if ( 'preference' === $type ) {
			update_post_meta( $saved, self::CONTROL_META, $clean['control'] );
			update_post_meta( $saved, self::STRENGTH_META, $clean['strength'] );
			update_post_meta( $saved, self::TARGETS_META, $clean['targets'] );
		}
		// wp_update_post() does not record the editor; edit_post() does, and this
		// is not going through it. The audit line on the screen reads this.
		update_post_meta( $saved, '_edit_last', get_current_user_id() );

		Caidel_Sync_Outbox::queue( $type, (int) $saved );

		// llms.txt and the MCP initialize text carry the global instruction.
		delete_transient( 'caidel_rules_global' );

		return (int) $saved;
	}

	/**
	 * Who last touched a rule, for the audit line.
	 *
	 * @param WP_Post $post Rule.
	 * @return string
	 */
	public static function editor_name( $post ) {
		$user_id = (int) get_post_meta( $post->ID, '_edit_last', true );
		$user_id = $user_id ? $user_id : (int) $post->post_author;
		$user    = $user_id ? get_userdata( $user_id ) : false;

		return $user ? $user->display_name : '';
	}

	/**
	 * "Parent > Child" for each category id, in the same order.
	 *
	 * @param int[] $term_ids Term ids.
	 * @return string[]
	 */
	public static function term_paths( array $term_ids ) {
		if ( ! $term_ids ) {
			return array();
		}

		if ( ! class_exists( 'Caidel_Knowledge_Products' ) ) {
			require_once dirname( __DIR__ ) . '/knowledge/class-caidel-html-to-markdown.php';
			require_once dirname( __DIR__ ) . '/knowledge/class-caidel-knowledge-products.php';
		}

		$paths = array();

		foreach ( $term_ids as $term_id ) {
			$term = get_term( $term_id, 'product_cat' );

			if ( $term instanceof WP_Term ) {
				$paths[] = Caidel_Knowledge_Products::term_path( $term );
			}
		}

		return $paths;
	}

	/**
	 * Text as a person typed it: unslashed, tags stripped, line breaks kept.
	 *
	 * @param string $raw Submitted value.
	 * @return string
	 */
	private static function plain( $raw ) {
		$text = wp_strip_all_tags( wp_unslash( (string) $raw ), false );
		$text = str_replace( array( "\r\n", "\r" ), "\n", $text );

		return preg_replace( "/\n{3,}/", "\n\n", $text );
	}
}
