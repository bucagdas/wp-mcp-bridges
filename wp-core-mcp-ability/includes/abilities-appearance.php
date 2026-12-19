<?php
/**
 * Customizer settings (theme mods, theme options, Additional CSS), the
 * block type registry, and cache clearing.
 *
 * Customizer writes go through the Customizer's own save path,
 * WP_Customize_Manager::save_changeset_post() with status "publish",
 * not set_theme_mod()/update_option(). That runs each setting's
 * capability check, validate and sanitize callbacks, and the
 * customize_save / customize_save_after actions themes hang their
 * caches on (GeneratePress rebuilds its dynamic CSS cache on
 * customize_save_after; a raw set_theme_mod() would leave the front end
 * serving the old CSS with no error). A changeset post is created and
 * published exactly as when someone clicks Publish in the Customizer.
 *
 * @package WPCoreMCPAbility
 */

namespace WPCoreMCPAbility;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Appearance {

	public static function register(): void {
		wp_register_ability(
			'wp-core-mcp/list-customizer-settings',
			array(
				'label'               => __( 'List Customizer settings', 'wp-core-mcp-ability' ),
				'description'         => __( 'Lists the settings the active theme and plugins register in the Customizer (Appearance > Customize), with their current values: theme mods, theme options, site identity, Additional CSS (custom_css[<theme>]). Filter by section or a search term in the id. Widget and menu settings are not included (and cannot be updated here); use the widget and menu abilities. Settings whose id looks like a secret are left out.', 'wp-core-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => array( 'object', 'null' ),
					'properties'           => array(
						'section'  => array(
							'type'        => 'string',
							'description' => 'Only settings shown in this Customizer section (e.g. "title_tagline", "custom_css").',
						),
						'search'   => array(
							'type'        => 'string',
							'description' => 'Only settings whose id contains this text.',
						),
						'per_page' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 100,
							'default' => 20,
						),
						'page'     => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => 'Object with "total" and "settings": array of {id, type, section, label, value}.',
				),
				'execute_callback'    => array( __CLASS__, 'cb_list_settings' ),
				'permission_callback' => array( __CLASS__, 'permission_customize' ),
				'meta'                => Plugin::meta( true, false, true ),
			)
		);

		wp_register_ability(
			'wp-core-mcp/update-customizer-settings',
			array(
				'label'               => __( 'Update Customizer settings', 'wp-core-mcp-ability' ),
				'description'         => __( 'Saves one or more Customizer settings (ids from list-customizer-settings) and publishes them, the same way the Customizer\'s Publish button does: each setting\'s own validation and sanitizing runs, and the theme\'s after-save hooks run (for example GeneratePress rebuilding its CSS). A value that fails validation is reported and nothing is saved. Returns {old, new} per setting, read back after publishing. dry_run: true only validates.', 'wp-core-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'settings' => array(
							'type'                 => 'object',
							'minProperties'        => 1,
							'description'          => 'Setting id => new value, e.g. {"blogdescription":"New tagline","custom_css[generatepress]":"body{}"}.',
							'additionalProperties' => array(
								'type' => array( 'string', 'integer', 'number', 'boolean', 'array', 'object', 'null' ),
							),
						),
						'dry_run'  => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => 'true = validate only, save nothing.',
						),
					),
					'required'             => array( 'settings' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => 'Object with "updated": setting id => {old, new}, or "valid": true on a dry run.',
				),
				'execute_callback'    => array( __CLASS__, 'cb_update_settings' ),
				'permission_callback' => array( __CLASS__, 'permission_customize' ),
				'meta'                => Plugin::meta( false, false, true ),
			)
		);

		wp_register_ability(
			'wp-core-mcp/list-block-types',
			array(
				'label'               => __( 'List block types', 'wp-core-mcp-ability' ),
				'description'         => __( 'Lists the block types registered on the site (core and plugin blocks) with title, category, parent restriction, whether they render on the server, and their attribute names. Use it before writing block markup into post content. Filter by namespace (e.g. "core", "generateblocks") or a search term.', 'wp-core-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => array( 'object', 'null' ),
					'properties'           => array(
						'namespace' => array( 'type' => 'string' ),
						'search'    => array( 'type' => 'string' ),
						'per_page'  => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 100,
							'default' => 20,
						),
						'page'      => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => 'Object with "total" and "block_types": array of {name, title, category, parent, dynamic, attributes}.',
				),
				'execute_callback'    => array( __CLASS__, 'cb_list_block_types' ),
				'permission_callback' => static function () {
					return current_user_can( 'edit_posts' );
				},
				'meta'                => Plugin::meta( true, false, true ),
			)
		);

		wp_register_ability(
			'wp-core-mcp/flush-cache',
			array(
				'label'               => __( 'Clear a cache', 'wp-core-mcp-ability' ),
				'description'         => __( 'Clears one of WordPress\'s own caches. "expired_transients" deletes transients whose time is up (what WordPress does daily). "object_cache" empties the whole object cache (wp_cache_flush): harmless on a site without a persistent cache, but on a Redis/Memcached site every following request rebuilds its cache, so it needs confirm: true. Page-cache plugins and CDNs are not touched.', 'wp-core-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'target'  => array(
							'type' => 'string',
							'enum' => array( 'expired_transients', 'object_cache' ),
						),
						'confirm' => array(
							'type'        => 'boolean',
							'description' => 'Required (true) for object_cache.',
						),
					),
					'required'             => array( 'target' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => 'Object with "target", "persistent_object_cache" and, for transients, "old"/"new" counts.',
				),
				'execute_callback'    => array( __CLASS__, 'cb_flush_cache' ),
				'permission_callback' => static function () {
					return current_user_can( 'manage_options' );
				},
				'meta'                => Plugin::meta( false, false, true ),
			)
		);
	}

	public static function permission_customize( $input = null ): bool {
		return current_user_can( 'customize' );
	}

	// ---------------------------------------------------------------------
	// Customizer
	// ---------------------------------------------------------------------

	/**
	 * A Customizer manager with settings registered, as the Customizer
	 * screen builds it. The widget and menu components stay loaded:
	 * themes' customize_register callbacks may expect them, and their
	 * settings are filtered out by listable() instead.
	 */
	private static function manager(): \WP_Customize_Manager {
		require_once ABSPATH . WPINC . '/class-wp-customize-manager.php';
		$manager = new \WP_Customize_Manager( array( 'settings_previewed' => false ) );
		// Core builds the Customizer in the global $wp_customize, and theme
		// callbacks use that global rather than their argument
		// (GeneratePress_Customize_Field::add_title() did, and failed on
		// null without it).
		global $wp_customize;
		$previous     = $wp_customize;
		$wp_customize = $manager;
		ob_start();
		do_action( 'customize_register', $manager );
		ob_end_clean();
		$wp_customize = $previous;
		return $manager;
	}

	private static function setting_sections( \WP_Customize_Manager $manager ): array {
		$map = array();
		foreach ( $manager->controls() as $control ) {
			foreach ( (array) $control->settings as $setting ) {
				if ( $setting instanceof \WP_Customize_Setting && ! isset( $map[ $setting->id ] ) ) {
					$map[ $setting->id ] = array( 'section' => (string) $control->section, 'label' => wp_strip_all_tags( (string) $control->label ) );
				}
			}
		}
		return $map;
	}

	/**
	 * Widget and menu settings belong to the widget and menu abilities,
	 * which keep their own bookkeeping; secrets are never listed.
	 */
	private static function listable( \WP_Customize_Setting $setting ): bool {
		if ( preg_match( '/^(widget_|sidebars_widgets\[|nav_menu)/', $setting->id ) ) {
			return false;
		}
		return ! Plugin::is_sensitive_key( $setting->id ) && $setting->check_capabilities();
	}

	public static function cb_list_settings( $input ) {
		$manager  = self::manager();
		$sections = self::setting_sections( $manager );
		$section  = isset( $input['section'] ) ? (string) $input['section'] : '';
		$search   = isset( $input['search'] ) ? (string) $input['search'] : '';
		$per_page = isset( $input['per_page'] ) ? min( 100, max( 1, (int) $input['per_page'] ) ) : 20;
		$page     = isset( $input['page'] ) ? max( 1, (int) $input['page'] ) : 1;

		$rows = array();
		foreach ( $manager->settings() as $setting ) {
			if ( ! self::listable( $setting ) ) {
				continue;
			}
			$where = $sections[ $setting->id ]['section'] ?? '';
			if ( '' !== $section && $section !== $where ) {
				continue;
			}
			if ( '' !== $search && false === stripos( $setting->id, $search ) ) {
				continue;
			}
			$rows[] = $setting;
		}
		$total = count( $rows );
		$rows  = array_slice( $rows, ( $page - 1 ) * $per_page, $per_page );

		$out = array();
		foreach ( $rows as $setting ) {
			$value = $setting->value();
			$out[] = array(
				'id'      => $setting->id,
				'type'    => $setting->type,
				'section' => $sections[ $setting->id ]['section'] ?? null,
				'label'   => $sections[ $setting->id ]['label'] ?? null,
				'value'   => is_array( $value ) ? Plugin::strip_sensitive( $value ) : $value,
			);
		}
		return array( 'total' => $total, 'settings' => $out );
	}

	public static function cb_update_settings( $input ) {
		$values = (array) $input['settings'];
		$manager = self::manager();

		$old = array();
		foreach ( $values as $id => $value ) {
			$setting = $manager->get_setting( (string) $id );
			if ( ! $setting ) {
				return new \WP_Error( 'unknown_setting', sprintf( /* translators: %s: setting id */ __( 'No Customizer setting "%s". See list-customizer-settings.', 'wp-core-mcp-ability' ), $id ) );
			}
			if ( ! self::listable( $setting ) ) {
				return new \WP_Error( 'setting_not_allowed', sprintf( /* translators: %s: setting id */ __( 'Setting "%s" cannot be changed through this ability.', 'wp-core-mcp-ability' ), $id ) );
			}
			$old[ $id ] = $setting->value();
		}

		$validities = $manager->validate_setting_values( $values, array( 'validate_capability' => true ) );
		$errors     = array();
		foreach ( $validities as $id => $validity ) {
			if ( is_wp_error( $validity ) ) {
				$errors[ $id ] = $validity->get_error_message();
			}
		}
		if ( $errors ) {
			return new \WP_Error( 'invalid_setting_values', __( 'Some values were rejected by their setting\'s validation; nothing was saved.', 'wp-core-mcp-ability' ), array( 'settings' => $errors ) );
		}
		if ( ! empty( $input['dry_run'] ) ) {
			return array( 'valid' => true, 'settings' => array_keys( $values ) );
		}

		$data = array();
		foreach ( $values as $id => $value ) {
			$data[ $id ] = array( 'value' => $value );
		}

		// _wp_customize_publish_changeset() publishes through the global
		// manager when one exists.
		global $wp_customize;
		$previous     = $wp_customize;
		$wp_customize = $manager;
		ob_start();
		$result = $manager->save_changeset_post( array( 'status' => 'publish', 'data' => $data ) );
		ob_end_clean();
		$wp_customize = $previous;
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$updated = array();
		foreach ( $old as $id => $value ) {
			$updated[ $id ] = array( 'old' => $value, 'new' => self::stored_value( $manager->get_setting( (string) $id ) ) );
		}
		return array( 'updated' => $updated );
	}

	/**
	 * Reads an option or theme_mod setting from storage. value() is not
	 * enough for read-back: multidimensional settings (theme_options[key])
	 * share a static per-request cache of the root value, and a second
	 * manager built in the same request did not have the theme's settings
	 * at all; both gave null for a value that was stored correctly
	 * (measured with generate_settings[background_color]).
	 */
	private static function stored_value( \WP_Customize_Setting $setting ) {
		$data = $setting->id_data();
		if ( 'option' === $setting->type ) {
			$root = get_option( $data['base'], null );
		} elseif ( 'theme_mod' === $setting->type ) {
			$root = get_theme_mod( $data['base'], null );
		} else {
			return $setting->value();
		}
		foreach ( (array) $data['keys'] as $key ) {
			if ( ! is_array( $root ) || ! array_key_exists( $key, $root ) ) {
				return $setting->default;
			}
			$root = $root[ $key ];
		}
		return null === $root ? $setting->default : $root;
	}

	// ---------------------------------------------------------------------
	// Block types, caches
	// ---------------------------------------------------------------------

	public static function cb_list_block_types( $input ) {
		$namespace = isset( $input['namespace'] ) ? rtrim( (string) $input['namespace'], '/' ) . '/' : '';
		$search    = isset( $input['search'] ) ? (string) $input['search'] : '';
		$per_page  = isset( $input['per_page'] ) ? min( 100, max( 1, (int) $input['per_page'] ) ) : 20;
		$page      = isset( $input['page'] ) ? max( 1, (int) $input['page'] ) : 1;

		$rows = array();
		foreach ( \WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $type ) {
			if ( '/' !== $namespace && '' !== $namespace && 0 !== strpos( $name, $namespace ) ) {
				continue;
			}
			if ( '' !== $search && false === stripos( $name . ' ' . $type->title, $search ) ) {
				continue;
			}
			$rows[ $name ] = $type;
		}
		ksort( $rows );
		$total = count( $rows );
		$out   = array();
		foreach ( array_slice( $rows, ( $page - 1 ) * $per_page, $per_page ) as $name => $type ) {
			$out[] = array(
				'name'       => $name,
				'title'      => (string) $type->title,
				'category'   => $type->category,
				'parent'     => $type->parent,
				'dynamic'    => $type->is_dynamic(),
				'attributes' => array_keys( (array) $type->attributes ),
			);
		}
		return array( 'total' => $total, 'block_types' => $out );
	}

	private static function count_transients(): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%' OR option_name LIKE '\\_site\\_transient\\_%'" );
	}

	public static function cb_flush_cache( $input ) {
		$target     = (string) $input['target'];
		$persistent = wp_using_ext_object_cache();
		if ( 'object_cache' === $target ) {
			if ( true !== ( $input['confirm'] ?? false ) ) {
				return new \WP_Error( 'confirm_required', __( 'Pass confirm: true to empty the object cache.', 'wp-core-mcp-ability' ) );
			}
			return array(
				'target'                  => $target,
				'persistent_object_cache' => $persistent,
				'flushed'                 => (bool) wp_cache_flush(),
			);
		}
		$before = self::count_transients();
		delete_expired_transients( true );
		return array(
			'target'                  => $target,
			'persistent_object_cache' => $persistent,
			'old'                     => $before,
			'new'                     => self::count_transients(),
		);
	}
}
