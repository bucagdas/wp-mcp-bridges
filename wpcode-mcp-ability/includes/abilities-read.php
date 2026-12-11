<?php
/**
 * Read abilities: status, snippets, reference data, settings, header and
 * footer code, export.
 */

namespace WPCodeMCPAbility;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Reads {

	public static function register(): void {
		$ro = Plugin::meta( true, false, true );

		wp_register_ability(
			'wpcode-mcp/get-status',
			array(
				'label'               => __( 'Get WPCode status', 'wpcode-mcp-ability' ),
				'description'         => __( 'WPCode version and edition, whether snippets run at all (simple "headers & footers only" mode), whether WPCode\'s "AI & Automation Access" setting lets AI tools write, whether this bridge may write PHP snippets (WPCODE_MCP_ENABLE_CODE_WRITES), PHP disabled / testing mode, error logging, snippet counts by status and code type, how many snippets have errors, and how many snippets the front-end cache holds. Start here before writing.', 'wpcode-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'output_schema'       => array(
					'type'                 => 'object',
					'additionalProperties' => true,
				),
				'execute_callback'    => array( __CLASS__, 'get_status' ),
				'permission_callback' => array( Plugin::class, 'permission_read' ),
				'meta'                => $ro,
			)
		);

		wp_register_ability(
			'wpcode-mcp/list-snippets',
			array(
				'label'               => __( 'List WPCode snippets', 'wpcode-mcp-ability' ),
				'description'         => __( 'Lists code snippets (without their code) with filters: status (active, inactive, trash, all = active and inactive), code_type, location, tag, search (title and code). Paginated (per_page up to 100); include_total adds the total count. Use get-snippet for the code and every setting of one snippet.', 'wpcode-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => array( 'object', 'null' ),
					'additionalProperties' => false,
					'properties'           => array_merge(
						array(
							'status'        => array(
								'type'    => 'string',
								'enum'    => array( 'all', 'active', 'inactive', 'trash' ),
								'default' => 'all',
							),
							'code_type'     => array( 'type' => 'string' ),
							'location'      => array( 'type' => 'string' ),
							'tag'           => array( 'type' => 'string' ),
							'search'        => array( 'type' => 'string' ),
							'orderby'       => array(
								'type'    => 'string',
								'enum'    => array( 'modified', 'date', 'title', 'id' ),
								'default' => 'modified',
							),
							'order'         => array(
								'type'    => 'string',
								'enum'    => array( 'asc', 'desc' ),
								'default' => 'desc',
							),
							'include_total' => array(
								'type'    => 'boolean',
								'default' => false,
							),
						),
						Plugin::pagination_schema()
					),
				),
				'output_schema'       => array(
					'type'                 => 'object',
					'additionalProperties' => true,
					'properties'           => array(
						'items' => array( 'type' => 'array' ),
					),
				),
				'execute_callback'    => array( __CLASS__, 'list_snippets' ),
				'permission_callback' => array( Plugin::class, 'permission_read' ),
				'meta'                => $ro,
			)
		);

		wp_register_ability(
			'wpcode-mcp/get-snippet',
			array(
				'label'               => __( 'Get a WPCode snippet', 'wpcode-mcp-ability' ),
				'description'         => __( 'One snippet with its code and every setting: code type, status, insert method and location, location extra, insert number, priority, tags, note, conditional logic, shortcode and shortcode attributes, last error. Trashed snippets can be read too.', 'wpcode-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'id' ),
					'properties'           => array(
						'id' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => __( 'Snippet id.', 'wpcode-mcp-ability' ),
						),
					),
				),
				'output_schema'       => Plugin::snippet_output_schema(),
				'execute_callback'    => array( __CLASS__, 'get_snippet' ),
				'permission_callback' => array( Plugin::class, 'permission_snippet' ),
				'meta'                => $ro,
			)
		);

		wp_register_ability(
			'wpcode-mcp/list-code-types',
			array(
				'label'               => __( 'List WPCode code types', 'wpcode-mcp-ability' ),
				'description'         => __( 'The snippet code types (html, text, css, js, php, universal, and the Pro-only blocks and scss), whether each can be written on this site, whether it runs PHP on the server (those need WPCODE_MCP_ENABLE_CODE_WRITES to write through this bridge), and the capability WPCode requires for it.', 'wpcode-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'output_schema'       => array(
					'type'                 => 'object',
					'additionalProperties' => true,
					'properties'           => array(
						'items' => array( 'type' => 'array' ),
					),
				),
				'execute_callback'    => array( __CLASS__, 'list_code_types' ),
				'permission_callback' => array( Plugin::class, 'permission_read' ),
				'meta'                => $ro,
			)
		);

		wp_register_ability(
			'wpcode-mcp/list-insert-locations',
			array(
				'label'               => __( 'List WPCode insert locations', 'wpcode-mcp-ability' ),
				'description'         => __( 'Auto-insert locations ("location" of a snippet), grouped as WPCode groups them, with labels and descriptions. Filter by code_type to see only the locations that type can use (PHP has "everywhere", "frontend_only", ...; HTML/JS/CSS use site-wide, single post and archive locations). Groups marked pro_only are listed by WPCode Lite but never insert anything there.', 'wpcode-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => array( 'object', 'null' ),
					'additionalProperties' => false,
					'properties'           => array(
						'code_type'        => array( 'type' => 'string' ),
						'include_pro_only' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
				'output_schema'       => array(
					'type'                 => 'object',
					'additionalProperties' => true,
					'properties'           => array(
						'groups' => array( 'type' => 'array' ),
					),
				),
				'execute_callback'    => array( __CLASS__, 'list_insert_locations' ),
				'permission_callback' => array( Plugin::class, 'permission_read' ),
				'meta'                => $ro,
			)
		);

		wp_register_ability(
			'wpcode-mcp/list-conditional-logic-options',
			array(
				'label'               => __( 'List WPCode conditional logic options', 'wpcode-mcp-ability' ),
				'description'         => __( 'The rule types and options a snippet\'s conditional_logic can use (user: logged_in, user_role; page: type_of_page, post_type, page_url, post_id, taxonomy_term, ...), with the allowed values of select options. Options marked pro_only are shown by WPCode Lite but not evaluated, and are refused on write.', 'wpcode-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'output_schema'       => array(
					'type'                 => 'object',
					'additionalProperties' => true,
					'properties'           => array(
						'types' => array( 'type' => 'array' ),
					),
				),
				'execute_callback'    => array( __CLASS__, 'list_conditional_logic_options' ),
				'permission_callback' => array( Plugin::class, 'permission_read' ),
				'meta'                => $ro,
			)
		);

		wp_register_ability(
			'wpcode-mcp/list-snippet-tags',
			array(
				'label'               => __( 'List WPCode snippet tags', 'wpcode-mcp-ability' ),
				'description'         => __( 'Snippet tags with the number of snippets (active and inactive) using each. Paginated.', 'wpcode-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => array( 'object', 'null' ),
					'additionalProperties' => false,
					'properties'           => Plugin::pagination_schema(),
				),
				'output_schema'       => array(
					'type'                 => 'object',
					'additionalProperties' => true,
					'properties'           => array(
						'items' => array( 'type' => 'array' ),
					),
				),
				'execute_callback'    => array( __CLASS__, 'list_snippet_tags' ),
				'permission_callback' => array( Plugin::class, 'permission_read' ),
				'meta'                => $ro,
			)
		);

		wp_register_ability(
			'wpcode-mcp/get-settings',
			array(
				'label'               => __( 'Get WPCode settings', 'wpcode-mcp-ability' ),
				'description'         => __( 'WPCode\'s stored settings (wpcode_settings), with secrets removed, plus which keys update-settings may change and which it leaves to a person in WPCode > Settings (the AI access switch, usage tracking, the PHP kill switch and access roles).', 'wpcode-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'output_schema'       => array(
					'type'                 => 'object',
					'additionalProperties' => true,
					'properties'           => array(
						'settings' => array( 'type' => 'object' ),
					),
				),
				'execute_callback'    => array( __CLASS__, 'get_settings' ),
				'permission_callback' => array( Plugin::class, 'permission_admin' ),
				'meta'                => $ro,
			)
		);

		wp_register_ability(
			'wpcode-mcp/get-headers-footers',
			array(
				'label'               => __( 'Get WPCode header and footer code', 'wpcode-mcp-ability' ),
				'description'         => __( 'The site-wide header, body and footer code from WPCode > Header & Footer, and whether the theme supports the body section (wp_body_open).', 'wpcode-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'output_schema'       => array(
					'type'                 => 'object',
					'additionalProperties' => true,
					'properties'           => array(
						'header' => array( 'type' => 'string' ),
						'body'   => array( 'type' => 'string' ),
						'footer' => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( __CLASS__, 'get_headers_footers' ),
				'permission_callback' => array( __CLASS__, 'permission_headers_footers' ),
				'meta'                => $ro,
			)
		);

		wp_register_ability(
			'wpcode-mcp/export-snippets',
			array(
				'label'               => __( 'Export WPCode snippets', 'wpcode-mcp-ability' ),
				'description'         => __( 'Snippets in WPCode\'s own export format (the JSON WPCode > Tools > Export downloads), filtered by status, code types, tags or ids, oldest first, paginated. The "snippets" array can be saved as a .json file and imported with WPCode > Tools > Import or with import-snippets. Cloud library ids are left out.', 'wpcode-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => array( 'object', 'null' ),
					'additionalProperties' => false,
					'properties'           => array_merge(
						array(
							'status'     => array(
								'type'    => 'string',
								'enum'    => array( 'all', 'active', 'inactive' ),
								'default' => 'all',
							),
							'code_types' => array(
								'type'  => 'array',
								'items' => array( 'type' => 'string' ),
							),
							'tags'       => array(
								'type'  => 'array',
								'items' => array( 'type' => 'string' ),
							),
							'ids'        => array(
								'type'     => 'array',
								'items'    => array( 'type' => 'integer' ),
								'maxItems' => 100,
							),
						),
						Plugin::pagination_schema()
					),
				),
				'output_schema'       => array(
					'type'                 => 'object',
					'additionalProperties' => true,
					'properties'           => array(
						'snippets' => array( 'type' => 'array' ),
					),
				),
				'execute_callback'    => array( __CLASS__, 'export_snippets' ),
				'permission_callback' => array( Plugin::class, 'permission_read' ),
				'meta'                => $ro,
			)
		);
	}

	// ---------------------------------------------------------------------

	public static function get_status(): array {
		$counts = wp_count_posts( 'wpcode' );
		$types  = array();
		foreach ( (array) get_terms(
			array(
				'taxonomy'   => 'wpcode_type',
				'hide_empty' => false,
			)
		) as $term ) {
			if ( $term instanceof \WP_Term ) {
				$types[ $term->slug ] = (int) $term->count;
			}
		}
		$cached = 0;
		foreach ( (array) wpcode()->cache->get_option() as $snippets ) {
			$cached += is_array( $snippets ) ? count( $snippets ) : 0;
		}
		$simple = class_exists( '\WPCode_Abilities_API' ) ? \WPCode_Abilities_API::is_simple_mode() : (bool) wpcode()->settings->get_option( 'headers_footers_mode' );
		return array(
			'wpcode_version'        => defined( 'WPCODE_VERSION' ) ? WPCODE_VERSION : '',
			'edition'               => function_exists( 'wpcode_plugins_loaded_load_lite_files' ) ? 'lite' : 'pro',
			'snippets_enabled'      => ! $simple,
			'headers_footers_mode'  => $simple,
			'ai_writes_enabled'     => class_exists( '\WPCode_Abilities_API' ) ? \WPCode_Abilities_API::write_enabled() : null,
			'code_writes_enabled'   => Plugin::code_writes_enabled(),
			'php_disabled'          => class_exists( '\WPCode_Access' ) && method_exists( '\WPCode_Access', 'php_disabled' ) ? (bool) \WPCode_Access::php_disabled() : false,
			'testing_mode'          => Plugin::testing_mode(),
			'error_logging'         => (bool) wpcode()->settings->get_option( 'error_logging' ),
			'snippets'              => array(
				'active'   => (int) ( $counts->publish ?? 0 ),
				'inactive' => (int) ( $counts->draft ?? 0 ),
				'trash'    => (int) ( $counts->trash ?? 0 ),
			),
			'snippets_by_code_type' => $types,
			'snippets_with_errors'  => (int) wpcode()->error->get_error_count(),
			'front_end_cache'       => array(
				'snippets' => $cached,
				'note'     => __( 'Active auto-insert snippets WPCode loads on the front end. WPCode rebuilds this when a snippet is saved, and this bridge rebuilds it after trash, restore, delete and duplicate.', 'wpcode-mcp-ability' ),
			),
			'writable_code_types'   => Plugin::writable_code_types(),
			'body_supported'        => function_exists( 'wp_body_open' ),
		);
	}

	public static function list_snippets( $input = null ): array {
		$input              = is_array( $input ) ? $input : array();
		list( $page, $per ) = Plugin::pagination( $input );
		$status             = (string) ( $input['status'] ?? 'all' );
		$map                = array(
			'all'      => array( 'publish', 'draft' ),
			'active'   => array( 'publish' ),
			'inactive' => array( 'draft' ),
			'trash'    => array( 'trash' ),
		);
		$orderby            = array(
			'modified' => 'modified',
			'date'     => 'date',
			'title'    => 'title',
			'id'       => 'ID',
		);
		$args               = array(
			'post_type'        => 'wpcode',
			'post_status'      => $map[ $status ] ?? $map['all'],
			'posts_per_page'   => $per,
			'paged'            => $page,
			'orderby'          => $orderby[ $input['orderby'] ?? 'modified' ] ?? 'modified',
			'order'            => 'asc' === ( $input['order'] ?? 'desc' ) ? 'ASC' : 'DESC',
			'no_found_rows'    => empty( $input['include_total'] ),
			'suppress_filters' => false,
		);
		$tax                = array();
		foreach ( array(
			'code_type' => 'wpcode_type',
			'location'  => 'wpcode_location',
		) as $key => $taxonomy ) {
			if ( ! empty( $input[ $key ] ) ) {
				$tax[] = array(
					'taxonomy' => $taxonomy,
					'field'    => 'slug',
					'terms'    => sanitize_key( (string) $input[ $key ] ),
				);
			}
		}
		if ( ! empty( $input['tag'] ) ) {
			$tax[] = array(
				'taxonomy' => 'wpcode_tags',
				'field'    => 'name',
				'terms'    => sanitize_text_field( (string) $input['tag'] ),
			);
		}
		if ( $tax ) {
			$args['tax_query'] = $tax; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
		}
		if ( ! empty( $input['search'] ) ) {
			$args['s'] = sanitize_text_field( (string) $input['search'] );
		}
		$query = new \WP_Query( $args );
		$items = array();
		foreach ( $query->posts as $post ) {
			$items[] = Plugin::snippet_summary( new \WPCode_Snippet( $post ) );
		}
		$out = array(
			'page'     => $page,
			'per_page' => $per,
			'items'    => $items,
		);
		if ( ! empty( $input['include_total'] ) ) {
			$out['total']       = (int) $query->found_posts;
			$out['total_pages'] = (int) $query->max_num_pages;
		}
		return $out;
	}

	public static function get_snippet( $input ) {
		$snippet = Plugin::load_snippet( (int) Plugin::snippet_id( $input ), array( 'publish', 'draft', 'trash' ) );
		if ( is_wp_error( $snippet ) ) {
			return $snippet;
		}
		return Plugin::snippet_full( $snippet );
	}

	public static function list_code_types(): array {
		$items = array();
		foreach ( (array) wpcode()->execute->get_types() as $type => $info ) {
			$type       = (string) $type;
			$capability = \WPCode_Snippet_Input::capability_for_code_type( $type );
			$items[]    = array(
				'code_type'          => $type,
				'label'              => wp_strip_all_tags( (string) ( $info['label'] ?? $type ) ),
				'description'        => wp_strip_all_tags( (string) ( $info['description'] ?? '' ) ),
				'available'          => ! empty( $info['class'] ) && class_exists( $info['class'] ),
				'pro_only'           => ! empty( $info['is_pro'] ),
				'runs_php'           => Plugin::is_server_code( $type ),
				'capability'         => $capability,
				'current_user_can'   => \WPCode_Snippet_Input::can_edit( $type ),
				'bridge_can_write'   => ! Plugin::is_server_code( $type ) || Plugin::code_writes_enabled(),
			);
		}
		return array( 'items' => $items );
	}

	public static function list_insert_locations( $input = null ): array {
		$input   = is_array( $input ) ? $input : array();
		$filter  = isset( $input['code_type'] ) ? sanitize_key( (string) $input['code_type'] ) : '';
		$pro     = ! empty( $input['include_pro_only'] );
		$groups  = array();
		foreach ( (array) wpcode()->auto_insert->get_types() as $type ) {
			$pro_only = ! empty( $type->label_pill );
			if ( $pro_only && ! $pro ) {
				continue;
			}
			if ( $filter && 'all' !== $type->code_type && $type->code_type !== $filter && ! $pro_only ) {
				continue;
			}
			$locations = array();
			foreach ( (array) $type->get_locations() as $slug => $location ) {
				$locations[] = array(
					'location'    => (string) $slug,
					'label'       => wp_strip_all_tags( (string) ( $location['label'] ?? $slug ) ),
					'description' => wp_strip_all_tags( (string) ( $location['description'] ?? '' ) ),
				);
			}
			$groups[] = array(
				'group'      => (string) ( $type->name ?? '' ),
				'label'      => wp_strip_all_tags( (string) ( $type->label ?? '' ) ),
				'category'   => (string) ( $type->category ?? '' ),
				'code_types' => 'all' === $type->code_type ? 'all' : (string) $type->code_type,
				'pro_only'   => $pro_only,
				'locations'  => $locations,
			);
		}
		return array(
			'code_type' => $filter,
			'groups'    => $groups,
		);
	}

	public static function list_conditional_logic_options(): array {
		$types = array();
		foreach ( (array) wpcode()->conditional_logic->get_all_admin_options() as $name => $type ) {
			$options = array();
			foreach ( (array) ( $type['options'] ?? array() ) as $id => $option ) {
				$choices = array();
				if ( is_array( $option['options'] ?? null ) ) {
					foreach ( $option['options'] as $choice ) {
						if ( ! is_array( $choice ) || ! empty( $choice['disabled'] ) ) {
							continue;
						}
						$choices[] = array(
							'label' => wp_strip_all_tags( (string) ( $choice['label'] ?? '' ) ),
							'value' => $choice['value'] ?? '',
						);
					}
				}
				$entry = array(
					'option'      => (string) $id,
					'label'       => wp_strip_all_tags( (string) ( $option['label'] ?? $id ) ),
					'description' => wp_strip_all_tags( (string) ( $option['description'] ?? '' ) ),
					'field'       => (string) ( $option['type'] ?? '' ),
					'multiple'    => ! empty( $option['multiple'] ),
					'pro_only'    => isset( $option['upgrade'] ),
					'choices'     => $choices,
				);
				if ( 'ajax' === ( $option['type'] ?? '' ) ) {
					$entry['value_hint'] = __( 'An id (post, term, ...). WPCode\'s editor looks these up by search; pass the id directly.', 'wpcode-mcp-ability' );
				}
				$options[] = $entry;
			}
			$types[] = array(
				'type'     => (string) $name,
				'label'    => wp_strip_all_tags( (string) ( $type['label'] ?? $name ) ),
				'category' => (string) ( $type['category'] ?? '' ),
				'options'  => $options,
			);
		}
		return array(
			'relations' => Plugin::RELATIONS,
			'types'     => $types,
		);
	}

	public static function list_snippet_tags( $input = null ): array {
		list( $page, $per ) = Plugin::pagination( is_array( $input ) ? $input : array() );
		$terms              = get_terms(
			array(
				'taxonomy'   => 'wpcode_tags',
				'hide_empty' => false,
				'number'     => $per,
				'offset'     => ( $page - 1 ) * $per,
				'orderby'    => 'name',
			)
		);
		$items              = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$items[] = array(
				'name'  => $term->name,
				'slug'  => $term->slug,
				'count' => (int) $term->count,
			);
		}
		return array(
			'page'     => $page,
			'per_page' => $per,
			'items'    => $items,
		);
	}

	public static function get_settings(): array {
		return array(
			'settings'  => Plugin::redact( (array) wpcode()->settings->get_options() ),
			'writable'  => array_keys( SiteWrites::WRITABLE_SETTINGS ),
			'read_only' => SiteWrites::read_only_settings(),
		);
	}

	public static function permission_headers_footers(): bool {
		if ( function_exists( 'wpcode_current_user_can_edit_header_footer' ) ) {
			return (bool) wpcode_current_user_can_edit_header_footer();
		}
		return current_user_can( 'unfiltered_html' ) && current_user_can( 'wpcode_activate_snippets' );
	}

	public static function headers_footers_values(): array {
		$out = array();
		foreach ( array( 'header', 'body', 'footer' ) as $section ) {
			$out[ $section ] = (string) wp_unslash( get_option( 'ihaf_insert_' . $section, '' ) );
		}
		return $out;
	}

	public static function get_headers_footers(): array {
		return array_merge(
			self::headers_footers_values(),
			array(
				'body_supported' => function_exists( 'wp_body_open' ),
				'testing_mode'   => Plugin::testing_mode(),
			)
		);
	}

	public static function export_snippets( $input = null ): array {
		$input              = is_array( $input ) ? $input : array();
		list( $page, $per ) = Plugin::pagination( $input );
		$status             = (string) ( $input['status'] ?? 'all' );
		$args               = array(
			'post_type'      => 'wpcode',
			'post_status'    => 'active' === $status ? array( 'publish' ) : ( 'inactive' === $status ? array( 'draft' ) : array( 'publish', 'draft' ) ),
			'posts_per_page' => $per,
			'paged'          => $page,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		);
		$tax                = array();
		if ( ! empty( $input['code_types'] ) ) {
			$tax[] = array(
				'taxonomy' => 'wpcode_type',
				'terms'    => array_map( 'sanitize_key', (array) $input['code_types'] ),
				'field'    => 'slug',
			);
		}
		if ( ! empty( $input['tags'] ) ) {
			$tax[] = array(
				'taxonomy' => 'wpcode_tags',
				'terms'    => array_map( 'sanitize_text_field', (array) $input['tags'] ),
				'field'    => 'name',
			);
		}
		if ( $tax ) {
			$args['tax_query'] = $tax; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
		}
		if ( ! empty( $input['ids'] ) ) {
			$args['post__in'] = array_map( 'absint', (array) $input['ids'] );
		}
		$snippets = array();
		$skipped  = array();
		foreach ( get_posts( $args ) as $post ) {
			$snippet = new \WPCode_Snippet( $post );
			if ( ! \WPCode_Snippet_Input::can_edit( (string) $snippet->get_code_type(), (int) $post->ID ) ) {
				$skipped[] = (int) $post->ID;
				continue;
			}
			// The fields WPCode's exporter writes (WPCode_Admin_Page_Tools::handle_export), minus the cloud id.
			$data                     = $snippet->get_data_for_caching();
			$data['tags']             = $snippet->get_tags();
			$data['note']             = $snippet->get_note();
			$data['custom_shortcode'] = $snippet->get_custom_shortcode();
			$snippets[]               = apply_filters( 'wpcode_export_snippet_data', $data, $snippet );
		}
		return array(
			'page'          => $page,
			'per_page'      => $per,
			'count'         => count( $snippets ),
			'snippets'      => $snippets,
			'skipped_no_permission' => $skipped,
			'file_name'     => 'wpcode-snippets-export-' . current_time( 'Y-m-d' ) . '.json',
		);
	}
}
