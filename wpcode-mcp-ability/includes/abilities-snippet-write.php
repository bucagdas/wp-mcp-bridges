<?php
/**
 * Snippet writes. Create, update and status changes go through WPCode's own
 * WPCode_Abilities_Snippets execute methods, which run the checks of the
 * snippet editor (code type capabilities, location validation, the PHP
 * test-run before activation, testing mode, PHP disabled). Trash, restore,
 * delete and duplicate follow WPCode's Code Snippets screen, including the
 * front-end cache rebuild.
 */

namespace WPCodeMCPAbility;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SnippetWrites {

	/** Fields WPCode's own create/update abilities accept. */
	const NATIVE_FIELDS = array( 'title', 'code', 'code_type', 'auto_insert', 'location', 'insert_number', 'location_extra', 'priority', 'tags', 'note' );

	/** Fields that never change where or how code runs. */
	const HARMLESS_FIELDS = array( 'id', 'title', 'note', 'tags' );

	public static function register(): void {
		$fields = self::field_properties();

		wp_register_ability(
			'wpcode-mcp/create-snippet',
			array(
				'label'               => __( 'Create a WPCode snippet', 'wpcode-mcp-ability' ),
				'description'         => __( 'Creates a code snippet through WPCode\'s own snippet abilities (same checks as the snippet editor). Inactive unless active=true; PHP and Universal code is test-run before activation. Location must be one list-insert-locations returns for the code type; with auto_insert=false the snippet runs only through its shortcode. conditional_logic and shortcode_attributes are saved before activation, so the snippet never runs without its rules. PHP/Universal snippets need WPCODE_MCP_ENABLE_CODE_WRITES in wp-config.php; every write needs WPCode\'s "AI & Automation Access" setting on (get-status shows both).', 'wpcode-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'code', 'code_type' ),
					'properties'           => array_merge(
						$fields,
						array(
							'active' => array(
								'type'    => 'boolean',
								'default' => false,
							),
						)
					),
				),
				'output_schema'       => self::write_output_schema(),
				'execute_callback'    => array( __CLASS__, 'create_snippet' ),
				'permission_callback' => array( __CLASS__, 'permission_create' ),
				'meta'                => Plugin::meta( false, false, false ),
			)
		);

		wp_register_ability(
			'wpcode-mcp/update-snippet',
			array(
				'label'               => __( 'Update a WPCode snippet', 'wpcode-mcp-ability' ),
				'description'         => __( 'Changes the fields that are sent; others keep their value. Goes through WPCode\'s own update ability (an active snippet\'s new code is test-run; editing an active snippet needs the activation capability). "active" switches the status after the other changes are saved. Returns {old, new}: sending the "old" values back undoes the change. A PHP/Universal snippet can have its title, note and tags changed, or be deactivated, without WPCODE_MCP_ENABLE_CODE_WRITES; anything else needs it.', 'wpcode-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'id' ),
					'properties'           => array_merge(
						array(
							'id' => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
						),
						$fields,
						array(
							'active' => array( 'type' => 'boolean' ),
						)
					),
				),
				'output_schema'       => self::write_output_schema(),
				'execute_callback'    => array( __CLASS__, 'update_snippet' ),
				'permission_callback' => array( Plugin::class, 'permission_snippet' ),
				'meta'                => Plugin::meta( false, true, false ),
			)
		);

		wp_register_ability(
			'wpcode-mcp/set-snippet-status',
			array(
				'label'               => __( 'Activate or deactivate a WPCode snippet', 'wpcode-mcp-ability' ),
				'description'         => __( 'Activates (active=true) or deactivates a snippet through WPCode\'s own status ability. PHP and Universal code is test-run first and the snippet stays inactive if the run fails (the error is returned); activating them needs WPCODE_MCP_ENABLE_CODE_WRITES. Returns {old, new}.', 'wpcode-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'id', 'active' ),
					'properties'           => array(
						'id'     => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'active' => array( 'type' => 'boolean' ),
					),
				),
				'output_schema'       => self::write_output_schema(),
				'execute_callback'    => array( __CLASS__, 'set_snippet_status' ),
				'permission_callback' => array( Plugin::class, 'permission_snippet' ),
				'meta'                => Plugin::meta( false, true, true ),
			)
		);

		wp_register_ability(
			'wpcode-mcp/duplicate-snippet',
			array(
				'label'               => __( 'Duplicate a WPCode snippet', 'wpcode-mcp-ability' ),
				'description'         => __( 'Copies a snippet with WPCode_Snippet::duplicate(), as the Duplicate action does: same code and settings, title " - Copy", always inactive. Returns the new snippet.', 'wpcode-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => self::id_schema(),
				'output_schema'       => self::write_output_schema(),
				'execute_callback'    => array( __CLASS__, 'duplicate_snippet' ),
				'permission_callback' => array( Plugin::class, 'permission_snippet' ),
				'meta'                => Plugin::meta( false, false, false ),
			)
		);

		wp_register_ability(
			'wpcode-mcp/trash-snippet',
			array(
				'label'               => __( 'Trash a WPCode snippet', 'wpcode-mcp-ability' ),
				'description'         => __( 'Moves a snippet to the trash as WPCode\'s Code Snippets screen does, which also stops an active snippet: the front-end snippet cache is rebuilt (without that, a trashed active snippet keeps running). restore-snippet brings it back as inactive. Check find-snippet-usage first for shortcode snippets.', 'wpcode-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => self::id_schema(),
				'output_schema'       => self::write_output_schema(),
				'execute_callback'    => array( __CLASS__, 'trash_snippet' ),
				'permission_callback' => array( Plugin::class, 'permission_snippet' ),
				'meta'                => Plugin::meta( false, true, true ),
			)
		);

		wp_register_ability(
			'wpcode-mcp/restore-snippet',
			array(
				'label'               => __( 'Restore a trashed WPCode snippet', 'wpcode-mcp-ability' ),
				'description'         => __( 'Restores a snippet from the trash as WPCode does: it comes back inactive. Use set-snippet-status to activate it again.', 'wpcode-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => self::id_schema(),
				'output_schema'       => self::write_output_schema(),
				'execute_callback'    => array( __CLASS__, 'restore_snippet' ),
				'permission_callback' => array( Plugin::class, 'permission_snippet' ),
				'meta'                => Plugin::meta( false, false, true ),
			)
		);

		wp_register_ability(
			'wpcode-mcp/delete-snippet',
			array(
				'label'               => __( 'Delete a WPCode snippet permanently', 'wpcode-mcp-ability' ),
				'description'         => __( 'Permanently deletes a snippet that is already in the trash (trash it first with trash-snippet), as "Delete Permanently" in WPCode does. Cannot be undone: needs confirm=true. Returns the deleted snippet with its code, so it can be recreated with create-snippet.', 'wpcode-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'id' ),
					'properties'           => array(
						'id'      => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'confirm' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
				'output_schema'       => self::write_output_schema(),
				'execute_callback'    => array( __CLASS__, 'delete_snippet' ),
				'permission_callback' => array( Plugin::class, 'permission_snippet' ),
				'meta'                => Plugin::meta( false, true, true ),
			)
		);

		wp_register_ability(
			'wpcode-mcp/bulk-update-snippets',
			array(
				'label'               => __( 'Bulk activate, deactivate, trash, restore or delete WPCode snippets', 'wpcode-mcp-ability' ),
				'description'         => __( 'Applies one action to up to 100 snippets, as the bulk actions of WPCode\'s Code Snippets screen do. Runs as a dry run (what would change, what is refused and why) unless dry_run=false and confirm=true; expected_count must match the number of snippets that would change when given. activate test-runs PHP/Universal code per snippet (needs WPCODE_MCP_ENABLE_CODE_WRITES); restore and delete work on trashed snippets only.', 'wpcode-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'ids', 'action' ),
					'properties'           => array(
						'ids'            => array(
							'type'     => 'array',
							'items'    => array( 'type' => 'integer' ),
							'minItems' => 1,
							'maxItems' => 100,
						),
						'action'         => array(
							'type' => 'string',
							'enum' => array( 'activate', 'deactivate', 'trash', 'restore', 'delete' ),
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
				'execute_callback'    => array( __CLASS__, 'bulk_update_snippets' ),
				'permission_callback' => array( Plugin::class, 'permission_read' ),
				'meta'                => Plugin::meta( false, true, false ),
			)
		);
	}

	// ---------------------------------------------------------------------
	// Schemas
	// ---------------------------------------------------------------------

	private static function field_properties(): array {
		$types = Plugin::writable_code_types();
		$code  = array(
			'type'        => 'string',
			'description' => __( 'Code type: html, text, css, js, php, universal (list-code-types).', 'wpcode-mcp-ability' ),
		);
		if ( $types ) {
			$code['enum'] = $types;
		}
		return array(
			'title'                => array( 'type' => 'string' ),
			'code'                 => array(
				'type'        => 'string',
				'description' => __( 'The code. PHP snippets are stored without the opening <?php tag, as WPCode\'s editor stores them.', 'wpcode-mcp-ability' ),
			),
			'code_type'            => $code,
			'auto_insert'          => array(
				'type'        => 'boolean',
				'description' => __( 'true: insert automatically at "location"; false: run only where its shortcode is used.', 'wpcode-mcp-ability' ),
			),
			'location'             => array(
				'type'        => 'string',
				'description' => __( 'Insert location (list-insert-locations), e.g. site_wide_header, site_wide_footer, everywhere, frontend_only.', 'wpcode-mcp-ability' ),
			),
			'insert_number'        => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			'location_extra'       => array( 'type' => 'string' ),
			'priority'             => array(
				'type'        => 'integer',
				'description' => __( 'Lower runs first (default 10).', 'wpcode-mcp-ability' ),
			),
			'tags'                 => array(
				'type'  => 'array',
				'items' => array( 'type' => 'string' ),
			),
			'note'                 => array( 'type' => 'string' ),
			'conditional_logic'    => Plugin::conditional_logic_schema(),
			'shortcode_attributes' => array(
				'type'        => 'array',
				'items'       => array( 'type' => 'string' ),
				'description' => __( 'Attribute names the snippet\'s shortcode accepts; WPCode passes them to the code as variables / {attr} placeholders.', 'wpcode-mcp-ability' ),
			),
		);
	}

	private static function id_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'id' ),
			'properties'           => array(
				'id' => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
		);
	}

	private static function write_output_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => true,
			'properties'           => array(
				'id'  => array( 'type' => 'integer' ),
				'old' => array( 'type' => array( 'object', 'null' ) ),
				'new' => array( 'type' => array( 'object', 'null' ) ),
			),
		);
	}

	// ---------------------------------------------------------------------
	// Shared pieces
	// ---------------------------------------------------------------------

	/** @return bool|\WP_Error */
	public static function permission_create( $input ) {
		if ( ! current_user_can( 'wpcode_edit_snippets' ) ) {
			return false;
		}
		$type = is_array( $input ) && isset( $input['code_type'] ) ? (string) $input['code_type'] : '';
		if ( '' === $type ) {
			return new \WP_Error( 'missing_code_type', __( 'Provide "code_type" (list-code-types).', 'wpcode-mcp-ability' ), array( 'status' => 400 ) );
		}
		return \WPCode_Snippet_Input::can_edit( $type );
	}

	/**
	 * Validates conditional_logic / shortcode_attributes from the input.
	 *
	 * @return array|\WP_Error Extras for Plugin::save_extras().
	 */
	private static function extras( array $input ) {
		$extras = array();
		if ( array_key_exists( 'conditional_logic', $input ) ) {
			$logic = Plugin::conditional_logic_data( $input['conditional_logic'] );
			if ( is_wp_error( $logic ) ) {
				return $logic;
			}
			$extras = $logic;
		}
		if ( array_key_exists( 'shortcode_attributes', $input ) ) {
			$extras['shortcode_attributes'] = Plugin::shortcode_attributes( $input['shortcode_attributes'] );
		}
		return $extras;
	}

	/** Input for WPCode's own abilities: the native fields that were sent. */
	private static function native_input( array $input ): array {
		$out = array_intersect_key( $input, array_flip( self::NATIVE_FIELDS ) );
		if ( isset( $out['tags'] ) ) {
			$out['tags'] = array_values( array_map( 'strval', (array) $out['tags'] ) );
		}
		return $out;
	}

	private static function fresh( int $id ): array {
		clean_post_cache( $id );
		return Plugin::snippet_full( new \WPCode_Snippet( $id ) );
	}

	/** Top-level fields whose value differs between two snippet_full() arrays. */
	private static function changed( ?array $old, array $new ): array {
		$changed = array();
		foreach ( $new as $key => $value ) {
			if ( in_array( $key, array( 'modified', 'edit_url' ), true ) ) {
				continue;
			}
			if ( ! is_array( $old ) || ! array_key_exists( $key, $old ) || $old[ $key ] !== $value ) {
				$changed[] = $key;
			}
		}
		return $changed;
	}

	/** Runs WPCode's own set-status ability. @return true|\WP_Error */
	private static function native_status( int $id, bool $active ) {
		$native = Plugin::native_snippets();
		if ( is_wp_error( $native ) ) {
			return $native;
		}
		$result = $native->execute_set_snippet_status(
			array(
				'id'     => $id,
				'active' => $active,
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		clean_post_cache( $id );
		if ( ( 'publish' === get_post_status( $id ) ) !== $active ) {
			return new \WP_Error( 'wpcode_status_unchanged', __( 'WPCode did not change the snippet status.', 'wpcode-mcp-ability' ), array( 'status' => 500 ) );
		}
		return true;
	}

	// ---------------------------------------------------------------------
	// Callbacks
	// ---------------------------------------------------------------------

	public static function create_snippet( $input ) {
		$input = (array) $input;
		$type  = (string) ( $input['code_type'] ?? '' );
		if ( ! isset( $input['code'] ) || ! is_string( $input['code'] ) ) {
			return new \WP_Error( 'missing_code', __( 'Provide "code" (a string).', 'wpcode-mcp-ability' ), array( 'status' => 400 ) );
		}
		$error = Plugin::ai_writes_error() ?? Plugin::code_write_error( $type );
		if ( $error ) {
			return $error;
		}
		$extras = self::extras( $input );
		if ( is_wp_error( $extras ) ) {
			return $extras;
		}
		$native = Plugin::native_snippets();
		if ( is_wp_error( $native ) ) {
			return $native;
		}
		$activate = ! empty( $input['active'] );
		$data     = self::native_input( $input );
		// With rules to save, create inactive, save the rules, then activate:
		// the snippet must never run without them.
		$data['active'] = $activate && ! $extras;
		$created        = $native->execute_create_snippet( $data );
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		$id    = (int) ( $created['id'] ?? 0 );
		$saved = Plugin::save_extras( $id, $extras );
		if ( is_wp_error( $saved ) ) {
			return new \WP_Error( $saved->get_error_code(), sprintf( /* translators: 1: id, 2: message */ __( 'Snippet %1$d was created inactive, but its conditional logic / shortcode attributes were not saved: %2$s', 'wpcode-mcp-ability' ), $id, $saved->get_error_message() ), array( 'status' => 500 ) );
		}
		if ( $activate && $extras ) {
			$status = self::native_status( $id, true );
			if ( is_wp_error( $status ) ) {
				return new \WP_Error( $status->get_error_code(), sprintf( /* translators: 1: id, 2: message */ __( 'Snippet %1$d was created with its rules but left inactive: %2$s', 'wpcode-mcp-ability' ), $id, $status->get_error_message() ), array( 'status' => 400 ) );
			}
		}
		return array(
			'id'      => $id,
			'created' => true,
			'old'     => null,
			'new'     => self::fresh( $id ),
		);
	}

	public static function update_snippet( $input ) {
		$input   = (array) $input;
		$snippet = Plugin::load_snippet( (int) Plugin::snippet_id( $input ) );
		if ( is_wp_error( $snippet ) ) {
			return $snippet;
		}
		$id     = (int) $snippet->get_id();
		$old    = Plugin::snippet_full( $snippet );
		$stored = $old['code_type'];
		$type   = isset( $input['code_type'] ) ? (string) $input['code_type'] : $stored;

		$error = Plugin::ai_writes_error();
		if ( $error ) {
			return $error;
		}
		$sent     = array_diff( array_keys( $input ), self::HARMLESS_FIELDS );
		$harmless = ! $sent || ( array( 'active' ) === array_values( $sent ) && false === $input['active'] );
		if ( ! $harmless ) {
			$error = Plugin::code_write_error( $stored ) ?? Plugin::code_write_error( $type );
			if ( $error ) {
				return $error;
			}
		}
		$extras = self::extras( $input );
		if ( is_wp_error( $extras ) ) {
			return $extras;
		}
		$data = self::native_input( $input );
		if ( ! $data && ! $extras && ! array_key_exists( 'active', $input ) ) {
			return new \WP_Error( 'nothing_to_update', __( 'Nothing to update: send at least one field besides "id".', 'wpcode-mcp-ability' ), array( 'status' => 400 ) );
		}
		$native = Plugin::native_snippets();
		if ( is_wp_error( $native ) ) {
			return $native;
		}
		if ( $data ) {
			$result = $native->execute_update_snippet( array_merge( array( 'id' => $id ), $data ) );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		$saved = Plugin::save_extras( $id, $extras );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		if ( array_key_exists( 'active', $input ) && (bool) $input['active'] !== ( 'publish' === get_post_status( $id ) ) ) {
			$status = self::native_status( $id, (bool) $input['active'] );
			if ( is_wp_error( $status ) ) {
				$status->add_data( array( 'status' => 400, 'saved_fields' => array_keys( $data + $extras ) ) );
				return $status;
			}
		}
		$new = self::fresh( $id );
		return array(
			'id'      => $id,
			'changed' => self::changed( $old, $new ),
			'old'     => $old,
			'new'     => $new,
		);
	}

	public static function set_snippet_status( $input ) {
		$input   = (array) $input;
		$snippet = Plugin::load_snippet( (int) Plugin::snippet_id( $input ) );
		if ( is_wp_error( $snippet ) ) {
			return $snippet;
		}
		$id     = (int) $snippet->get_id();
		$active = (bool) $input['active'];
		$was    = 'publish' === get_post_status( $id );
		$error  = Plugin::ai_writes_error() ?? ( $active ? Plugin::code_write_error( (string) $snippet->get_code_type() ) : null );
		if ( $error ) {
			return $error;
		}
		if ( $was !== $active ) {
			$status = self::native_status( $id, $active );
			if ( is_wp_error( $status ) ) {
				return $status;
			}
		}
		return array(
			'id'      => $id,
			'changed' => $was !== $active,
			'old'     => array( 'active' => $was ),
			'new'     => array( 'active' => 'publish' === get_post_status( $id ) ),
		);
	}

	public static function duplicate_snippet( $input ) {
		$snippet = Plugin::load_snippet( (int) Plugin::snippet_id( $input ) );
		if ( is_wp_error( $snippet ) ) {
			return $snippet;
		}
		$error = Plugin::ai_writes_error() ?? Plugin::bulk_refusal( array( (int) $snippet->get_id() ), 'duplicate' );
		if ( $error ) {
			return $error;
		}
		$source = (int) $snippet->get_id();
		$copy   = function_exists( 'wpcode_get_snippet' ) ? wpcode_get_snippet( $source ) : new \WPCode_Snippet( $source );
		$copy->duplicate();
		$id = (int) $copy->get_id();
		if ( ! $id || $id === $source ) {
			return new \WP_Error( 'wpcode_save_failed', __( 'WPCode did not create the copy.', 'wpcode-mcp-ability' ), array( 'status' => 500 ) );
		}
		Plugin::after_list_change();
		return array(
			'id'        => $id,
			'source_id' => $source,
			'old'       => null,
			'new'       => self::fresh( $id ),
		);
	}

	/** Trash / restore as WPCode's Code Snippets screen does. */
	private static function move( $input, string $action ) {
		$from    = 'trash' === $action ? array( 'publish', 'draft' ) : array( 'trash' );
		$snippet = Plugin::load_snippet( (int) Plugin::snippet_id( $input ), $from );
		if ( is_wp_error( $snippet ) ) {
			return $snippet;
		}
		$id    = (int) $snippet->get_id();
		$error = Plugin::ai_writes_error() ?? Plugin::bulk_refusal( array( $id ), 'trash' === $action ? 'trash' : 'untrash' );
		if ( $error ) {
			return $error;
		}
		$old = get_post_status( $id );
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'trash' === $action ? 'trash' : 'draft',
			)
		);
		Plugin::after_list_change();
		clean_post_cache( $id );
		return array(
			'id'  => $id,
			'old' => array( 'status' => Plugin::status_name( (string) $old ) ),
			'new' => array( 'status' => Plugin::status_name( (string) get_post_status( $id ) ) ),
		);
	}

	public static function trash_snippet( $input ) {
		return self::move( $input, 'trash' );
	}

	public static function restore_snippet( $input ) {
		return self::move( $input, 'untrash' );
	}

	public static function delete_snippet( $input ) {
		$id      = Plugin::snippet_id( $input );
		$snippet = Plugin::load_snippet( (int) $id, array( 'publish', 'draft', 'trash' ) );
		if ( is_wp_error( $snippet ) ) {
			return $snippet;
		}
		if ( 'trash' !== get_post_status( $id ) ) {
			return new \WP_Error( 'snippet_not_trashed', __( 'Only trashed snippets can be deleted permanently. Trash it first with trash-snippet.', 'wpcode-mcp-ability' ), array( 'status' => 409 ) );
		}
		$error = Plugin::ai_writes_error() ?? Plugin::bulk_refusal( array( (int) $id ), 'delete' );
		if ( $error ) {
			return $error;
		}
		$old = Plugin::snippet_full( $snippet );
		if ( empty( $input['confirm'] ) ) {
			return new \WP_Error( 'confirm_required', sprintf( /* translators: %s: title */ __( 'Deleting "%s" cannot be undone. Call again with confirm=true.', 'wpcode-mcp-ability' ), $old['title'] ), array( 'status' => 400 ) );
		}
		$deleted = wp_delete_post( (int) $id, true );
		Plugin::after_list_change();
		return array(
			'id'      => (int) $id,
			'deleted' => (bool) $deleted && null === get_post( (int) $id ),
			'old'     => $old,
			'new'     => null,
		);
	}

	public static function bulk_update_snippets( $input ) {
		$input  = (array) $input;
		$action = (string) $input['action'];
		$ids    = array_values( array_unique( array_filter( array_map( 'absint', (array) $input['ids'] ) ) ) );
		$need   = in_array( $action, array( 'restore', 'delete' ), true ) ? array( 'trash' ) : array( 'publish', 'draft' );
		$plan   = array();
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			$row  = array(
				'id'     => $id,
				'action' => 'rejected',
			);
			if ( ! $post || 'wpcode' !== $post->post_type ) {
				$plan[] = $row + array( 'reason' => 'snippet_not_found' );
				continue;
			}
			$snippet           = new \WPCode_Snippet( $post );
			$type              = (string) $snippet->get_code_type();
			$row['title']      = (string) $snippet->get_title();
			$row['code_type']  = $type;
			$row['old_status'] = Plugin::status_name( $post->post_status );
			if ( ! \WPCode_Snippet_Input::can_edit( $type, $id ) ) {
				$plan[] = $row + array( 'reason' => 'forbidden' );
				continue;
			}
			if ( ! in_array( $post->post_status, $need, true ) ) {
				$plan[] = $row + array( 'reason' => 'wrong_status' );
				continue;
			}
			if ( 'activate' === $action && Plugin::code_write_error( $type ) ) {
				$plan[] = $row + array( 'reason' => 'code_writes_disabled' );
				continue;
			}
			$unchanged     = ( 'activate' === $action && 'publish' === $post->post_status ) || ( 'deactivate' === $action && 'draft' === $post->post_status );
			$row['action'] = $unchanged ? 'unchanged' : $action;
			$plan[]        = $row;
		}
		$todo    = array_values( array_filter( $plan, static fn( $r ) => ! in_array( $r['action'], array( 'rejected', 'unchanged' ), true ) ) );
		$summary = array(
			'received'  => count( $ids ),
			'to_change' => count( $todo ),
			'unchanged' => count( array_filter( $plan, static fn( $r ) => 'unchanged' === $r['action'] ) ),
			'rejected'  => count( array_filter( $plan, static fn( $r ) => 'rejected' === $r['action'] ) ),
		);
		$dry = ! array_key_exists( 'dry_run', $input ) || ! empty( $input['dry_run'] );
		if ( $dry ) {
			return array(
				'dry_run' => true,
				'action'  => $action,
				'summary' => $summary,
				'items'   => $plan,
			);
		}
		$error = Plugin::ai_writes_error();
		if ( $error ) {
			return $error;
		}
		if ( empty( $input['confirm'] ) ) {
			return new \WP_Error( 'confirm_required', sprintf( /* translators: 1: action, 2: count */ __( 'This would %1$s %2$d snippet(s). Call again with confirm=true (run a dry run first to see them).', 'wpcode-mcp-ability' ), $action, count( $todo ) ), array( 'status' => 400 ) );
		}
		if ( isset( $input['expected_count'] ) && (int) $input['expected_count'] !== count( $todo ) ) {
			return new \WP_Error( 'expected_count_mismatch', sprintf( /* translators: 1: expected, 2: actual */ __( 'expected_count is %1$d but %2$d snippet(s) would change. Nothing was changed.', 'wpcode-mcp-ability' ), (int) $input['expected_count'], count( $todo ) ), array( 'status' => 409 ) );
		}
		$wpcode_action = array(
			'activate'   => 'enable',
			'deactivate' => 'disable',
			'trash'      => 'trash',
			'restore'    => 'untrash',
			'delete'     => 'delete',
		);
		$error         = Plugin::bulk_refusal( array_column( $todo, 'id' ), $wpcode_action[ $action ] );
		if ( $error ) {
			return $error;
		}
		$done = 0;
		foreach ( $plan as $i => $row ) {
			if ( in_array( $row['action'], array( 'rejected', 'unchanged' ), true ) ) {
				continue;
			}
			$id     = (int) $row['id'];
			$result = true;
			switch ( $action ) {
				case 'activate':
				case 'deactivate':
					$result = self::native_status( $id, 'activate' === $action );
					break;
				case 'trash':
				case 'restore':
					wp_update_post(
						array(
							'ID'          => $id,
							'post_status' => 'trash' === $action ? 'trash' : 'draft',
						)
					);
					break;
				case 'delete':
					$result = (bool) wp_delete_post( $id, true );
					break;
			}
			clean_post_cache( $id );
			$plan[ $i ]['ok'] = ! is_wp_error( $result ) && false !== $result;
			if ( is_wp_error( $result ) ) {
				$plan[ $i ]['error'] = $result->get_error_message();
			}
			$plan[ $i ]['new_status'] = get_post( $id ) ? Plugin::status_name( (string) get_post_status( $id ) ) : 'deleted';
			$done                    += $plan[ $i ]['ok'] ? 1 : 0;
		}
		Plugin::after_list_change();
		$summary['changed'] = $done;
		$summary['failed']  = count( $todo ) - $done;
		return array(
			'dry_run' => false,
			'action'  => $action,
			'summary' => $summary,
			'items'   => $plan,
		);
	}
}
