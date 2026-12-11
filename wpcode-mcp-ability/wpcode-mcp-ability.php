<?php
/**
 * Plugin Name: WPCode MCP Ability
 * Plugin URI: https://github.com/bucagdas/wp-mcp-bridges/tree/main/wpcode-mcp-ability
 * Description: WPCode (Insert Headers and Footers) abilities for MCP. Snippets (list, read, create, update, activate, duplicate, trash, restore, delete, bulk actions, export and import), insert locations and conditional logic, header and footer code, settings, snippet errors and error logs, and where a snippet's shortcode is used. Follows WPCode's own "AI & Automation Access" switch; PHP snippets also need WPCODE_MCP_ENABLE_CODE_WRITES.
 * Version: 0.1.0
 * Requires at least: 6.9
 * Requires PHP: 8.0
 * Author: bucagdas
 * Author URI: https://github.com/bucagdas/
 * Text Domain: wpcode-mcp-ability
 * Requires Plugins: insert-headers-and-footers
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

namespace WPCodeMCPAbility;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/includes/abilities-read.php';
require_once __DIR__ . '/includes/abilities-diagnostics.php';
require_once __DIR__ . '/includes/abilities-snippet-write.php';
require_once __DIR__ . '/includes/abilities-site-write.php';

require_once __DIR__ . '/includes/plugin-update-checker/plugin-update-checker.php';
\YahnisElsts\PluginUpdateChecker\v5p7\PucFactory::buildUpdateChecker(
	'https://raw.githubusercontent.com/bucagdas/wp-mcp-bridges/main/wpcode-mcp-ability/update.json',
	__FILE__,
	'wpcode-mcp-ability'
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
				esc_html__( 'Buy me a coffee', 'wpcode-mcp-ability' )
			);
		}
		return $links;
	},
	10,
	2
);

class Plugin {

	const CATEGORY = 'wpcode-mcp';

	/**
	 * Keys matching this pattern are removed from every settings read and
	 * refused on write. WPCode Pro keeps its license data and the library
	 * connection next to the ordinary settings.
	 */
	const SENSITIVE_PATTERN = '/(licen[cs]e|(^|[_-])key$|api[_-]?key|token|secret|password|credential|activation|nonce|(^|[_-])auth($|[_-]))/i';

	/** wp-config.php constant that unlocks PHP and Universal snippet writes. */
	const CODE_WRITES_CONSTANT = 'WPCODE_MCP_ENABLE_CODE_WRITES';

	/** Code types WPCode runs as PHP on the server. */
	const SERVER_CODE_TYPES = array( 'php', 'universal' );

	/** Conditional logic relations WPCode_Conditional_Type evaluates. */
	const RELATIONS = array( '=', '!=', 'contains', 'notcontains' );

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
				'label'       => __( 'WPCode MCP', 'wpcode-mcp-ability' ),
				'description' => __( 'Abilities for WPCode: code snippets, insert locations, conditional logic, header and footer code, settings and snippet errors.', 'wpcode-mcp-ability' ),
			)
		);
	}

	public static function register_abilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) || ! self::wpcode_ready() ) {
			return;
		}
		Reads::register();
		Diagnostics::register();
		SnippetWrites::register();
		SiteWrites::register();
	}

	public static function wpcode_ready(): bool {
		return function_exists( 'wpcode' ) && class_exists( '\WPCode_Snippet' ) && class_exists( '\WPCode_Snippet_Input' );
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

	/** WPCode's own read capability (its Code Snippets screens use it). */
	public static function permission_read(): bool {
		return current_user_can( 'wpcode_edit_snippets' );
	}

	/** The capability WPCode's own abilities use for settings and logs. */
	public static function permission_admin(): bool {
		return (bool) apply_filters( 'wpcode_abilities_admin_permission', current_user_can( 'manage_options' ) );
	}

	/**
	 * The snippet id from the input, or a WP_Error naming the parameter. The
	 * MCP adapter calls the permission callback with the raw input, so a
	 * missing id must not turn into a silent "permission denied".
	 *
	 * @return int|\WP_Error
	 */
	public static function snippet_id( $input ) {
		$id = is_array( $input ) && isset( $input['id'] ) ? absint( $input['id'] ) : 0;
		if ( ! $id ) {
			return new \WP_Error( 'missing_id', __( 'Provide "id": the snippet id (list-snippets returns it).', 'wpcode-mcp-ability' ), array( 'status' => 400 ) );
		}
		return $id;
	}

	/**
	 * Loads a snippet by id when its post status is one of $statuses.
	 *
	 * @param string[] $statuses Allowed post statuses (publish = active, draft = inactive, trash).
	 * @return \WPCode_Snippet|\WP_Error
	 */
	public static function load_snippet( int $id, array $statuses = array( 'publish', 'draft' ) ) {
		$post = $id ? get_post( $id ) : null;
		if ( ! $post || 'wpcode' !== $post->post_type ) {
			return new \WP_Error( 'snippet_not_found', __( 'No WPCode snippet has this id.', 'wpcode-mcp-ability' ), array( 'status' => 404 ) );
		}
		if ( ! in_array( $post->post_status, $statuses, true ) ) {
			return new \WP_Error(
				'snippet_wrong_status',
				sprintf(
					/* translators: 1: snippet status, 2: allowed statuses */
					__( 'The snippet is %1$s; this ability works on snippets that are %2$s.', 'wpcode-mcp-ability' ),
					self::status_name( $post->post_status ),
					implode( ' or ', array_map( array( __CLASS__, 'status_name' ), $statuses ) )
				),
				array( 'status' => 409 )
			);
		}
		return new \WPCode_Snippet( $post );
	}

	/**
	 * Permission for one snippet: WPCode's per-code-type capability plus
	 * edit_post on the snippet, the check WPCode's editor and abilities use.
	 *
	 * @return bool|\WP_Error
	 */
	public static function permission_snippet( $input ) {
		$id = self::snippet_id( $input );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$post = get_post( $id );
		if ( ! $post || 'wpcode' !== $post->post_type ) {
			// Let the execute callback report "not found" to users who may
			// read snippets at all; others get a plain refusal.
			return self::permission_read();
		}
		$type = ( new \WPCode_Snippet( $post ) )->get_code_type();
		return \WPCode_Snippet_Input::can_edit( (string) $type, $id );
	}

	public static function status_name( string $post_status ): string {
		switch ( $post_status ) {
			case 'publish':
				return 'active';
			case 'draft':
				return 'inactive';
			case 'trash':
				return 'trashed';
			default:
				return $post_status;
		}
	}

	/**
	 * WPCode's "AI & Automation Access" setting. The site owner turns it on
	 * to let tools connected through the Abilities API create and edit
	 * snippets and header & footer code. This bridge honours it and never
	 * changes it.
	 */
	public static function ai_writes_error(): ?\WP_Error {
		if ( ! class_exists( '\WPCode_Abilities_API' ) || \WPCode_Abilities_API::write_enabled() ) {
			return null;
		}
		return new \WP_Error(
			'wpcode_ai_writes_disabled',
			__( 'WPCode\'s "AI & Automation Access" setting (WPCode > Settings) is off, so AI tools may not create or change snippets or header & footer code on this site. A site administrator can turn it on there; this bridge does not change that setting. Nothing was written.', 'wpcode-mcp-ability' ),
			array( 'status' => 403 )
		);
	}

	public static function code_writes_enabled(): bool {
		return defined( self::CODE_WRITES_CONSTANT ) && true === constant( self::CODE_WRITES_CONSTANT );
	}

	public static function is_server_code( string $code_type ): bool {
		return in_array( $code_type, self::SERVER_CODE_TYPES, true );
	}

	/** Refuses PHP and Universal code unless the site opted in via wp-config.php. */
	public static function code_write_error( string $code_type ): ?\WP_Error {
		if ( ! self::is_server_code( $code_type ) || self::code_writes_enabled() ) {
			return null;
		}
		return new \WP_Error(
			'wpcode_mcp_code_writes_disabled',
			sprintf(
				/* translators: 1: code type, 2: constant name */
				__( '%1$s snippets run PHP on the server. Writing, importing or activating them through this bridge needs define( \'%2$s\', true ); in wp-config.php. Nothing was written.', 'wpcode-mcp-ability' ),
				'php' === $code_type ? 'PHP' : 'Universal',
				self::CODE_WRITES_CONSTANT
			),
			array( 'status' => 403 )
		);
	}

	/** Testing mode (WPCode Pro) stages changes; writes through automation are refused there. */
	public static function testing_mode(): bool {
		return function_exists( 'wpcode_testing_mode_enabled' ) && wpcode_testing_mode_enabled();
	}

	/** Code types with an executor on this site (Lite has none for Blocks and SCSS). */
	public static function writable_code_types(): array {
		$types = array();
		foreach ( (array) wpcode()->execute->get_types() as $type => $info ) {
			if ( ! empty( $info['class'] ) && class_exists( $info['class'] ) ) {
				$types[] = (string) $type;
			}
		}
		return $types;
	}

	/** WPCode's own snippet abilities class: its execute methods hold the editor's checks. */
	public static function native_snippets() {
		if ( ! class_exists( '\WPCode_Abilities_Snippets' ) ) {
			return new \WP_Error( 'wpcode_too_old', __( 'This WPCode version has no snippet abilities class (WPCode 2.4.1 or newer is needed for snippet writes).', 'wpcode-mcp-ability' ), array( 'status' => 501 ) );
		}
		return new \WPCode_Abilities_Snippets();
	}

	/** Short summary for lists. */
	public static function snippet_summary( \WPCode_Snippet $snippet ): array {
		$post  = $snippet->get_post_data();
		$error = $snippet->get_last_error();
		return array(
			'id'          => (int) $snippet->get_id(),
			'title'       => (string) $snippet->get_title(),
			'code_type'   => (string) $snippet->get_code_type(),
			'status'      => self::status_name( $post ? $post->post_status : '' ),
			'active'      => $post && 'publish' === $post->post_status,
			'auto_insert' => 1 === (int) $snippet->get_auto_insert(),
			'location'    => (string) $snippet->get_location(),
			'priority'    => (int) $snippet->get_priority(),
			'tags'        => array_values( (array) $snippet->get_tags() ),
			'has_error'   => ! empty( $error ),
			'modified'    => $post ? (string) $post->post_modified_gmt : '',
		);
	}

	/** Every field a client needs to read, edit or recreate a snippet. */
	public static function snippet_full( \WPCode_Snippet $snippet ): array {
		$id    = (int) $snippet->get_id();
		$post  = $snippet->get_post_data();
		$error = $snippet->get_last_error();
		$rules = $snippet->get_conditional_rules();
		$data  = self::snippet_summary( $snippet );

		$location               = (string) $snippet->get_location();
		$data['location_label'] = $location ? (string) wpcode()->auto_insert->get_location_label( $location ) : '';
		$data                   = array_merge(
			$data,
			array(
				'code'                 => (string) $snippet->get_code(),
				'insert_number'        => (int) $snippet->get_auto_insert_number(),
				'location_extra'       => (string) $snippet->get_location_extra(),
				'note'                 => (string) $snippet->get_note(),
				'conditional_logic'    => array(
					'enabled' => (bool) $snippet->conditional_rules_enabled(),
					'show'    => is_array( $rules ) && isset( $rules['show'] ) ? (string) $rules['show'] : 'show',
					'groups'  => is_array( $rules ) && isset( $rules['groups'] ) ? array_values( (array) $rules['groups'] ) : array(),
				),
				'shortcode'            => '[wpcode id="' . $id . '"]',
				'shortcode_attributes' => array_values( (array) $snippet->get_shortcode_attributes() ),
				'custom_shortcode'     => (string) $snippet->get_custom_shortcode(),
				'compress_output'      => (bool) $snippet->maybe_compress_output(),
				'library_id'           => (int) get_post_meta( $id, '_wpcode_library_id', true ),
				'generator'            => (string) get_post_meta( $id, '_wpcode_generator', true ),
				'last_error'           => $error ? self::error_view( $error ) : null,
				'created_gmt'          => $post ? (string) $post->post_date_gmt : '',
				'author'               => $post ? (int) $post->post_author : 0,
				'edit_url'             => (string) $snippet->get_edit_url(),
			)
		);
		return $data;
	}

	/** The parts of WPCode's _wpcode_last_error meta that are useful to read. */
	public static function error_view( $error ): array {
		$error = (array) $error;
		return array(
			'message' => isset( $error['message'] ) ? (string) $error['message'] : '',
			'time'    => isset( $error['time'] ) ? gmdate( 'c', (int) $error['time'] ) : '',
			'url'     => isset( $error['url'] ) ? (string) $error['url'] : '',
			'line'    => isset( $error['error_line'] ) ? (int) $error['error_line'] : null,
		);
	}

	/**
	 * Validates a conditional_logic input against the rule types WPCode
	 * registers here. Pro-only options (Lite shows them with an upgrade
	 * notice and never evaluates them) are refused.
	 *
	 * @return array|\WP_Error ['use_rules' => bool, 'rules' => array]
	 */
	public static function conditional_logic_data( $logic ) {
		if ( ! is_array( $logic ) ) {
			return new \WP_Error( 'invalid_conditional_logic', __( '"conditional_logic" must be an object.', 'wpcode-mcp-ability' ), array( 'status' => 400 ) );
		}
		$types  = (array) wpcode()->conditional_logic->get_all_admin_options();
		$groups = array();
		foreach ( array_values( (array) ( $logic['groups'] ?? array() ) ) as $g => $group ) {
			$rows = array();
			foreach ( array_values( (array) $group ) as $r => $row ) {
				$row  = (array) $row;
				$type = (string) ( $row['type'] ?? '' );
				$opt  = (string) ( $row['option'] ?? '' );
				$rel  = (string) ( $row['relation'] ?? '=' );
				$where = sprintf( 'groups[%d][%d]', $g, $r );
				if ( ! isset( $types[ $type ] ) ) {
					return new \WP_Error( 'invalid_conditional_logic', sprintf( /* translators: 1: position, 2: type, 3: list */ __( '%1$s: unknown rule type "%2$s". Use one of: %3$s (list-conditional-logic-options).', 'wpcode-mcp-ability' ), $where, $type, implode( ', ', array_keys( $types ) ) ), array( 'status' => 400 ) );
				}
				$options = (array) ( $types[ $type ]['options'] ?? array() );
				if ( ! isset( $options[ $opt ] ) ) {
					return new \WP_Error( 'invalid_conditional_logic', sprintf( /* translators: 1: position, 2: option, 3: type, 4: list */ __( '%1$s: "%2$s" is not an option of rule type "%3$s". Use one of: %4$s.', 'wpcode-mcp-ability' ), $where, $opt, $type, implode( ', ', array_keys( $options ) ) ), array( 'status' => 400 ) );
				}
				if ( ! empty( $options[ $opt ]['upgrade'] ) ) {
					return new \WP_Error( 'conditional_logic_pro_only', sprintf( /* translators: 1: position, 2: type, 3: option */ __( '%1$s: the %2$s/%3$s rule is a WPCode Pro feature; WPCode Lite does not evaluate it.', 'wpcode-mcp-ability' ), $where, $type, $opt ), array( 'status' => 400 ) );
				}
				if ( ! in_array( $rel, self::RELATIONS, true ) ) {
					return new \WP_Error( 'invalid_conditional_logic', sprintf( /* translators: 1: position, 2: relation */ __( '%1$s: relation "%2$s" is not one WPCode evaluates (=, !=, contains, notcontains).', 'wpcode-mcp-ability' ), $where, $rel ), array( 'status' => 400 ) );
				}
				$value = $row['value'] ?? '';
				// Booleans stay booleans: the logged_in option compares against one, as the editor posts it.
				if ( is_array( $value ) ) {
					$value = array_map( 'sanitize_text_field', array_map( 'strval', $value ) );
				} elseif ( ! is_bool( $value ) ) {
					$value = sanitize_text_field( (string) $value );
				}
				$rows[] = array(
					'type'     => $type,
					'option'   => $opt,
					'relation' => $rel,
					'value'    => $value,
				);
			}
			if ( $rows ) {
				$groups[] = $rows;
			}
		}
		$show = (string) ( $logic['show'] ?? 'show' );
		if ( ! in_array( $show, array( 'show', 'hide' ), true ) ) {
			return new \WP_Error( 'invalid_conditional_logic', __( '"conditional_logic.show" must be "show" or "hide".', 'wpcode-mcp-ability' ), array( 'status' => 400 ) );
		}
		$enabled = array_key_exists( 'enabled', $logic ) ? (bool) $logic['enabled'] : ! empty( $groups );
		return array(
			'use_rules' => $enabled,
			'rules'     => array(
				'show'   => $show,
				'groups' => $groups,
			),
		);
	}

	/**
	 * Saves the fields WPCode's own abilities do not take (conditional
	 * logic, shortcode attributes) through WPCode_Snippet::save(), as the
	 * snippet editor does: values slashed, cache rebuilt by save().
	 *
	 * @return true|\WP_Error
	 */
	public static function save_extras( int $id, array $extras ) {
		if ( ! $extras ) {
			return true;
		}
		$data = array( 'id' => $id );
		if ( array_key_exists( 'use_rules', $extras ) ) {
			$data['use_rules'] = (bool) $extras['use_rules'];
			// save() unslashes the rules, as the editor's submit handler notes.
			$data['rules'] = wp_slash( $extras['rules'] );
		}
		if ( array_key_exists( 'shortcode_attributes', $extras ) ) {
			$data['shortcode_attributes'] = $extras['shortcode_attributes'];
		}
		$snippet = new \WPCode_Snippet( $id );
		// Do not touch "active": save() would run activation checks again.
		$snippet->load_from_array( $data );
		wpcode()->error->clear_errors();
		$saved = function_exists( 'wpcode_save_slashed_snippet' ) ? wpcode_save_slashed_snippet( $snippet ) : $snippet->save();
		if ( empty( $saved ) ) {
			$message = wpcode()->error->get_last_error_message();
			wpcode()->error->clear_errors();
			return new \WP_Error( 'wpcode_save_failed', $message ? $message : __( 'WPCode did not save the conditional logic / shortcode attributes.', 'wpcode-mcp-ability' ), array( 'status' => 500 ) );
		}
		// The rules were stored slashed-then-unslashed: delete the in-memory copy WPCode keeps.
		clean_post_cache( $id );
		return true;
	}

	/** Shortcode attribute names, sanitised as the snippet editor does. */
	public static function shortcode_attributes( $value ): array {
		return array_values( array_filter( array_map( 'sanitize_key', array_map( 'strval', (array) $value ) ), 'strlen' ) );
	}

	/**
	 * What WPCode's Code Snippets screen does after trashing, restoring,
	 * deleting or duplicating: clear the error list, rebuild the snippet
	 * cache the front end loads from, and clear the library's used list.
	 * Without the rebuild a trashed active snippet keeps running (measured).
	 */
	public static function after_list_change(): void {
		wpcode()->error->clear_snippets_errors();
		if ( function_exists( 'wpcode_get_snippet' ) ) {
			wpcode_get_snippet( array() )->rebuild_cache();
		} else {
			wpcode()->cache->cache_all_loaded_snippets();
		}
		if ( function_exists( 'wpcode_maybe_load_library' ) ) {
			wpcode_maybe_load_library();
			if ( isset( wpcode()->library ) && method_exists( wpcode()->library, 'clear_used_snippets' ) ) {
				wpcode()->library->clear_used_snippets();
			}
		}
	}

	/** WPCode's bulk-action refusal filter (Pro uses it for remote-managed sites). */
	public static function bulk_refusal( array $ids, string $action ): ?\WP_Error {
		$refusal = (string) apply_filters( 'wpcode_snippets_bulk_action_refusal', '', $ids, $action );
		return '' === $refusal ? null : new \WP_Error( 'wpcode_forbidden', $refusal, array( 'status' => 403 ) );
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
		$per_page = max( 1, min( 100, $per_page ) );
		return array( $page, $per_page );
	}

	/** Shared JSON schema pieces. */
	public static function pagination_schema(): array {
		return array(
			'page'     => array(
				'type'    => 'integer',
				'minimum' => 1,
				'default' => 1,
			),
			'per_page' => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 100,
				'default' => 20,
			),
		);
	}

	public static function conditional_logic_schema(): array {
		return array(
			'type'                 => 'object',
			'description'          => __( 'Where the snippet runs. {enabled, show: "show"|"hide", groups: [[{type, option, relation, value}]]}: rows in a group must all match (AND); any group matching is enough (OR). Types and options: list-conditional-logic-options. Relations: =, !=, contains, notcontains.', 'wpcode-mcp-ability' ),
			'additionalProperties' => false,
			'properties'           => array(
				'enabled' => array( 'type' => 'boolean' ),
				'show'    => array(
					'type' => 'string',
					'enum' => array( 'show', 'hide' ),
				),
				'groups'  => array(
					'type'  => 'array',
					'items' => array(
						'type'  => 'array',
						'items' => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'required'             => array( 'type', 'option' ),
							'properties'           => array(
								'type'     => array( 'type' => 'string' ),
								'option'   => array( 'type' => 'string' ),
								'relation' => array(
									'type' => 'string',
									'enum' => self::RELATIONS,
								),
								'value'    => array( 'type' => array( 'string', 'boolean', 'number', 'array' ) ),
							),
						),
					),
				),
			),
		);
	}

	public static function snippet_output_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => true,
			'properties'           => array(
				'id'        => array( 'type' => 'integer' ),
				'title'     => array( 'type' => 'string' ),
				'code_type' => array( 'type' => 'string' ),
				'status'    => array( 'type' => 'string' ),
				'active'    => array( 'type' => 'boolean' ),
				'code'      => array( 'type' => 'string' ),
			),
		);
	}
}

Plugin::init();
