<?php
/**
 * Code-writing surface: plugin and theme install / activate / update /
 * delete, translation updates, plus a read-only update check.
 *
 * Everything except check-updates registers ONLY when wp-config.php
 * defines WP_CORE_MCP_ENABLE_CODE_WRITES as true, and every one of those
 * calls needs confirm: true. Without the constant the abilities do not
 * exist at all (not even as "permission denied").
 *
 * Each verb follows the path WordPress's own admin screens take
 * (wp_ajax_install_plugin, wp_ajax_update_plugin, wp_ajax_delete_theme
 * and so on): plugins_api()/themes_api() for the package, the core
 * upgrader classes with WP_Ajax_Upgrader_Skin, bulk_upgrade() for
 * updates (keeps an active plugin active and runs maintenance mode),
 * delete_plugins()/delete_theme() for removal. WordPress's own
 * capabilities apply, so DISALLOW_FILE_MODS switches the install,
 * update and delete verbs off by itself.
 *
 * Packages come only from wordpress.org: the caller gives a slug, never a
 * URL, and the download link the API returns must be on
 * downloads.wordpress.org. Taking a URL would let a caller make the
 * server fetch and execute code from anywhere.
 *
 * Not covered, on purpose: core updates (a failed or half-finished core
 * update takes down the same HTTP channel the agent is calling through,
 * and cannot be tested on Studio, which manages its own core), the
 * plugin/theme file editor and wp-config.php edits (one syntax error
 * makes the site, and this bridge, unreachable with no way back through
 * the same channel).
 *
 * @package WPCoreMCPAbility
 */

namespace WPCoreMCPAbility;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Code {

	const FLAG = 'WP_CORE_MCP_ENABLE_CODE_WRITES';

	/**
	 * Plugin directories this bridge refuses to deactivate or delete:
	 * the bridge itself and the MCP Adapter. Either would cut off the
	 * channel the agent is calling through, mid-call.
	 */
	const PROTECTED_PLUGIN_DIRS = array( 'wp-core-mcp-ability', 'mcp-adapter' );

	const SLUG_PATTERN = '^[a-z0-9][a-z0-9_-]*$';

	public static function enabled(): bool {
		return defined( self::FLAG ) && true === (bool) constant( self::FLAG );
	}

	public static function register(): void {
		wp_register_ability(
			'wp-core-mcp/check-updates',
			array(
				'label'               => __( 'Check for updates', 'wp-core-mcp-ability' ),
				'description'         => __( 'Lists available updates for WordPress core, plugins, themes and translations, from WordPress\'s own update data. By default it reads what WordPress last fetched (the Dashboard > Updates data); refresh: true asks wordpress.org again first, as the Updates screen\'s "Check again" does. Read-only: it never installs anything. The install/update/delete abilities exist only when wp-config.php defines WP_CORE_MCP_ENABLE_CODE_WRITES as true.', 'wp-core-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => array( 'object', 'null' ),
					'properties'           => array(
						'refresh' => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => 'true = ask wordpress.org for fresh update data before answering.',
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => 'Object with "core" {current, available}, "plugins" [{file, name, current, new}], "themes" [{stylesheet, name, current, new}], "translations" [{type, slug, language, version}], "checked" (last check time, UTC) and "code_writes_enabled".',
				),
				'execute_callback'    => array( __CLASS__, 'cb_check_updates' ),
				'permission_callback' => array( __CLASS__, 'permission_check_updates' ),
				'meta'                => Plugin::meta( true, false, true ),
			)
		);

		if ( ! self::enabled() ) {
			return;
		}

		$confirm = array(
			'type'        => 'boolean',
			'description' => 'Must be true to proceed.',
		);
		$file    = array(
			'type'        => 'string',
			'minLength'   => 3,
			'description' => 'Plugin file as list-plugins returns it, e.g. "hello-dolly/hello.php".',
		);
		$slug    = array(
			'type'        => 'string',
			'pattern'     => self::SLUG_PATTERN,
			'description' => 'wordpress.org slug, e.g. "hello-dolly".',
		);
		$sheet   = array(
			'type'        => 'string',
			'pattern'     => self::SLUG_PATTERN,
			'description' => 'Theme directory name (stylesheet) as list-themes returns it.',
		);

		$verbs = array(
			'install-plugin'    => array( 'Install a plugin', 'Installs a plugin from the wordpress.org directory by slug (never from a URL). The plugin is left inactive; use activate-plugin next. Refuses a slug that is already installed. Requires confirm: true and the install_plugins capability.', array( 'slug' => $slug ), 'cb_install_plugin', 'install_plugins', false, false ),
			'activate-plugin'   => array( 'Activate a plugin', 'Activates an installed plugin and runs its activation hook, like the Activate link on the Plugins screen. WordPress first checks the plugin\'s required WordPress and PHP versions. A plugin that crashes on activation can end this request with a server error, exactly as it would in wp-admin. Requires confirm: true.', array( 'file' => $file ), 'cb_activate_plugin', 'activate_plugin', false, true ),
			'deactivate-plugin' => array( 'Deactivate a plugin', 'Deactivates an active plugin and runs its deactivation hook. Refuses this bridge and the MCP Adapter, since either would cut off the connection this call came through. Requires confirm: true.', array( 'file' => $file ), 'cb_deactivate_plugin', 'deactivate_plugin', true, true ),
			'update-plugin'     => array( 'Update a plugin', 'Updates one plugin to the version WordPress\'s update data offers (see check-updates), the way the Update now link does: maintenance mode during the swap, and an active plugin stays active. Refuses when no update is available. Requires confirm: true.', array( 'file' => $file ), 'cb_update_plugin', 'update_plugins', true, false ),
			'delete-plugin'     => array( 'Delete a plugin', 'Deletes an inactive plugin\'s files, running its uninstall routine, like Delete on the Plugins screen. Refuses an active plugin, this bridge, the MCP Adapter, and any plugin whose folder is a symbolic link (a development checkout: deleting through the link would delete the source it points to). Cannot be undone. Requires confirm: true.', array( 'file' => $file ), 'cb_delete_plugin', 'delete_plugins', true, true ),
			'install-theme'     => array( 'Install a theme', 'Installs a theme from the wordpress.org directory by slug (never from a URL). The theme is not activated; use activate-theme next. Refuses a theme that is already installed. Requires confirm: true.', array( 'slug' => $slug ), 'cb_install_theme', 'install_themes', false, false ),
			'activate-theme'    => array( 'Activate a theme', 'Switches the site to an installed theme, like Activate on the Themes screen. Menu locations, widgets in sidebars and Customizer settings belong to each theme: WordPress tries to map widgets and menus to the new theme\'s areas, and switching back restores the old theme\'s own Customizer settings, but widget placement may not come back exactly. Requires confirm: true.', array( 'stylesheet' => $sheet ), 'cb_activate_theme', 'switch_themes', true, true ),
			'update-theme'      => array( 'Update a theme', 'Updates one theme to the version WordPress\'s update data offers (see check-updates), as the Themes screen does. Refuses when no update is available. Requires confirm: true.', array( 'stylesheet' => $sheet ), 'cb_update_theme', 'update_themes', true, false ),
			'delete-theme'      => array( 'Delete a theme', 'Deletes an installed theme\'s files. Refuses the active theme, its parent theme, and any theme whose folder is a symbolic link. Cannot be undone. Requires confirm: true.', array( 'stylesheet' => $sheet ), 'cb_delete_theme', 'delete_themes', true, true ),
			'update-translations' => array( 'Update translations', 'Installs every pending translation update for core, plugins and themes (the "Update Translations" button on Dashboard > Updates). Requires confirm: true.', array(), 'cb_update_translations', 'update_languages', false, true ),
		);

		foreach ( $verbs as $name => $def ) {
			list( $label, $description, $props, $callback, $cap, $destructive, $idempotent ) = $def;
			$props['confirm'] = $confirm;
			wp_register_ability(
				'wp-core-mcp/' . $name,
				array(
					'label'               => $label,
					'description'         => $description,
					'category'            => Plugin::CATEGORY,
					'input_schema'        => array(
						'type'                 => 'object',
						'properties'           => $props,
						'required'             => array_keys( $props ),
						'additionalProperties' => false,
					),
					'output_schema'       => array(
						'type'        => 'object',
						'description' => 'The plugin, theme or translation set, with "old" and "new" state read back after the change.',
					),
					'execute_callback'    => array( __CLASS__, $callback ),
					'permission_callback' => static function ( $input = null ) use ( $cap ) {
						return Code::permission( $cap, $input );
					},
					'meta'                => Plugin::meta( false, $destructive, $idempotent ),
				)
			);
		}
	}

	// ---------------------------------------------------------------------
	// Permissions
	// ---------------------------------------------------------------------

	public static function permission_check_updates( $input = null ): bool {
		return current_user_can( 'update_plugins' ) || current_user_can( 'update_themes' ) || current_user_can( 'update_core' );
	}

	/**
	 * activate_plugin / deactivate_plugin are meta capabilities that take
	 * the plugin file, as on the Plugins screen.
	 */
	public static function permission( string $cap, $input = null ) {
		if ( in_array( $cap, array( 'activate_plugin', 'deactivate_plugin' ), true ) ) {
			if ( empty( $input['file'] ) ) {
				return new \WP_Error( 'missing_file', __( 'Provide "file" (the plugin file as list-plugins returns it).', 'wp-core-mcp-ability' ) );
			}
			return current_user_can( $cap, (string) $input['file'] );
		}
		return current_user_can( $cap );
	}

	// ---------------------------------------------------------------------
	// Shared helpers
	// ---------------------------------------------------------------------

	private static function load_admin(): void {
		foreach ( array( 'file.php', 'misc.php', 'plugin.php', 'theme.php', 'update.php', 'plugin-install.php', 'theme-install.php', 'class-wp-upgrader.php', 'translation-install.php' ) as $f ) {
			require_once ABSPATH . 'wp-admin/includes/' . $f;
		}
	}

	private static function confirm_error( $input ) {
		if ( true !== ( $input['confirm'] ?? false ) ) {
			return new \WP_Error( 'confirm_required', __( 'Pass confirm: true to proceed.', 'wp-core-mcp-ability' ) );
		}
		return null;
	}

	/**
	 * Connects WP_Filesystem the way the core delete handlers do. On hosts
	 * that need FTP credentials this fails, and the caller gets the reason.
	 */
	private static function filesystem_error() {
		ob_start();
		$credentials = request_filesystem_credentials( admin_url() );
		ob_end_clean();
		if ( false !== $credentials && WP_Filesystem( $credentials ) ) {
			return null;
		}
		global $wp_filesystem;
		if ( $wp_filesystem instanceof \WP_Filesystem_Base && is_wp_error( $wp_filesystem->errors ) && $wp_filesystem->errors->has_errors() ) {
			return new \WP_Error( 'filesystem_unavailable', $wp_filesystem->errors->get_error_message() );
		}
		return new \WP_Error( 'filesystem_unavailable', __( 'WordPress cannot write to the filesystem here without FTP/SSH credentials, which this bridge never handles.', 'wp-core-mcp-ability' ) );
	}

	/**
	 * Turns an upgrader run into a WP_Error the way the core AJAX
	 * handlers do, or null when it succeeded.
	 */
	private static function upgrader_error( $result, \WP_Ajax_Upgrader_Skin $skin, string $fallback ) {
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( is_wp_error( $skin->result ) ) {
			return $skin->result;
		}
		if ( $skin->get_errors()->has_errors() ) {
			return new \WP_Error( 'upgrader_failed', $skin->get_error_messages() );
		}
		if ( null === $result || false === $result ) {
			$fs = self::filesystem_error();
			return $fs ? $fs : new \WP_Error( 'upgrader_failed', $fallback );
		}
		return null;
	}

	private static function is_wporg_download( $url ): bool {
		$parts = wp_parse_url( (string) $url );
		return is_array( $parts ) && 'https' === ( $parts['scheme'] ?? '' ) && 'downloads.wordpress.org' === strtolower( $parts['host'] ?? '' );
	}

	private static function plugin_state( string $file ): ?array {
		wp_clean_plugins_cache( false );
		$all = get_plugins();
		if ( ! isset( $all[ $file ] ) ) {
			return null;
		}
		return array(
			'file'    => $file,
			'name'    => $all[ $file ]['Name'],
			'version' => $all[ $file ]['Version'],
			'active'  => is_plugin_active( $file ),
		);
	}

	private static function theme_state( string $stylesheet ): ?array {
		wp_clean_themes_cache( false );
		$theme = wp_get_theme( $stylesheet );
		if ( ! $theme->exists() ) {
			return null;
		}
		return array(
			'stylesheet' => $stylesheet,
			'name'       => (string) $theme->get( 'Name' ),
			'version'    => (string) $theme->get( 'Version' ),
			'active'     => get_stylesheet() === $stylesheet,
			'parent'     => $theme->parent() ? $theme->parent()->get_stylesheet() : null,
		);
	}

	/**
	 * Validates a plugin file argument: a real installed plugin, no path
	 * tricks.
	 */
	private static function installed_plugin( $input ) {
		$file = plugin_basename( (string) ( $input['file'] ?? '' ) );
		if ( '' === $file || 0 !== validate_file( $file ) ) {
			return new \WP_Error( 'invalid_plugin', __( 'Invalid plugin file.', 'wp-core-mcp-ability' ) );
		}
		$state = self::plugin_state( $file );
		if ( null === $state ) {
			return new \WP_Error( 'plugin_not_found', __( 'No plugin is installed at the given file path. See list-plugins for valid values.', 'wp-core-mcp-ability' ) );
		}
		return $state;
	}

	private static function is_protected_plugin( string $file ): bool {
		return in_array( dirname( $file ), self::PROTECTED_PLUGIN_DIRS, true );
	}

	// ---------------------------------------------------------------------
	// Callbacks
	// ---------------------------------------------------------------------

	public static function cb_check_updates( $input ) {
		self::load_admin();
		if ( ! empty( $input['refresh'] ) ) {
			wp_version_check( array(), true );
			wp_update_plugins();
			wp_update_themes();
		}

		$core      = array( 'current' => get_bloginfo( 'version' ), 'available' => array() );
		$core_data = get_site_transient( 'update_core' );
		if ( $core_data && ! empty( $core_data->updates ) ) {
			foreach ( $core_data->updates as $offer ) {
				if ( isset( $offer->response ) && 'upgrade' === $offer->response ) {
					$core['available'][] = $offer->current;
				}
			}
			$core['available'] = array_values( array_unique( $core['available'] ) );
		}

		$plugins = array();
		$all     = get_plugins();
		$pdata   = get_site_transient( 'update_plugins' );
		foreach ( (array) ( $pdata->response ?? array() ) as $file => $offer ) {
			$plugins[] = array(
				'file'    => $file,
				'name'    => $all[ $file ]['Name'] ?? $file,
				'current' => $all[ $file ]['Version'] ?? null,
				'new'     => $offer->new_version ?? null,
			);
		}

		$themes = array();
		$tdata  = get_site_transient( 'update_themes' );
		foreach ( (array) ( $tdata->response ?? array() ) as $stylesheet => $offer ) {
			$theme    = wp_get_theme( $stylesheet );
			$themes[] = array(
				'stylesheet' => $stylesheet,
				'name'       => (string) $theme->get( 'Name' ),
				'current'    => (string) $theme->get( 'Version' ),
				'new'        => $offer['new_version'] ?? null,
			);
		}

		$translations = array();
		foreach ( wp_get_translation_updates() as $t ) {
			$translations[] = array(
				'type'     => $t->type,
				'slug'     => $t->slug,
				'language' => $t->language,
				'version'  => $t->version,
			);
		}

		return array(
			'core'                => $core,
			'plugins'             => $plugins,
			'themes'              => $themes,
			'translations'        => $translations,
			'checked'             => isset( $pdata->last_checked ) ? gmdate( 'Y-m-d H:i:s', (int) $pdata->last_checked ) : null,
			'code_writes_enabled' => self::enabled(),
		);
	}

	public static function cb_install_plugin( $input ) {
		$err = self::confirm_error( $input );
		if ( $err ) {
			return $err;
		}
		self::load_admin();
		$slug = (string) $input['slug'];
		foreach ( array_keys( get_plugins() ) as $file ) {
			if ( dirname( $file ) === $slug ) {
				return new \WP_Error( 'plugin_exists', sprintf( /* translators: %s: plugin file */ __( 'Already installed as %s.', 'wp-core-mcp-ability' ), $file ) );
			}
		}
		$api = plugins_api( 'plugin_information', array( 'slug' => $slug, 'fields' => array( 'sections' => false ) ) );
		if ( is_wp_error( $api ) ) {
			return $api;
		}
		if ( ! self::is_wporg_download( $api->download_link ?? '' ) ) {
			return new \WP_Error( 'untrusted_package', __( 'The package is not served from downloads.wordpress.org; refusing to install it.', 'wp-core-mcp-ability' ) );
		}

		$skin     = new \WP_Ajax_Upgrader_Skin();
		$upgrader = new \Plugin_Upgrader( $skin );
		ob_start();
		$result = $upgrader->install( $api->download_link );
		ob_end_clean();
		$error = self::upgrader_error( $result, $skin, __( 'Plugin installation failed.', 'wp-core-mcp-ability' ) );
		if ( $error ) {
			return $error;
		}

		$file = (string) $upgrader->plugin_info();
		return array(
			'slug' => $slug,
			'file' => $file,
			'old'  => null,
			'new'  => '' !== $file ? self::plugin_state( $file ) : null,
		);
	}

	public static function cb_activate_plugin( $input ) {
		$err = self::confirm_error( $input );
		if ( $err ) {
			return $err;
		}
		self::load_admin();
		$old = self::installed_plugin( $input );
		if ( is_wp_error( $old ) ) {
			return $old;
		}
		if ( $old['active'] ) {
			return new \WP_Error( 'already_active', __( 'The plugin is already active.', 'wp-core-mcp-ability' ) );
		}
		ob_start();
		$result = activate_plugin( $old['file'] );
		$output = ob_get_clean();
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$response = array(
			'file' => $old['file'],
			'old'  => $old,
			'new'  => self::plugin_state( $old['file'] ),
		);
		if ( '' !== trim( (string) $output ) ) {
			$response['warning'] = sprintf( /* translators: %d: byte count */ __( 'The plugin printed %d bytes of unexpected output while activating (WordPress shows the same warning on the Plugins screen).', 'wp-core-mcp-ability' ), strlen( $output ) );
		}
		return $response;
	}

	public static function cb_deactivate_plugin( $input ) {
		$err = self::confirm_error( $input );
		if ( $err ) {
			return $err;
		}
		self::load_admin();
		$old = self::installed_plugin( $input );
		if ( is_wp_error( $old ) ) {
			return $old;
		}
		if ( self::is_protected_plugin( $old['file'] ) ) {
			return new \WP_Error( 'protected_plugin', __( 'This bridge and the MCP Adapter cannot be deactivated through MCP: it would cut off the connection this call came through. Use wp-admin.', 'wp-core-mcp-ability' ) );
		}
		if ( ! $old['active'] ) {
			return new \WP_Error( 'not_active', __( 'The plugin is not active.', 'wp-core-mcp-ability' ) );
		}
		ob_start();
		deactivate_plugins( $old['file'] );
		ob_end_clean();
		return array(
			'file' => $old['file'],
			'old'  => $old,
			'new'  => self::plugin_state( $old['file'] ),
		);
	}

	public static function cb_update_plugin( $input ) {
		$err = self::confirm_error( $input );
		if ( $err ) {
			return $err;
		}
		self::load_admin();
		$old = self::installed_plugin( $input );
		if ( is_wp_error( $old ) ) {
			return $old;
		}
		wp_update_plugins();
		$updates = get_site_transient( 'update_plugins' );
		if ( empty( $updates->response[ $old['file'] ] ) ) {
			return new \WP_Error( 'no_update', __( 'WordPress reports no update for this plugin.', 'wp-core-mcp-ability' ) );
		}

		$skin     = new \WP_Ajax_Upgrader_Skin();
		$upgrader = new \Plugin_Upgrader( $skin );
		ob_start();
		$result = $upgrader->bulk_upgrade( array( $old['file'] ) );
		ob_end_clean();
		$error = self::upgrader_error( $result, $skin, __( 'Plugin update failed.', 'wp-core-mcp-ability' ) );
		if ( $error ) {
			return $error;
		}
		if ( is_array( $result ) && empty( $result[ $old['file'] ] ) ) {
			return new \WP_Error( 'upgrader_failed', __( 'Plugin update failed.', 'wp-core-mcp-ability' ) );
		}
		return array(
			'file' => $old['file'],
			'old'  => $old,
			'new'  => self::plugin_state( $old['file'] ),
		);
	}

	public static function cb_delete_plugin( $input ) {
		$err = self::confirm_error( $input );
		if ( $err ) {
			return $err;
		}
		self::load_admin();
		$old = self::installed_plugin( $input );
		if ( is_wp_error( $old ) ) {
			return $old;
		}
		if ( self::is_protected_plugin( $old['file'] ) ) {
			return new \WP_Error( 'protected_plugin', __( 'This bridge and the MCP Adapter cannot be deleted through MCP.', 'wp-core-mcp-ability' ) );
		}
		if ( $old['active'] ) {
			return new \WP_Error( 'plugin_active', __( 'Deactivate the plugin before deleting it.', 'wp-core-mcp-ability' ) );
		}
		$dir = WP_PLUGIN_DIR . '/' . dirname( $old['file'] );
		if ( '.' !== dirname( $old['file'] ) && is_link( $dir ) ) {
			return new \WP_Error( 'symlinked_plugin', __( 'The plugin folder is a symbolic link (a development checkout). Deleting through it would delete the source it points to; remove the link by hand.', 'wp-core-mcp-ability' ) );
		}
		$fs = self::filesystem_error();
		if ( $fs ) {
			return $fs;
		}
		ob_start();
		$result = delete_plugins( array( $old['file'] ) );
		ob_end_clean();
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( true !== $result ) {
			return new \WP_Error( 'delete_failed', __( 'The plugin could not be deleted.', 'wp-core-mcp-ability' ) );
		}
		return array(
			'file' => $old['file'],
			'old'  => $old,
			'new'  => self::plugin_state( $old['file'] ),
		);
	}

	public static function cb_install_theme( $input ) {
		$err = self::confirm_error( $input );
		if ( $err ) {
			return $err;
		}
		self::load_admin();
		$slug = (string) $input['slug'];
		if ( wp_get_theme( $slug )->exists() ) {
			return new \WP_Error( 'theme_exists', __( 'The theme is already installed.', 'wp-core-mcp-ability' ) );
		}
		$api = themes_api( 'theme_information', array( 'slug' => $slug, 'fields' => array( 'sections' => false ) ) );
		if ( is_wp_error( $api ) ) {
			return $api;
		}
		if ( ! self::is_wporg_download( $api->download_link ?? '' ) ) {
			return new \WP_Error( 'untrusted_package', __( 'The package is not served from downloads.wordpress.org; refusing to install it.', 'wp-core-mcp-ability' ) );
		}

		$skin     = new \WP_Ajax_Upgrader_Skin();
		$upgrader = new \Theme_Upgrader( $skin );
		ob_start();
		$result = $upgrader->install( $api->download_link );
		ob_end_clean();
		$error = self::upgrader_error( $result, $skin, __( 'Theme installation failed.', 'wp-core-mcp-ability' ) );
		if ( $error ) {
			return $error;
		}
		$info       = $upgrader->theme_info();
		$stylesheet = $info ? $info->get_stylesheet() : $slug;
		return array(
			'slug' => $slug,
			'old'  => null,
			'new'  => self::theme_state( $stylesheet ),
		);
	}

	public static function cb_activate_theme( $input ) {
		$err = self::confirm_error( $input );
		if ( $err ) {
			return $err;
		}
		self::load_admin();
		$stylesheet = (string) $input['stylesheet'];
		$theme      = wp_get_theme( $stylesheet );
		if ( ! $theme->exists() ) {
			return new \WP_Error( 'theme_not_found', __( 'No theme is installed with that stylesheet. See list-themes.', 'wp-core-mcp-ability' ) );
		}
		if ( $theme->errors() ) {
			return $theme->errors();
		}
		if ( ! $theme->is_allowed() ) {
			return new \WP_Error( 'theme_not_allowed', __( 'The theme is not allowed on this site.', 'wp-core-mcp-ability' ) );
		}
		$old = get_stylesheet();
		if ( $old === $stylesheet ) {
			return new \WP_Error( 'already_active', __( 'The theme is already active.', 'wp-core-mcp-ability' ) );
		}
		$requirements = validate_theme_requirements( $stylesheet );
		if ( is_wp_error( $requirements ) ) {
			return $requirements;
		}
		switch_theme( $stylesheet );
		return array(
			'old' => self::theme_state( $old ),
			'new' => self::theme_state( get_stylesheet() ),
		);
	}

	public static function cb_update_theme( $input ) {
		$err = self::confirm_error( $input );
		if ( $err ) {
			return $err;
		}
		self::load_admin();
		$stylesheet = (string) $input['stylesheet'];
		$old        = self::theme_state( $stylesheet );
		if ( null === $old ) {
			return new \WP_Error( 'theme_not_found', __( 'No theme is installed with that stylesheet. See list-themes.', 'wp-core-mcp-ability' ) );
		}
		wp_update_themes();
		$updates = get_site_transient( 'update_themes' );
		if ( empty( $updates->response[ $stylesheet ] ) ) {
			return new \WP_Error( 'no_update', __( 'WordPress reports no update for this theme.', 'wp-core-mcp-ability' ) );
		}

		$skin     = new \WP_Ajax_Upgrader_Skin();
		$upgrader = new \Theme_Upgrader( $skin );
		ob_start();
		$result = $upgrader->bulk_upgrade( array( $stylesheet ) );
		ob_end_clean();
		$error = self::upgrader_error( $result, $skin, __( 'Theme update failed.', 'wp-core-mcp-ability' ) );
		if ( $error ) {
			return $error;
		}
		if ( is_array( $result ) && empty( $result[ $stylesheet ] ) ) {
			return new \WP_Error( 'upgrader_failed', __( 'Theme update failed.', 'wp-core-mcp-ability' ) );
		}
		return array(
			'old' => $old,
			'new' => self::theme_state( $stylesheet ),
		);
	}

	public static function cb_delete_theme( $input ) {
		$err = self::confirm_error( $input );
		if ( $err ) {
			return $err;
		}
		self::load_admin();
		$stylesheet = (string) $input['stylesheet'];
		$old        = self::theme_state( $stylesheet );
		if ( null === $old ) {
			return new \WP_Error( 'theme_not_found', __( 'No theme is installed with that stylesheet. See list-themes.', 'wp-core-mcp-ability' ) );
		}
		if ( get_stylesheet() === $stylesheet || get_template() === $stylesheet ) {
			return new \WP_Error( 'theme_in_use', __( 'The active theme and its parent theme cannot be deleted.', 'wp-core-mcp-ability' ) );
		}
		if ( is_link( get_theme_root( $stylesheet ) . '/' . $stylesheet ) ) {
			return new \WP_Error( 'symlinked_theme', __( 'The theme folder is a symbolic link (a development checkout). Deleting through it would delete the source it points to; remove the link by hand.', 'wp-core-mcp-ability' ) );
		}
		$fs = self::filesystem_error();
		if ( $fs ) {
			return $fs;
		}
		ob_start();
		$result = delete_theme( $stylesheet );
		ob_end_clean();
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( true !== $result ) {
			return new \WP_Error( 'delete_failed', __( 'The theme could not be deleted.', 'wp-core-mcp-ability' ) );
		}
		return array(
			'old' => $old,
			'new' => self::theme_state( $stylesheet ),
		);
	}

	public static function cb_update_translations( $input ) {
		$err = self::confirm_error( $input );
		if ( $err ) {
			return $err;
		}
		self::load_admin();
		$pending = wp_get_translation_updates();
		$list    = static function ( array $updates ): array {
			return array_map(
				static function ( $t ) {
					return array( 'type' => $t->type, 'slug' => $t->slug, 'language' => $t->language, 'version' => $t->version );
				},
				$updates
			);
		};
		if ( empty( $pending ) ) {
			return array( 'old' => array(), 'new' => array(), 'message' => __( 'No translation updates are pending.', 'wp-core-mcp-ability' ) );
		}

		$skin     = new \WP_Ajax_Upgrader_Skin();
		$upgrader = new \Language_Pack_Upgrader( $skin );
		ob_start();
		$result = $upgrader->bulk_upgrade( $pending );
		ob_end_clean();
		$error = self::upgrader_error( $result, $skin, __( 'Translation update failed.', 'wp-core-mcp-ability' ) );
		if ( $error ) {
			return $error;
		}
		// The upgrader clears WordPress's update data when it finishes; fetch
		// it again so "new" shows what is really still pending.
		wp_version_check( array(), true );
		wp_update_plugins();
		wp_update_themes();
		return array(
			'old' => $list( $pending ),
			'new' => $list( wp_get_translation_updates() ),
		);
	}
}
