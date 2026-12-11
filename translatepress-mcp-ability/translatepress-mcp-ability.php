<?php
/**
 * Plugin Name: TranslatePress MCP Ability
 * Plugin URI: https://github.com/bucagdas/wp-mcp-bridges/tree/main/translatepress-mcp-ability
 * Description: TranslatePress abilities for MCP. Status, settings, language URLs and hreflang, translation coverage per language and per post, translation search, gettext translations, saving page-string and theme/plugin string translations the way the TranslatePress editor does, and scanning a page so TranslatePress registers its new strings.
 * Version: 0.4.0
 * Requires at least: 7.0
 * Requires PHP: 8.0
 * Author: bucagdas
 * Author URI: https://github.com/bucagdas/
 * Text Domain: translatepress-mcp-ability
 * Requires Plugins: translatepress-multilingual
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

namespace TRPMCPAbility;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/includes/abilities-settings.php';
require_once __DIR__ . '/includes/abilities-translations.php';
require_once __DIR__ . '/includes/abilities-write.php';
require_once __DIR__ . '/includes/abilities-scan.php';
require_once __DIR__ . '/includes/abilities-gettext-write.php';

require_once __DIR__ . '/includes/plugin-update-checker/plugin-update-checker.php';
\YahnisElsts\PluginUpdateChecker\v5p7\PucFactory::buildUpdateChecker(
	'https://raw.githubusercontent.com/bucagdas/wp-mcp-bridges/main/translatepress-mcp-ability/update.json',
	__FILE__,
	'translatepress-mcp-ability'
);

// A "Buy me a coffee" link beside Version / By / View details on the Plugins
// screen. Admin-only, and deliberately not part of any ability output: agents
// read that text, people read this.
add_filter(
	'plugin_row_meta',
	static function ( $links, $file ) {
		if ( plugin_basename( __FILE__ ) === $file ) {
			$links[] = sprintf(
				'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
				esc_url( 'https://buymeacoffee.com/bucagdas' ),
				esc_html__( 'Buy me a coffee', 'translatepress-mcp-ability' )
			);
		}
		return $links;
	},
	10,
	2
);

class Plugin {

	const CATEGORY = 'translatepress-mcp';

	/**
	 * Keys matching this pattern are removed from every read and refused on
	 * write. TranslatePress keeps its license key, the DeepL / Google / AI
	 * engine keys and license status in options next to the ordinary
	 * settings, so the settings verbs filter recursively.
	 */
	const SENSITIVE_PATTERN = '/(licen[cs]e|(^|[_-])key$|api[_-]?key|token|secret|password|credential|activation|nonce)/i';

	/** TranslatePress dictionary / gettext status codes (TRP_Query constants). */
	const STATUS_LABELS = array(
		0 => 'not_translated',
		1 => 'machine_translated',
		2 => 'human_reviewed',
		3 => 'similar_translated',
		4 => 'translated_in_language_file',
	);

	/** Dictionary rows with this block_type are retired translation blocks. */
	const BLOCK_TYPE_DEPRECATED = 2;

	public static function init(): void {
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ) );
	}

	public static function register_category(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'TranslatePress MCP', 'translatepress-mcp-ability' ),
				'description' => __( 'Abilities for TranslatePress: languages, language URLs and hreflang, translation coverage and translation strings.', 'translatepress-mcp-ability' ),
			)
		);
	}

	public static function register_abilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) || ! class_exists( 'TRP_Translate_Press' ) ) {
			return;
		}
		Settings::register();
		Translations::register();
		Writes::register();
		Scan::register();
		GettextWrites::register();
	}

	// ---------------------------------------------------------------------
	// Shared helpers
	// ---------------------------------------------------------------------

	public static function meta( bool $readonly, bool $destructive, bool $idempotent ): array {
		return array(
			'show_in_rest' => true,
			'mcp'          => array(
				'public' => true,
			),
			'annotations'  => array(
				'readonly'    => $readonly,
				'destructive' => $destructive,
				'idempotent'  => $idempotent,
			),
		);
	}

	/** The running TranslatePress instance. */
	public static function trp() {
		return \TRP_Translate_Press::get_trp_instance();
	}

	/** A TranslatePress component: settings, query, url_converter, languages, ... */
	public static function component( string $name ) {
		return self::trp()->get_component( $name );
	}

	/** Effective TranslatePress settings, as TranslatePress itself reads them. */
	public static function settings(): array {
		$settings = self::component( 'settings' )->get_settings();
		return is_array( $settings ) ? $settings : array();
	}

	public static function default_language(): string {
		$settings = self::settings();
		return (string) ( $settings['default-language'] ?? '' );
	}

	/** @return string[] */
	public static function translation_languages(): array {
		$settings = self::settings();
		return array_values( array_map( 'strval', (array) ( $settings['translation-languages'] ?? array() ) ) );
	}

	/** Translation languages other than the default one. */
	public static function secondary_languages(): array {
		return array_values( array_diff( self::translation_languages(), array( self::default_language() ) ) );
	}

	/** @return array<string,string> code => English name */
	public static function language_names( array $codes ): array {
		$names = self::component( 'languages' )->get_language_names( $codes, 'english_name' );
		return is_array( $names ) ? $names : array();
	}

	public static function status_label( $status ): string {
		$status = (int) $status;
		return self::STATUS_LABELS[ $status ] ?? 'status_' . $status;
	}

	/** Status filter name => SQL condition on a dictionary/gettext row alias. */
	public static function status_condition( string $filter, string $alias ): string {
		// NULL-safe: callers LEFT JOIN the dictionary, and a string that was
		// never seen in a language has no row there at all.
		$translated = "( COALESCE({$alias}.status, 0) IN (1,2,3,4) AND COALESCE({$alias}.translated, '') <> '' )";
		switch ( $filter ) {
			case 'translated':
				return $translated;
			case 'untranslated':
				return "NOT {$translated}";
			case 'machine':
				return "( COALESCE({$alias}.status, 0) = 1 AND {$translated} )";
			case 'human':
				return "( COALESCE({$alias}.status, 0) = 2 AND {$translated} )";
			default:
				return '1=1';
		}
	}

	/**
	 * Resolves a language parameter against the configured translation
	 * languages. When omitted and exactly one non-default language exists,
	 * that one is used.
	 *
	 * @return string|\WP_Error
	 */
	public static function resolve_language( $input, bool $allow_default = false ) {
		$language  = is_array( $input ) && isset( $input['language'] ) ? (string) $input['language'] : '';
		$available = $allow_default ? self::translation_languages() : self::secondary_languages();
		if ( '' === $language ) {
			// Infer only a single non-default language; the default one is
			// never picked implicitly.
			$secondary = self::secondary_languages();
			if ( 1 === count( $secondary ) ) {
				return $secondary[0];
			}
			return new \WP_Error(
				'language_required',
				sprintf(
					/* translators: %s: comma-separated language codes */
					__( 'Provide "language". Configured languages: %s.', 'translatepress-mcp-ability' ),
					$available ? implode( ', ', $available ) : __( 'none besides the default language', 'translatepress-mcp-ability' )
				)
			);
		}
		if ( ! in_array( $language, $available, true ) ) {
			return new \WP_Error(
				'unknown_language',
				sprintf(
					/* translators: 1: requested code, 2: comma-separated language codes */
					__( 'Language "%1$s" is not a configured translation language here. Use one of: %2$s.', 'translatepress-mcp-ability' ),
					$language,
					$available ? implode( ', ', $available ) : __( 'none', 'translatepress-mcp-ability' )
				)
			);
		}
		return $language;
	}

	/** Dictionary table name for a translation language, or '' when it does not exist. */
	public static function dictionary_table( string $language ): string {
		$query = self::component( 'query' );
		$table = $query->get_table_name( $language );
		return ( is_string( $table ) && 'trp_language_code_is_invalid_error' !== $table && $query->table_exists( $table ) ) ? $table : '';
	}

	/** Gettext table name for a language, or '' when it does not exist. */
	public static function gettext_table( string $language ): string {
		$query = self::component( 'query' );
		$table = $query->get_gettext_table_name( $language );
		return ( is_string( $table ) && 'trp_language_code_is_invalid_error' !== $table && $query->table_exists( $table ) ) ? $table : '';
	}

	public static function table_if_exists( string $table ): string {
		return self::component( 'query' )->table_exists( $table ) ? $table : '';
	}

	/** Recursively removes keys that look like secrets. */
	public static function redact( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$out = array();
		foreach ( $value as $key => $item ) {
			if ( is_string( $key ) && preg_match( self::SENSITIVE_PATTERN, $key ) ) {
				continue;
			}
			$out[ $key ] = self::redact( $item );
		}
		return $out;
	}

	public static function pagination( $input ): array {
		$page     = max( 1, (int) ( $input['page'] ?? 1 ) );
		$per_page = (int) ( $input['per_page'] ?? 20 );
		$per_page = min( 100, max( 1, $per_page ) );
		return array( $page, $per_page, ( $page - 1 ) * $per_page );
	}

	public static function pagination_schema(): array {
		return array(
			'page'     => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'default'     => 1,
				'description' => __( 'Page number, 1-based.', 'translatepress-mcp-ability' ),
			),
			'per_page' => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'maximum'     => 100,
				'default'     => 20,
				'description' => __( 'Items per page (max 100).', 'translatepress-mcp-ability' ),
			),
		);
	}

	// ---------------------------------------------------------------------
	// Permissions
	// ---------------------------------------------------------------------

	/** TranslatePress's own capability for its settings screens. */
	public static function permission_settings( $input = null ): bool {
		return current_user_can( apply_filters( 'trp_settings_capability', 'manage_options' ) );
	}

	/** TranslatePress's own capability for the translation editor. */
	public static function permission_translate( $input = null ): bool {
		return current_user_can( apply_filters( 'trp_translating_capability', 'manage_options' ) );
	}

	/**
	 * Translation capability plus, when a post is named, permission to read
	 * that post: a site that lowers trp_translating_capability must not leak
	 * the text of drafts or private posts through these verbs.
	 */
	public static function permission_translate_post( $input = null ) {
		if ( ! self::permission_translate() ) {
			return false;
		}
		if ( ! is_array( $input ) || ! array_key_exists( 'id', $input ) ) {
			return true;
		}
		$id = self::resolve_id( $input );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		return current_user_can( 'read_post', $id );
	}

	/** Same as permission_translate_post(), but "id" is mandatory. */
	public static function permission_translate_required_post( $input = null ) {
		$id = self::resolve_id( $input );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		return self::permission_translate() && current_user_can( 'read_post', $id );
	}

	/**
	 * Resolves the required `id` from $input as a positive integer, or a
	 * WP_Error if missing/invalid. The MCP Adapter's execute-ability path can
	 * reach the permission callback with input the schema never saw; a
	 * silent 0 would surface as a bare "permission denied".
	 *
	 * @return int|\WP_Error
	 */
	public static function resolve_id( $input ) {
		$id = is_array( $input ) && isset( $input['id'] ) ? (int) $input['id'] : 0;
		if ( $id <= 0 ) {
			return new \WP_Error( 'missing_id', __( 'Provide "id": the numeric ID of a post, page or other post type entry.', 'translatepress-mcp-ability' ) );
		}
		if ( ! get_post( $id ) ) {
			return new \WP_Error( 'post_not_found', __( 'No post exists with the given ID.', 'translatepress-mcp-ability' ) );
		}
		return $id;
	}
}

Plugin::init();
