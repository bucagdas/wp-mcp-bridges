<?php
/**
 * Diagnostics: snippet errors, WPCode's error log files, shortcode usage.
 */

namespace WPCodeMCPAbility;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Diagnostics {

	/** Bytes read from the end of a log file at most. */
	const LOG_READ_LIMIT = 524288;

	public static function register(): void {
		wp_register_ability(
			'wpcode-mcp/list-snippet-errors',
			array(
				'label'               => __( 'List WPCode snippet errors', 'wpcode-mcp-ability' ),
				'description'         => __( 'Snippets WPCode recorded an error for (the red error notice in the snippet list), with the message, time, page URL and line, and whether WPCode deactivated the snippet automatically because of it. Paginated. Use clear-snippet-errors after fixing a snippet.', 'wpcode-mcp-ability' ),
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
				'execute_callback'    => array( __CLASS__, 'list_snippet_errors' ),
				'permission_callback' => array( Plugin::class, 'permission_read' ),
				'meta'                => Plugin::meta( true, false, true ),
			)
		);

		wp_register_ability(
			'wpcode-mcp/clear-snippet-errors',
			array(
				'label'               => __( 'Clear WPCode snippet errors', 'wpcode-mcp-ability' ),
				'description'         => __( 'Removes the recorded last error of the given snippets (or of every snippet with all=true) with WPCode_Snippet::reset_last_error(), which also refreshes WPCode\'s error count. Does not change the snippets or their status. Returns {old, new} per snippet.', 'wpcode-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'ids' => array(
							'type'     => 'array',
							'items'    => array( 'type' => 'integer' ),
							'maxItems' => 100,
						),
						'all' => array(
							'type'    => 'boolean',
							'default' => false,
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
				'execute_callback'    => array( __CLASS__, 'clear_snippet_errors' ),
				'permission_callback' => array( Plugin::class, 'permission_read' ),
				'meta'                => Plugin::meta( false, false, true ),
			)
		);

		wp_register_ability(
			'wpcode-mcp/list-error-logs',
			array(
				'label'               => __( 'List WPCode error log files', 'wpcode-mcp-ability' ),
				'description'         => __( 'WPCode\'s error log files (written when WPCode > Settings > Errors > error logging is on), with size and modification time. Read one with read-error-log.', 'wpcode-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'output_schema'       => array(
					'type'                 => 'object',
					'additionalProperties' => true,
					'properties'           => array(
						'items' => array( 'type' => 'array' ),
					),
				),
				'execute_callback'    => array( __CLASS__, 'list_error_logs' ),
				'permission_callback' => array( Plugin::class, 'permission_admin' ),
				'meta'                => Plugin::meta( true, false, true ),
			)
		);

		wp_register_ability(
			'wpcode-mcp/read-error-log',
			array(
				'label'               => __( 'Read a WPCode error log', 'wpcode-mcp-ability' ),
				'description'         => __( 'The last lines of one WPCode error log file (filename from list-error-logs). lines: how many lines from the end (default 200, at most 2000); at most the last 512 KB are read.', 'wpcode-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'filename' ),
					'properties'           => array(
						'filename' => array( 'type' => 'string' ),
						'lines'    => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 2000,
							'default' => 200,
						),
					),
				),
				'output_schema'       => array(
					'type'                 => 'object',
					'additionalProperties' => true,
					'properties'           => array(
						'lines' => array( 'type' => 'array' ),
					),
				),
				'execute_callback'    => array( __CLASS__, 'read_error_log' ),
				'permission_callback' => array( Plugin::class, 'permission_admin' ),
				'meta'                => Plugin::meta( true, false, true ),
			)
		);

		wp_register_ability(
			'wpcode-mcp/delete-error-log',
			array(
				'label'               => __( 'Delete a WPCode error log', 'wpcode-mcp-ability' ),
				'description'         => __( 'Deletes one WPCode error log file with WPCode\'s own WPCode_File_Logger::delete_log(), as the delete link on WPCode > Tools > Logs does. Cannot be undone: needs confirm=true.', 'wpcode-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'filename' ),
					'properties'           => array(
						'filename' => array( 'type' => 'string' ),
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
						'deleted' => array( 'type' => 'boolean' ),
					),
				),
				'execute_callback'    => array( __CLASS__, 'delete_error_log' ),
				'permission_callback' => array( Plugin::class, 'permission_admin' ),
				'meta'                => Plugin::meta( false, true, true ),
			)
		);

		wp_register_ability(
			'wpcode-mcp/find-snippet-usage',
			array(
				'label'               => __( 'Find where a WPCode snippet is used', 'wpcode-mcp-ability' ),
				'description'         => __( 'Posts, pages, block templates and other snippets whose content uses the snippet\'s shortcode ([wpcode id="..."] or its custom shortcode), found the way the snippet editor\'s "Shortcode locations" list finds them. Useful before trashing or changing a shortcode snippet. Paginated (100 candidates per page).', 'wpcode-mcp-ability' ),
				'category'            => Plugin::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'id' ),
					'properties'           => array(
						'id'   => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'page' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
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
				'execute_callback'    => array( __CLASS__, 'find_snippet_usage' ),
				'permission_callback' => array( Plugin::class, 'permission_snippet' ),
				'meta'                => Plugin::meta( true, false, true ),
			)
		);
	}

	// ---------------------------------------------------------------------

	public static function list_snippet_errors( $input = null ): array {
		list( $page, $per ) = Plugin::pagination( is_array( $input ) ? $input : array() );
		// The query WPCode_Error::gather_errors() runs.
		$query = new \WP_Query(
			array(
				'post_type'      => 'wpcode',
				'post_status'    => 'any',
				'posts_per_page' => $per,
				'paged'          => $page,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => '_wpcode_last_error',
						'compare' => 'EXISTS',
					),
				),
			)
		);
		$items = array();
		foreach ( $query->posts as $post ) {
			$snippet = new \WPCode_Snippet( $post );
			$error   = $snippet->get_last_error();
			$items[] = array(
				'id'               => (int) $post->ID,
				'title'            => (string) $snippet->get_title(),
				'code_type'        => (string) $snippet->get_code_type(),
				'status'           => Plugin::status_name( $post->post_status ),
				'error'            => $error ? Plugin::error_view( $error ) : null,
				'auto_deactivated' => '' !== (string) get_post_meta( $post->ID, '_wpcode_recently_deactivated', true ),
			);
		}
		return array(
			'snippets_with_errors' => (int) $query->found_posts,
			'wpcode_error_count'   => (int) wpcode()->error->get_error_count(),
			'page'                 => $page,
			'per_page'             => $per,
			'items'                => $items,
		);
	}

	public static function clear_snippet_errors( $input ) {
		$input = is_array( $input ) ? $input : array();
		$ids   = array_values( array_unique( array_filter( array_map( 'absint', (array) ( $input['ids'] ?? array() ) ) ) ) );
		if ( ! $ids && empty( $input['all'] ) ) {
			return new \WP_Error( 'missing_ids', __( 'Provide "ids" (snippet ids from list-snippet-errors) or all=true.', 'wpcode-mcp-ability' ), array( 'status' => 400 ) );
		}
		if ( ! $ids ) {
			$ids = get_posts(
				array(
					'post_type'      => 'wpcode',
					'post_status'    => 'any',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
						array(
							'key'     => '_wpcode_last_error',
							'compare' => 'EXISTS',
						),
					),
				)
			);
		}
		$items = array();
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post || 'wpcode' !== $post->post_type ) {
				$items[] = array(
					'id'      => $id,
					'cleared' => false,
					'reason'  => 'snippet_not_found',
				);
				continue;
			}
			$snippet = new \WPCode_Snippet( $post );
			if ( ! \WPCode_Snippet_Input::can_edit( (string) $snippet->get_code_type(), $id ) ) {
				$items[] = array(
					'id'      => $id,
					'cleared' => false,
					'reason'  => 'forbidden',
				);
				continue;
			}
			$old = $snippet->get_last_error();
			if ( $old ) {
				$snippet->reset_last_error();
			}
			$new     = ( new \WPCode_Snippet( $id ) )->get_last_error();
			$items[] = array(
				'id'      => $id,
				'cleared' => (bool) $old && ! $new,
				'old'     => $old ? Plugin::error_view( $old ) : null,
				'new'     => $new ? Plugin::error_view( $new ) : null,
			);
		}
		return array(
			'items'              => $items,
			'wpcode_error_count' => (int) wpcode()->error->get_error_count(),
		);
	}

	/** Log files WPCode knows about, keyed by file name. */
	private static function logs(): array {
		$out = array();
		foreach ( (array) wpcode()->logger->get_logs() as $log ) {
			if ( ! empty( $log['filename'] ) && ! empty( $log['path'] ) ) {
				$out[ (string) $log['filename'] ] = $log;
			}
		}
		return $out;
	}

	public static function list_error_logs(): array {
		$items = array();
		foreach ( self::logs() as $name => $log ) {
			$items[] = array(
				'filename'     => $name,
				'size'         => (int) $log['size'],
				'modified_gmt' => gmdate( 'c', (int) @filemtime( $log['path'] ) ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			);
		}
		return array(
			'error_logging' => (bool) wpcode()->settings->get_option( 'error_logging' ),
			'items'         => $items,
		);
	}

	/** @return array|\WP_Error */
	private static function find_log( $input ) {
		$name = is_array( $input ) ? basename( (string) ( $input['filename'] ?? '' ) ) : '';
		$logs = self::logs();
		if ( '' === $name || ! isset( $logs[ $name ] ) ) {
			return new \WP_Error(
				'log_not_found',
				sprintf(
					/* translators: %s: comma-separated file names */
					__( 'No WPCode log file has this name. Files: %s.', 'wpcode-mcp-ability' ),
					$logs ? implode( ', ', array_keys( $logs ) ) : __( 'none', 'wpcode-mcp-ability' )
				),
				array( 'status' => 404 )
			);
		}
		return $logs[ $name ];
	}

	public static function read_error_log( $input ) {
		$log = self::find_log( $input );
		if ( is_wp_error( $log ) ) {
			return $log;
		}
		$want = max( 1, min( 2000, (int) ( $input['lines'] ?? 200 ) ) );
		$size = (int) filesize( $log['path'] );
		$from = max( 0, $size - self::LOG_READ_LIMIT );
		$fh   = fopen( $log['path'], 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $fh ) {
			return new \WP_Error( 'log_unreadable', __( 'The log file could not be opened.', 'wpcode-mcp-ability' ), array( 'status' => 500 ) );
		}
		fseek( $fh, $from );
		$text = (string) stream_get_contents( $fh );
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$lines = preg_split( '/\r\n|\n|\r/', rtrim( $text, "\r\n" ) );
		if ( $from > 0 ) {
			array_shift( $lines ); // The first line was cut by the byte limit.
		}
		$total = count( $lines );
		return array(
			'filename'   => basename( $log['path'] ),
			'size'       => $size,
			'truncated'  => $from > 0 || $total > $want,
			'line_count' => min( $total, $want ),
			'lines'      => array_values( array_slice( $lines, -$want ) ),
		);
	}

	public static function delete_error_log( $input ) {
		$log = self::find_log( $input );
		if ( is_wp_error( $log ) ) {
			return $log;
		}
		if ( empty( $input['confirm'] ) ) {
			return new \WP_Error( 'confirm_required', sprintf( /* translators: 1: file, 2: size */ __( 'Deleting %1$s (%2$d bytes) cannot be undone. Call again with confirm=true.', 'wpcode-mcp-ability' ), basename( $log['path'] ), (int) $log['size'] ), array( 'status' => 400 ) );
		}
		wpcode()->logger->delete_log( basename( $log['path'] ) );
		clearstatcache( true, $log['path'] );
		$gone = ! file_exists( $log['path'] );
		return array(
			'filename' => basename( $log['path'] ),
			'deleted'  => $gone,
			'old'      => array( 'size' => (int) $log['size'] ),
			'new'      => $gone ? null : array( 'size' => (int) filesize( $log['path'] ) ),
		);
	}

	public static function find_snippet_usage( $input ) {
		$snippet = Plugin::load_snippet( (int) Plugin::snippet_id( $input ), array( 'publish', 'draft', 'trash' ) );
		if ( is_wp_error( $snippet ) ) {
			return $snippet;
		}
		global $wpdb;
		$id       = (int) $snippet->get_id();
		$page     = max( 1, (int) ( $input['page'] ?? 1 ) );
		$per_page = 100;
		$custom   = (string) $snippet->get_custom_shortcode();
		// The search wpcode_get_shortcode_locations() runs for the snippet editor.
		$types  = array_values( array_merge( get_post_types( array( 'public' => true ) ), array( 'wp_template', 'wp_template_part', 'wpcode' ) ) );
		$params = $types;
		$terms  = array( '[wpcode' );
		if ( '' !== $custom ) {
			$terms[] = '[' . $custom;
		}
		$likes = array();
		foreach ( $terms as $term ) {
			$likes[]  = 'post_content LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $term ) . '%';
		}
		$params[] = $per_page;
		$params[] = ( $page - 1 ) * $per_page;
		$sql      = sprintf(
			"SELECT ID FROM {$wpdb->posts} WHERE post_type IN (%s) AND post_status != 'trash' AND (%s) ORDER BY ID ASC LIMIT %%d OFFSET %%d",
			implode( ', ', array_fill( 0, count( $types ), '%s' ) ),
			implode( ' OR ', $likes )
		);
		$candidates = $wpdb->get_col( $wpdb->prepare( $sql, $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		$items      = array();
		foreach ( array_map( 'intval', (array) $candidates ) as $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post || ! current_user_can( 'read_post', $post_id ) ) {
				continue;
			}
			$content = (string) $post->post_content;
			$match   = has_shortcode( $content, 'wpcode' ) && preg_match( '/\[wpcode[^\]]*id\s*=\s*["\']\s*' . preg_quote( (string) $id, '/' ) . '\s*["\'][^\]]*\]/', $content );
			if ( ! $match && '' !== $custom ) {
				$match = has_shortcode( $content, $custom ) && preg_match( '/\[' . preg_quote( $custom, '/' ) . '[^\]]*\]/', $content );
			}
			if ( ! $match ) {
				continue;
			}
			$items[] = array(
				'id'        => $post_id,
				'title'     => (string) get_the_title( $post ),
				'post_type' => (string) $post->post_type,
				'status'    => (string) $post->post_status,
				'url'       => 'wpcode' === $post->post_type ? '' : (string) get_permalink( $post ),
			);
		}
		return array(
			'id'               => $id,
			'shortcode'        => '[wpcode id="' . $id . '"]',
			'custom_shortcode' => $custom,
			'page'             => $page,
			'candidates'       => count( (array) $candidates ),
			'more'             => count( (array) $candidates ) === $per_page,
			'items'            => $items,
		);
	}
}
