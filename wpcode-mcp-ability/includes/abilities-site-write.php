<?php
/**
 * Site-level writes: header and footer code, settings, import.
 */

namespace WPCodeMCPAbility;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SiteWrites {

	/**
	 * Settings update-settings may change: the keys WPCode > Settings saves
	 * in Lite (WPCode_Admin_Page_Settings::submit_listener), minus those left
	 * to a person (read_only_settings()).
	 */
	const WRITABLE_SETTINGS = array(
		'error_logging'        => 'boolean',
		'headers_footers_mode' => 'boolean',
		'editor_height_auto'   => 'boolean',
		'editor_height'        => 'integer',
		'admin_bar_info'       => 'boolean',
		'dark_mode'            => 'boolean',
		'uninstall_data'       => 'boolean',
	);

	/** Settings that change what WPCode deletes or disables: confirm before turning them on. */
	const CONFIRM_SETTINGS = array( 'headers_footers_mode', 'uninstall_data' );

	public static function read_only_settings(): array {
		return array(
			'abilities_write_enabled' => __( 'WPCode\'s "AI & Automation Access" switch decides whether AI tools may write; an AI tool must not change it.', 'wpcode-mcp-ability' ),
			'usage_tracking'          => __( 'Sends usage data to WPCode: a consent decision for a person.', 'wpcode-mcp-ability' ),
			'completely_disable_php'  => __( 'A security switch (WPCode Pro): left to a person.', 'wpcode-mcp-ability' ),
			'wpcode_edit_php_snippets / wpcode_edit_html_snippets / wpcode_edit_text_snippets / wpcode_manage_conversion_pixels / wpcode_file_editor' => __( 'Access roles (WPCode Pro): left to a person.', 'wpcode-mcp-ability' ),
		);
	}

	public static function register(): void {
		$setting_props = array();
		foreach ( self::WRITABLE_SETTINGS as $key => $type ) {
			$setting_props[ $key ] = 'integer' === $type ? array(
				'type'    => 'integer',
				'minimum' => 1,
			) : array( 'type' => 'boolean' );
		}

		wp_register_ability(
			'wpcode-mcp/update-headers-footers',
			array(
				'label'               => __( 'Update WPCode header and footer code', 'wpcode-mcp-ability' ),
				'description'         => __( 'Changes the site-wide header, body and/or footer code (WPCode > Header & Footer) through WPCode\'s own ability, which also clears supported page caches. mode "append" (default) adds the code on a new line after the existing code; "replace" overwrites the sections that are sent. Returns {old, new}: calling again with mode "replace" and the "old" values undoes it. Needs WPCode\'s "AI & Automation Access" setting on.', 'wpcode-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'header' => array( 'type' => 'string' ),
						'body'   => array( 'type' => 'string' ),
						'footer' => array( 'type' => 'string' ),
						'mode'   => array(
							'type'    => 'string',
							'enum'    => array( 'append', 'replace' ),
							'default' => 'append',
						),
					),
				),
				'output_schema'       => array(
					'type'                 => 'object',
					'additionalProperties' => true,
					'properties'           => array(
						'old' => array( 'type' => 'object' ),
						'new' => array( 'type' => 'object' ),
					),
				),
				'execute_callback'    => array( __CLASS__, 'update_headers_footers' ),
				'permission_callback' => array( Reads::class, 'permission_headers_footers' ),
				'meta'                => Plugin::meta( false, true, false ),
			)
		);

		wp_register_ability(
			'wpcode-mcp/update-settings',
			array(
				'label'               => __( 'Update WPCode settings', 'wpcode-mcp-ability' ),
				'description'         => __( 'Changes WPCode settings, as WPCode > Settings saves them: error_logging, headers_footers_mode (true turns every snippet off and keeps only Header & Footer code), editor_height, editor_height_auto, admin_bar_info, dark_mode, uninstall_data (true deletes all WPCode data when the plugin is deleted). Turning headers_footers_mode or uninstall_data on needs confirm=true. The AI access switch, usage tracking, PHP kill switch and access roles are left to a person. Returns {old, new}.', 'wpcode-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'settings' ),
					'properties'           => array(
						'settings' => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'minProperties'        => 1,
							'properties'           => $setting_props,
						),
						'confirm'  => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
				'output_schema'       => array(
					'type'                 => 'object',
					'additionalProperties' => true,
					'properties'           => array(
						'old' => array( 'type' => 'object' ),
						'new' => array( 'type' => 'object' ),
					),
				),
				'execute_callback'    => array( __CLASS__, 'update_settings' ),
				'permission_callback' => array( __CLASS__, 'permission_settings' ),
				'meta'                => Plugin::meta( false, true, true ),
			)
		);

		wp_register_ability(
			'wpcode-mcp/import-snippets',
			array(
				'label'               => __( 'Import WPCode snippets', 'wpcode-mcp-ability' ),
				'description'         => __( 'Creates snippets from WPCode export data (the objects export-snippets returns, or the contents of a WPCode export .json file), the way WPCode > Tools > Import does: ids are dropped so nothing existing is overwritten. Imported snippets are always inactive; activate them with set-snippet-status. Runs as a dry run unless dry_run=false and confirm=true; expected_count must match the number of snippets that would be created when given. PHP/Universal snippets need WPCODE_MCP_ENABLE_CODE_WRITES and are otherwise refused one by one.', 'wpcode-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'snippets' ),
					'properties'           => array(
						'snippets'       => array(
							'type'     => 'array',
							'minItems' => 1,
							'maxItems' => 100,
							'items'    => array(
								'type'                 => 'object',
								'additionalProperties' => true,
								'required'             => array( 'code_type' ),
								'properties'           => array(
									'title'     => array( 'type' => 'string' ),
									'code'      => array( 'type' => 'string' ),
									'code_type' => array( 'type' => 'string' ),
								),
							),
						),
						'dry_run'        => array(
							'type'    => 'boolean',
							'default' => true,
						),
						'confirm'        => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'expected_count' => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
					),
				),
				'output_schema'       => array(
					'type'                 => 'object',
					'additionalProperties' => true,
					'properties'           => array(
						'items' => array( 'type' => 'array' ),
					),
				),
				'execute_callback'    => array( __CLASS__, 'import_snippets' ),
				'permission_callback' => array( Plugin::class, 'permission_read' ),
				'meta'                => Plugin::meta( false, false, false ),
			)
		);
	}

	// ---------------------------------------------------------------------

	public static function update_headers_footers( $input ) {
		$input = (array) $input;
		$error = Plugin::ai_writes_error();
		if ( $error ) {
			return $error;
		}
		if ( ! class_exists( '\WPCode_Abilities_Headers_Footers' ) ) {
			return new \WP_Error( 'wpcode_too_old', __( 'This WPCode version has no header & footer abilities class (WPCode 2.4.1 or newer is needed).', 'wpcode-mcp-ability' ), array( 'status' => 501 ) );
		}
		$old    = Reads::headers_footers_values();
		$result = ( new \WPCode_Abilities_Headers_Footers() )->execute_update_headers_footers( $input );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$new = Reads::headers_footers_values();
		return array(
			'mode'    => ( $input['mode'] ?? 'append' ),
			'changed' => array_keys( array_diff_assoc( $new, $old ) ),
			'old'     => $old,
			'new'     => $new,
		);
	}

	/** WPCode > Settings is gated by this capability (WPCode_Admin_Page_Settings). */
	public static function permission_settings(): bool {
		return current_user_can( 'wpcode_manage_settings' );
	}

	public static function update_settings( $input ) {
		$input    = (array) $input;
		$settings = (array) ( $input['settings'] ?? array() );
		$changes  = array();
		foreach ( $settings as $key => $value ) {
			if ( ! isset( self::WRITABLE_SETTINGS[ $key ] ) || preg_match( Plugin::SENSITIVE_PATTERN, (string) $key ) ) {
				$reason = self::read_only_settings()[ $key ] ?? __( 'Not a setting this bridge changes.', 'wpcode-mcp-ability' );
				return new \WP_Error( 'setting_not_writable', sprintf( /* translators: 1: key, 2: reason */ __( '"%1$s" cannot be changed here: %2$s Nothing was changed.', 'wpcode-mcp-ability' ), $key, $reason ), array( 'status' => 400 ) );
			}
			$changes[ $key ] = 'integer' === self::WRITABLE_SETTINGS[ $key ] ? max( 1, absint( $value ) ) : (bool) $value;
		}
		if ( ! $changes ) {
			return new \WP_Error( 'nothing_to_update', __( 'Send at least one setting.', 'wpcode-mcp-ability' ), array( 'status' => 400 ) );
		}
		$stored = get_option( 'wpcode_settings', array() );
		$stored = is_array( $stored ) ? $stored : array();
		$old    = array();
		foreach ( $changes as $key => $value ) {
			$old[ $key ] = $stored[ $key ] ?? null;
		}
		foreach ( self::CONFIRM_SETTINGS as $key ) {
			if ( ! empty( $changes[ $key ] ) && empty( $old[ $key ] ) && empty( $input['confirm'] ) ) {
				return new \WP_Error(
					'confirm_required',
					'headers_footers_mode' === $key
						? __( 'Turning on headers_footers_mode stops every snippet on the site (only Header & Footer code stays). Call again with confirm=true.', 'wpcode-mcp-ability' )
						: __( 'Turning on uninstall_data makes WPCode delete all snippets and settings when the plugin is deleted. Call again with confirm=true.', 'wpcode-mcp-ability' ),
					array( 'status' => 400 )
				);
			}
		}
		// What WPCode > Settings does on save.
		wpcode()->settings->bulk_update_options( $changes );
		$stored = get_option( 'wpcode_settings', array() );
		$new    = array();
		foreach ( $changes as $key => $value ) {
			$new[ $key ] = is_array( $stored ) ? ( $stored[ $key ] ?? null ) : null;
		}
		return array(
			'changed' => array_keys( array_filter( $changes, static fn( $v, $k ) => $old[ $k ] !== $new[ $k ], ARRAY_FILTER_USE_BOTH ) ),
			'old'     => $old,
			'new'     => $new,
		);
	}

	public static function import_snippets( $input ) {
		$input = (array) $input;
		$plan  = array();
		$rows  = array();
		foreach ( array_values( (array) $input['snippets'] ) as $i => $item ) {
			$item = (array) $item;
			$type = isset( $item['code_type'] ) ? sanitize_key( (string) $item['code_type'] ) : '';
			$row  = array(
				'index'     => $i,
				'title'     => (string) ( $item['title'] ?? '' ),
				'code_type' => $type,
				'action'    => 'create',
			);
			if ( '' === $type ) {
				// WPCode's importer skips these too.
				$row['action'] = 'rejected';
				$row['reason'] = 'missing_code_type';
			} elseif ( ! \WPCode_Snippet_Input::can_edit( $type ) ) {
				$row['action'] = 'rejected';
				$row['reason'] = 'forbidden';
			} elseif ( Plugin::code_write_error( $type ) ) {
				$row['action'] = 'rejected';
				$row['reason'] = 'code_writes_disabled';
			} elseif ( ! in_array( $type, Plugin::writable_code_types(), true ) ) {
				$row['note'] = __( 'This code type does not run on this site (WPCode Pro type); it is imported but stays unused.', 'wpcode-mcp-ability' );
			}
			$plan[] = $row;
			if ( 'create' === $row['action'] ) {
				$rows[ $i ] = $item;
			}
		}
		$summary = array(
			'received'  => count( $plan ),
			'to_create' => count( $rows ),
			'rejected'  => count( $plan ) - count( $rows ),
		);
		if ( ! array_key_exists( 'dry_run', $input ) || ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run' => true,
				'summary' => $summary,
				'items'   => $plan,
			);
		}
		$error = Plugin::ai_writes_error();
		if ( $error ) {
			return $error;
		}
		if ( empty( $input['confirm'] ) ) {
			return new \WP_Error( 'confirm_required', sprintf( /* translators: %d: count */ __( 'This would create %d snippet(s). Call again with confirm=true.', 'wpcode-mcp-ability' ), count( $rows ) ), array( 'status' => 400 ) );
		}
		if ( isset( $input['expected_count'] ) && (int) $input['expected_count'] !== count( $rows ) ) {
			return new \WP_Error( 'expected_count_mismatch', sprintf( /* translators: 1: expected, 2: actual */ __( 'expected_count is %1$d but %2$d snippet(s) would be created. Nothing was imported.', 'wpcode-mcp-ability' ), (int) $input['expected_count'], count( $rows ) ), array( 'status' => 409 ) );
		}
		$created = 0;
		foreach ( $rows as $i => $item ) {
			// As WPCode_Admin_Page_Tools::handle_import_file(): drop the id, slash, filter, save.
			unset( $item['id'], $item['active'] );
			if ( ! isset( $item['code'] ) ) {
				$item['code'] = '';
			}
			if ( 'text' === $plan[ $i ]['code_type'] && ! current_user_can( 'unfiltered_html' ) ) {
				$item['code'] = wp_kses_post( (string) $item['code'] );
			}
			$data = apply_filters( 'wpcode_import_snippet_data', wp_slash( $item ) );
			wpcode()->error->clear_errors();
			$snippet = new \WPCode_Snippet( $data );
			$id      = (int) $snippet->save();
			if ( $id ) {
				$plan[ $i ]['id']     = $id;
				$plan[ $i ]['status'] = Plugin::status_name( (string) get_post_status( $id ) );
				++$created;
			} else {
				$plan[ $i ]['action'] = 'failed';
				$plan[ $i ]['reason'] = wpcode()->error->get_last_error_message();
			}
		}
		$summary['created'] = $created;
		return array(
			'dry_run' => false,
			'summary' => $summary,
			'items'   => $plan,
		);
	}
}
