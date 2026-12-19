<?php
/**
 * User meta, term meta and comment editing.
 *
 * Meta keys that carry privileges or secrets are refused on write and
 * left out of reads: the role/capability keys (writing them would be a
 * role change that skips update-user-role's promote_user check), session
 * tokens, application passwords, and anything SENSITIVE_PATTERN matches.
 *
 * @package WPCoreMCPAbility
 */

namespace WPCoreMCPAbility;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Meta {

	public static function register(): void {
		$id_prop  = array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => 'Object id.',
		);
		$key_prop = array(
			'type'        => 'string',
			'minLength'   => 1,
			'description' => 'Meta key.',
		);
		$value    = array( 'description' => 'New value (string, number, boolean, array or object). An empty string deletes the key.' );

		$defs = array(
			'get-user-meta'    => array( 'Get user meta', 'Returns one meta key of a user, or all of them when key is omitted. Role/capability keys are included in the full list; session tokens, application passwords and keys that look like secrets are never returned.', false, 'cb_get_user_meta', 'edit_user', true ),
			'update-user-meta' => array( 'Update user meta', 'Sets or deletes (empty string) one meta key of a user and returns {old, new}. Refuses role/capability keys (use update-user-role), session tokens, application passwords and keys that look like secrets.', true, 'cb_update_user_meta', 'edit_user', false ),
			'get-term-meta'    => array( 'Get term meta', 'Returns one meta key of a term, or all of them when key is omitted. Keys that look like secrets are left out.', false, 'cb_get_term_meta', 'edit_term', true ),
			'update-term-meta' => array( 'Update term meta', 'Sets or deletes (empty string) one meta key of a term and returns {old, new}. Refuses keys that look like secrets.', true, 'cb_update_term_meta', 'edit_term', false ),
		);
		foreach ( $defs as $name => $def ) {
			list( $label, $description, $write, $callback, $cap, $readonly ) = $def;
			$props = array( 'id' => $id_prop, 'key' => $key_prop );
			if ( $write ) {
				$props['value'] = $value;
			}
			wp_register_ability(
				'wp-core-mcp/' . $name,
				array(
					'label'               => $label,
					'description'         => $description,
					'category'            => Plugin::CATEGORY,
					'input_schema'        => array(
						'type'                 => 'object',
						'properties'           => $props,
						'required'             => $write ? array( 'id', 'key', 'value' ) : array( 'id' ),
						'additionalProperties' => false,
					),
					'output_schema'       => array(
						'type'        => 'object',
						'description' => $write ? 'Object with "id", "key", "old" and "new".' : 'Object with "id" and "meta".',
					),
					'execute_callback'    => array( __CLASS__, $callback ),
					'permission_callback' => static function ( $input = null ) use ( $cap ) {
						$id = Plugin::resolve_id( $input );
						return is_wp_error( $id ) ? $id : current_user_can( $cap, $id );
					},
					'meta'                => Plugin::meta( $readonly, false, true ),
				)
			);
		}

		wp_register_ability(
			'wp-core-mcp/update-comment',
			array(
				'label'               => __( 'Edit a comment', 'wp-core-mcp-ability' ),
				'description'         => __( 'Edits a comment\'s text or author name, email and URL, as the Edit Comment screen does, and returns {old, new} per changed field. Status changes go through update-comment-status. Needs the edit_comment capability for the comment.', 'wp-core-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'id'           => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => 'Comment id.',
						),
						'content'      => array( 'type' => 'string', 'minLength' => 1 ),
						'author_name'  => array( 'type' => 'string' ),
						'author_email' => array( 'type' => 'string' ),
						'author_url'   => array( 'type' => 'string' ),
					),
					'required'             => array( 'id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => 'Object with "id" and "updated": per-field {old, new}.',
				),
				'execute_callback'    => array( __CLASS__, 'cb_update_comment' ),
				'permission_callback' => static function ( $input = null ) {
					$id = Plugin::resolve_id( $input );
					return is_wp_error( $id ) ? $id : current_user_can( 'edit_comment', $id );
				},
				'meta'                => Plugin::meta( false, false, true ),
			)
		);
	}

	// ---------------------------------------------------------------------
	// Helpers
	// ---------------------------------------------------------------------

	/**
	 * User meta keys never written here and (except the role keys) never
	 * read: privileges and credentials.
	 */
	private static function user_key_refused( string $key, bool $write ): bool {
		global $wpdb;
		if ( Plugin::is_sensitive_key( $key ) ) {
			return true;
		}
		if ( in_array( $key, array( 'session_tokens', '_application_passwords' ), true ) ) {
			return true;
		}
		$role_keys = array( $wpdb->get_blog_prefix() . 'capabilities', $wpdb->get_blog_prefix() . 'user_level' );
		return $write && ( in_array( $key, $role_keys, true ) || (bool) preg_match( '/capabilities$|user_level$/', $key ) );
	}

	private static function first_or_null( $value ) {
		return '' === $value ? null : $value;
	}

	// ---------------------------------------------------------------------
	// Callbacks
	// ---------------------------------------------------------------------

	public static function cb_get_user_meta( $input ) {
		$id = (int) $input['id'];
		if ( ! get_userdata( $id ) ) {
			return new \WP_Error( 'user_not_found', __( 'No user exists with the given ID.', 'wp-core-mcp-ability' ) );
		}
		if ( isset( $input['key'] ) && '' !== $input['key'] ) {
			$key = (string) $input['key'];
			if ( self::user_key_refused( $key, false ) ) {
				return new \WP_Error( 'sensitive_key', __( 'This key holds credentials and is never returned.', 'wp-core-mcp-ability' ) );
			}
			return array( 'id' => $id, 'meta' => array( $key => get_user_meta( $id, $key ) ) );
		}
		$all = array();
		foreach ( (array) get_user_meta( $id ) as $key => $values ) {
			if ( ! self::user_key_refused( (string) $key, false ) ) {
				$all[ $key ] = array_map( 'maybe_unserialize', $values );
			}
		}
		return array( 'id' => $id, 'meta' => (object) $all );
	}

	public static function cb_update_user_meta( $input ) {
		$id = (int) $input['id'];
		if ( ! get_userdata( $id ) ) {
			return new \WP_Error( 'user_not_found', __( 'No user exists with the given ID.', 'wp-core-mcp-ability' ) );
		}
		$key = (string) $input['key'];
		if ( self::user_key_refused( $key, true ) ) {
			return new \WP_Error( 'protected_key', __( 'Role, capability, session and credential keys cannot be written here. Use update-user-role for roles.', 'wp-core-mcp-ability' ) );
		}
		$old = get_user_meta( $id, $key, true );
		if ( '' === $input['value'] ) {
			delete_user_meta( $id, $key );
		} else {
			// update_user_meta() expects slashed data, like update_post_meta().
			update_user_meta( $id, $key, wp_slash( $input['value'] ) );
		}
		return array(
			'id'  => $id,
			'key' => $key,
			'old' => self::first_or_null( $old ),
			'new' => self::first_or_null( get_user_meta( $id, $key, true ) ),
		);
	}

	public static function cb_get_term_meta( $input ) {
		$id   = (int) $input['id'];
		$term = get_term( $id );
		if ( ! $term || is_wp_error( $term ) ) {
			return new \WP_Error( 'term_not_found', __( 'No term exists with the given ID.', 'wp-core-mcp-ability' ) );
		}
		if ( isset( $input['key'] ) && '' !== $input['key'] ) {
			$key = (string) $input['key'];
			if ( Plugin::is_sensitive_key( $key ) ) {
				return new \WP_Error( 'sensitive_key', __( 'This key may contain secrets and is never returned.', 'wp-core-mcp-ability' ) );
			}
			return array( 'id' => $id, 'meta' => array( $key => get_term_meta( $id, $key ) ) );
		}
		$all = array();
		foreach ( (array) get_term_meta( $id ) as $key => $values ) {
			$all[ $key ] = array_map( 'maybe_unserialize', $values );
		}
		return array( 'id' => $id, 'meta' => (object) Plugin::strip_sensitive( $all ) );
	}

	public static function cb_update_term_meta( $input ) {
		$id   = (int) $input['id'];
		$term = get_term( $id );
		if ( ! $term || is_wp_error( $term ) ) {
			return new \WP_Error( 'term_not_found', __( 'No term exists with the given ID.', 'wp-core-mcp-ability' ) );
		}
		$key = (string) $input['key'];
		if ( Plugin::is_sensitive_key( $key ) ) {
			return new \WP_Error( 'sensitive_key', __( 'This key may contain secrets and cannot be written through this ability.', 'wp-core-mcp-ability' ) );
		}
		$old = get_term_meta( $id, $key, true );
		if ( '' === $input['value'] ) {
			delete_term_meta( $id, $key );
		} else {
			update_term_meta( $id, $key, wp_slash( $input['value'] ) );
		}
		return array(
			'id'  => $id,
			'key' => $key,
			'old' => self::first_or_null( $old ),
			'new' => self::first_or_null( get_term_meta( $id, $key, true ) ),
		);
	}

	public static function cb_update_comment( $input ) {
		$id      = (int) $input['id'];
		$comment = get_comment( $id );
		if ( ! $comment ) {
			return new \WP_Error( 'comment_not_found', __( 'No comment exists with the given ID.', 'wp-core-mcp-ability' ) );
		}
		$map  = array(
			'content'      => 'comment_content',
			'author_name'  => 'comment_author',
			'author_email' => 'comment_author_email',
			'author_url'   => 'comment_author_url',
		);
		$args = array( 'comment_ID' => $id );
		$old  = array();
		foreach ( $map as $in => $column ) {
			if ( array_key_exists( $in, $input ) ) {
				$args[ $column ] = (string) $input[ $in ];
				$old[ $in ]      = $comment->$column;
			}
		}
		if ( empty( $old ) ) {
			return new \WP_Error( 'no_fields', __( 'Provide at least one field to change.', 'wp-core-mcp-ability' ) );
		}
		if ( isset( $args['comment_author_email'] ) && '' !== $args['comment_author_email'] && ! is_email( $args['comment_author_email'] ) ) {
			return new \WP_Error( 'invalid_email', __( 'author_email is not a valid email address.', 'wp-core-mcp-ability' ) );
		}
		// wp_update_comment() expects slashed data, like wp_insert_comment().
		$result = wp_update_comment( wp_slash( $args ), true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$fresh   = get_comment( $id );
		$updated = array();
		foreach ( $old as $in => $value ) {
			$column         = $map[ $in ];
			$updated[ $in ] = array( 'old' => $value, 'new' => $fresh->$column );
		}
		return array( 'id' => $id, 'updated' => $updated );
	}
}
