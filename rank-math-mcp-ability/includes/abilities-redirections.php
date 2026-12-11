<?php
/**
 * Redirections module abilities.
 *
 * Talks to the rank_math_redirections table directly (with existence
 * checks) so the verbs work independent of module class autoloading;
 * the cache table is cleared on every write to avoid stale redirects.
 *
 * @package RankMathMCPAbility
 */

namespace RankMathMCPAbility;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Redirections {

	const HEADER_CODES = array( 301, 302, 307, 410, 451 );
	const COMPARISONS  = array( 'exact', 'contains', 'start', 'end', 'regex' );

	public static function register(): void {

		wp_register_ability(
			'rank-math-mcp/list-redirections',
			array(
				'label'               => __( 'List redirections', 'rank-math-mcp-ability' ),
				'description'         => __( 'Lists Rank Math redirections with sources, target URL, header code, status and hit count. Filter by status, or search: a search matches either a source pattern or the target URL. Overlaps with the native rank-math/get-redirections ability added in Rank Math 1.0.278, which is read-only and whose "all" status still excludes trashed rows; this verb reaches the trashed status as well, and the bridge adds the create, update, delete and bulk verbs that have no native counterpart. Requires the redirections module (returns module_inactive otherwise).', 'rank-math-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => array( 'object', 'null' ),
					'properties'           => array(
						'status'   => array(
							'type'        => 'string',
							'enum'        => array( 'active', 'inactive', 'trashed', 'any' ),
							'default'     => 'any',
							'description' => 'Filter by status. Default "any".',
						),
						'search'   => array(
							'type'        => 'string',
							'description' => 'Substring to look for in the target URL.',
						),
						'per_page' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => 100,
							'default'     => 20,
							'description' => 'Maximum rows. Default 20.',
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
					'description' => 'Object with "total" and "redirections".',
				),
				'execute_callback'    => array( __CLASS__, 'cb_list' ),
				'permission_callback' => array( Plugin::class, 'permission_redirections' ),
				'meta'                => Plugin::meta( true, false, true ),
			)
		);

		wp_register_ability(
			'rank-math-mcp/get-redirection',
			array(
				'label'               => __( 'Get a redirection', 'rank-math-mcp-ability' ),
				'description'         => __( 'Returns one Rank Math redirection by id, including all source patterns.', 'rank-math-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'id' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => 'Redirection id.',
						),
					),
					'required'             => array( 'id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => 'The redirection row.',
				),
				'execute_callback'    => array( __CLASS__, 'cb_get' ),
				'permission_callback' => array( Plugin::class, 'permission_redirections' ),
				'meta'                => Plugin::meta( true, false, true ),
			)
		);

		wp_register_ability(
			'rank-math-mcp/create-redirection',
			array(
				'label'               => __( 'Create a redirection', 'rank-math-mcp-ability' ),
				'description'         => __( 'Creates a Rank Math redirection from one source pattern to a target URL, through Rank Math\'s own save path (the same one its Redirections screen uses). comparison: exact, contains, start, end or regex (default exact). header_code: 301, 302, 307, 410 or 451 (default 301; 410/451 need no target URL). Rank Math normalizes the source the way its screen does: the leading slash and the site domain are dropped, so "/old-page/" is stored as "old-page/"; a relative url_to becomes an absolute URL on this site. An invalid regex and a redirection that would loop to its own source are refused. If a redirection with exactly the same source already exists, Rank Math updates that one instead of adding a duplicate; the response then has created: false, the existing id and its old row. A TranslatePress-style language prefix (e.g. /en/old-page/) is a different source and needs its own redirection.', 'rank-math-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'source'      => array(
							'type'        => 'string',
							'minLength'   => 1,
							'description' => 'Source pattern, e.g. "/eski-sayfa" (without the domain).',
						),
						'comparison'  => array(
							'type'        => 'string',
							'enum'        => self::COMPARISONS,
							'default'     => 'exact',
							'description' => 'How the source is matched. Default "exact".',
						),
						'url_to'      => array(
							'type'        => 'string',
							'description' => 'Target URL. Required unless header_code is 410 or 451.',
						),
						'header_code' => array(
							'type'        => 'integer',
							'enum'        => self::HEADER_CODES,
							'default'     => 301,
							'description' => 'HTTP status code. Default 301.',
						),
						'status'      => array(
							'type'        => 'string',
							'enum'        => array( 'active', 'inactive' ),
							'default'     => 'active',
							'description' => 'Initial status. Default "active".',
						),
						'ignore_case' => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => 'Match the source case-insensitively (Rank Math\'s "Ignore case" flag).',
						),
					),
					'required'             => array( 'source' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => 'The created redirection row.',
				),
				'execute_callback'    => array( __CLASS__, 'cb_create' ),
				'permission_callback' => array( Plugin::class, 'permission_redirections' ),
				'meta'                => Plugin::meta( false, false, false ),
			)
		);

		wp_register_ability(
			'rank-math-mcp/update-redirection',
			array(
				'label'               => __( 'Update a redirection', 'rank-math-mcp-ability' ),
				'description'         => __( 'Updates one Rank Math redirection. Provide only the fields to change: source, comparison, ignore_case, url_to, header_code and/or status (active, inactive or trashed). Saved through Rank Math\'s own save path, so the source is normalized the way its screen does it, an invalid regex or a self-loop is refused, and the redirection\'s lookup cache is purged. source/comparison/ignore_case change the first source only; any further sources a redirection has (Rank Math\'s screen allows several) are kept. Returns {old,new} rows read back after the write.', 'rank-math-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'id'          => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => 'Redirection id.',
						),
						'source'      => array( 'type' => 'string', 'minLength' => 1 ),
						'comparison'  => array(
							'type' => 'string',
							'enum' => self::COMPARISONS,
						),
						'url_to'      => array( 'type' => 'string' ),
						'header_code' => array(
							'type' => 'integer',
							'enum' => self::HEADER_CODES,
						),
						'status'      => array(
							'type' => 'string',
							'enum' => array( 'active', 'inactive', 'trashed' ),
						),
						'ignore_case' => array(
							'type'        => 'boolean',
							'description' => 'Rank Math\'s "Ignore case" flag for the source being changed.',
						),
					),
					'required'             => array( 'id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => 'Object with "old" and "new" redirection rows.',
				),
				'execute_callback'    => array( __CLASS__, 'cb_update' ),
				'permission_callback' => array( Plugin::class, 'permission_redirections' ),
				'meta'                => Plugin::meta( false, false, true ),
			)
		);

		wp_register_ability(
			'rank-math-mcp/bulk-update-redirection-status',
			array(
				'label'               => __( 'Bulk update redirection status', 'rank-math-mcp-ability' ),
				'description'         => __( 'Sets the status (active, inactive or trashed) of many redirections at once, filtered by their current status. ALWAYS run with dry_run: true first to see how many rows match. The real run requires confirm: true.', 'rank-math-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'from_status' => array(
							'type'        => 'string',
							'enum'        => array( 'active', 'inactive', 'trashed' ),
							'description' => 'Only redirections currently in this status are affected.',
						),
						'to_status'   => array(
							'type'        => 'string',
							'enum'        => array( 'active', 'inactive', 'trashed' ),
							'description' => 'New status to set.',
						),
						'limit'       => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => 200,
							'default'     => 50,
							'description' => 'Maximum rows to affect. Default 50.',
						),
						'dry_run'     => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => 'true = report matches only, change nothing.',
						),
						'confirm'     => array(
							'type'        => 'boolean',
							'description' => 'Must be true for a real (non-dry_run) run.',
						),
					),
					'required'             => array( 'from_status', 'to_status' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => 'Object with "dry_run", "matched", "changed" and "ids".',
				),
				'execute_callback'    => array( __CLASS__, 'cb_bulk_update_status' ),
				'permission_callback' => array( Plugin::class, 'permission_redirections' ),
				'meta'                => Plugin::meta( false, true, true ),
			)
		);

		wp_register_ability(
			'rank-math-mcp/get-redirection-stats',
			array(
				'label'               => __( 'Get redirection statistics', 'rank-math-mcp-ability' ),
				'description'         => __( 'Returns redirection counts by status and the top redirections by hit count. Useful for spotting the most-used redirects or how many are inactive/trashed. The native rank-math/get-redirections ability also returns counts, but by status and by type only; the hit ranking here has no native counterpart.', 'rank-math-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'output_schema'       => array(
					'type'        => 'object',
					'description' => 'Object with "by_status" (counts) and "top_hits" (array of {id, url_to, hits}).',
				),
				'execute_callback'    => array( __CLASS__, 'cb_get_stats' ),
				'permission_callback' => array( Plugin::class, 'permission_redirections' ),
				'meta'                => Plugin::meta( true, false, true ),
			)
		);

		wp_register_ability(
			'rank-math-mcp/delete-redirection',
			array(
				'label'               => __( 'Delete a redirection', 'rank-math-mcp-ability' ),
				'description'         => __( 'Deletes one Rank Math redirection. Requires confirm: true. By default the row is moved to "trashed" status; set force: true to remove it permanently.', 'rank-math-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'id'      => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => 'Redirection id.',
						),
						'confirm' => array(
							'type'        => 'boolean',
							'description' => 'Must be true to proceed.',
						),
						'force'   => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => 'true = delete permanently, false (default) = move to trash.',
						),
					),
					'required'             => array( 'id', 'confirm' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => 'Object with "id", "old" (previous status) and "new" ("trashed" or "deleted").',
				),
				'execute_callback'    => array( __CLASS__, 'cb_delete' ),
				'permission_callback' => array( Plugin::class, 'permission_redirections' ),
				'meta'                => Plugin::meta( false, true, true ),
			)
		);
	}

	// ---------------------------------------------------------------------
	// Helpers
	// ---------------------------------------------------------------------

	private static function table() {
		return Plugin::table_or_null( 'rank_math_redirections' );
	}

	private static function format_row( $row ): array {
		$sources = maybe_unserialize( $row->sources );
		return array(
			'id'            => (int) $row->id,
			'sources'       => is_array( $sources ) ? array_values( $sources ) : array(),
			'url_to'        => $row->url_to,
			'header_code'   => (int) $row->header_code,
			'status'        => $row->status,
			'hits'          => (int) $row->hits,
			'created'       => $row->created,
			'updated'       => $row->updated,
			'last_accessed' => $row->last_accessed ?? null,
		);
	}

	private static function fetch_row( string $table, int $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) );
	}

	/**
	 * True when Rank Math's own redirection model is loadable. Writes go
	 * through it (Redirection::from() + save(), DB::change_status(),
	 * DB::delete()) so they get the same source normalization, regex and
	 * loop checks, duplicate-source merge, cache maintenance and actions
	 * as Rank Math's Redirections screen. Before v2.3.0 this bridge wrote
	 * the table directly and skipped all of that (measured 2026-12-10:
	 * "/x/" stored as "/x/" instead of "x/", invalid regex stored active,
	 * self-loops stored active, duplicate sources stored twice, relative
	 * targets left relative).
	 */
	private static function rm_api_available(): bool {
		return class_exists( 'RankMath\\Redirections\\Redirection' )
			&& class_exists( 'RankMath\\Redirections\\DB' )
			&& class_exists( 'RankMath\\Redirections\\Cache' );
	}

	private static function rm_api_missing_error(): \WP_Error {
		return new \WP_Error( 'redirections_api_missing', __( 'Rank Math\'s redirection classes are not loaded, so the bridge cannot save through Rank Math\'s own path. Nothing was written.', 'rank-math-mcp-ability' ) );
	}

	/**
	 * Saves through Rank Math's model. Returns the saved id, or a WP_Error
	 * naming why Rank Math refused (no valid source left after its
	 * sanitization, or a self-loop).
	 *
	 * @param array $data id (optional), sources, url_to, header_code, status.
	 */
	private static function rm_save( array $data ) {
		$redirection = \RankMath\Redirections\Redirection::from( $data );
		if ( ! $redirection->has_sources() ) {
			return new \WP_Error( 'invalid_source', __( 'Rank Math rejected the source: it is empty after Rank Math\'s own clean-up, or it is not a valid regular expression (comparison "regex"). Nothing was written.', 'rank-math-mcp-ability' ) );
		}
		if ( '' !== (string) ( $redirection->url_to ?? '' ) && $redirection->is_infinite_loop() ) {
			return new \WP_Error( 'infinite_loop', __( 'The target URL is the source itself, so the redirection would loop forever. Rank Math\'s own screen refuses this too. Nothing was written.', 'rank-math-mcp-ability' ) );
		}
		$id = $redirection->save();
		if ( ! $id ) {
			return new \WP_Error( 'save_failed', __( 'Rank Math did not save the redirection.', 'rank-math-mcp-ability' ) );
		}
		// The same action Rank Math's REST save fires after a successful save.
		do_action( 'rank_math/redirection/saved', $redirection, $data );
		return (int) $id;
	}

	// ---------------------------------------------------------------------
	// Callbacks
	// ---------------------------------------------------------------------

	public static function cb_list( $input ) {
		$table = self::table();
		if ( ! $table ) {
			return Plugin::module_inactive_error( 'redirections' );
		}
		global $wpdb;

		$status   = isset( $input['status'] ) ? (string) $input['status'] : 'any';
		$search   = isset( $input['search'] ) ? (string) $input['search'] : '';
		$per_page = isset( $input['per_page'] ) ? min( 100, max( 1, (int) $input['per_page'] ) ) : 20;
		$page     = isset( $input['page'] ) ? max( 1, (int) $input['page'] ) : 1;

		$where  = array();
		$params = array();
		if ( 'any' !== $status ) {
			$where[]  = 'status = %s';
			$params[] = $status;
		}
		if ( '' !== $search ) {
			// Match Rank Math's own DB layer (Redirections\DB::get_redirections):
			// a search hits either a source pattern or the target URL. Sources are
			// stored serialized, so the LIKE runs against the raw column, which is
			// what the plugin itself does.
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '( sources LIKE %s OR url_to LIKE %s )';
			$params[] = $like;
			$params[] = $like;
		}
		$where_sql = $where ? 'WHERE ' . implode( ' AND ', $where ) : '';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$total = (int) $wpdb->get_var( $params ? $wpdb->prepare( "SELECT COUNT(*) FROM {$table} {$where_sql}", $params ) : "SELECT COUNT(*) FROM {$table}" );

		$offset   = ( $page - 1 ) * $per_page;
		$params2  = array_merge( $params, array( $per_page, $offset ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} {$where_sql} ORDER BY id DESC LIMIT %d OFFSET %d", $params2 ) );

		return array(
			'total'        => $total,
			'redirections' => array_map( array( __CLASS__, 'format_row' ), (array) $rows ),
		);
	}

	public static function cb_get( $input ) {
		$table = self::table();
		if ( ! $table ) {
			return Plugin::module_inactive_error( 'redirections' );
		}
		$row = self::fetch_row( $table, (int) $input['id'] );
		if ( ! $row ) {
			return new \WP_Error( 'redirection_not_found', __( 'No redirection exists with the given id.', 'rank-math-mcp-ability' ) );
		}
		return self::format_row( $row );
	}

	public static function cb_create( $input ) {
		$table = self::table();
		if ( ! $table ) {
			return Plugin::module_inactive_error( 'redirections' );
		}
		if ( ! self::rm_api_available() ) {
			return self::rm_api_missing_error();
		}

		$header_code = isset( $input['header_code'] ) ? (int) $input['header_code'] : 301;
		$url_to      = isset( $input['url_to'] ) ? (string) $input['url_to'] : '';
		if ( '' === trim( $url_to ) && ! in_array( $header_code, array( 410, 451 ), true ) ) {
			return new \WP_Error( 'missing_url_to', __( 'url_to is required unless header_code is 410 or 451.', 'rank-math-mcp-ability' ) );
		}

		$sources = array(
			array(
				'pattern'    => (string) $input['source'],
				'comparison' => isset( $input['comparison'] ) ? (string) $input['comparison'] : 'exact',
				'ignore'     => ! empty( $input['ignore_case'] ) ? 'case' : '',
			),
		);

		// Rank Math merges a new redirection into an existing one with the
		// same (normalized) sources; find out beforehand so the response
		// can say so instead of looking like a fresh row.
		$probe       = \RankMath\Redirections\Redirection::from( array( 'sources' => $sources ) );
		$existing_id = 0;
		$old         = null;
		if ( $probe->has_sources() ) {
			$match = \RankMath\Redirections\DB::match_redirections_source( maybe_serialize( $probe->sources ) );
			if ( ! empty( $match[0]['id'] ) ) {
				$existing_id = (int) $match[0]['id'];
				$old         = self::format_row( self::fetch_row( $table, $existing_id ) );
			}
		}

		$id = self::rm_save(
			array(
				'sources'     => $sources,
				'url_to'      => in_array( $header_code, array( 410, 451 ), true ) ? '' : $url_to,
				'header_code' => $header_code,
				'status'      => isset( $input['status'] ) ? (string) $input['status'] : 'active',
			)
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		$row = self::format_row( self::fetch_row( $table, $id ) );
		if ( $existing_id ) {
			return array_merge(
				$row,
				array(
					'created'            => false,
					'merged_into'        => $existing_id,
					'old'                => $old,
					'note'               => __( 'A redirection with the same source already existed; Rank Math updated it instead of adding a duplicate.', 'rank-math-mcp-ability' ),
				)
			);
		}
		return array_merge( $row, array( 'created' => true ) );
	}

	public static function cb_update( $input ) {
		$table = self::table();
		if ( ! $table ) {
			return Plugin::module_inactive_error( 'redirections' );
		}
		if ( ! self::rm_api_available() ) {
			return self::rm_api_missing_error();
		}

		$id  = (int) $input['id'];
		$row = self::fetch_row( $table, $id );
		if ( ! $row ) {
			return new \WP_Error( 'redirection_not_found', __( 'No redirection exists with the given id.', 'rank-math-mcp-ability' ) );
		}
		$old = self::format_row( $row );

		// Rank Math's save replaces the whole row, so start from what is
		// stored and change only what the caller sent.
		$sources = $old['sources'];
		if ( isset( $input['source'] ) || isset( $input['comparison'] ) || isset( $input['ignore_case'] ) ) {
			$first      = $sources[0] ?? array( 'pattern' => '', 'comparison' => 'exact', 'ignore' => '' );
			$sources[0] = array(
				'pattern'    => isset( $input['source'] ) ? (string) $input['source'] : (string) ( $first['pattern'] ?? '' ),
				'comparison' => isset( $input['comparison'] ) ? (string) $input['comparison'] : (string) ( $first['comparison'] ?? 'exact' ),
				'ignore'     => isset( $input['ignore_case'] ) ? ( $input['ignore_case'] ? 'case' : '' ) : (string) ( $first['ignore'] ?? '' ),
			);
		}
		$header_code = isset( $input['header_code'] ) ? (int) $input['header_code'] : (int) $old['header_code'];

		$saved = self::rm_save(
			array(
				'id'          => $id,
				'sources'     => $sources,
				'url_to'      => isset( $input['url_to'] ) ? (string) $input['url_to'] : (string) $old['url_to'],
				'header_code' => $header_code,
				'status'      => isset( $input['status'] ) ? (string) $input['status'] : (string) $old['status'],
			)
		);
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return array(
			'old' => $old,
			'new' => self::format_row( self::fetch_row( $table, $id ) ),
		);
	}

	public static function cb_bulk_update_status( $input ) {
		$dry_run = ! empty( $input['dry_run'] );
		if ( ! $dry_run && true !== ( $input['confirm'] ?? false ) ) {
			return new \WP_Error( 'confirm_required', __( 'Pass confirm: true for a real run, or use dry_run: true to preview.', 'rank-math-mcp-ability' ) );
		}

		$table = self::table();
		if ( ! $table ) {
			return Plugin::module_inactive_error( 'redirections' );
		}
		global $wpdb;

		$from  = (string) $input['from_status'];
		$to    = (string) $input['to_status'];
		$limit = isset( $input['limit'] ) ? min( 200, max( 1, (int) $input['limit'] ) ) : 50;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE status = %s ORDER BY id ASC LIMIT %d", $from, $limit ) );
		$ids = array_map( 'intval', $ids );

		if ( ! $dry_run && ! empty( $ids ) ) {
			if ( ! self::rm_api_available() ) {
				return self::rm_api_missing_error();
			}
			// Rank Math's own bulk action (modules/redirections/class-admin.php
			// perform_action()); its lookup cache is purged with Rank Math's
			// own Cache::purge() so a deactivated source stops matching at once.
			\RankMath\Redirections\DB::change_status( $ids, $to );
			\RankMath\Redirections\Cache::purge( $ids );
		}

		return array(
			'dry_run' => $dry_run,
			'matched' => count( $ids ),
			'changed' => $dry_run ? 0 : count( $ids ),
			'ids'     => $ids,
		);
	}

	public static function cb_get_stats() {
		$table = self::table();
		if ( ! $table ) {
			return Plugin::module_inactive_error( 'redirections' );
		}
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$counts = $wpdb->get_results( "SELECT status, COUNT(*) as c FROM {$table} GROUP BY status" );
		$by_status = array(
			'active'   => 0,
			'inactive' => 0,
			'trashed'  => 0,
		);
		foreach ( (array) $counts as $row ) {
			$by_status[ $row->status ] = (int) $row->c;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$top = $wpdb->get_results( "SELECT id, url_to, hits FROM {$table} WHERE status != 'trashed' ORDER BY hits DESC LIMIT 10" );

		return array(
			'by_status' => $by_status,
			'top_hits'  => array_map(
				static function ( $row ) {
					return array(
						'id'     => (int) $row->id,
						'url_to' => $row->url_to,
						'hits'   => (int) $row->hits,
					);
				},
				(array) $top
			),
		);
	}

	public static function cb_delete( $input ) {
		if ( true !== ( $input['confirm'] ?? false ) ) {
			return new \WP_Error( 'confirm_required', __( 'Pass confirm: true to delete a redirection.', 'rank-math-mcp-ability' ) );
		}

		$table = self::table();
		if ( ! $table ) {
			return Plugin::module_inactive_error( 'redirections' );
		}
		global $wpdb;

		$id  = (int) $input['id'];
		$row = self::fetch_row( $table, $id );
		if ( ! $row ) {
			return new \WP_Error( 'redirection_not_found', __( 'No redirection exists with the given id.', 'rank-math-mcp-ability' ) );
		}

		if ( ! self::rm_api_available() ) {
			return self::rm_api_missing_error();
		}
		$force = ! empty( $input['force'] );
		if ( $force ) {
			// Rank Math's delete: purges the cache and fires
			// rank_math/redirection/deleted.
			\RankMath\Redirections\DB::delete( array( $id ) );
		} else {
			// Rank Math's "trash" bulk action.
			\RankMath\Redirections\DB::change_status( array( $id ), 'trashed' );
			\RankMath\Redirections\Cache::purge( array( $id ) );
		}

		return array(
			'id'  => $id,
			'old' => $row->status,
			'new' => $force ? 'deleted' : 'trashed',
		);
	}
}
