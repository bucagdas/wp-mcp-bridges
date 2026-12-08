<?php
/**
 * WooCommerce feature abilities (WooCommerce > Settings > Advanced > Features).
 *
 * Feature flags such as order_withdrawal (added in 11.3), cost_of_goods_sold
 * or the block email editor are switched on that screen only. The wc/v3
 * settings API lists a handful of them in its "advanced" group and leaves
 * the rest out (order_withdrawal is not there on 11.3.1), so before these
 * abilities an agent could not reach most of them.
 *
 * The rows come from FeaturesController::add_feature_settings(), the same
 * call that builds the screen, so what is listed here is what the screen
 * shows, including the extra checkbox rows some features add (HPOS data
 * sync, for example). A row is only writable when the screen would let a
 * person change it: a checkbox that is not disabled. The HPOS storage
 * choice is a radio with its own migration flow and is never written here.
 *
 * Writing a feature goes through FeaturesController::change_feature_enable(),
 * which is update_option() on the feature's option, the same write the
 * settings screen makes. WooCommerce listens on updated_option for these
 * options and fires woocommerce_feature_enabled_changed from there, so the
 * side effects a feature hangs on that action (order_withdrawal queues a
 * rewrite flush and adds an inbox note) run the same way. Measured on 11.3.1.
 *
 * @package WCMCPAbility
 */

namespace WCMCPAbility;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Features {

	const CONTROLLER = 'Automattic\\WooCommerce\\Internal\\Features\\FeaturesController';

	public static function register(): void {
		wp_register_ability(
			'wc-mcp/list-features',
			array(
				'label'               => __( 'List WooCommerce features', 'wc-mcp-ability' ),
				'description'         => __( 'Lists the rows of WooCommerce > Settings > Advanced > Features: each feature flag (order_withdrawal, cost_of_goods_sold, rate_limit_checkout, ...) and the extra checkbox rows some features add. Per row: id (the feature id, or the option name for a row that is not a feature), setting_id (the option it is stored in), title, whether it is enabled, whether it is experimental, the active plugins that declared themselves incompatible with it, and whether toggle-feature can change it (writable) with the reason when it cannot. Most of these flags are not in the wc/v3 settings API, so wc-request cannot reach them.', 'wc-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => array( 'object', 'null' ),
					'properties'           => array(
						'page'     => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => 'Page number, default 1.',
						),
						'per_page' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => 100,
							'description' => 'Rows per page, default 20, at most 100.',
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => 'Object with "features" (array of rows), "total", "page" and "per_page".',
				),
				'execute_callback'    => array( __CLASS__, 'cb_list' ),
				'permission_callback' => array( Plugin::class, 'permission' ),
				'meta'                => Plugin::meta( true, false, true ),
			)
		);

		wp_register_ability(
			'wc-mcp/toggle-feature',
			array(
				'label'               => __( 'Turn a WooCommerce feature on or off', 'wc-mcp-ability' ),
				'description'         => __( 'Turns one row of WooCommerce > Settings > Advanced > Features on or off, by feature id (e.g. "order_withdrawal") or by its setting_id from list-features. Only rows the screen lets a person change are accepted: checkbox rows that are not disabled. The HPOS order storage choice is refused, since it has its own migration flow. Turning on a feature that an active plugin declared itself incompatible with is refused unless allow_incompatible is true; WooCommerce warns about the same plugins on its screen. The write is the one the settings screen makes, so WooCommerce\'s own reactions to a feature changing still run (order_withdrawal, for example, queues a rewrite rule flush and adds an inbox note). Requires confirm: true. Returns {old,new} for the enabled state, read back after the write.', 'wc-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'id'                 => array(
							'type'        => 'string',
							'description' => 'Feature id (e.g. "order_withdrawal") or a setting_id from list-features.',
						),
						'enabled'            => array(
							'type'        => 'boolean',
							'description' => 'true to turn the row on, false to turn it off.',
						),
						'allow_incompatible' => array(
							'type'        => 'boolean',
							'description' => 'Turn the feature on even though an active plugin declared itself incompatible with it. Default false.',
						),
						'confirm'            => array(
							'type'        => 'boolean',
							'description' => 'Must be true. A feature changes how the store behaves for every customer.',
						),
					),
					'required'             => array( 'id', 'enabled', 'confirm' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => 'Object with "id", "setting_id", "old" and "new" (enabled state before and after).',
				),
				'execute_callback'    => array( __CLASS__, 'cb_toggle' ),
				'permission_callback' => array( Plugin::class, 'permission' ),
				'meta'                => Plugin::meta( false, false, true ),
			)
		);
	}

	/**
	 * WooCommerce's FeaturesController, or null when this WooCommerce does not
	 * have the methods these abilities rely on.
	 *
	 * @return object|null
	 */
	private static function controller() {
		if ( ! function_exists( 'wc_get_container' ) || ! class_exists( self::CONTROLLER ) ) {
			return null;
		}
		try {
			$controller = wc_get_container()->get( self::CONTROLLER );
		} catch ( \Throwable $e ) {
			return null;
		}
		foreach ( array( 'get_features', 'add_feature_settings', 'feature_enable_option_name', 'feature_is_enabled', 'change_feature_enable', 'get_compatible_plugins_for_feature', 'should_skip_compatibility_checks' ) as $method ) {
			if ( ! method_exists( $controller, $method ) ) {
				return null;
			}
		}
		return $controller;
	}

	private static function unavailable(): \WP_Error {
		return new \WP_Error( 'features_unavailable', __( 'This WooCommerce version does not expose its Features screen in the way these abilities expect.', 'wc-mcp-ability' ) );
	}

	/**
	 * The writable rows of the Features screen, in screen order.
	 *
	 * @param object $controller FeaturesController.
	 * @return array[]
	 */
	private static function rows( $controller ): array {
		$features  = $controller->get_features( true, false );
		$by_option = array();
		foreach ( array_keys( $features ) as $feature_id ) {
			$by_option[ $controller->feature_enable_option_name( $feature_id ) ] = $feature_id;
		}

		$rows = array();
		foreach ( (array) $controller->add_feature_settings( array(), 'features' ) as $setting ) {
			$type       = (string) ( $setting['type'] ?? '' );
			$setting_id = (string) ( $setting['id'] ?? '' );
			if ( '' === $setting_id || in_array( $type, array( 'title', 'sectionend' ), true ) ) {
				continue;
			}

			$feature_id = $by_option[ $setting_id ] ?? null;
			$writable   = true;
			$reason     = null;
			if ( 'checkbox' !== $type ) {
				$writable = false;
				$reason   = 'Not a checkbox on the Features screen; it has its own flow there.';
			} elseif ( ! empty( $setting['disabled'] ) ) {
				$writable = false;
				$reason   = 'Disabled on the Features screen.';
			}

			$incompatible = array();
			if ( null !== $feature_id && ! $controller->should_skip_compatibility_checks( $feature_id ) ) {
				$info         = (array) $controller->get_compatible_plugins_for_feature( $feature_id, true );
				$incompatible = array_values( array_map( 'strval', (array) ( $info['incompatible'] ?? array() ) ) );
			}

			$title = (string) ( $setting['title'] ?? '' );
			if ( '' === $title ) {
				$title = (string) ( $setting['desc'] ?? '' );
			}

			$rows[] = array(
				'id'                   => null !== $feature_id ? $feature_id : $setting_id,
				'setting_id'           => $setting_id,
				'is_feature'           => null !== $feature_id,
				'title'                => trim( wp_strip_all_tags( $title ) ),
				'enabled'              => null !== $feature_id
					? (bool) $controller->feature_is_enabled( $feature_id )
					: 'yes' === get_option( $setting_id, (string) ( $setting['default'] ?? 'no' ) ),
				'experimental'         => null !== $feature_id && ! empty( $features[ $feature_id ]['is_experimental'] ),
				'incompatible_plugins' => $incompatible,
				'writable'             => $writable,
				'reason'               => $reason,
			);
		}
		return $rows;
	}

	public static function cb_list( $input = null ) {
		$controller = self::controller();
		if ( null === $controller ) {
			return self::unavailable();
		}
		$input    = is_array( $input ) ? $input : array();
		$page     = max( 1, (int) ( $input['page'] ?? 1 ) );
		$per_page = min( 100, max( 1, (int) ( $input['per_page'] ?? 20 ) ) );
		$rows     = self::rows( $controller );

		return array(
			'features' => array_slice( $rows, ( $page - 1 ) * $per_page, $per_page ),
			'total'    => count( $rows ),
			'page'     => $page,
			'per_page' => $per_page,
		);
	}

	/**
	 * @param array[] $rows Rows from rows().
	 * @param string  $id   Feature id or setting id.
	 * @return array|null
	 */
	private static function find( array $rows, string $id ): ?array {
		foreach ( $rows as $row ) {
			if ( $row['id'] === $id || $row['setting_id'] === $id ) {
				return $row;
			}
		}
		return null;
	}

	public static function cb_toggle( $input ) {
		if ( true !== ( $input['confirm'] ?? false ) ) {
			return new \WP_Error( 'confirm_required', __( 'Pass confirm: true to turn a WooCommerce feature on or off.', 'wc-mcp-ability' ) );
		}
		$controller = self::controller();
		if ( null === $controller ) {
			return self::unavailable();
		}

		$id = trim( (string) ( $input['id'] ?? '' ) );
		if ( '' === $id ) {
			return new \WP_Error( 'missing_id', __( 'Provide "id": a feature id or a setting_id from list-features.', 'wc-mcp-ability' ) );
		}
		$row = self::find( self::rows( $controller ), $id );
		if ( null === $row ) {
			return new \WP_Error( 'feature_not_found', __( 'No row with this id on WooCommerce > Settings > Advanced > Features. See list-features.', 'wc-mcp-ability' ) );
		}
		if ( ! $row['writable'] ) {
			return new \WP_Error(
				'feature_not_writable',
				/* translators: %s: reason the row cannot be changed */
				sprintf( __( 'This row cannot be changed here: %s', 'wc-mcp-ability' ), (string) $row['reason'] )
			);
		}

		$enable = (bool) $input['enabled'];
		if ( $enable && ! $row['enabled'] && ! empty( $row['incompatible_plugins'] ) && true !== ( $input['allow_incompatible'] ?? false ) ) {
			return new \WP_Error(
				'incompatible_plugins',
				/* translators: %s: comma-separated plugin files */
				sprintf( __( 'Active plugins declared themselves incompatible with this feature: %s. Pass allow_incompatible: true to turn it on anyway.', 'wc-mcp-ability' ), implode( ', ', $row['incompatible_plugins'] ) )
			);
		}

		$old = $row['enabled'];
		if ( $row['is_feature'] ) {
			$controller->change_feature_enable( $row['id'], $enable );
		} else {
			update_option( $row['setting_id'], $enable ? 'yes' : 'no' );
		}

		$fresh = self::find( self::rows( $controller ), $row['setting_id'] );

		return array(
			'id'         => $row['id'],
			'setting_id' => $row['setting_id'],
			'old'        => $old,
			'new'        => null !== $fresh ? $fresh['enabled'] : null,
		);
	}
}
