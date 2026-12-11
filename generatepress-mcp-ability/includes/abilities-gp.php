<?php
/**
 * GP Premium abilities: modules, module settings and GP Elements.
 *
 * @package GeneratePressMCPAbility
 */

namespace GeneratePressMCPAbility;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class GP {

	public static function register(): void {
		// 3. GP Elements — only when GP Premium is installed.
		if ( Plugin::has_gp_premium() ) {
			wp_register_ability(
				'generatepress-mcp/list-gp-elements',
				array(
					'label'               => __( 'List GP Elements', 'generatepress-mcp-ability' ),
					'description'         => __( 'Lists GP Premium Elements (gp_elements posts) with id, title, element type, status and modified date. Returns an error explaining how to activate the Elements module if it is not active.', 'generatepress-mcp-ability' ),
					'category'            => Plugin::CATEGORY,
					'input_schema'        => array(
						'type'                 => array( 'object', 'null' ),
						'properties'           => array(
							'type'     => array(
								'type'        => 'string',
								'description' => 'Optional element type filter, e.g. "block", "header", "hook", "layout".',
							),
							'per_page' => array(
								'type'        => 'integer',
								'minimum'     => 1,
								'maximum'     => 100,
								'default'     => 20,
								'description' => 'Maximum number of elements to return. Default 20.',
							),
							'page'     => array(
								'type'        => 'integer',
								'minimum'     => 1,
								'default'     => 1,
								'description' => 'Result page. Default 1.',
							),
						),
						'additionalProperties' => false,
					),
					'output_schema'       => array(
						'type'        => 'object',
						'description' => 'Object with "total" and "elements" (array of {id, title, type, status, modified}).',
					),
					'execute_callback'    => array( __CLASS__, 'cb_list_gp_elements' ),
					'permission_callback' => array( Plugin::class, 'permission_gp_elements' ),
					'meta'                => Plugin::meta( true, false, true ),
				)
			);
		}
		// --- Block B: GP Premium read/write verbs — only when GP Premium is installed.
		if ( Plugin::has_gp_premium() ) {

			wp_register_ability(
				'generatepress-mcp/toggle-gp-module',
				array(
					'label'               => __( 'Toggle a GP Premium module', 'generatepress-mcp-ability' ),
					'description'         => __( 'Activates or deactivates one GP Premium module by writing its generate_package_* option. Requires confirm: true. The module list and current states come from get-status. Note: module code loads on the next request, so effects are visible after this call returns.', 'generatepress-mcp-ability' ),
					'category'            => Plugin::CATEGORY,
					'input_schema'        => array(
						'type'                 => 'object',
						'properties'           => array(
							'module'  => array(
								'type'        => 'string',
								'enum'        => array_keys( Plugin::GP_MODULES ),
								'description' => 'Module key, e.g. "elements" or "typography".',
							),
							'active'  => array(
								'type'        => 'boolean',
								'description' => 'true to activate, false to deactivate.',
							),
							'confirm' => array(
								'type'        => 'boolean',
								'description' => 'Must be true to proceed. Toggling modules changes site behavior.',
							),
						),
						'required'             => array( 'module', 'active', 'confirm' ),
						'additionalProperties' => false,
					),
					'output_schema'       => array(
						'type'        => 'object',
						'description' => 'Object with "module", "old" and "new" (active booleans, read back after the write).',
					),
					'execute_callback'    => array( __CLASS__, 'cb_toggle_gp_module' ),
					'permission_callback' => array( Plugin::class, 'permission_manage_options' ),
					'meta'                => Plugin::meta( false, false, true ),
				)
			);

			wp_register_ability(
				'generatepress-mcp/get-module-settings',
				array(
					'label'               => __( 'Get GP Premium module settings', 'generatepress-mcp-ability' ),
					'description'         => __( 'Returns the settings option of one GP Premium module group: blog, menu_plus, secondary_nav, spacing, page_header, backgrounds or hooks. Also reports whether the module is currently active. Sensitive keys are filtered out.', 'generatepress-mcp-ability' ),
					'category'            => Plugin::CATEGORY,
					'input_schema'        => array(
						'type'                 => 'object',
						'properties'           => array(
							'group' => array(
								'type'        => 'string',
								'enum'        => array_keys( Plugin::MODULE_SETTINGS ),
								'description' => 'Module settings group to read.',
							),
						),
						'required'             => array( 'group' ),
						'additionalProperties' => false,
					),
					'output_schema'       => array(
						'type'        => 'object',
						'description' => 'Object with "group", "module_active" and "settings".',
					),
					'execute_callback'    => array( __CLASS__, 'cb_get_module_settings' ),
					'permission_callback' => array( Plugin::class, 'permission_theme_options' ),
					'meta'                => Plugin::meta( true, false, true ),
				)
			);

			wp_register_ability(
				'generatepress-mcp/update-module-setting',
				array(
					'label'               => __( 'Update a GP Premium module setting', 'generatepress-mcp-ability' ),
					'description'         => __( 'Updates one top-level key in a GP Premium module settings option (groups as in get-module-settings). Sensitive keys are refused. Returns the old and new value, read back after the write.', 'generatepress-mcp-ability' ),
					'category'            => Plugin::CATEGORY,
					'input_schema'        => array(
						'type'                 => 'object',
						'properties'           => array(
							'group' => array(
								'type'        => 'string',
								'enum'        => array_keys( Plugin::MODULE_SETTINGS ),
								'description' => 'Module settings group containing the key.',
							),
							'key'   => array(
								'type'        => 'string',
								'minLength'   => 1,
								'description' => 'Top-level settings key to update.',
							),
							'value' => array(
								// Declared as a union so core's schema validator does
								// not call _doing_it_wrong() on every call.
								'type'        => array( 'string', 'integer', 'number', 'boolean', 'array', 'object', 'null' ),
								'description' => 'New value (string, number, boolean or array).',
							),
						),
						'required'             => array( 'group', 'key', 'value' ),
						'additionalProperties' => false,
					),
					'output_schema'       => array(
						'type'        => 'object',
						'description' => 'Object with "group", "key", "old" and "new".',
					),
					'execute_callback'    => array( __CLASS__, 'cb_update_module_setting' ),
					'permission_callback' => array( Plugin::class, 'permission_theme_options' ),
					'meta'                => Plugin::meta( false, false, true ),
				)
			);

			wp_register_ability(
				'generatepress-mcp/get-gp-element',
				array(
					'label'               => __( 'Get a GP Element', 'generatepress-mcp-ability' ),
					'description'         => __( 'Returns the full detail of one GP Element: title, type, status, content, display/exclude/user conditions and internal notes. Provide id (element_id is accepted as a deprecated alias). Type-specific settings are returned only for the type that uses them: layout_settings for a layout element, header_settings for a header element, block_settings (only the settings its block_type reads) for a block element, custom_hook for hook and block elements; the others are null.', 'generatepress-mcp-ability' ),
					'category'            => Plugin::CATEGORY,
					'input_schema'        => array(
						'type'                 => array( 'object', 'null' ),
						'properties'           => array(
							'id'         => array(
								'type'        => 'integer',
								'minimum'     => 1,
								'description' => 'ID of the gp_elements post. Preferred over element_id.',
							),
							'element_id' => array(
								'type'        => 'integer',
								'minimum'     => 1,
								'description' => 'Deprecated alias for id, kept for backward compatibility. Use id instead.',
							),
						),
						'additionalProperties' => false,
					),
					'output_schema'       => array(
						'type'        => 'object',
						'description' => 'Element detail: id, title, type, status, content, conditions, hook_name, hook_priority, notes.',
					),
					'execute_callback'    => array( __CLASS__, 'cb_get_gp_element' ),
					'permission_callback' => array( Plugin::class, 'permission_gp_element_read' ),
					'meta'                => Plugin::meta( true, false, true ),
				)
			);

			wp_register_ability(
				'generatepress-mcp/update-gp-element-status',
				array(
					'label'               => __( 'Update GP Element status', 'generatepress-mcp-ability' ),
					'description'         => __( 'Publishes or drafts one GP Element. Requires confirm: true, since the change goes live on every page the element\'s display rules match. Provide id (element_id is accepted as a deprecated alias). Drafting an element disables it on the site without deleting it. Publishing additionally requires the publish_post capability for this post (WordPress silently downgrades an unauthorized publish to "pending" rather than erroring; this ability detects that and returns an error naming the missing capability instead). Returns the old and new status, read back after the write.', 'generatepress-mcp-ability' ),
					'category'            => Plugin::CATEGORY,
					'input_schema'        => array(
						'type'                 => 'object',
						'properties'           => array(
							'id'         => array(
								'type'        => 'integer',
								'minimum'     => 1,
								'description' => 'ID of the gp_elements post. Preferred over element_id.',
							),
							'element_id' => array(
								'type'        => 'integer',
								'minimum'     => 1,
								'description' => 'Deprecated alias for id, kept for backward compatibility. Use id instead.',
							),
							'status'     => array(
								'type'        => 'string',
								'enum'        => array( 'publish', 'draft' ),
								'description' => 'New status.',
							),
							'confirm'    => array(
								'type'        => 'boolean',
								'description' => 'Must be true. Publishing or drafting an element adds it to or removes it from every page its display rules match.',
							),
						),
						'required'             => array( 'status', 'confirm' ),
						'additionalProperties' => false,
					),
					'output_schema'       => array(
						'type'        => 'object',
						'description' => 'Object with "element_id", "old" and "new" (statuses).',
					),
					'execute_callback'    => array( __CLASS__, 'cb_update_gp_element_status' ),
					'permission_callback' => array( Plugin::class, 'permission_gp_element_publish' ),
					'meta'                => Plugin::meta( false, false, true ),
				)
			);

			wp_register_ability(
				'generatepress-mcp/delete-gp-element',
				array(
					'label'               => __( 'Delete a GP Element', 'generatepress-mcp-ability' ),
					'description'         => __( 'Deletes one GP Element. Provide id (element_id is accepted as a deprecated alias). Requires confirm: true. By default the element is moved to trash; set force: true to delete permanently. This is destructive and cannot be undone when forced.', 'generatepress-mcp-ability' ),
					'category'            => Plugin::CATEGORY,
					'input_schema'        => array(
						'type'                 => 'object',
						'properties'           => array(
							'id'         => array(
								'type'        => 'integer',
								'minimum'     => 1,
								'description' => 'ID of the gp_elements post. Preferred over element_id.',
							),
							'element_id' => array(
								'type'        => 'integer',
								'minimum'     => 1,
								'description' => 'Deprecated alias for id, kept for backward compatibility. Use id instead.',
							),
							'confirm'    => array(
								'type'        => 'boolean',
								'description' => 'Must be true to proceed.',
							),
							'force'      => array(
								'type'        => 'boolean',
								'default'     => false,
								'description' => 'true = delete permanently, false (default) = move to trash.',
							),
						),
						'required'             => array( 'confirm' ),
						'additionalProperties' => false,
					),
					'output_schema'       => array(
						'type'        => 'object',
						'description' => 'Object with "element_id", "old" (previous status) and "new" ("trash" or "deleted").',
					),
					'execute_callback'    => array( __CLASS__, 'cb_delete_gp_element' ),
					'permission_callback' => array( Plugin::class, 'permission_gp_element_delete' ),
					'meta'                => Plugin::meta( false, true, true ),
				)
			);

			wp_register_ability(
				'generatepress-mcp/create-gp-element',
				array(
					'label'               => __( 'Create a GP Element', 'generatepress-mcp-ability' ),
					'description'         => __( 'Creates a new GP Premium Element. type is required (hook, layout, header or block); title and content are recommended. For type "hook", hook_name is required and hook_priority is optional (default 10); display_conditions defaults to the entire site if omitted, since an element with no display rule never renders anywhere. Content is validated before saving: block-comment markup must parse as valid blocks. If the acting user has unfiltered_html, raw content is accepted as-is (same as wp-admin); otherwise it must pass kses (extended with a safe inline-SVG tag/attribute whitelist — script/foreignObject/event-handler attributes stay rejected). Set dry_run: true to run validation only, without creating anything: on dry_run, invalid content never errors — it returns {dry_run:true, valid:false, reason} where reason names exactly what sanitization would change (which tag(s) were dropped entirely, which attribute(s) were dropped from which tag, or the first differing character), not just "content changed". A real (non-dry_run) write with invalid content still fails with that same detail in the error message. New elements default to status "draft"; creating directly with status "publish" additionally requires the publish_posts capability (checked before creation — gp_elements has no post ID yet at this point, so this is the site-wide capability rather than the per-post one update-gp-element-status uses). For type "block", block_type selects which theme hook the element renders on (site-header, site-footer, page-hero, content-template, loop-template, post-meta-template, the navigation/sidebar templates, or search-modal) — a block element saved without it is stored but never rendered anywhere. For type "layout", layout_settings carries the layout overrides (sidebar_layout, footer_widgets, content_area, content_width and the eight disable_* toggles); omit a setting to leave it inheriting the site default, and note that footer_widgets here spells "none" as "no-widgets" (the per-post update-post-layout verb uses "0" for the theme\'s own meta — different vocabulary, same idea). For type "block", block_settings carries the per-block-type options GP Premium shows in the block element sidebar (for a page-hero: disable_title, disable_featured_image, disable_primary_post_meta; post meta, navigation and content-template options for those block types). custom_hook sets the hook name used when hook_name is "custom" (hook and block elements). Passing block_type or block_settings on a non-block element, a block setting its block_type never reads, or layout_settings on a non-layout one, is refused rather than silently ignored, since GP Premium would never read it. Permission follows GP Premium\'s own Elements admin screen: the generate_elements_admin_menu_capability filter (default manage_options), honored as the site configures it. Never sets the PHP-execution hook flag — that remains a wp-admin-only, code-writing operation outside this bridge\'s scope.', 'generatepress-mcp-ability' ),
					'category'            => Plugin::CATEGORY,
					'input_schema'        => array(
						'type'                 => 'object',
						'properties'           => array(
							'type'                => array(
								'type'        => 'string',
								'enum'        => array( 'hook', 'layout', 'header', 'block' ),
								'description' => 'Element type.',
							),
							'title'               => array(
								'type'        => 'string',
								'description' => 'Element title.',
							),
							'content'             => array(
								'type'        => 'string',
								'description' => 'Block/HTML markup content.',
							),
							'hook_name'           => array(
								'type'        => 'string',
								'description' => 'WordPress action hook name (required when type is "hook"), e.g. "generate_before_header" or a custom hook name.',
							),
							'hook_priority'       => array(
								'type'        => 'integer',
								'default'     => 10,
								'description' => 'Hook priority (type "hook" only). Default 10.',
							),
							'block_type'          => array(
								'type'        => 'string',
								'enum'        => Plugin::GP_BLOCK_TYPES,
								'description' => 'Block sub-type (type "block" only) — decides which theme hook the element renders on. Without it a block element is stored but never rendered.',
							),
							'layout_settings'     => self::layout_settings_schema(),
							'block_settings'      => self::block_settings_schema(),
							'custom_hook'         => self::custom_hook_schema(),
							'header_settings'     => self::header_settings_schema(),
							'editor_width'        => array(
								'type'        => array( 'integer', 'null' ),
								'minimum'     => 0,
								'description' => 'Block editor canvas width for a "block" element. 0 or null removes the override.',
							),
							'editor_width_unit'   => array(
								'type'        => array( 'string', 'null' ),
								'description' => 'Unit for editor_width, e.g. "px" or "%". Empty removes it.',
							),
							'ignore_languages'    => array(
								'type'        => 'boolean',
								'description' => 'Polylang only: show this element in every language instead of only its own. GP Premium has no WPML integration in PHP — this is its Polylang flag (_generate_element_ignore_languages).',
							),
							'display_conditions'  => array(
								'type'        => 'array',
								'description' => 'Display condition rules (GP Premium condition format).',
							),
							'exclude_conditions'  => array(
								'type'        => 'array',
								'description' => 'Exclude condition rules.',
							),
							'user_conditions'     => array(
								'type'        => 'array',
								'description' => 'User/role condition rules.',
							),
							'internal_notes'      => array(
								'type'        => 'string',
								'description' => 'Internal notes (not shown on the front end).',
							),
							'status'              => array(
								'type'        => 'string',
								'enum'        => array( 'draft', 'publish' ),
								'default'     => 'draft',
								'description' => 'Initial status. Default "draft".',
							),
							'dry_run'             => array(
								'type'        => 'boolean',
								'default'     => false,
								'description' => 'true = validate content only, create nothing.',
							),
						),
						'required'             => array( 'type' ),
						'additionalProperties' => false,
					),
					'output_schema'       => array(
						'type'        => 'object',
						'description' => 'The created element (or, when dry_run, {dry_run:true, valid:true}).',
					),
					'execute_callback'    => array( __CLASS__, 'cb_create_gp_element' ),
					'permission_callback' => array( Plugin::class, 'permission_gp_element_create' ),
					'meta'                => Plugin::meta( false, false, false ),
				)
			);

			wp_register_ability(
				'generatepress-mcp/update-gp-element',
				array(
					'label'               => __( 'Update a GP Element', 'generatepress-mcp-ability' ),
					'description'         => __( 'Updates one or more fields of an existing GP Element: title, content, hook_name, hook_priority, block_type, layout_settings, display/exclude/user conditions, internal_notes. At least one field is required. Content is validated the same way as create-gp-element (kses against a safe whitelist, unfiltered_html accounts bypass it); set dry_run: true to validate without saving — on dry_run, invalid content never errors, it returns {dry_run:true, valid:false, reason} naming exactly what would change (dropped tag(s)/attribute(s), or the first differing character). This can overwrite an element\'s working configuration, so no confirm gate — instead every call reads back and returns {old,new} per changed field so the effect is always visible. Provide id (element_id is accepted as a deprecated alias). block_type (block elements), block_settings (block elements; each setting only on the block_type GP reads it for, e.g. disable_title on a page-hero), custom_hook (hook and block elements) and layout_settings (layout elements) are editable here too — passing either on an element of the wrong type is refused rather than silently ignored, since GP Premium would never read it. Within layout_settings, omitting a key leaves it untouched, while sending an empty string / 0 / false clears the override so the element inherits the site default again. Permission follows GP Premium\'s own Elements admin screen: the generate_elements_admin_menu_capability filter (default manage_options). Never touches the PHP-execution hook flag.', 'generatepress-mcp-ability' ),
					'category'            => Plugin::CATEGORY,
					'input_schema'        => array(
						'type'                 => array( 'object', 'null' ),
						'properties'           => array(
							'id'         => array(
								'type'        => 'integer',
								'minimum'     => 1,
								'description' => 'ID of the gp_elements post. Preferred over element_id.',
							),
							'element_id' => array(
								'type'        => 'integer',
								'minimum'     => 1,
								'description' => 'Deprecated alias for id, kept for backward compatibility. Use id instead.',
							),
							'title'               => array( 'type' => 'string' ),
							'content'             => array( 'type' => 'string' ),
							'hook_name'           => array( 'type' => 'string' ),
							'hook_priority'       => array( 'type' => 'integer' ),
							'block_type'          => array(
								'type'        => 'string',
								'enum'        => Plugin::GP_BLOCK_TYPES,
								'description' => 'Block sub-type (type "block" only) — which theme hook the element renders on.',
							),
							'layout_settings'     => self::layout_settings_schema(),
							'block_settings'      => self::block_settings_schema(),
							'custom_hook'         => self::custom_hook_schema(),
							'header_settings'     => self::header_settings_schema(),
							'editor_width'        => array(
								'type'        => array( 'integer', 'null' ),
								'minimum'     => 0,
								'description' => 'Block editor canvas width for a "block" element. 0 or null removes the override.',
							),
							'editor_width_unit'   => array(
								'type'        => array( 'string', 'null' ),
								'description' => 'Unit for editor_width, e.g. "px" or "%". Empty removes it.',
							),
							'ignore_languages'    => array(
								'type'        => 'boolean',
								'description' => 'Polylang only: show this element in every language instead of only its own. GP Premium has no WPML integration in PHP — this is its Polylang flag (_generate_element_ignore_languages).',
							),
							'display_conditions'  => array( 'type' => 'array' ),
							'exclude_conditions'  => array( 'type' => 'array' ),
							'user_conditions'     => array( 'type' => 'array' ),
							'internal_notes'      => array( 'type' => 'string' ),
							'dry_run'             => array(
								'type'        => 'boolean',
								'default'     => false,
								'description' => 'true = validate content only, save nothing.',
							),
						),
						'additionalProperties' => false,
					),
					'output_schema'       => array(
						'type'        => 'object',
						'description' => 'Object with "element_id" and "updated": per-field {old, new} (or, when dry_run, {dry_run:true, valid:true}).',
					),
					'execute_callback'    => array( __CLASS__, 'cb_update_gp_element' ),
					'permission_callback' => array( Plugin::class, 'permission_gp_element_edit' ),
					'meta'                => Plugin::meta( false, false, true ),
				)
			);

			wp_register_ability(
				'generatepress-mcp/list-disabled-elements',
				array(
					'label'               => __( 'List posts with disabled elements', 'generatepress-mcp-ability' ),
					'description'         => __( 'Lists posts and pages that have any GeneratePress Disable Elements flag set (disabled header, footer, headline, nav, etc.), with the list of disabled elements per post.', 'generatepress-mcp-ability' ),
					'category'            => Plugin::CATEGORY,
					'input_schema'        => array(
						'type'                 => array( 'object', 'null' ),
						'properties'           => array(
							'per_page' => array(
								'type'        => 'integer',
								'minimum'     => 1,
								'maximum'     => 100,
								'default'     => 20,
								'description' => 'Maximum number of posts to return. Default 20.',
							),
							'page'     => array(
								'type'        => 'integer',
								'minimum'     => 1,
								'default'     => 1,
								'description' => 'Result page. Default 1.',
							),
						),
						'additionalProperties' => false,
					),
					'output_schema'       => array(
						'type'        => 'object',
						'description' => 'Object with "total" and "posts": array of {id, title, post_type, disabled}.',
					),
					'execute_callback'    => array( __CLASS__, 'cb_list_disabled_elements' ),
					'permission_callback' => array( Plugin::class, 'permission_edit_posts' ),
					'meta'                => Plugin::meta( true, false, true ),
				)
			);

			wp_register_ability(
				'generatepress-mcp/reset-gp-premium-settings',
				array(
					'label'               => __( 'Reset GP Premium settings', 'generatepress-mcp-ability' ),
					'description'         => __( 'Runs GP Premium\'s own reset routine, which DELETES the settings options of the selected modules, removes the related theme mods, and clears the compiled CSS so it rebuilds. This is not an undo — there is no backup, so export first with export-customizer-settings if you may want the values back. Requires confirm: true. Use dry_run: true first to see exactly which options and theme mods would be deleted without touching anything. Omitting "modules" resets every exportable module plus Core (generate_settings), which is the whole site design.', 'generatepress-mcp-ability' ),
					'category'            => Plugin::CATEGORY,
					'input_schema'        => array(
						'type'                 => 'object',
						'properties'           => array(
							'modules' => array(
								'type'        => 'array',
								'items'       => array( 'type' => 'string' ),
								'description' => 'Module keys to reset, e.g. ["Core", "Blog"]. Keys come from GP Premium\'s own exportable module list, which dry_run reports. Omit to reset everything exportable.',
							),
							'dry_run' => array(
								'type'        => 'boolean',
								'description' => 'Report what would be deleted and change nothing. Does not require confirm.',
							),
							'confirm' => array(
								'type'        => 'boolean',
								'description' => 'Must be true for a real reset. Ignored when dry_run is true.',
							),
						),
						'additionalProperties' => false,
					),
					'output_schema'       => array(
						'type'        => 'object',
						'description' => 'On dry_run: {dry_run:true, modules, options_to_delete, theme_mods_to_remove, available_modules}. On a real reset: {reset:true, modules, options_deleted, message}.',
					),
					'execute_callback'    => array( __CLASS__, 'cb_reset_gp_premium' ),
					'permission_callback' => array( Plugin::class, 'permission_manage_options' ),
					'meta'                => Plugin::meta( false, true, true ),
				)
			);
		}

	}

	// ---------------------------------------------------------------------
	// Execute callbacks
	// ---------------------------------------------------------------------

	/**
	 * Resets GP Premium settings through GP Premium's OWN reset endpoint
	 * (generatepress-pro/v1/reset/), dispatched internally with
	 * rest_do_request(). We deliberately do not reimplement the routine:
	 * it deletes module options, strips theme mods, clears both dynamic-CSS
	 * caches, resets the external CSS file stamp AND removes GeneratePress
	 * Site CSS from Additional CSS — a hand-rolled copy would drift from
	 * GP's version on the next update, and this is a destructive operation
	 * where drifting means losing the wrong thing.
	 *
	 * The route enforces its own manage_options check on top of ours.
	 *
	 * dry_run reads GP's own maps (get_exportable_modules() /
	 * get_setting_keys() / get_theme_mods()) to report exactly what the
	 * real call would delete, without dispatching anything.
	 */
	public static function cb_reset_gp_premium( $input ) {
		if ( ! class_exists( '\GeneratePress_Pro_Dashboard' ) ) {
			return new \WP_Error(
				'reset_unavailable',
				__( 'GP Premium\'s dashboard class is not loaded, so its reset routine cannot be reached.', 'generatepress-mcp-ability' )
			);
		}

		$available = \GeneratePress_Pro_Dashboard::get_exportable_modules();
		$requested = isset( $input['modules'] ) ? (array) $input['modules'] : array();

		if ( $requested ) {
			$unknown = array_diff( $requested, array_keys( $available ) );
			if ( $unknown ) {
				return new \WP_Error(
					'unknown_module',
					sprintf(
						/* translators: 1: rejected module keys, 2: accepted module keys */
						__( 'Unknown module(s): %1$s. Exportable modules on this site: %2$s.', 'generatepress-mcp-ability' ),
						implode( ', ', $unknown ),
						implode( ', ', array_keys( $available ) )
					)
				);
			}
			$items = array_intersect_key( $available, array_flip( $requested ) );
		} else {
			$items = $available;
		}

		$option_names = array();
		foreach ( $items as $data ) {
			if ( isset( $data['settings'] ) ) {
				$option_names[] = $data['settings'];
			}
		}
		// GP only deletes names that are on its own whitelist.
		$options_to_delete = array_values(
			array_intersect( \GeneratePress_Pro_Dashboard::get_setting_keys(), $option_names )
		);

		$theme_mods = \GeneratePress_Pro_Dashboard::get_theme_mods();
		$mods_to_remove = array();
		foreach ( $theme_mods as $mod ) {
			if ( 'generate_copyright' === $mod ) {
				if ( in_array( 'copyright', $option_names, true ) ) {
					$mods_to_remove[] = $mod;
				}
			} elseif ( in_array( 'generate_settings', $option_names, true ) ) {
				$mods_to_remove[] = $mod;
			}
		}

		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run'              => true,
				'modules'              => array_keys( $items ),
				'options_to_delete'    => $options_to_delete,
				'theme_mods_to_remove' => $mods_to_remove,
				'available_modules'    => array_keys( $available ),
			);
		}

		if ( empty( $input['confirm'] ) ) {
			return new \WP_Error(
				'confirm_required',
				sprintf(
					/* translators: %s: comma-separated option names */
					__( 'Pass confirm: true. This deletes these options with no backup: %s. Run with dry_run: true first.', 'generatepress-mcp-ability' ),
					implode( ', ', $options_to_delete ) ? implode( ', ', $options_to_delete ) : '(none)'
				)
			);
		}

		// No trailing slash: GP registers '/reset/' but register_rest_route()
		// trims it, so the dispatchable path is .../v1/reset. Verified
		// against the live route table — a trailing slash 404s here.
		// Also note the THEME registers its own /generatepress/v1/reset;
		// this is deliberately GP Premium's /generatepress-pro/ one.
		$request = new \WP_REST_Request( 'POST', '/generatepress-pro/v1/reset' );
		$request->set_param( 'items', $items );
		$response = rest_do_request( $request );

		if ( $response->is_error() ) {
			return $response->as_error();
		}

		$data = $response->get_data();

		return array(
			'reset'           => true,
			'modules'         => array_keys( $items ),
			'options_deleted' => $options_to_delete,
			'message'         => is_array( $data ) && isset( $data['message'] )
				? (string) $data['message']
				: __( 'Settings reset.', 'generatepress-mcp-ability' ),
		);
	}

	public static function cb_list_gp_elements( $input ) {
		if ( ! post_type_exists( 'gp_elements' ) ) {
			return new \WP_Error(
				'elements_module_inactive',
				__( 'The GP Premium Elements module is not active, so no gp_elements post type exists. Activate it under Appearance > GeneratePress (option generate_package_elements).', 'generatepress-mcp-ability' )
			);
		}

		$per_page = isset( $input['per_page'] ) ? (int) $input['per_page'] : 20;
		$page     = isset( $input['page'] ) ? (int) $input['page'] : 1;

		$args = array(
			'post_type'      => 'gp_elements',
			'post_status'    => 'any',
			'posts_per_page' => min( 100, max( 1, $per_page ) ),
			'paged'          => max( 1, $page ),
			'orderby'        => 'modified',
			'order'          => 'DESC',
		);

		if ( ! empty( $input['type'] ) ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			$args['meta_query'] = array(
				array(
					'key'   => '_generate_element_type',
					'value' => sanitize_text_field( (string) $input['type'] ),
				),
			);
		}

		$query = new \WP_Query( $args );

		$elements = array();
		foreach ( $query->posts as $post ) {
			$elements[] = array(
				'id'       => (int) $post->ID,
				'title'    => $post->post_title,
				'type'     => (string) get_post_meta( $post->ID, '_generate_element_type', true ),
				'status'   => $post->post_status,
				'modified' => $post->post_modified,
			);
		}

		return array(
			'total'    => (int) $query->found_posts,
			'elements' => $elements,
		);
	}

	public static function cb_toggle_gp_module( $input ) {
		if ( true !== ( $input['confirm'] ?? false ) ) {
			return new \WP_Error( 'confirm_required', __( 'Pass confirm: true to toggle a module. Toggling modules changes site behavior.', 'generatepress-mcp-ability' ) );
		}

		$module = (string) $input['module'];
		if ( ! isset( Plugin::GP_MODULES[ $module ] ) ) {
			return new \WP_Error( 'unknown_module', __( 'Unknown module key. See get-status for the module list.', 'generatepress-mcp-ability' ) );
		}

		$option   = 'generate_package_' . $module;
		$constant = Plugin::GP_MODULES[ $module ];
		$old      = function_exists( 'generatepress_is_module_active' )
			? generatepress_is_module_active( $option, $constant )
			: ( 'activated' === get_option( $option ) );

		if ( ! empty( $input['active'] ) ) {
			update_option( $option, 'activated' );
		} else {
			if ( defined( $constant ) ) {
				return new \WP_Error( 'module_forced_active', sprintf(
					/* translators: %s: constant name */
					__( 'This module is force-activated via the %s constant and cannot be deactivated by option.', 'generatepress-mcp-ability' ),
					$constant
				) );
			}
			delete_option( $option );
		}

		$new = 'activated' === get_option( $option ) || defined( $constant );

		return array(
			'module' => $module,
			'old'    => (bool) $old,
			'new'    => (bool) $new,
		);
	}

	public static function cb_get_module_settings( $input ) {
		$group = (string) $input['group'];
		if ( ! isset( Plugin::MODULE_SETTINGS[ $group ] ) ) {
			return new \WP_Error( 'invalid_group', __( 'Unknown module settings group.', 'generatepress-mcp-ability' ) );
		}

		$settings = get_option( Plugin::MODULE_SETTINGS[ $group ], array() );

		$module_active = null;
		if ( isset( Plugin::GP_MODULES[ $group ] ) && function_exists( 'generatepress_is_module_active' ) ) {
			$module_active = generatepress_is_module_active( 'generate_package_' . $group, Plugin::GP_MODULES[ $group ] );
		}

		return array(
			'group'         => $group,
			'module_active' => $module_active,
			'settings'      => is_array( $settings ) ? Plugin::strip_sensitive( $settings ) : $settings,
		);
	}

	public static function cb_update_module_setting( $input ) {
		$group = (string) $input['group'];
		$key   = (string) $input['key'];

		if ( ! isset( Plugin::MODULE_SETTINGS[ $group ] ) ) {
			return new \WP_Error( 'invalid_group', __( 'Unknown module settings group.', 'generatepress-mcp-ability' ) );
		}
		if ( Plugin::is_sensitive_key( $key ) ) {
			return new \WP_Error( 'sensitive_key', __( 'This key may contain secrets and cannot be written through this ability.', 'generatepress-mcp-ability' ) );
		}

		$option_name = Plugin::MODULE_SETTINGS[ $group ];
		$settings    = get_option( $option_name, array() );
		if ( ! is_array( $settings ) ) {
			return new \WP_Error( 'invalid_option', __( 'The module settings option is not stored as an array.', 'generatepress-mcp-ability' ) );
		}

		$old              = array_key_exists( $key, $settings ) ? $settings[ $key ] : null;
		$settings[ $key ] = $input['value'];
		update_option( $option_name, $settings );
		// Several GP Premium module settings (spacing, backgrounds,
		// secondary nav, ...) feed the compiled theme CSS, and none of
		// these options has a hook on it — see
		// Plugin::flush_theme_css_cache()'s docblock.
		Plugin::flush_theme_css_cache();

		$readback = get_option( $option_name, array() );
		$new      = is_array( $readback ) && array_key_exists( $key, $readback ) ? $readback[ $key ] : null;

		return array(
			'group' => $group,
			'key'   => $key,
			'old'   => $old,
			'new'   => $new,
		);
	}

	/**
	 * Validates block/HTML markup before it is saved to a GP Element or
	 * GB global style. Two checks:
	 *   1. If the content contains block comments ("<!-- wp:") but
	 *      has_blocks() finds none, the markup is malformed (unbalanced
	 *      or unrecognized block syntax).
	 *   2. wp_kses_post() must not change the content — if it does,
	 *      the input contained disallowed HTML/attributes and is
	 *      rejected rather than silently stripped.
	 * Returns true when valid, or a WP_Error describing what failed.
	 */
	/**
	 * Resolves the element id from input (id, or the deprecated
	 * element_id) and loads the element.
	 */
	private static function get_element_post_from_input( $input ) {
		$id = Plugin::resolve_element_id( $input );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		return self::get_element_post( $id );
	}

	private static function get_element_post( int $element_id ) {
		if ( ! post_type_exists( 'gp_elements' ) ) {
			return new \WP_Error(
				'elements_module_inactive',
				__( 'The GP Premium Elements module is not active. Activate it first (toggle-gp-module with module "elements").', 'generatepress-mcp-ability' )
			);
		}
		$post = get_post( $element_id );
		if ( ! $post || 'gp_elements' !== $post->post_type ) {
			return new \WP_Error( 'element_not_found', __( 'No GP Element exists with the given ID.', 'generatepress-mcp-ability' ) );
		}
		return $post;
	}

	/**
	 * GP Premium's own admin UI stores content in two DIFFERENT places
	 * depending on element type, and its hook/header renderers only ever
	 * read the meta copy — post_content is never consulted for those two
	 * types (confirmed in gp-premium/elements/class-metabox.php's
	 * "hook"/"header" textarea and class-hooks.php/class-hero.php's
	 * renderers):
	 *   - type hook/header: raw content lives in postmeta
	 *     "_generate_element_content" (a dedicated textarea in wp-admin,
	 *     NOT the block editor).
	 *   - type block/layout: content lives in the normal post_content
	 *     column (block editor).
	 * Writing content to post_content for a hook/header element is why
	 * such elements previously rendered as empty on the front end even
	 * once display_conditions were correct — GeneratePress_Hook::execute_hook()
	 * only ever echoes the postmeta copy.
	 */
	private static function uses_content_meta( string $type ): bool {
		return in_array( $type, array( 'hook', 'header' ), true );
	}

	private static function read_element_content( int $post_id, string $type ): string {
		if ( self::uses_content_meta( $type ) ) {
			return (string) get_post_meta( $post_id, '_generate_element_content', true );
		}
		return (string) get_post_field( 'post_content', $post_id );
	}

	/**
	 * Writes content to whichever storage GP Premium actually reads for
	 * this element type (see read_element_content()), and clears the
	 * other one so a stale copy never lingers in two places.
	 */
	private static function write_element_content( int $post_id, string $type, string $content ): void {
		// update_post_meta()/wp_update_post() both expect SLASHED data (the
		// classic WP core "magic quotes" contract) — passing raw content
		// let WordPress's own unslash step strip every literal backslash
		// the content contains, not just wherever a caller might expect
		// escaping (e.g. `-` in Gutenberg block JSON attributes becomes
		// `u002d`, breaking block validation). Confirmed empirically
		// 2026-08-08; see docs/KOPRU-EKSIKLERI.md.
		if ( self::uses_content_meta( $type ) ) {
			if ( '' !== $content ) {
				update_post_meta( $post_id, '_generate_element_content', wp_slash( $content ) );
			} else {
				delete_post_meta( $post_id, '_generate_element_content' );
			}
			wp_update_post( array( 'ID' => $post_id, 'post_content' => '' ), true );
		} else {
			wp_update_post( wp_slash( array( 'ID' => $post_id, 'post_content' => $content ) ), true );
			delete_post_meta( $post_id, '_generate_element_content' );
		}
	}

	/**
	 * Input schema for a layout element's settings — shared by
	 * create-gp-element and update-gp-element so the two cannot drift.
	 */
	private static function layout_settings_schema(): array {
		return array(
			'type'                 => 'object',
			'description'          => 'Layout overrides (type "layout" only). Omit any key to leave it inheriting the site default.',
			'properties'           => array(
				'sidebar_layout'               => array(
					'type'        => 'string',
					'enum'        => Plugin::SIDEBAR_LAYOUTS,
					'description' => 'Sidebar layout; empty string inherits.',
				),
				'footer_widgets'               => array(
					'type'        => 'string',
					'enum'        => Plugin::GP_ELEMENT_FOOTER_WIDGETS,
					'description' => 'Footer widget count. "no-widgets" means none; empty string inherits. (Not the same vocabulary as update-post-layout, which uses "0".)',
				),
				'content_area'                 => array(
					'type'        => 'string',
					'enum'        => Plugin::GP_ELEMENT_CONTENT_AREAS,
					'description' => 'Content area width mode; empty string inherits.',
				),
				'content_width'                => array(
					'type'        => 'integer',
					'minimum'     => 0,
					'description' => 'Content width in px. 0 removes the override.',
				),
				'disable_site_header'          => array( 'type' => 'boolean' ),
				'disable_mobile_header'        => array( 'type' => 'boolean' ),
				'disable_top_bar'              => array( 'type' => 'boolean' ),
				'disable_primary_navigation'   => array( 'type' => 'boolean' ),
				'disable_secondary_navigation' => array( 'type' => 'boolean' ),
				'disable_featured_image'       => array( 'type' => 'boolean' ),
				'disable_content_title'        => array( 'type' => 'boolean' ),
				'disable_footer'               => array( 'type' => 'boolean' ),
			),
			'additionalProperties' => false,
		);
	}

	/**
	 * Reads a layout element's settings into the ability's input-key
	 * shape (Plugin::GP_ELEMENT_LAYOUT_FIELDS). GP spells "inherit the
	 * site default" by DELETING the meta, so an absent meta comes back
	 * as null (or false for the disable_* booleans) rather than ''.
	 */
	private static function read_layout_settings( int $post_id ): array {
		$out = array();
		foreach ( Plugin::GP_ELEMENT_LAYOUT_FIELDS as $in_key => $spec ) {
			list( $meta_key, $kind ) = $spec;
			$raw = get_post_meta( $post_id, $meta_key, true );

			if ( 'bool' === $kind ) {
				$out[ $in_key ] = ( 'true' === $raw );
			} elseif ( 'number' === $kind ) {
				$out[ $in_key ] = ( '' === $raw ) ? null : (int) $raw;
			} else {
				$out[ $in_key ] = ( '' === $raw ) ? null : (string) $raw;
			}
		}
		return $out;
	}

	/**
	 * Writes layout element settings using GP Premium's own contract
	 * (elements/class-metabox.php's $layout_values loop): sanitize_key()
	 * for key fields, absint() for content_width, 'true' for a checked
	 * boolean — and DELETE the meta for any falsy value, because that is
	 * how GP represents "inherit the site default". Storing '' or '0'
	 * instead would leave a value GP's own checks never expect.
	 * Returns {old,new} per field actually present in $settings.
	 */
	private static function write_layout_settings( int $post_id, array $settings ): array {
		$before  = self::read_layout_settings( $post_id );
		$touched = array();

		foreach ( Plugin::GP_ELEMENT_LAYOUT_FIELDS as $in_key => $spec ) {
			if ( ! array_key_exists( $in_key, $settings ) ) {
				continue;
			}
			list( $meta_key, $kind ) = $spec;
			$value = $settings[ $in_key ];

			if ( 'bool' === $kind ) {
				$store = ! empty( $value ) ? 'true' : false;
			} elseif ( 'number' === $kind ) {
				$store = absint( $value );
				$store = $store > 0 ? $store : false;
			} else {
				$clean = sanitize_key( (string) $value );
				$store = '' !== $clean ? $clean : false;
			}

			if ( false === $store ) {
				delete_post_meta( $post_id, $meta_key );
			} else {
				// update_post_meta() expects SLASHED data (see
				// write_element_content()'s note). sanitize_key()/absint()
				// output can never contain a backslash, so this is
				// contract-uniformity rather than an active fix — kept so
				// the rule stays consistent across every write here.
				update_post_meta( $post_id, $meta_key, wp_slash( $store ) );
			}
			$touched[ $in_key ] = true;
		}

		if ( ! $touched ) {
			return array();
		}

		$after   = self::read_layout_settings( $post_id );
		$changed = array();
		foreach ( array_keys( $touched ) as $in_key ) {
			$changed[ $in_key ] = array(
				'old' => $before[ $in_key ],
				'new' => $after[ $in_key ],
			);
		}
		return $changed;
	}

	/**
	 * Schema for the "header" (hero) element settings.
	 *
	 * This is the Elements hero, NOT the legacy Page Header module — the
	 * two are separate systems and the legacy one has its own verbs in
	 * abilities-page-header.php. A hero lives on a gp_elements post whose
	 * _generate_element_type is "header".
	 */
	private static function header_settings_schema(): array {
		$props = array();
		foreach ( Plugin::GP_ELEMENT_HEADER_FIELDS as $key => $spec ) {
			$zero          = in_array( $key, Plugin::GP_ELEMENT_HERO_ZERO_KEYS, true );
			$props[ $key ] = array(
				'type'        => array( 'string', 'integer', 'boolean', 'null' ),
				'description' => sprintf(
					/* translators: 1: WordPress meta key, 2: value kind, 3: extra note */
					__( 'Maps to %1$s (%2$s).%3$s', 'generatepress-mcp-ability' ),
					$spec[0],
					$spec[1],
					$zero ? __( ' A literal "0" is preserved here (GP keeps zero mobile padding on purpose).', 'generatepress-mcp-ability' ) : ''
				),
			);
		}
		return array(
			'type'                 => 'object',
			'description'          => 'Hero settings (type "header" only). An empty string removes a field, and so does "0" except for the four mobile padding fields GP itself special-cases — the response reports new: null for anything removed.',
			'properties'           => $props,
			'additionalProperties' => false,
		);
	}

	/**
	 * Reads hero settings. Absent metas come back as empty strings, which
	 * is exactly how GP's own GeneratePress_Hero::get_options() reads them.
	 */
	private static function read_header_settings( int $post_id ): array {
		return Plugin::read_meta_fields( $post_id, Plugin::GP_ELEMENT_HEADER_FIELDS );
	}

	/**
	 * Writes hero settings through the shared meta writer, which mirrors
	 * GP's own empty-equals-delete contract and reports {old,new} honestly
	 * (new: null when a field was removed).
	 */
	private static function write_header_settings( int $post_id, array $settings ) {
		return Plugin::write_meta_fields(
			$post_id,
			Plugin::GP_ELEMENT_HEADER_FIELDS,
			$settings,
			Plugin::GP_ELEMENT_HERO_ZERO_KEYS
		);
	}

	/**
	 * Refuses block_type on a non-block element (and layout_settings on a
	 * non-layout one) instead of accepting it and quietly doing nothing.
	 * GP Premium only ever reads those metas for their own element type,
	 * so an accepted-but-ignored write would report success while
	 * changing nothing — the same silent-no-op failure mode as the
	 * page_header option bug (docs/KOPRU-EKSIKLERI.md madde 13).
	 */
	private static function validate_type_scoped_fields( string $type, $input, int $post_id = 0 ) {
		if ( isset( $input['block_type'] ) && 'block' !== $type ) {
			return new \WP_Error(
				'block_type_not_applicable',
				sprintf(
					/* translators: %s: the element's actual type */
					__( 'block_type only applies to a "block" element, but this one is "%s". GP Premium never reads _generate_block_type for other types, so setting it here would change nothing.', 'generatepress-mcp-ability' ),
					$type
				)
			);
		}
		if ( isset( $input['layout_settings'] ) && 'layout' !== $type ) {
			return new \WP_Error(
				'layout_settings_not_applicable',
				sprintf(
					/* translators: %s: the element's actual type */
					__( 'layout_settings only applies to a "layout" element, but this one is "%s". GP Premium never reads those metas for other types, so setting them here would change nothing.', 'generatepress-mcp-ability' ),
					$type
				)
			);
		}
		if ( isset( $input['header_settings'] ) && 'header' !== $type ) {
			return new \WP_Error(
				'header_settings_not_applicable',
				sprintf(
					/* translators: %s: the element's actual type */
					__( 'header_settings only applies to a "header" (hero) element, but this one is "%s". GP Premium only saves those metas for the header type, so setting them here would change nothing. The legacy Page Header module is a separate system with its own abilities.', 'generatepress-mcp-ability' ),
					$type
				)
			);
		}
		if ( ( isset( $input['editor_width'] ) || isset( $input['editor_width_unit'] ) ) && 'block' !== $type ) {
			return new \WP_Error(
				'editor_width_not_applicable',
				sprintf(
					/* translators: %s: the element's actual type */
					__( 'editor_width only applies to a "block" element, but this one is "%s". GP Premium registers those metas for block elements only.', 'generatepress-mcp-ability' ),
					$type
				)
			);
		}
		if ( isset( $input['block_settings'] ) ) {
			if ( 'block' !== $type ) {
				return new \WP_Error(
					'block_settings_not_applicable',
					sprintf(
						/* translators: %s: the element's actual type */
						__( 'block_settings only applies to a "block" element, but this one is "%s". For a layout element use layout_settings (e.g. disable_content_title).', 'generatepress-mcp-ability' ),
						$type
					)
				);
			}
			$block_type = isset( $input['block_type'] ) ? (string) $input['block_type'] : ( $post_id ? (string) get_post_meta( $post_id, '_generate_block_type', true ) : '' );
			foreach ( array_keys( (array) $input['block_settings'] ) as $key ) {
				if ( ! isset( Plugin::GP_ELEMENT_BLOCK_FIELDS[ $key ] ) ) {
					continue; // The schema rejects unknown keys.
				}
				$types = Plugin::GP_ELEMENT_BLOCK_FIELDS[ $key ][2];
				if ( ! in_array( $block_type, $types, true ) ) {
					return new \WP_Error(
						'block_setting_not_applicable',
						sprintf(
							/* translators: 1: setting name, 2: block types that read it, 3: this element's block type */
							__( 'block_settings.%1$s is only read by GP Premium for block_type %2$s, but this element\'s block_type is "%3$s". Setting it would change nothing.', 'generatepress-mcp-ability' ),
							$key,
							implode( ' / ', $types ),
							'' === $block_type ? '(none)' : $block_type
						)
					);
				}
			}
		}
		if ( isset( $input['custom_hook'] ) ) {
			if ( 'hook' !== $type && 'block' !== $type ) {
				return new \WP_Error(
					'custom_hook_not_applicable',
					sprintf(
						/* translators: %s: the element's actual type */
						__( 'custom_hook only applies to "hook" and "block" elements, but this one is "%s".', 'generatepress-mcp-ability' ),
						$type
					)
				);
			}
			if ( in_array( trim( (string) $input['custom_hook'] ), Plugin::GP_CUSTOM_HOOK_BLACKLIST, true ) ) {
				return new \WP_Error(
					'custom_hook_not_allowed',
					sprintf(
						/* translators: %s: the rejected hook name */
						__( 'GP Premium does not allow "%s" as a custom hook (it would run too early or too often); its own screens silently drop it. Choose a later hook.', 'generatepress-mcp-ability' ),
						trim( (string) $input['custom_hook'] )
					)
				);
			}
		}
		return true;
	}

	/**
	 * Applies what GP Premium's block element editor writes when a block
	 * type is chosen (Plugin::GP_BLOCK_TYPE_DEFAULTS): the default hook
	 * and priority, and the 100% editor canvas. Fields the caller passes
	 * explicitly (hook_name, hook_priority, editor_width,
	 * editor_width_unit) are left to the caller.
	 *
	 * @return array Map of field => {old, new} for changed fields.
	 */
	private static function apply_block_type_defaults( int $post_id, string $block_type, $input ): array {
		$changed = array();
		$sets    = array();
		if ( isset( Plugin::GP_BLOCK_TYPE_DEFAULTS[ $block_type ] ) ) {
			$d = Plugin::GP_BLOCK_TYPE_DEFAULTS[ $block_type ];
			if ( ! isset( $input['hook_name'] ) ) {
				$sets['hook_name'] = array( '_generate_hook', $d['hook'] );
			}
			if ( null !== $d['priority'] && ! isset( $input['hook_priority'] ) ) {
				$sets['hook_priority'] = array( '_generate_hook_priority', $d['priority'] );
			}
			if ( ! isset( $input['editor_width'] ) && ! isset( $input['editor_width_unit'] ) ) {
				$sets['editor_width']      = array( '_generate_block_element_editor_width', '100' );
				$sets['editor_width_unit'] = array( '_generate_block_element_editor_width_unit', '%' );
			}
		}
		foreach ( $sets as $field => $pair ) {
			list( $meta_key, $value ) = $pair;
			$old = (string) get_post_meta( $post_id, $meta_key, true );
			update_post_meta( $post_id, $meta_key, $value );
			$new = (string) get_post_meta( $post_id, $meta_key, true );
			if ( $old !== $new ) {
				$changed[ $field ] = array( 'old' => $old, 'new' => $new );
			}
		}
		return $changed;
	}

	/**
	 * Schema for block element settings; keys and allowed values come from
	 * Plugin::GP_ELEMENT_BLOCK_FIELDS so schema, reader and writer cannot
	 * drift.
	 */
	private static function block_settings_schema(): array {
		$props = array();
		foreach ( Plugin::GP_ELEMENT_BLOCK_FIELDS as $key => $spec ) {
			list( , $kind, $types, $enum ) = $spec;
			$applies = sprintf( 'Read by GP Premium for block_type %s.', implode( ' / ', $types ) );
			if ( 'bool' === $kind ) {
				$props[ $key ] = array(
					'type'        => 'boolean',
					'description' => $applies . ' false removes the setting.',
				);
			} elseif ( 'enum' === $kind ) {
				$props[ $key ] = array(
					'type'        => 'string',
					'enum'        => array_merge( array( '' ), $enum ),
					'description' => $applies . ' Empty string removes the setting (GP\'s default).',
				);
			} else {
				$props[ $key ] = array(
					'type'        => 'string',
					'description' => $applies . ' Empty string removes the setting.',
				);
			}
		}
		return array(
			'type'                 => 'object',
			'description'          => 'Block element settings (type "block" only). Each key applies only to the block types named in its description; others are refused. Omit a key to leave it unchanged.',
			'properties'           => $props,
			'additionalProperties' => false,
		);
	}

	private static function custom_hook_schema(): array {
		return array(
			'type'        => 'string',
			'description' => 'Hook name used when hook_name is "custom" (hook and block elements). Empty string removes it. GP Premium\'s blacklisted early hooks (init, wp, template_redirect, ...) are refused.',
		);
	}

	/**
	 * Reads the block settings that apply to $block_type, in the shape the
	 * schema accepts: booleans as booleans, absent strings as "".
	 */
	private static function read_block_settings( int $post_id, string $block_type ): array {
		$out = array();
		foreach ( Plugin::GP_ELEMENT_BLOCK_FIELDS as $key => $spec ) {
			list( $meta_key, $kind, $types ) = $spec;
			if ( ! in_array( $block_type, $types, true ) ) {
				continue;
			}
			$raw         = get_post_meta( $post_id, $meta_key, true );
			$out[ $key ] = 'bool' === $kind ? (bool) $raw : (string) $raw;
		}
		return $out;
	}

	/**
	 * Writes block settings the way GP Premium's block element editor
	 * does: it saves these registered metas over REST, where a boolean
	 * true is stored as "1" and GP's readers only test truthiness, so
	 * true is stored as "1" and false/"" delete the meta (GP's default).
	 * Strings go through sanitize_text_field(), GP's registered sanitizer
	 * for every string meta here.
	 *
	 * @return array Map of key => {old, new} for changed settings.
	 */
	private static function write_block_settings( int $post_id, array $settings ): array {
		$changed = array();
		foreach ( $settings as $key => $value ) {
			if ( ! isset( Plugin::GP_ELEMENT_BLOCK_FIELDS[ $key ] ) ) {
				continue;
			}
			list( $meta_key, $kind ) = Plugin::GP_ELEMENT_BLOCK_FIELDS[ $key ];
			$old_raw = get_post_meta( $post_id, $meta_key, true );
			if ( 'bool' === $kind ) {
				$store = ! empty( $value ) ? '1' : '';
			} else {
				$store = sanitize_text_field( (string) $value );
			}
			if ( '' === $store ) {
				delete_post_meta( $post_id, $meta_key );
			} else {
				update_post_meta( $post_id, $meta_key, wp_slash( $store ) );
			}
			$new_raw = get_post_meta( $post_id, $meta_key, true );
			$old     = 'bool' === $kind ? (bool) $old_raw : (string) $old_raw;
			$new     = 'bool' === $kind ? (bool) $new_raw : (string) $new_raw;
			if ( $old !== $new ) {
				$changed[ $key ] = array( 'old' => $old, 'new' => $new );
			}
		}
		return $changed;
	}

	/**
	 * Writes custom_hook with the sanitizer of the screen that owns the
	 * element type: hook elements save through GP's classic metabox
	 * (sanitize_text_field), block elements through its registered REST
	 * meta (sanitize_key). The blacklist was checked beforehand.
	 *
	 * @return array|null {old, new} when the value changed, else null.
	 */
	private static function write_custom_hook( int $post_id, string $type, string $value ) {
		$old   = (string) get_post_meta( $post_id, '_generate_custom_hook', true );
		$clean = 'block' === $type ? sanitize_key( $value ) : sanitize_text_field( $value );
		if ( '' === $clean ) {
			delete_post_meta( $post_id, '_generate_custom_hook' );
		} else {
			update_post_meta( $post_id, '_generate_custom_hook', wp_slash( $clean ) );
		}
		$new = (string) get_post_meta( $post_id, '_generate_custom_hook', true );
		return $old !== $new ? array( 'old' => $old, 'new' => $new ) : null;
	}

	/**
	 * Element metas that are not type-scoped: the block editor width pair
	 * (block elements only, enforced above) and the Polylang flag.
	 *
	 * NOTE ON THE LANGUAGE FLAG: despite GP Premium shipping a
	 * wpml-config.xml, there is no WPML integration in its PHP at all —
	 * this meta is read by its Polylang handling
	 * (elements/elements.php:127-140), and its metabox row only appears
	 * when pll_get_post_language() exists. Calling it a "WPML flag" was a
	 * factory-side mistake corrected on 2026-08-09.
	 */
	const GP_ELEMENT_EXTRA_FIELDS = array(
		'editor_width'      => array( '_generate_block_element_editor_width', 'int' ),
		'editor_width_unit' => array( '_generate_block_element_editor_width_unit', 'text' ),
		'ignore_languages'  => array( '_generate_element_ignore_languages', 'key' ),
	);

	/**
	 * Writes whichever of GP_ELEMENT_EXTRA_FIELDS are present in $input.
	 *
	 * ignore_languages arrives as a boolean but GP stores its own sentinel
	 * string 'true' (elements/class-metabox.php:1880-1890) and deletes the
	 * meta otherwise, so we translate rather than storing "1" — a value
	 * its reader (elements/elements.php:127-140) would not match.
	 *
	 * @return array|\WP_Error Map of field => {old, new} for changed fields.
	 */
	private static function write_extra_element_fields( int $post_id, $input ) {
		$values = array();
		foreach ( array_keys( self::GP_ELEMENT_EXTRA_FIELDS ) as $key ) {
			if ( ! isset( $input[ $key ] ) ) {
				continue;
			}
			$values[ $key ] = 'ignore_languages' === $key
				? ( ! empty( $input[ $key ] ) ? 'true' : '' )
				: $input[ $key ];
		}
		if ( ! $values ) {
			return array();
		}
		return Plugin::write_meta_fields( $post_id, self::GP_ELEMENT_EXTRA_FIELDS, $values );
	}

	/**
	 * GP Premium's own wp-admin UI refuses to consider a published,
	 * non-block element "live" without a Display Rules location (it shows
	 * an inline warning to that effect — see class-metabox.php's
	 * "elements-no-location-error"), and GeneratePress_Conditions::show_data()
	 * returns false (never shows) when _generate_element_display_conditions
	 * is empty. type "block" is exempt because block elements are placed by
	 * inserting a GP Element block, not by a location rule.
	 */
	const DEFAULT_DISPLAY_CONDITIONS = array(
		array( 'rule' => 'general:site', 'object' => '' ),
	);

	private static function needs_display_conditions( string $type ): bool {
		return 'block' !== $type;
	}

	public static function cb_get_gp_element( $input ) {
		$post = self::get_element_post_from_input( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$type = (string) get_post_meta( $post->ID, '_generate_element_type', true );

		return array(
			'id'                 => (int) $post->ID,
			'title'              => $post->post_title,
			'type'               => $type,
			'status'             => $post->post_status,
			'content'            => self::read_element_content( $post->ID, $type ),
			'display_conditions' => get_post_meta( $post->ID, '_generate_element_display_conditions', true ),
			'exclude_conditions' => get_post_meta( $post->ID, '_generate_element_exclude_conditions', true ),
			'user_conditions'    => get_post_meta( $post->ID, '_generate_element_user_conditions', true ),
			'hook_name'          => (string) get_post_meta( $post->ID, '_generate_hook', true ),
			'hook_priority'      => '' === get_post_meta( $post->ID, '_generate_hook_priority', true ) ? null : (int) get_post_meta( $post->ID, '_generate_hook_priority', true ),
			'block_type'         => (string) get_post_meta( $post->ID, '_generate_block_type', true ),
			'layout_settings'    => 'layout' === $type ? self::read_layout_settings( $post->ID ) : null,
			'block_settings'     => 'block' === $type ? self::read_block_settings( $post->ID, (string) get_post_meta( $post->ID, '_generate_block_type', true ) ) : null,
			'custom_hook'        => ( 'hook' === $type || 'block' === $type ) ? (string) get_post_meta( $post->ID, '_generate_custom_hook', true ) : null,
			'header_settings'    => 'header' === $type ? self::read_header_settings( $post->ID ) : null,
			'editor_width'       => '' === get_post_meta( $post->ID, '_generate_block_element_editor_width', true ) ? null : (int) get_post_meta( $post->ID, '_generate_block_element_editor_width', true ),
			'editor_width_unit'  => (string) get_post_meta( $post->ID, '_generate_block_element_editor_width_unit', true ),
			'ignore_languages'   => 'true' === (string) get_post_meta( $post->ID, '_generate_element_ignore_languages', true ),
			'internal_notes'     => (string) get_post_meta( $post->ID, '_generate_element_internal_notes', true ),
			'modified'           => $post->post_modified,
			'warnings'           => self::element_warnings( $post->ID, $type ),
		);
	}

	/**
	 * Flags a block element GP Premium will never render because it has
	 * no hook (class-block.php: `if ( ! $hook ) return;`). Elements created
	 * by this bridge before v1.5.0 could end up like that.
	 */
	private static function element_warnings( int $post_id, string $type ): array {
		$warnings = array();
		if ( 'block' !== $type ) {
			return $warnings;
		}
		$block_type = (string) get_post_meta( $post_id, '_generate_block_type', true );
		$hook       = (string) get_post_meta( $post_id, '_generate_hook', true );
		$location   = (string) get_post_meta( $post_id, '_generate_post_meta_location', true );
		$needs_hook = in_array( $block_type, Plugin::GP_BLOCK_TYPES_USING_HOOK, true )
			&& ( 'post-meta-template' !== $block_type || 'custom' === $location );
		if ( '' === $block_type ) {
			$warnings[] = __( 'No block_type set: GP Premium does not render this block element anywhere.', 'generatepress-mcp-ability' );
		} elseif ( $needs_hook && '' === $hook ) {
			$warnings[] = sprintf(
				/* translators: %s: block type */
				__( 'This %s block element has no hook_name, so GP Premium never renders it and its block_settings have no effect. Set hook_name (GP\'s editor default for a page-hero is generate_after_header).', 'generatepress-mcp-ability' ),
				$block_type
			);
		}
		return $warnings;
	}

	public static function cb_update_gp_element_status( $input ) {
		if ( true !== ( $input['confirm'] ?? false ) ) {
			return new \WP_Error( 'confirm_required', __( 'Pass confirm: true to publish or draft a GP Element. The change goes live on every page its display rules match.', 'generatepress-mcp-ability' ) );
		}
		$post = self::get_element_post_from_input( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$old            = $post->post_status;
		$requested      = (string) $input['status'];
		$result         = wp_update_post(
			wp_slash( array(
				'ID'          => $post->ID,
				'post_status' => $requested,
			) ),
			true
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$new = get_post_status( $post->ID );
		// wp_update_post() does not error when the acting user lacks
		// publish_post — WordPress core silently stores "pending" instead
		// of "publish" (see map_meta_cap()/_wp_translate_postdata()).
		// permission_gp_element_publish() should already catch this before
		// we get here, but detect and name it explicitly as a fallback so
		// a caller never sees an unexplained status mismatch.
		if ( 'publish' === $requested && 'publish' !== $new ) {
			return new \WP_Error(
				'status_not_applied',
				sprintf(
					/* translators: 1: requested status, 2: actual resulting status */
					__( 'Requested status "%1$s" but the element was saved as "%2$s" instead. The acting user likely lacks the publish_post capability for this element.', 'generatepress-mcp-ability' ),
					$requested,
					$new
				)
			);
		}

		// Publishing/unpublishing an element adds or removes it from the
		// pages it renders on — invalidate their cached CSS. See
		// Plugin::flush_gb_css_cache()'s docblock.
		Plugin::flush_gb_css_cache();

		return array(
			'element_id' => (int) $post->ID,
			'old'        => $old,
			'new'        => $new,
		);
	}

	public static function cb_delete_gp_element( $input ) {
		if ( true !== ( $input['confirm'] ?? false ) ) {
			return new \WP_Error( 'confirm_required', __( 'Pass confirm: true to delete a GP Element.', 'generatepress-mcp-ability' ) );
		}

		$post = self::get_element_post_from_input( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$old   = $post->post_status;
		$force = ! empty( $input['force'] );

		$result = $force ? wp_delete_post( $post->ID, true ) : wp_trash_post( $post->ID );
		if ( ! $result ) {
			return new \WP_Error( 'delete_failed', __( 'The element could not be deleted.', 'generatepress-mcp-ability' ) );
		}

		// Removing an element changes the pages it used to render on. See
		// Plugin::flush_gb_css_cache()'s docblock. (wp_trash_post fires
		// save_post, but GB's handler only touches the element's OWN id,
		// not its host pages — so we still need this.)
		Plugin::flush_gb_css_cache();

		return array(
			'element_id' => (int) $post->ID,
			'old'        => $old,
			'new'        => $force ? 'deleted' : 'trash',
		);
	}

	public static function cb_create_gp_element( $input ) {
		if ( ! post_type_exists( 'gp_elements' ) ) {
			return new \WP_Error(
				'elements_module_inactive',
				__( 'The GP Premium Elements module is not active. Activate it first (toggle-gp-module with module "elements").', 'generatepress-mcp-ability' )
			);
		}

		$type = (string) $input['type'];
		if ( 'hook' === $type && empty( $input['hook_name'] ) ) {
			return new \WP_Error( 'missing_hook_name', __( 'hook_name is required when type is "hook".', 'generatepress-mcp-ability' ) );
		}
		if ( 'block' === $type && 'hook' === ( $input['block_type'] ?? '' ) && empty( $input['hook_name'] ) ) {
			return new \WP_Error( 'missing_hook_name', __( 'hook_name is required for a block element with block_type "hook": GP Premium does not render a block element that has no hook.', 'generatepress-mcp-ability' ) );
		}

		$scope_check = self::validate_type_scoped_fields( $type, $input );
		if ( is_wp_error( $scope_check ) ) {
			return $scope_check;
		}

		$content = isset( $input['content'] ) ? (string) $input['content'] : '';
		$valid   = Plugin::validate_block_markup( $content );
		if ( is_wp_error( $valid ) ) {
			if ( ! empty( $input['dry_run'] ) ) {
				return array(
					'dry_run' => true,
					'valid'   => false,
					'reason'  => $valid->get_error_message(),
				);
			}
			return $valid;
		}

		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run' => true,
				'valid'   => true,
			);
		}

		// wp_insert_post()/update_post_meta() expect SLASHED data — see
		// write_element_content()'s note above.
		$post_id = wp_insert_post(
			wp_slash( array(
				'post_type'   => 'gp_elements',
				'post_title'  => isset( $input['title'] ) ? (string) $input['title'] : __( '(no title)', 'generatepress-mcp-ability' ),
				'post_status' => isset( $input['status'] ) ? (string) $input['status'] : 'draft',
			) ),
			true
		);
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		update_post_meta( $post_id, '_generate_element_type', $type );
		self::write_element_content( $post_id, $type, $content );
		if ( 'block' === $type && isset( $input['block_type'] ) ) {
			update_post_meta( $post_id, '_generate_block_type', sanitize_key( (string) $input['block_type'] ) );
		}
		if ( 'layout' === $type && isset( $input['layout_settings'] ) ) {
			self::write_layout_settings( $post_id, (array) $input['layout_settings'] );
		}
		if ( 'block' === $type && isset( $input['block_settings'] ) ) {
			self::write_block_settings( $post_id, (array) $input['block_settings'] );
		}
		if ( 'block' === $type ) {
			self::apply_block_type_defaults( $post_id, (string) ( $input['block_type'] ?? '' ), $input );
			if ( isset( $input['hook_name'] ) ) {
				update_post_meta( $post_id, '_generate_hook', wp_slash( (string) $input['hook_name'] ) );
			}
			if ( isset( $input['hook_priority'] ) ) {
				update_post_meta( $post_id, '_generate_hook_priority', (int) $input['hook_priority'] );
			}
		}
		if ( isset( $input['custom_hook'] ) ) {
			self::write_custom_hook( $post_id, $type, (string) $input['custom_hook'] );
		}
		if ( 'header' === $type && isset( $input['header_settings'] ) ) {
			$hero_written = self::write_header_settings( $post_id, (array) $input['header_settings'] );
			if ( is_wp_error( $hero_written ) ) {
				// Same rationale as create-page-header: a rejected field
				// must not leave a half-built element behind.
				wp_delete_post( $post_id, true );
				return $hero_written;
			}
		}
		$extra_written = self::write_extra_element_fields( $post_id, $input );
		if ( is_wp_error( $extra_written ) ) {
			wp_delete_post( $post_id, true );
			return $extra_written;
		}
		if ( 'hook' === $type ) {
			update_post_meta( $post_id, '_generate_hook', wp_slash( (string) $input['hook_name'] ) );
			update_post_meta( $post_id, '_generate_hook_priority', isset( $input['hook_priority'] ) ? (int) $input['hook_priority'] : 10 );
		}
		foreach ( array(
			'display_conditions' => '_generate_element_display_conditions',
			'exclude_conditions' => '_generate_element_exclude_conditions',
			'user_conditions'    => '_generate_element_user_conditions',
		) as $in_key => $meta_key ) {
			if ( isset( $input[ $in_key ] ) ) {
				update_post_meta( $post_id, $meta_key, wp_slash( (array) $input[ $in_key ] ) );
			}
		}
		if ( ! isset( $input['display_conditions'] ) && self::needs_display_conditions( $type ) ) {
			update_post_meta( $post_id, '_generate_element_display_conditions', self::DEFAULT_DISPLAY_CONDITIONS );
		}
		if ( isset( $input['internal_notes'] ) ) {
			update_post_meta( $post_id, '_generate_element_internal_notes', wp_slash( sanitize_textarea_field( (string) $input['internal_notes'] ) ) );
		}

		// A new element renders across pages GB has already cached; GP
		// Premium's own cache invalidation is nonce-gated and never runs
		// for an API write. See Plugin::flush_gb_css_cache()'s docblock.
		Plugin::flush_gb_css_cache();

		return self::cb_get_gp_element( array( 'id' => $post_id ) );
	}

	public static function cb_update_gp_element( $input ) {
		$post = self::get_element_post_from_input( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$type = (string) get_post_meta( $post->ID, '_generate_element_type', true );

		$scope_check = self::validate_type_scoped_fields( $type, $input, (int) $post->ID );
		if ( is_wp_error( $scope_check ) ) {
			return $scope_check;
		}

		if ( isset( $input['content'] ) ) {
			$valid = Plugin::validate_block_markup( (string) $input['content'] );
			if ( is_wp_error( $valid ) ) {
				if ( ! empty( $input['dry_run'] ) ) {
					return array(
						'dry_run' => true,
						'valid'   => false,
						'reason'  => $valid->get_error_message(),
					);
				}
				return $valid;
			}
		}

		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run' => true,
				'valid'   => true,
			);
		}

		$updated = array();

		// wp_update_post()/update_post_meta() expect SLASHED data — see
		// write_element_content()'s note above.
		if ( isset( $input['title'] ) ) {
			$old = $post->post_title;
			wp_update_post( wp_slash( array( 'ID' => $post->ID, 'post_title' => (string) $input['title'] ) ), true );
			$updated['title'] = array( 'old' => $old, 'new' => get_the_title( $post->ID ) );
		}
		if ( isset( $input['content'] ) ) {
			$old = self::read_element_content( $post->ID, $type );
			self::write_element_content( $post->ID, $type, (string) $input['content'] );
			$updated['content'] = array( 'old' => $old, 'new' => self::read_element_content( $post->ID, $type ) );
		}
		if ( isset( $input['hook_name'] ) ) {
			$old = get_post_meta( $post->ID, '_generate_hook', true );
			update_post_meta( $post->ID, '_generate_hook', wp_slash( (string) $input['hook_name'] ) );
			$updated['hook_name'] = array( 'old' => $old, 'new' => get_post_meta( $post->ID, '_generate_hook', true ) );
		}
		if ( isset( $input['hook_priority'] ) ) {
			$old = get_post_meta( $post->ID, '_generate_hook_priority', true );
			update_post_meta( $post->ID, '_generate_hook_priority', (int) $input['hook_priority'] );
			$updated['hook_priority'] = array( 'old' => $old, 'new' => get_post_meta( $post->ID, '_generate_hook_priority', true ) );
		}
		if ( isset( $input['block_type'] ) ) {
			$old = (string) get_post_meta( $post->ID, '_generate_block_type', true );
			update_post_meta( $post->ID, '_generate_block_type', sanitize_key( (string) $input['block_type'] ) );
			$new = (string) get_post_meta( $post->ID, '_generate_block_type', true );
			$updated['block_type'] = array( 'old' => $old, 'new' => $new );
			if ( $new !== $old ) {
				// GP's editor writes the new type's default hook on a block
				// type change; do the same. Fields this call sets itself
				// (hook_name etc., written above) are skipped by the helper.
				$updated = array_merge( $updated, self::apply_block_type_defaults( $post->ID, $new, $input ) );
			}
		}
		if ( isset( $input['layout_settings'] ) ) {
			$layout_changed = self::write_layout_settings( $post->ID, (array) $input['layout_settings'] );
			if ( $layout_changed ) {
				$updated['layout_settings'] = $layout_changed;
			}
		}
		if ( isset( $input['block_settings'] ) ) {
			$block_changed = self::write_block_settings( $post->ID, (array) $input['block_settings'] );
			if ( $block_changed ) {
				$updated['block_settings'] = $block_changed;
			}
		}
		if ( isset( $input['custom_hook'] ) ) {
			$hook_changed = self::write_custom_hook( $post->ID, $type, (string) $input['custom_hook'] );
			if ( $hook_changed ) {
				$updated['custom_hook'] = $hook_changed;
			}
		}
		if ( isset( $input['header_settings'] ) ) {
			$hero_changed = self::write_header_settings( $post->ID, (array) $input['header_settings'] );
			if ( is_wp_error( $hero_changed ) ) {
				return $hero_changed;
			}
			if ( $hero_changed ) {
				$updated['header_settings'] = $hero_changed;
			}
		}
		$extra_changed = self::write_extra_element_fields( $post->ID, $input );
		if ( is_wp_error( $extra_changed ) ) {
			return $extra_changed;
		}
		$updated = array_merge( $updated, $extra_changed );
		foreach ( array(
			'display_conditions' => '_generate_element_display_conditions',
			'exclude_conditions' => '_generate_element_exclude_conditions',
			'user_conditions'    => '_generate_element_user_conditions',
		) as $in_key => $meta_key ) {
			if ( isset( $input[ $in_key ] ) ) {
				$old = get_post_meta( $post->ID, $meta_key, true );
				update_post_meta( $post->ID, $meta_key, wp_slash( (array) $input[ $in_key ] ) );
				$updated[ $in_key ] = array( 'old' => $old, 'new' => get_post_meta( $post->ID, $meta_key, true ) );
			}
		}
		// Self-heal: an element saved before this fix (or created with no
		// rule) has no display_conditions meta at all and can never show,
		// regardless of status. If this call isn't already setting one,
		// give it the same "entire site" default create uses.
		if ( ! isset( $input['display_conditions'] ) && self::needs_display_conditions( $type )
			&& ! get_post_meta( $post->ID, '_generate_element_display_conditions', true ) ) {
			update_post_meta( $post->ID, '_generate_element_display_conditions', self::DEFAULT_DISPLAY_CONDITIONS );
			$updated['display_conditions'] = array( 'old' => array(), 'new' => self::DEFAULT_DISPLAY_CONDITIONS );
		}
		if ( isset( $input['internal_notes'] ) ) {
			$old   = get_post_meta( $post->ID, '_generate_element_internal_notes', true );
			$clean = sanitize_textarea_field( (string) $input['internal_notes'] );
			update_post_meta( $post->ID, '_generate_element_internal_notes', wp_slash( $clean ) );
			$updated['internal_notes'] = array( 'old' => $old, 'new' => get_post_meta( $post->ID, '_generate_element_internal_notes', true ) );
		}

		if ( empty( $updated ) ) {
			return new \WP_Error( 'no_fields', __( 'Provide at least one field to change.', 'generatepress-mcp-ability' ) );
		}

		// Editing an element changes the CSS of every page it renders on;
		// see Plugin::flush_gb_css_cache()'s docblock for why an API write
		// leaves those pages stale otherwise.
		Plugin::flush_gb_css_cache();

		return array(
			'element_id' => (int) $post->ID,
			'updated'    => $updated,
		);
	}

	public static function cb_list_disabled_elements( $input ) {
		$per_page = isset( $input['per_page'] ) ? (int) $input['per_page'] : 20;
		$page     = isset( $input['page'] ) ? (int) $input['page'] : 1;

		$meta_query = array( 'relation' => 'OR' );
		foreach ( Plugin::DISABLE_FIELDS as $meta_key ) {
			$meta_query[] = array(
				'key'   => $meta_key,
				'value' => 'true',
			);
		}

		$args = array(
			'post_type'      => 'any',
			'post_status'    => 'any',
			'posts_per_page' => min( 100, max( 1, $per_page ) ),
			'paged'          => max( 1, $page ),
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			'meta_query'     => $meta_query,
		);
		// Only posts the caller may edit. The verb asks for edit_posts, which
		// authors and contributors hold, and without a limit the listing gave
		// them every user's draft and private titles, which core's own
		// permission checks keep from them. Measured before this change.
		//
		// Not WP_Query's 'perm' => 'editable': combined with post_type 'any'
		// it also hid other users' drafts from administrators, and with
		// post_status 'any' it did not limit authors at all. Both measured.
		// An author clause in SQL keeps the totals and paging right and does
		// not leak how many posts were left out.
		if ( ! current_user_can( 'edit_others_posts' ) || ! current_user_can( 'edit_others_pages' ) ) {
			$args['author'] = get_current_user_id();
		}
		$query = new \WP_Query( $args );

		$posts = array();
		foreach ( $query->posts as $post ) {
			$disabled = array();
			foreach ( Plugin::DISABLE_FIELDS as $field => $meta_key ) {
				if ( 'true' === get_post_meta( $post->ID, $meta_key, true ) ) {
					$disabled[] = $field;
				}
			}
			$posts[] = array(
				'id'        => (int) $post->ID,
				'title'     => $post->post_title,
				'post_type' => $post->post_type,
				'disabled'  => $disabled,
			);
		}

		return array(
			'total' => (int) $query->found_posts,
			'posts' => $posts,
		);
	}


}
