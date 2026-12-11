<?php
/**
 * scan-page-strings: makes TranslatePress register the strings of one page.
 *
 * TranslatePress adds a page's strings to a language's dictionary only when
 * that page is rendered in that language (TRP_Translation_Render, which runs
 * TRP_Query::insert_strings() on strings it has not seen). Until a visitor or
 * the translation editor opens the translated page, a new string has no
 * dictionary row and save-translations cannot target it. This verb renders
 * the page the same way, by requesting its translated URL from the site
 * itself, and reports which rows appeared.
 *
 * Request safety: the caller never supplies a URL. It names a post (id) or a
 * path on this site; the URL is always built from home_url() and passed
 * through TranslatePress's own URL converter, the host is checked against
 * home_url() again, and redirects are not followed. The request is anonymous,
 * so it captures only what a logged-out visitor sees.
 */

namespace TRPMCPAbility;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Scan {

	const MAX_LISTED = 100;

	public static function register(): void {
		wp_register_ability(
			'translatepress-mcp/scan-page-strings',
			array(
				'label'               => __( 'Scan a page for new strings', 'translatepress-mcp-ability' ),
				'description'         => __( 'Makes TranslatePress register the strings of one page in a translation language, then lists the dictionary rows that appeared. TranslatePress only adds a string to a language\'s dictionary when the page is rendered in that language, so a new or edited string cannot be translated with save-translations until someone opens the translated page; this verb does that by requesting the page\'s translated URL from the site itself, as a logged-out visitor. Name the page with id (a published post or page) or path (a path on this site such as "/about/"); a full URL is not accepted. Only what a logged-out visitor sees is captured. If a page cache serves the request, TranslatePress does not run and nothing is registered; the response reports the cache headers it saw so this is visible. Gettext strings that appeared during the request are counted too.', 'translatepress-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'id'       => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => 'ID of a published post, page or other public post type entry. Use either id or path.',
						),
						'path'     => array(
							'type'        => 'string',
							'minLength'   => 1,
							'maxLength'   => 2000,
							'description' => 'Path on this site, starting with "/", e.g. "/about/" or "/category/news/". Written in the default language; the bridge converts it to the translated URL. Use either id or path.',
						),
						'language' => array(
							'type'        => 'string',
							'description' => 'Translation language code (not the default language). Optional when the site has exactly one translation language.',
						),
						'limit'    => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => self::MAX_LISTED,
							'default'     => 50,
							'description' => 'How many of the new dictionary rows to list (all are counted).',
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => '{language, url, http_status, cache_headers, new_strings_count, new_strings:[{id, original}], new_gettext_count, note?}',
				),
				'execute_callback'    => array( __CLASS__, 'cb_scan' ),
				'permission_callback' => array( __CLASS__, 'permission' ),
				'meta'                => Plugin::meta( false, false, true ),
			)
		);
	}

	/**
	 * Translation capability; when a post is named, it must also be one the
	 * caller may read (it is fetched anonymously anyway, see cb_scan()).
	 */
	public static function permission( $input = null ) {
		if ( is_array( $input ) && isset( $input['id'] ) && isset( $input['path'] ) ) {
			return new \WP_Error( 'id_or_path', __( 'Provide either "id" or "path", not both.', 'translatepress-mcp-ability' ) );
		}
		if ( ! is_array( $input ) || ( ! isset( $input['id'] ) && ! isset( $input['path'] ) ) ) {
			return new \WP_Error( 'id_or_path', __( 'Provide "id" (a published post or page) or "path" (a path on this site, starting with "/").', 'translatepress-mcp-ability' ) );
		}
		return Plugin::permission_translate_post( $input );
	}

	public static function cb_scan( $input ) {
		$language = Plugin::resolve_language( $input );
		if ( is_wp_error( $language ) ) {
			return $language;
		}
		$table = Plugin::dictionary_table( $language );
		if ( '' === $table ) {
			return new \WP_Error( 'no_dictionary_table', __( 'TranslatePress has no dictionary table for this language yet.', 'translatepress-mcp-ability' ) );
		}

		$base = self::base_url( $input );
		if ( is_wp_error( $base ) ) {
			return $base;
		}

		$converter = Plugin::component( 'url_converter' );
		$url       = $converter ? (string) $converter->get_url_for_language( $language, $base, '' ) : '';
		if ( '' === $url || ! self::same_host( $url ) ) {
			return new \WP_Error( 'url_not_on_site', __( 'TranslatePress did not produce a translated URL on this site for that page. Nothing was requested.', 'translatepress-mcp-ability' ) );
		}
		// A unique query argument keeps a page cache from answering instead
		// of WordPress (caches that ignore unknown arguments still can; the
		// cache headers below show it).
		$url = add_query_arg( 'trp_mcp_scan', wp_generate_password( 8, false ), $url );

		global $wpdb;
		$gettext   = Plugin::gettext_table( $language );
		$max_dict  = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id),0) FROM `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$max_gtext = $gettext ? (int) $wpdb->get_var( "SELECT COALESCE(MAX(id),0) FROM `{$gettext}`" ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 30,
				'redirection' => 0,
				'cookies'     => array(),
				'headers'     => array( 'Cache-Control' => 'no-cache' ),
				// Same switch WordPress core uses for its own loopback requests.
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return new \WP_Error(
				'request_failed',
				sprintf(
					/* translators: %s: error message */
					__( 'The site could not request its own page: %s', 'translatepress-mcp-ability' ),
					$response->get_error_message()
				)
			);
		}
		$status = (int) wp_remote_retrieve_response_code( $response );

		// TranslatePress may store strings at the end of the request; count
		// again briefly if nothing has landed yet.
		$new_count = 0;
		for ( $i = 0; $i < 4; $i++ ) {
			$new_count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE id > %d", $max_dict ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $new_count > 0 || $i === 3 ) {
				break;
			}
			usleep( 500000 );
		}
		$limit = isset( $input['limit'] ) ? min( self::MAX_LISTED, max( 1, (int) $input['limit'] ) ) : 50;
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, original FROM `{$table}` WHERE id > %d ORDER BY id ASC LIMIT %d", $max_dict, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$new_gettext = $gettext ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$gettext}` WHERE id > %d", $max_gtext ) ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$cache_headers = array();
		foreach ( array( 'x-litespeed-cache', 'x-cache', 'cf-cache-status', 'x-proxy-cache', 'x-wp-super-cache', 'age' ) as $h ) {
			$v = wp_remote_retrieve_header( $response, $h );
			if ( '' !== $v && array() !== $v ) {
				$cache_headers[ $h ] = is_array( $v ) ? implode( ', ', $v ) : (string) $v;
			}
		}

		$out = array(
			'language'          => $language,
			'url'               => remove_query_arg( 'trp_mcp_scan', $url ),
			'http_status'       => $status,
			'cache_headers'     => (object) $cache_headers,
			'new_strings_count' => $new_count,
			'new_strings'       => array_map(
				static function ( $r ) {
					return array( 'id' => (int) $r['id'], 'original' => (string) $r['original'] );
				},
				(array) $rows
			),
			'new_gettext_count' => $new_gettext,
		);
		if ( $status >= 300 && $status < 400 ) {
			$out['note'] = __( 'The page answered with a redirect, which is not followed. Scan the page it redirects to instead.', 'translatepress-mcp-ability' );
		} elseif ( 200 !== $status ) {
			$out['note'] = __( 'The page did not answer 200, so TranslatePress may not have rendered it.', 'translatepress-mcp-ability' );
		} elseif ( 0 === $new_count ) {
			$out['note'] = self::looks_cached( $cache_headers )
				? __( 'No new strings, and the response looks like it came from a page cache, so TranslatePress probably did not run. Purge the page in the cache, then scan again.', 'translatepress-mcp-ability' )
				: __( 'No new strings: TranslatePress already had every string of this page in this language.', 'translatepress-mcp-ability' );
		}
		return $out;
	}

	/**
	 * The page's URL in the default language, built on home_url() only.
	 *
	 * @return string|\WP_Error
	 */
	private static function base_url( $input ) {
		if ( isset( $input['id'] ) ) {
			$id   = Plugin::resolve_id( $input );
			if ( is_wp_error( $id ) ) {
				return $id;
			}
			$post = get_post( $id );
			if ( 'publish' !== $post->post_status || ! is_post_publicly_viewable( $post ) ) {
				return new \WP_Error( 'not_public', __( 'Only published, publicly viewable content can be scanned: the page is requested as a logged-out visitor.', 'translatepress-mcp-ability' ) );
			}
			$url = get_permalink( $post );
			return ( $url && self::same_host( $url ) ) ? $url : new \WP_Error( 'url_not_on_site', __( 'This post has no permalink on this site.', 'translatepress-mcp-ability' ) );
		}

		$path = (string) $input['path'];
		// A path, not a URL: no scheme, no protocol-relative "//host", no
		// backslashes or control characters that some parsers treat as "/".
		if ( '/' !== substr( $path, 0, 1 ) || '//' === substr( $path, 0, 2 ) || preg_match( '/[\\\\\x00-\x20\x7f]/', $path ) || false !== strpos( $path, '://' ) ) {
			return new \WP_Error( 'invalid_path', __( '"path" must be a path on this site starting with a single "/", e.g. "/about/". Full URLs are not accepted.', 'translatepress-mcp-ability' ) );
		}
		$home = untrailingslashit( home_url() );
		$url  = $home . $path;
		return self::same_host( $url ) ? $url : new \WP_Error( 'invalid_path', __( '"path" does not resolve to this site.', 'translatepress-mcp-ability' ) );
	}

	/** True when $url has the same scheme-less host and port as home_url(). */
	private static function same_host( string $url ): bool {
		$home = wp_parse_url( home_url() );
		$test = wp_parse_url( $url );
		if ( ! is_array( $home ) || ! is_array( $test ) || empty( $test['host'] ) ) {
			return false;
		}
		return strtolower( $test['host'] ) === strtolower( (string) ( $home['host'] ?? '' ) )
			&& ( $test['port'] ?? null ) === ( $home['port'] ?? null )
			&& in_array( strtolower( $test['scheme'] ?? '' ), array( 'http', 'https' ), true );
	}

	private static function looks_cached( array $headers ): bool {
		foreach ( $headers as $name => $value ) {
			$v = strtolower( (string) $value );
			if ( 'age' === $name ? (int) $v > 0 : ( false !== strpos( $v, 'hit' ) ) ) {
				return true;
			}
		}
		return false;
	}
}
