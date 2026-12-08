<?php
/**
 * Site-level abilities: settings, status, sitemap, modules, analytics.
 *
 * @package RankMathMCPAbility
 */

namespace RankMathMCPAbility;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Site {

	public static function register(): void {

		wp_register_ability(
			'rank-math-mcp/get-settings',
			array(
				'label'               => __( 'Get Rank Math settings', 'rank-math-mcp-ability' ),
				'description'         => __( 'Returns one Rank Math settings group: "general", "titles", "sitemap" or "instant-indexing". Sensitive values such as API keys, tokens and secrets are removed from the response. Rank Math 1.0.277 added a native core/get-settings of its own; that one returns every group at once, this one is scoped to a single group and redacts secrets.', 'rank-math-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'group' => array(
							'type'        => 'string',
							'enum'        => array_keys( Plugin::SETTINGS_GROUPS ),
							'description' => 'Settings group to read.',
						),
					),
					'required'             => array( 'group' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => 'Object with "group" and "settings" (sensitive keys filtered out).',
				),
				'execute_callback'    => array( __CLASS__, 'cb_get_settings' ),
				'permission_callback' => array( Plugin::class, 'permission_settings' ),
				'meta'                => Plugin::meta( true, false, true ),
			)
		);

		wp_register_ability(
			'rank-math-mcp/update-settings',
			array(
				'label'               => __( 'Update a Rank Math setting', 'rank-math-mcp-ability' ),
				'description'         => __( 'Updates one top-level key in a Rank Math settings group ("general", "titles", "sitemap" or "instant-indexing"). Keys that may contain secrets are refused with an error. Rank Math 1.0.277 added native set-* abilities covering parts of the same ground (set-sitemap-settings, set-global-seo-settings and so on); those take curated field sets, while this one writes any single key in a group by name. Keys Rank Math sanitises by field id (site verification tags, custom webmaster tags, robots.txt content, sitemap page size) go through Rank Math\'s own sanitiser first, as on its settings screen; the response then carries sanitized: true when what was stored differs from what was sent. Returns the old and new value, read back after the write.', 'rank-math-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'group' => array(
							'type'        => 'string',
							'enum'        => array_keys( Plugin::SETTINGS_GROUPS ),
							'description' => 'Settings group containing the key.',
						),
						'key'   => array(
							'type'        => 'string',
							'minLength'   => 1,
							'description' => 'Top-level settings key to update.',
						),
						'value' => array(
							// Settings values are untyped by nature; declaring the
							// union keeps core's schema validator from calling
							// _doing_it_wrong() on every call.
							'type'        => array( 'string', 'integer', 'number', 'boolean', 'array', 'object', 'null' ),
							'description' => 'New value for the key.',
						),
					),
					'required'             => array( 'group', 'key', 'value' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => 'Object with "group", "key", "old" and "new"; plus "sanitized": true when Rank Math\'s own sanitiser changed the value before it was stored.',
				),
				'execute_callback'    => array( __CLASS__, 'cb_update_settings' ),
				'permission_callback' => array( Plugin::class, 'permission_settings' ),
				'meta'                => Plugin::meta( false, false, true ),
			)
		);

		wp_register_ability(
			'rank-math-mcp/toggle-module',
			array(
				'label'               => __( 'Toggle a Rank Math module', 'rank-math-mcp-ability' ),
				'description'         => __( 'Activates or deactivates one Rank Math module by updating the rank_math_modules option (same option Rank Math\'s own module screen writes). Requires confirm: true. The write goes through Rank Math\'s own Helper::update_modules(), so a module that needs database tables (redirections, 404-monitor) gets them created as part of being activated. Afterwards it does what Rank Math\'s module screen does: the rewrite rules are dropped when the sitemap or llms-txt module changes, so their URLs start or stop resolving at once, and the rank_math/module_changed action runs. Like the native set-module-status, it refuses to activate a module Rank Math marks as unavailable (e.g. a Pro module without Pro) or one whose dependency modules are off. Rank Math 1.0.277 added a native set-module-status that toggles several modules at once; this one toggles a single module and reports its old and new state. See get-status for the current module map.', 'rank-math-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'module'  => array(
							'type'        => 'string',
							'enum'        => Plugin::KNOWN_MODULES,
							'description' => 'Module id, e.g. "redirections" or "sitemap".',
						),
						'active'  => array(
							'type'        => 'boolean',
							'description' => 'true to activate, false to deactivate.',
						),
						'confirm' => array(
							'type'        => 'boolean',
							'description' => 'Must be true to proceed.',
						),
					),
					'required'             => array( 'module', 'active', 'confirm' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => 'Object with "module", "old" and "new" (active booleans).',
				),
				'execute_callback'    => array( __CLASS__, 'cb_toggle_module' ),
				'permission_callback' => array( Plugin::class, 'permission_manage_options' ),
				'meta'                => Plugin::meta( false, false, true ),
			)
		);

		wp_register_ability(
			'rank-math-mcp/get-sitemap-status',
			array(
				'label'               => __( 'Get sitemap cache status', 'rank-math-mcp-ability' ),
				'description'         => __( 'Returns the Rank Math XML sitemap cache status: whether the sitemap module is active, the cache directory path, and the list of cached sitemap files with their type. Not the same thing as the native rank-math/get-sitemap-status ability despite the shared name: that one describes the sitemap itself (whether it is enabled, the index URL, and each sitemap type with its URL and estimated entry count), while this one reports what is cached on disk, which is what clear-sitemap-cache acts on. Requires the sitemap module.', 'rank-math-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'output_schema'       => array(
					'type'        => 'object',
					'description' => 'Object with "module_active", "cache_directory" and "cached_files".',
				),
				'execute_callback'    => array( __CLASS__, 'cb_get_sitemap_status' ),
				'permission_callback' => array( Plugin::class, 'permission_sitemap' ),
				'meta'                => Plugin::meta( true, false, true ),
			)
		);

		wp_register_ability(
			'rank-math-mcp/clear-sitemap-cache',
			array(
				'label'               => __( 'Clear the sitemap cache', 'rank-math-mcp-ability' ),
				'description'         => __( 'Deletes all cached XML sitemap files so they regenerate on next request. Same effect as Rank Math\'s own cache-clearing on settings save. Safe and idempotent. Requires the sitemap module.', 'rank-math-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'output_schema'       => array(
					'type'        => 'object',
					'description' => 'Object with "old" (cached file count before) and "new" (0 after clearing).',
				),
				'execute_callback'    => array( __CLASS__, 'cb_clear_sitemap_cache' ),
				'permission_callback' => array( Plugin::class, 'permission_sitemap' ),
				'meta'                => Plugin::meta( false, false, true ),
			)
		);

		wp_register_ability(
			'rank-math-mcp/get-status',
			array(
				'label'               => __( 'Get Rank Math status', 'rank-math-mcp-ability' ),
				'description'         => __( 'Returns the Rank Math plugin status: version, database version, per-module activation map (with every toggleable module), presence of the redirections/404/analytics database tables, whether the plugin is connected to a Rank Math account, and the post types Rank Math manages. Rank Math 1.0.277 added a native get-system-status covering similar ground in its own admin-report shape; this one reads the live plugin state directly.', 'rank-math-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'output_schema'       => array(
					'type'        => 'object',
					'description' => 'Rank Math version, module map, table presence and connection status.',
				),
				'execute_callback'    => array( __CLASS__, 'cb_get_status' ),
				'permission_callback' => array( Plugin::class, 'permission_general' ),
				'meta'                => Plugin::meta( true, false, true ),
			)
		);
	}

	// ---------------------------------------------------------------------
	// Callbacks
	// ---------------------------------------------------------------------

	public static function cb_get_settings( $input ) {
		$group = (string) $input['group'];
		if ( ! isset( Plugin::SETTINGS_GROUPS[ $group ] ) ) {
			return new \WP_Error( 'invalid_group', __( 'Unknown settings group.', 'rank-math-mcp-ability' ) );
		}

		$settings = get_option( Plugin::SETTINGS_GROUPS[ $group ][0], array() );

		return array(
			'group'    => $group,
			'settings' => is_array( $settings ) ? Plugin::strip_sensitive( $settings ) : array(),
		);
	}

	public static function cb_update_settings( $input ) {
		$group = (string) $input['group'];
		$key   = (string) $input['key'];

		if ( ! isset( Plugin::SETTINGS_GROUPS[ $group ] ) ) {
			return new \WP_Error( 'invalid_group', __( 'Unknown settings group.', 'rank-math-mcp-ability' ) );
		}
		if ( Plugin::is_sensitive_key( $key ) ) {
			return new \WP_Error( 'sensitive_key', __( 'This key may contain secrets and cannot be written through this ability.', 'rank-math-mcp-ability' ) );
		}

		$option_name = Plugin::SETTINGS_GROUPS[ $group ][0];
		$settings    = get_option( $option_name, array() );
		if ( ! is_array( $settings ) ) {
			return new \WP_Error( 'invalid_option', __( 'The settings group is not stored as an array.', 'rank-math-mcp-ability' ) );
		}

		$old   = array_key_exists( $key, $settings ) ? $settings[ $key ] : null;
		$value = self::sanitize_like_rank_math( $key, $input['value'] );
		$settings[ $key ] = $value;
		update_option( $option_name, $settings );
		Plugin::reset_settings_cache();

		$readback = get_option( $option_name, array() );
		$new      = is_array( $readback ) && array_key_exists( $key, $readback ) ? $readback[ $key ] : null;

		$result = array(
			'group' => $group,
			'key'   => $key,
			'old'   => $old,
			'new'   => $new,
		);
		if ( $value !== $input['value'] ) {
			// Tell the caller that what was stored is not what was sent.
			$result['sanitized'] = true;
		}
		return $result;
	}

	/**
	 * Keys Rank Math sanitises by field id before anything else, mirrored from
	 * RankMath\Admin\Sanitize_Settings::sanitize_by_field_id() (private). These
	 * are the values Rank Math prints into <head> (site verification tags,
	 * custom webmaster tags), serves as robots.txt, or validates (sitemap page
	 * size). Re-check this list against that method on every Rank Math round:
	 * 1.0.283 added items_per_page to it.
	 */
	const FIELD_ID_SANITIZED = array(
		'robots_txt_content',
		'google_verify',
		'bing_verify',
		'baidu_verify',
		'yandex_verify',
		'pinterest_verify',
		'norton_verify',
		'custom_webmaster_tags',
		'console_caching_control',
		'items_per_page',
	);

	/**
	 * Run a value through Rank Math's own settings sanitiser where Rank Math has
	 * a rule for that field id. Writing these keys straight to the option
	 * skipped it, so update-settings stored a <script> in custom_webmaster_tags
	 * that Rank Math then printed into the <head> of every page, while Rank
	 * Math's own settings screen would have kept only the <meta> tag. Measured
	 * before this change.
	 *
	 * Only the field-id rules are applied. Rank Math picks its type-based rules
	 * from a field type its settings screen sends with each save, which a write
	 * through this verb does not have, and guessing it would corrupt values (its
	 * toggle rule turns the string "off" into "on"). The field-id rule runs
	 * first inside sanitize_field(), so the type passed here never decides the
	 * result for these keys; the rank_math/settings/sanitize_fields filter still
	 * applies.
	 *
	 * @param string $key   Setting key.
	 * @param mixed  $value Value as sent.
	 * @return mixed Value to store.
	 */
	private static function sanitize_like_rank_math( string $key, $value ) {
		if ( ! in_array( $key, self::FIELD_ID_SANITIZED, true ) || ! class_exists( '\RankMath\Admin\Sanitize_Settings' ) ) {
			return $value;
		}
		return \RankMath\Admin\Sanitize_Settings::sanitize_field( $value, 'text', $key );
	}

	public static function cb_toggle_module( $input ) {
		if ( true !== ( $input['confirm'] ?? false ) ) {
			return new \WP_Error( 'confirm_required', __( 'Pass confirm: true to toggle a module.', 'rank-math-mcp-ability' ) );
		}

		$module = (string) $input['module'];
		$enable = ! empty( $input['active'] );
		if ( ! in_array( $module, Plugin::module_ids(), true ) ) {
			return new \WP_Error( 'unknown_module', __( 'Unknown module id. See get-status for the module list.', 'rank-math-mcp-ability' ) );
		}

		// The same refusals as Rank Math's native set-module-status: a module
		// whose requirements are not met (Rank Math marks it disabled, e.g. a
		// Pro module without Pro) cannot be turned on, nor one whose
		// dependency modules are off.
		$registered = Plugin::registered_modules();
		if ( $enable && isset( $registered[ $module ] ) ) {
			$object = $registered[ $module ];
			if ( method_exists( $object, 'is_disabled' ) && $object->is_disabled() ) {
				$text = method_exists( $object, 'get' ) ? (string) $object->get( 'disabled_text' ) : '';
				return new \WP_Error(
					'module_disabled',
					'' !== $text ? wp_strip_all_tags( $text ) : __( 'Rank Math marks this module as unavailable on this site, so it cannot be activated.', 'rank-math-mcp-ability' )
				);
			}
			$deps = method_exists( $object, 'get_dependencies' ) ? (array) $object->get_dependencies() : array();
			foreach ( $deps as $dep ) {
				if ( ! Plugin::is_module_active( (string) $dep ) ) {
					return new \WP_Error(
						'unmet_dependency',
						/* translators: %s: required module id */
						sprintf( __( 'This module requires the "%s" module to be active first.', 'rank-math-mcp-ability' ), (string) $dep )
					);
				}
			}
		}

		$old = Plugin::is_module_active( $module );

		// Helper::update_modules() expects module_id => 'on'/'off' and
		// merges into the stored list itself (also creates DB tables for
		// activated modules); it does NOT take a full replacement array.
		if ( method_exists( '\RankMath\Helper', 'update_modules' ) ) {
			\RankMath\Helper::update_modules( array( $module => $enable ? 'on' : 'off' ) );
		} else {
			$modules = (array) get_option( 'rank_math_modules', array() );
			$modules = ! empty( $input['active'] )
				? array_unique( array_merge( $modules, array( $module ) ) )
				: array_values( array_diff( $modules, array( $module ) ) );
			update_option( 'rank_math_modules', $modules );
		}

		// What Rank Math's own module screen does after the same write
		// (RankMath\Rest\Admin::save_module()). Its rewrite rules carry the
		// sitemap and llms.txt routes, so they are dropped for WordPress to
		// rebuild; without this, turning the sitemap module on through this
		// ability left /sitemap_index.xml at 404 (measured on 1.0.283), while
		// the module screen served it at once. rank_math/module_changed lets
		// Rank Math react the way it does to its screen (conflicting plugin
		// notices, analytics).
		if ( in_array( $module, array( 'sitemap', 'llms-txt' ), true ) ) {
			delete_option( 'rewrite_rules' );
		}
		do_action( 'rank_math/module_changed', $module, $enable ? 'on' : 'off' );

		$new = Plugin::is_module_active( $module );

		return array(
			'module' => $module,
			'old'    => $old,
			'new'    => $new,
		);
	}

	public static function cb_get_sitemap_status() {
		if ( ! Plugin::is_module_active( 'sitemap' ) ) {
			return Plugin::module_inactive_error( 'sitemap' );
		}
		if ( ! class_exists( '\RankMath\Sitemap\Cache' ) ) {
			return new \WP_Error( 'sitemap_class_missing', __( 'Rank Math sitemap classes are not loaded.', 'rank-math-mcp-ability' ) );
		}

		$files = \RankMath\Sitemap\Cache::cached_files();

		return array(
			'module_active'   => true,
			'cache_directory' => \RankMath\Sitemap\Cache::get_cache_directory(),
			'cached_files'    => is_array( $files ) ? $files : array(),
		);
	}

	public static function cb_clear_sitemap_cache() {
		if ( ! Plugin::is_module_active( 'sitemap' ) ) {
			return Plugin::module_inactive_error( 'sitemap' );
		}
		if ( ! class_exists( '\RankMath\Sitemap\Cache' ) ) {
			return new \WP_Error( 'sitemap_class_missing', __( 'Rank Math sitemap classes are not loaded.', 'rank-math-mcp-ability' ) );
		}

		$before = \RankMath\Sitemap\Cache::cached_files();
		$old    = is_array( $before ) ? count( $before ) : 0;

		\RankMath\Sitemap\Cache::invalidate_storage();

		$after = \RankMath\Sitemap\Cache::cached_files();

		return array(
			'old' => $old,
			'new' => is_array( $after ) ? count( $after ) : 0,
		);
	}

	public static function cb_get_status() {
		$active  = (array) get_option( 'rank_math_modules', array() );
		$modules = array();
		foreach ( Plugin::module_ids() as $module ) {
			$modules[ $module ] = in_array( $module, $active, true );
		}

		return array(
			'version'          => defined( 'RANK_MATH_VERSION' ) ? RANK_MATH_VERSION : null,
			'db_version'       => (string) get_option( 'rank_math_db_version', '' ),
			'modules'          => $modules,
			'tables'           => array(
				'redirections' => null !== Plugin::table_or_null( 'rank_math_redirections' ),
				'404_logs'     => null !== Plugin::table_or_null( 'rank_math_404_logs' ),
				'analytics'    => null !== Plugin::table_or_null( 'rank_math_analytics_gsc' ),
			),
			'is_connected'     => ! empty( get_option( 'rank_math_connect_data', false ) ),
			'known_post_types' => array_values( (array) get_option( 'rank_math_known_post_types', array() ) ),
			'install_date'     => (int) get_option( 'rank_math_install_date', 0 ),
		);
	}
}
