<?php
/**
 * Status, settings and language-URL abilities.
 */

namespace TRPMCPAbility;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Settings {

	public static function register(): void {
		$ns = Plugin::CATEGORY;

		wp_register_ability(
			"{$ns}/get-status",
			array(
				'label'               => __( 'Get TranslatePress status', 'translatepress-mcp-ability' ),
				'description'         => __( 'Returns the TranslatePress version, the configured languages, every TranslatePress table with its row count, the number of recorded SQL errors, machine translation on/off and engine, active TranslatePress add-ons, and TranslatePress\'s own registered abilities with whether they are visible over MCP. No license or API key data is read.', 'translatepress-mcp-ability' ),
				'category'            => $ns,
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'version'               => array( 'type' => 'string' ),
						'database_engine'       => array( 'type' => 'string' ),
						'default_language'      => array( 'type' => 'string' ),
						'translation_languages' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
						'publish_languages'     => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
						'tables'                => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
						'sql_error_count'       => array( 'type' => 'integer' ),
						'machine_translation'   => array( 'type' => 'object' ),
						'addons'                => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
						'native_abilities'      => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
					),
				),
				'execute_callback'    => array( __CLASS__, 'cb_get_status' ),
				'permission_callback' => array( Plugin::class, 'permission_settings' ),
				'meta'                => Plugin::meta( true, false, true ),
			)
		);

		wp_register_ability(
			"{$ns}/get-settings",
			array(
				'label'               => __( 'Get TranslatePress settings', 'translatepress-mcp-ability' ),
				'description'         => __( 'Returns the effective TranslatePress settings as TranslatePress itself reads them: default, translation and published languages with names and URL slugs, URL options, language switcher configuration, advanced settings and machine translation settings. Keys that look like licenses, API keys, tokens or secrets are removed.', 'translatepress-mcp-ability' ),
				'category'            => $ns,
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'languages'         => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
						'settings'          => array( 'type' => 'object' ),
						'language_switcher' => array( 'type' => array( 'object', 'array', 'null' ) ),
					),
				),
				'execute_callback'    => array( __CLASS__, 'cb_get_settings' ),
				'permission_callback' => array( Plugin::class, 'permission_settings' ),
				'meta'                => Plugin::meta( true, false, true ),
			)
		);

		wp_register_ability(
			"{$ns}/get-language-urls",
			array(
				'label'               => __( 'Get language URLs and hreflang for a page', 'translatepress-mcp-ability' ),
				'description'         => __( 'For one post/page ("id") or one URL on this site ("url"), returns its address in every translation language and the hreflang links TranslatePress prints in that page\'s head (including x-default when enabled). Computed with TranslatePress\'s own URL converter and the same filters wp_head uses. Only published languages get hreflang links; unpublished translation languages are listed with published=false.', 'translatepress-mcp-ability' ),
				'category'            => $ns,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'id'  => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => __( 'Post/page ID. Give either "id" or "url".', 'translatepress-mcp-ability' ),
						),
						'url' => array(
							'type'        => 'string',
							'description' => __( 'Any URL on this site, in any of its languages. Give either "id" or "url".', 'translatepress-mcp-ability' ),
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'source_url'        => array( 'type' => 'string' ),
						'default_language'  => array( 'type' => 'string' ),
						'languages'         => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
						'hreflang'          => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
						'hreflang_excluded' => array( 'type' => 'boolean' ),
					),
				),
				'execute_callback'    => array( __CLASS__, 'cb_get_language_urls' ),
				'permission_callback' => array( Plugin::class, 'permission_translate_post' ),
				'meta'                => Plugin::meta( true, false, true ),
			)
		);
	}

	// ---------------------------------------------------------------------

	public static function cb_get_status() {
		global $wpdb;
		$settings = Plugin::settings();
		$default  = Plugin::default_language();
		$query    = Plugin::component( 'query' );

		$candidates = array(
			array( 'original_strings', '', $query->get_table_name_for_original_strings() ),
			array( 'original_meta', '', $query->get_table_name_for_original_meta() ),
			array( 'gettext_original_strings', '', $query->get_table_name_for_gettext_original_strings() ),
			array( 'gettext_original_meta', '', $query->get_table_name_for_gettext_original_meta() ),
		);
		foreach ( Plugin::secondary_languages() as $language ) {
			$candidates[] = array( 'dictionary', $language, $query->get_table_name( $language ) );
		}
		foreach ( Plugin::translation_languages() as $language ) {
			$candidates[] = array( 'gettext', $language, $query->get_gettext_table_name( $language ) );
		}

		$tables = array();
		foreach ( $candidates as $candidate ) {
			list( $kind, $language, $table ) = $candidate;
			$exists   = is_string( $table ) && '' !== Plugin::table_if_exists( $table );
			$tables[] = array(
				'kind'     => $kind,
				'language' => $language,
				'table'    => (string) $table,
				'exists'   => $exists,
				// Table names come from TranslatePress and were checked to exist.
				'rows'     => $exists ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ) : 0, // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);
		}

		$db_errors = get_option( 'trp_db_errors' );
		$mt        = (array) ( $settings['trp_machine_translation_settings'] ?? array() );

		$addons = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $plugin ) {
			$slug = dirname( (string) $plugin );
			if ( 'translatepress-multilingual' !== $slug && false !== strpos( $slug, 'translatepress' ) && 'translatepress-mcp-ability' !== $slug ) {
				$addons[] = $slug;
			}
		}

		$native = array();
		if ( function_exists( 'wp_get_abilities' ) ) {
			foreach ( wp_get_abilities() as $ability ) {
				$name = $ability->get_name();
				if ( 0 === strpos( $name, 'translatepress/' ) ) {
					$meta     = $ability->get_meta();
					$native[] = array(
						'name'       => $name,
						'mcp_public' => ! empty( $meta['mcp']['public'] ),
					);
				}
			}
		}

		return array(
			'version'               => defined( 'TRP_PLUGIN_VERSION' ) ? (string) TRP_PLUGIN_VERSION : '',
			'database_engine'       => defined( 'DB_ENGINE' ) ? (string) DB_ENGINE : 'mysql',
			'default_language'      => $default,
			'translation_languages' => Plugin::translation_languages(),
			'publish_languages'     => array_values( array_map( 'strval', (array) ( $settings['publish-languages'] ?? array() ) ) ),
			'tables'                => $tables,
			'sql_error_count'       => is_array( $db_errors ) && isset( $db_errors['errors'] ) ? count( (array) $db_errors['errors'] ) : 0,
			'machine_translation'   => array(
				'enabled' => 'yes' === ( $mt['machine-translation'] ?? '' ),
				'engine'  => isset( $mt['translation-engine'] ) ? (string) $mt['translation-engine'] : null,
			),
			'addons'                => $addons,
			'native_abilities'      => $native,
		);
	}

	public static function cb_get_settings() {
		$settings  = Plugin::settings();
		$languages = Plugin::translation_languages();
		$names     = Plugin::language_names( $languages );
		$publish   = (array) ( $settings['publish-languages'] ?? array() );
		$slugs     = (array) ( $settings['url-slugs'] ?? array() );
		$default   = Plugin::default_language();

		$rows = array();
		foreach ( $languages as $code ) {
			$rows[] = array(
				'code'       => $code,
				'name'       => (string) ( $names[ $code ] ?? $code ),
				'slug'       => (string) ( $slugs[ $code ] ?? '' ),
				'published'  => in_array( $code, $publish, true ),
				'is_default' => $code === $default,
			);
		}

		$switcher = get_option( 'trp_language_switcher_settings', null );

		return array(
			'languages'         => $rows,
			'settings'          => (object) Plugin::redact( $settings ),
			'language_switcher' => is_array( $switcher ) ? Plugin::redact( $switcher ) : null,
		);
	}

	public static function cb_get_language_urls( $input ) {
		$input = is_array( $input ) ? $input : array();
		if ( ! empty( $input['id'] ) ) {
			$id = Plugin::resolve_id( $input );
			if ( is_wp_error( $id ) ) {
				return $id;
			}
			$url = get_permalink( $id );
			if ( ! $url ) {
				return new \WP_Error( 'no_permalink', __( 'This post has no permalink.', 'translatepress-mcp-ability' ) );
			}
		} elseif ( ! empty( $input['url'] ) ) {
			$url       = esc_url_raw( (string) $input['url'] );
			$home_host = wp_parse_url( home_url(), PHP_URL_HOST );
			if ( '' === $url || wp_parse_url( $url, PHP_URL_HOST ) !== $home_host ) {
				return new \WP_Error( 'foreign_url', __( '"url" must be an absolute URL on this site.', 'translatepress-mcp-ability' ) );
			}
		} else {
			return new \WP_Error( 'missing_target', __( 'Provide "id" (a post/page ID) or "url" (a URL on this site).', 'translatepress-mcp-ability' ) );
		}

		$settings  = Plugin::settings();
		$default   = Plugin::default_language();
		$languages = Plugin::translation_languages();
		$publish   = array_values( array_map( 'strval', (array) ( $settings['publish-languages'] ?? array() ) ) );
		$slugs     = (array) ( $settings['url-slugs'] ?? array() );
		$names     = Plugin::language_names( $languages );
		$converter = Plugin::component( 'url_converter' );

		// TranslatePress decides whether to tag links as processed from the
		// current request language; pin it to the default language so the
		// output does not depend on which URL the request came in through.
		global $TRP_LANGUAGE;
		$previous     = $TRP_LANGUAGE;
		$TRP_LANGUAGE = $default; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$for = static function ( string $language, string $source ) use ( $converter ): string {
			return str_replace( '#TRPLINKPROCESSED', '', (string) $converter->get_url_for_language( $language, $source, '' ) );
		};

		$rows = array();
		foreach ( $languages as $code ) {
			$rows[] = array(
				'code'       => $code,
				'name'       => (string) ( $names[ $code ] ?? $code ),
				'slug'       => (string) ( $slugs[ $code ] ?? '' ),
				'published'  => in_array( $code, $publish, true ),
				'is_default' => $code === $default,
				'url'        => $for( $code, $url ),
			);
		}

		// Mirrors TRP_Url_Converter::add_hreflang_to_head(): country tags,
		// then region-independent tags that do not collide, then x-default.
		$original_url = $for( $default, $url );
		$excluded     = (bool) apply_filters( 'trp-exclude-hreflang', false, $original_url ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		$hreflang     = array();
		if ( ! $excluded ) {
			$source           = $converter->get_hreflang_source_url( $url );
			$country_codes    = array();
			$independent      = array();
			$independent_seen = array();
			foreach ( $publish as $language ) {
				if ( apply_filters( 'trp_add_country_hreflang_tags', true ) ) {
					$code            = str_replace( '_', '-', $converter->strip_formality_from_language_code( $language ) );
					$code            = apply_filters( 'trp_hreflang', $code, $language );
					$country_codes[] = $code;
					$hreflang[]      = array(
						'hreflang' => (string) $code,
						'href'     => esc_url_raw( $for( $language, $source ) ),
					);
				}
				if ( apply_filters( 'trp_add_region_independent_hreflang_tags', true ) ) {
					$short = apply_filters( 'trp_hreflang', strtok( $language, '_' ), $language );
					if ( ! empty( $short ) && ! in_array( $short, $independent_seen, true ) ) {
						$independent_seen[]       = $short;
						$independent[ $language ] = array(
							'hreflang' => (string) $short,
							'href'     => esc_url_raw( $for( $language, $source ) ),
						);
					}
				}
			}
			foreach ( $publish as $language ) {
				$short = apply_filters( 'trp_hreflang', strtok( $language, '_' ), $language );
				if ( ! in_array( $short, $country_codes, true ) && isset( $independent[ $language ] ) ) {
					$hreflang[] = $independent[ $language ];
				}
			}
			$xdefault = $settings['trp_advanced_settings']['enable_hreflang_xdefault'] ?? '';
			if ( ! empty( $xdefault ) && 'disabled' !== $xdefault && in_array( $xdefault, $languages, true ) ) {
				$hreflang[] = array(
					'hreflang' => 'x-default',
					'href'     => esc_url_raw( $for( (string) $xdefault, $source ) ),
				);
			}
		}

		$TRP_LANGUAGE = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		return array(
			'source_url'        => $url,
			'default_language'  => $default,
			'languages'         => $rows,
			'hreflang'          => $hreflang,
			'hreflang_excluded' => $excluded,
		);
	}
}
