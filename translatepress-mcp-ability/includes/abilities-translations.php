<?php
/**
 * Translation coverage and translation-string read abilities.
 *
 * TranslatePress stores one dictionary table per translation language
 * (original + translated text + status), one shared table of original
 * strings, and a meta table that links originals found inside a post's
 * content/title to that post (meta_key "post_parent_id"). Strings are only
 * recorded once a page has been rendered in a language, so "untranslated"
 * here counts both strings with an empty translation and strings that have
 * never been seen in that language.
 */

namespace TRPMCPAbility;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Translations {

	const STATUS_FILTERS = array( 'all', 'translated', 'untranslated', 'machine', 'human' );

	public static function register(): void {
		$ns = Plugin::CATEGORY;

		$language = array(
			'type'        => 'string',
			'description' => __( 'Translation language code, e.g. "tr_TR". Optional when the site has exactly one translation language besides the default.', 'translatepress-mcp-ability' ),
		);
		$status   = array(
			'type'        => 'string',
			'enum'        => self::STATUS_FILTERS,
			'default'     => 'all',
			'description' => __( 'Filter by translation state. "machine" and "human" only include strings that actually have a translation.', 'translatepress-mcp-ability' ),
		);
		$total    = array(
			'type'        => 'boolean',
			'default'     => false,
			'description' => __( 'Also return the total number of matching rows (an extra COUNT query).', 'translatepress-mcp-ability' ),
		);
		$rows     = array(
			'type'       => 'object',
			'properties' => array(
				'items'    => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
				'page'     => array( 'type' => 'integer' ),
				'per_page' => array( 'type' => 'integer' ),
				'total'    => array( 'type' => array( 'integer', 'null' ) ),
			),
		);

		wp_register_ability(
			"{$ns}/get-translation-coverage",
			array(
				'label'               => __( 'Get translation coverage', 'translatepress-mcp-ability' ),
				'description'         => __( 'How much is translated, per language. Without "id"/"post_type": site-wide counts of original strings and translated/machine/human strings, plus gettext (theme and plugin text) counts. With "id": counts for the strings inside that post\'s content and title. With "post_type": the same per-post counts for a page of published entries. TranslatePress records a post\'s strings only after the post has been viewed in a translation language, and links them to the post at most once a day; a post with linked_strings=0 has not been scanned yet. Menus, headers, footers and widgets are site-wide strings and are not linked to any post.', 'translatepress-mcp-ability' ),
				'category'            => $ns,
				'input_schema'        => array(
					'type'                 => array( 'object', 'null' ),
					'properties'           => array_merge(
						array(
							'language'  => array(
								'type'        => 'string',
								'description' => __( 'Limit to one translation language. Default: every translation language except the default one.', 'translatepress-mcp-ability' ),
							),
							'id'        => array(
								'type'        => 'integer',
								'minimum'     => 1,
								'description' => __( 'Post/page ID for single-post coverage.', 'translatepress-mcp-ability' ),
							),
							'post_type' => array(
								'type'        => 'string',
								'description' => __( 'List per-post coverage for published entries of this post type (e.g. "page", "post").', 'translatepress-mcp-ability' ),
							),
						),
						Plugin::pagination_schema()
					),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'mode'      => array( 'type' => 'string' ),
						'languages' => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
						'post'      => array( 'type' => 'object' ),
						'items'     => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
						'page'      => array( 'type' => 'integer' ),
						'per_page'  => array( 'type' => 'integer' ),
						'total'     => array( 'type' => 'integer' ),
					),
				),
				'execute_callback'    => array( __CLASS__, 'cb_get_coverage' ),
				'permission_callback' => array( Plugin::class, 'permission_translate_post' ),
				'meta'                => Plugin::meta( true, false, true ),
			)
		);

		wp_register_ability(
			"{$ns}/list-post-translations",
			array(
				'label'               => __( 'List a post\'s translations in one language', 'translatepress-mcp-ability' ),
				'description'         => __( 'Lists the strings TranslatePress linked to a post\'s content and title, with their translation in one language and its state (not_translated, machine_translated, human_reviewed, similar_translated). discovered=false means the string has never been seen in that language. Only content/title strings are linked to a post; use search-translations for menus, headers and other site-wide text.', 'translatepress-mcp-ability' ),
				'category'            => $ns,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array_merge(
						array(
							'id'       => array(
								'type'        => 'integer',
								'minimum'     => 1,
								'description' => __( 'Post/page ID.', 'translatepress-mcp-ability' ),
							),
							'language' => $language,
							'status'   => $status,
						),
						Plugin::pagination_schema()
					),
					'required'             => array( 'id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'id'             => array( 'type' => 'integer' ),
						'language'       => array( 'type' => 'string' ),
						'linked_strings' => array( 'type' => 'integer' ),
						'items'          => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
						'page'           => array( 'type' => 'integer' ),
						'per_page'       => array( 'type' => 'integer' ),
						'total'          => array( 'type' => 'integer' ),
					),
				),
				'execute_callback'    => array( __CLASS__, 'cb_list_post_translations' ),
				'permission_callback' => array( Plugin::class, 'permission_translate_required_post' ),
				'meta'                => Plugin::meta( true, false, true ),
			)
		);

		wp_register_ability(
			"{$ns}/search-translations",
			array(
				'label'               => __( 'Search translations', 'translatepress-mcp-ability' ),
				'description'         => __( 'Searches the TranslatePress dictionary (page content, menus, titles and every other string TranslatePress has seen on the front end) by substring in the original text, the translation or both. Searches every translation language unless "language" is given. Retired translation blocks are excluded.', 'translatepress-mcp-ability' ),
				'category'            => $ns,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array_merge(
						array(
							'search'        => array(
								'type'        => 'string',
								'minLength'   => 2,
								'description' => __( 'Substring to look for (case sensitivity follows the database collation).', 'translatepress-mcp-ability' ),
							),
							'in'            => array(
								'type'        => 'string',
								'enum'        => array( 'original', 'translated', 'both' ),
								'default'     => 'both',
								'description' => __( 'Where to search.', 'translatepress-mcp-ability' ),
							),
							'language'      => array(
								'type'        => 'string',
								'description' => __( 'Limit to one translation language. Default: all translation languages except the default one.', 'translatepress-mcp-ability' ),
							),
							'status'        => $status,
							'include_total' => $total,
						),
						Plugin::pagination_schema()
					),
					'required'             => array( 'search' ),
					'additionalProperties' => false,
				),
				'output_schema'       => $rows,
				'execute_callback'    => array( __CLASS__, 'cb_search_translations' ),
				'permission_callback' => array( Plugin::class, 'permission_translate' ),
				'meta'                => Plugin::meta( true, false, true ),
			)
		);

		wp_register_ability(
			"{$ns}/list-gettext-translations",
			array(
				'label'               => __( 'List gettext translations', 'translatepress-mcp-ability' ),
				'description'         => __( 'Lists theme and plugin interface strings (gettext) TranslatePress has recorded for a language, with their translation and state. translated_in_language_file means the translation came from a .mo/.l10n.php file. Filter by text domain and substring. Strings appear only after they were rendered in that language. Each row keeps its own copy of the original text; when the shared gettext original that original_id points to has different text, it is returned as original_from_original_id (an inconsistent link).', 'translatepress-mcp-ability' ),
				'category'            => $ns,
				'input_schema'        => array(
					'type'                 => array( 'object', 'null' ),
					'properties'           => array_merge(
						array(
							'language'      => array(
								'type'        => 'string',
								'description' => __( 'Language code; the default language is allowed here. Optional when exactly one translation language exists besides the default.', 'translatepress-mcp-ability' ),
							),
							'domain'        => array(
								'type'        => 'string',
								'description' => __( 'Text domain, e.g. "woocommerce" or "generatepress".', 'translatepress-mcp-ability' ),
							),
							'search'        => array(
								'type'        => 'string',
								'description' => __( 'Substring in the original or the translation.', 'translatepress-mcp-ability' ),
							),
							'status'        => $status,
							'include_total' => $total,
						),
						Plugin::pagination_schema()
					),
					'additionalProperties' => false,
				),
				'output_schema'       => $rows,
				'execute_callback'    => array( __CLASS__, 'cb_list_gettext' ),
				'permission_callback' => array( Plugin::class, 'permission_translate' ),
				'meta'                => Plugin::meta( true, false, true ),
			)
		);
	}

	// ---------------------------------------------------------------------
	// Coverage
	// ---------------------------------------------------------------------

	/** @return string[]|\WP_Error */
	private static function coverage_languages( array $input ) {
		if ( ! empty( $input['language'] ) ) {
			$language = Plugin::resolve_language( $input );
			return is_wp_error( $language ) ? $language : array( $language );
		}
		return Plugin::secondary_languages();
	}

	/** Translated-string condition on dictionary alias d. */
	private static function translated_sql(): string {
		return Plugin::status_condition( 'translated', 'd' );
	}

	public static function cb_get_coverage( $input ) {
		global $wpdb;
		$input     = is_array( $input ) ? $input : array();
		$languages = self::coverage_languages( $input );
		if ( is_wp_error( $languages ) ) {
			return $languages;
		}
		$names = Plugin::language_names( $languages );
		$query = Plugin::component( 'query' );
		$meta  = Plugin::table_if_exists( $query->get_table_name_for_original_meta() );
		$tr    = self::translated_sql();
		$live  = 'COALESCE(d.block_type, 0) <> ' . Plugin::BLOCK_TYPE_DEPRECATED;

		// Single post.
		if ( ! empty( $input['id'] ) ) {
			$id = Plugin::resolve_id( $input );
			if ( is_wp_error( $id ) ) {
				return $id;
			}
			$per_language = array();
			$linked       = $meta ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT original_id) FROM `{$meta}` WHERE meta_key = 'post_parent_id' AND meta_value = %s", (string) $id ) ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( $languages as $language ) {
				$dict   = Plugin::dictionary_table( $language );
				$counts = array( 'translated' => 0, 'machine' => 0, 'human' => 0 );
				if ( $dict && $linked ) {
					$row    = $wpdb->get_row( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$wpdb->prepare(
							"SELECT COUNT(DISTINCT CASE WHEN {$tr} THEN m.original_id END) AS translated,
								COUNT(DISTINCT CASE WHEN {$tr} AND d.status = 1 THEN m.original_id END) AS machine,
								COUNT(DISTINCT CASE WHEN {$tr} AND d.status = 2 THEN m.original_id END) AS human
							FROM `{$meta}` m LEFT JOIN `{$dict}` d ON d.original_id = m.original_id AND {$live}
							WHERE m.meta_key = 'post_parent_id' AND m.meta_value = %s",
							(string) $id
						),
						ARRAY_A
					);
					$counts = array_map( 'intval', (array) $row );
				}
				$per_language[] = array(
					'language'     => $language,
					'name'         => (string) ( $names[ $language ] ?? $language ),
					'translated'   => (int) ( $counts['translated'] ?? 0 ),
					'machine'      => (int) ( $counts['machine'] ?? 0 ),
					'human'        => (int) ( $counts['human'] ?? 0 ),
					'untranslated' => max( 0, $linked - (int) ( $counts['translated'] ?? 0 ) ),
				);
			}
			$post = get_post( $id );
			return array(
				'mode'      => 'post',
				'post'      => array(
					'id'             => $id,
					'title'          => get_the_title( $post ),
					'post_type'      => $post->post_type,
					'status'         => $post->post_status,
					'linked_strings' => $linked,
					'scanned'        => $linked > 0,
				),
				'languages' => $per_language,
			);
		}

		// A page of posts of one type.
		if ( ! empty( $input['post_type'] ) ) {
			$post_type = sanitize_key( (string) $input['post_type'] );
			if ( ! post_type_exists( $post_type ) ) {
				return new \WP_Error( 'unknown_post_type', __( 'Unknown post type.', 'translatepress-mcp-ability' ) );
			}
			list( $page, $per_page ) = Plugin::pagination( $input );
			$q   = new \WP_Query(
				array(
					'post_type'      => $post_type,
					'post_status'    => 'publish',
					'posts_per_page' => $per_page,
					'paged'          => $page,
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'fields'         => 'ids',
					'no_found_rows'  => false,
				)
			);
			$ids = array_map( 'intval', $q->posts );

			$linked = array();
			$done   = array();
			if ( $ids && $meta ) {
				$in = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
				$sv = array_map( 'strval', $ids );
				foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT meta_value AS post_id, COUNT(DISTINCT original_id) AS n FROM `{$meta}` WHERE meta_key = 'post_parent_id' AND meta_value IN ({$in}) GROUP BY meta_value", $sv ) ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$linked[ (int) $r->post_id ] = (int) $r->n;
				}
				foreach ( $languages as $language ) {
					$dict = Plugin::dictionary_table( $language );
					if ( ! $dict ) {
						continue;
					}
					$sql = "SELECT m.meta_value AS post_id, COUNT(DISTINCT CASE WHEN {$tr} THEN m.original_id END) AS n
						FROM `{$meta}` m LEFT JOIN `{$dict}` d ON d.original_id = m.original_id AND {$live}
						WHERE m.meta_key = 'post_parent_id' AND m.meta_value IN ({$in}) GROUP BY m.meta_value";
					foreach ( $wpdb->get_results( $wpdb->prepare( $sql, $sv ) ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
						$done[ $language ][ (int) $r->post_id ] = (int) $r->n;
					}
				}
			}

			$items = array();
			foreach ( $ids as $post_id ) {
				$n     = $linked[ $post_id ] ?? 0;
				$langs = array();
				foreach ( $languages as $language ) {
					$t       = $done[ $language ][ $post_id ] ?? 0;
					$langs[] = array(
						'language'     => $language,
						'translated'   => $t,
						'untranslated' => max( 0, $n - $t ),
					);
				}
				$items[] = array(
					'id'             => $post_id,
					'title'          => get_the_title( $post_id ),
					'url'            => get_permalink( $post_id ),
					'linked_strings' => $n,
					'scanned'        => $n > 0,
					'languages'      => $langs,
				);
			}
			return array(
				'mode'     => 'post_type',
				'items'    => $items,
				'page'     => $page,
				'per_page' => $per_page,
				'total'    => (int) $q->found_posts,
			);
		}

		// Site-wide.
		$originals_table = Plugin::table_if_exists( $query->get_table_name_for_original_strings() );
		$gettext_orig    = Plugin::table_if_exists( $query->get_table_name_for_gettext_original_strings() );
		$originals       = $originals_table ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$originals_table}`" ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$gettext_total   = $gettext_orig ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$gettext_orig}`" ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$per_language = array();
		foreach ( $languages as $language ) {
			$dict = Plugin::dictionary_table( $language );
			$c    = array( 'discovered' => 0, 'translated' => 0, 'machine' => 0, 'human' => 0 );
			if ( $dict ) {
				$c = array_map(
					'intval',
					(array) $wpdb->get_row( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						"SELECT COUNT(*) AS discovered,
							SUM(CASE WHEN {$tr} THEN 1 ELSE 0 END) AS translated,
							SUM(CASE WHEN {$tr} AND d.status = 1 THEN 1 ELSE 0 END) AS machine,
							SUM(CASE WHEN {$tr} AND d.status = 2 THEN 1 ELSE 0 END) AS human
						FROM `{$dict}` d WHERE {$live}",
						ARRAY_A
					)
				);
			}
			$gt   = Plugin::gettext_table( $language );
			$g    = $gt ? (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . $gt . '` d WHERE ' . Plugin::status_condition( 'translated', 'd' ) ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$gs   = $gt ? (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . $gt . '`' ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$per_language[] = array(
				'language'     => $language,
				'name'         => (string) ( $names[ $language ] ?? $language ),
				'originals'    => $originals,
				'discovered'   => (int) ( $c['discovered'] ?? 0 ),
				'translated'   => (int) ( $c['translated'] ?? 0 ),
				'machine'      => (int) ( $c['machine'] ?? 0 ),
				'human'        => (int) ( $c['human'] ?? 0 ),
				'untranslated' => max( 0, $originals - (int) ( $c['translated'] ?? 0 ) ),
				'gettext'      => array(
					'originals'  => $gettext_total,
					'seen'       => $gs,
					'translated' => $g,
				),
			);
		}

		return array(
			'mode'      => 'site',
			'languages' => $per_language,
		);
	}

	// ---------------------------------------------------------------------
	// Strings
	// ---------------------------------------------------------------------

	public static function cb_list_post_translations( $input ) {
		global $wpdb;
		$id = Plugin::resolve_id( $input );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$language = Plugin::resolve_language( $input );
		if ( is_wp_error( $language ) ) {
			return $language;
		}
		$filter = in_array( $input['status'] ?? 'all', self::STATUS_FILTERS, true ) ? (string) ( $input['status'] ?? 'all' ) : 'all';
		list( $page, $per_page, $offset ) = Plugin::pagination( $input );

		$query     = Plugin::component( 'query' );
		$meta      = Plugin::table_if_exists( $query->get_table_name_for_original_meta() );
		$originals = Plugin::table_if_exists( $query->get_table_name_for_original_strings() );
		$dict      = Plugin::dictionary_table( $language );
		$base      = array(
			'id'             => $id,
			'language'       => $language,
			'linked_strings' => 0,
			'items'          => array(),
			'page'           => $page,
			'per_page'       => $per_page,
			'total'          => 0,
		);
		if ( ! $meta || ! $originals ) {
			return $base;
		}

		$base['linked_strings'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT original_id) FROM `{$meta}` WHERE meta_key = 'post_parent_id' AND meta_value = %s", (string) $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$join = $dict
			? "LEFT JOIN `{$dict}` d ON d.original_id = m.original_id AND COALESCE(d.block_type, 0) <> " . Plugin::BLOCK_TYPE_DEPRECATED
			: 'LEFT JOIN (SELECT NULL AS id, NULL AS original_id, NULL AS translated, NULL AS status) d ON 1=0';
		$cond = Plugin::status_condition( $filter, 'd' );
		$from = "FROM `{$meta}` m JOIN `{$originals}` o ON o.id = m.original_id {$join}
			WHERE m.meta_key = 'post_parent_id' AND m.meta_value = %s AND {$cond}";

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare( "SELECT m.original_id, o.original, d.id AS dictionary_id, d.translated, d.status {$from} ORDER BY m.original_id ASC LIMIT %d OFFSET %d", (string) $id, $per_page, $offset )
		);
		$base['total'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) {$from}", (string) $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		foreach ( $rows as $r ) {
			$base['items'][] = self::format_row( $r, null );
		}
		return $base;
	}

	public static function cb_search_translations( $input ) {
		global $wpdb;
		$input  = is_array( $input ) ? $input : array();
		$search = (string) ( $input['search'] ?? '' );
		if ( mb_strlen( $search ) < 2 ) {
			return new \WP_Error( 'search_too_short', __( 'Provide "search" with at least 2 characters.', 'translatepress-mcp-ability' ) );
		}
		if ( ! empty( $input['language'] ) ) {
			$language = Plugin::resolve_language( $input );
			if ( is_wp_error( $language ) ) {
				return $language;
			}
			$languages = array( $language );
		} else {
			$languages = Plugin::secondary_languages();
		}
		$filter = in_array( $input['status'] ?? 'all', self::STATUS_FILTERS, true ) ? (string) ( $input['status'] ?? 'all' ) : 'all';
		$in     = in_array( $input['in'] ?? 'both', array( 'original', 'translated', 'both' ), true ) ? (string) ( $input['in'] ?? 'both' ) : 'both';
		list( $page, $per_page, $offset ) = Plugin::pagination( $input );

		$like  = '%' . $wpdb->esc_like( $search ) . '%';
		$parts = array();
		$args  = array();
		foreach ( $languages as $language ) {
			$dict = Plugin::dictionary_table( $language );
			if ( ! $dict ) {
				continue;
			}
			if ( 'original' === $in ) {
				$match  = 'd.original LIKE %s';
				$args[] = $like;
			} elseif ( 'translated' === $in ) {
				$match  = 'd.translated LIKE %s';
				$args[] = $like;
			} else {
				$match  = '( d.original LIKE %s OR d.translated LIKE %s )';
				$args[] = $like;
				$args[] = $like;
			}
			$parts[] = $wpdb->prepare( 'SELECT %s AS language, ', $language )
				. "d.id AS dictionary_id, d.original_id, d.original, d.translated, d.status FROM `{$dict}` d
				WHERE COALESCE(d.block_type, 0) <> " . Plugin::BLOCK_TYPE_DEPRECATED . " AND {$match} AND " . Plugin::status_condition( $filter, 'd' );
		}

		$out = array(
			'items'    => array(),
			'page'     => $page,
			'per_page' => $per_page,
			'total'    => null,
		);
		if ( ! $parts ) {
			if ( ! empty( $input['include_total'] ) ) {
				$out['total'] = 0;
			}
			return $out;
		}

		$union = implode( ' UNION ALL ', $parts );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM ( {$union} ) t ORDER BY language ASC, dictionary_id ASC LIMIT %d OFFSET %d", array_merge( $args, array( $per_page, $offset ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $rows as $r ) {
			$out['items'][] = self::format_row( $r, (string) $r->language );
		}
		if ( ! empty( $input['include_total'] ) ) {
			$out['total'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM ( {$union} ) t", $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return $out;
	}

	public static function cb_list_gettext( $input ) {
		global $wpdb;
		$input    = is_array( $input ) ? $input : array();
		$language = Plugin::resolve_language( $input, true );
		if ( is_wp_error( $language ) ) {
			return $language;
		}
		$filter = in_array( $input['status'] ?? 'all', self::STATUS_FILTERS, true ) ? (string) ( $input['status'] ?? 'all' ) : 'all';
		list( $page, $per_page, $offset ) = Plugin::pagination( $input );

		$out   = array(
			'items'    => array(),
			'page'     => $page,
			'per_page' => $per_page,
			'total'    => null,
		);
		$table = Plugin::gettext_table( $language );
		if ( ! $table ) {
			if ( ! empty( $input['include_total'] ) ) {
				$out['total'] = 0;
			}
			return $out;
		}
		$originals = Plugin::table_if_exists( Plugin::component( 'query' )->get_table_name_for_gettext_original_strings() );

		$where = array( Plugin::status_condition( $filter, 'g' ) );
		$args  = array();
		if ( ! empty( $input['domain'] ) ) {
			$where[] = 'g.domain = %s';
			$args[]  = (string) $input['domain'];
		}
		if ( isset( $input['search'] ) && '' !== (string) $input['search'] ) {
			$like    = '%' . $wpdb->esc_like( (string) $input['search'] ) . '%';
			$where[] = '( g.original LIKE %s OR g.translated LIKE %s )';
			$args[]  = $like;
			$args[]  = $like;
		}
		$join  = $originals ? "LEFT JOIN `{$originals}` o ON o.id = g.original_id" : '';
		$ctx   = $originals ? 'o.context' : 'NULL';
		$by_id = $originals ? 'o.original' : 'NULL';
		$from  = "FROM `{$table}` g {$join} WHERE " . implode( ' AND ', $where );
		$sql   = "SELECT g.id, g.original_id, g.original, g.translated, g.domain, g.status, g.plural_form, {$ctx} AS context, {$by_id} AS original_by_id {$from} ORDER BY g.id ASC LIMIT %d OFFSET %d";
		$rows  = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $args, array( $per_page, $offset ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		foreach ( $rows as $r ) {
			$context        = (string) ( $r->context ?? '' );
			$out['items'][] = array(
				'id'          => (int) $r->id,
				'original_id' => null === $r->original_id ? null : (int) $r->original_id,
				'original'    => (string) $r->original,
				'translated'  => (string) ( $r->translated ?? '' ),
				'domain'      => (string) ( $r->domain ?? '' ),
				'context'     => ( '' === $context || 'trp_context' === $context ) ? null : $context,
				'plural_form' => (int) ( $r->plural_form ?? 0 ),
				'status'      => Plugin::status_label( $r->status ?? 0 ),
			);
			// The row keeps its own copy of the original. When the shared
			// gettext original its original_id points to has different text,
			// the link is inconsistent; show both so it can be diagnosed.
			if ( null !== $r->original_by_id && (string) $r->original_by_id !== (string) $r->original ) {
				$out['items'][ count( $out['items'] ) - 1 ]['original_from_original_id'] = (string) $r->original_by_id;
			}
		}
		if ( ! empty( $input['include_total'] ) ) {
			$count        = "SELECT COUNT(*) {$from}";
			$out['total'] = (int) ( $args ? $wpdb->get_var( $wpdb->prepare( $count, $args ) ) : $wpdb->get_var( $count ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		return $out;
	}

	private static function format_row( $r, ?string $language ): array {
		$discovered = null !== $r->dictionary_id;
		$row        = array(
			'original_id'   => null === $r->original_id ? null : (int) $r->original_id,
			'dictionary_id' => $discovered ? (int) $r->dictionary_id : null,
			'original'      => (string) $r->original,
			'translated'    => $discovered ? (string) ( $r->translated ?? '' ) : null,
			'status'        => $discovered ? Plugin::status_label( $r->status ?? 0 ) : 'not_translated',
			'discovered'    => $discovered,
		);
		if ( null !== $language ) {
			$row = array( 'language' => $language ) + $row;
		}
		return $row;
	}
}
