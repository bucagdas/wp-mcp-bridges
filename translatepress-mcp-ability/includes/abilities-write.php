<?php
/**
 * Translation write abilities.
 *
 * save-translations follows the path of TranslatePress's own translation
 * editor (TRP_Editor_Api_Regular_Strings::save_translations_of_strings):
 * the same sanitising, TRP_Query::update_strings() with the same columns
 * (which also invalidates TranslatePress's browser-side dynamic translation
 * cache), remove_possible_duplicates(), and the
 * trp_save_editor_translations_regular_strings action. Rows that do not exist
 * yet in a language are created with TRP_Query::insert_strings(), the method
 * TranslatePress uses when it first sees a string on a rendered page.
 */

namespace TRPMCPAbility;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Writes {

	const MAX_ITEMS = 100;

	/** Accepted status names => TranslatePress status code. */
	const STATUS_INPUT = array(
		'human'                       => 2,
		'machine'                     => 1,
		'human_reviewed'              => 2,
		'machine_translated'          => 1,
		'similar_translated'          => 3,
		'translated_in_language_file' => 4,
		'not_translated'              => 0,
	);

	public static function register(): void {
		$ns = Plugin::CATEGORY;

		wp_register_ability(
			"{$ns}/save-translations",
			array(
				'label'               => __( 'Save translations', 'translatepress-mcp-ability' ),
				'description'         => __( 'Saves translations of page strings (post content, titles, menus, headers and other site text TranslatePress has recorded) in one language, the way TranslatePress\'s own translation editor saves them. Identify each string by "original_id" (from list-post-translations / search-translations) or "dictionary_id". If the string has no row in that language yet (discovered=false), the row is created. An empty "translated" resets the string to not_translated. Runs as a dry run unless dry_run=false and confirm=true; the dry run reports what would change. Each result returns {old, new}; calling the verb again with the "old" values undoes the change. Text is sanitised like the editor does (scripts removed, HTML filtered, surrounding whitespace trimmed, percent-encoded octets removed outside URLs); "sanitized": true marks a value stored differently from the input. HTML entities such as &#8217; or &amp; are stored as given. TranslatePress does not purge page caches (e.g. LiteSpeed) when translations change, and neither does this verb; "linked_post_ids" lists the posts whose content or title contains the saved strings so their cached pages can be purged.', 'translatepress-mcp-ability' ),
				'category'            => $ns,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'language'       => array(
							'type'        => 'string',
							'description' => __( 'Translation language code, e.g. "en_US". Optional when the site has exactly one translation language besides the default. The default language cannot be written.', 'translatepress-mcp-ability' ),
						),
						'items'          => array(
							'type'        => 'array',
							'minItems'    => 1,
							'maxItems'    => self::MAX_ITEMS,
							'description' => __( 'Up to 100 strings. Each item names exactly one of original_id / dictionary_id.', 'translatepress-mcp-ability' ),
							'items'       => array(
								'type'                 => 'object',
								'properties'           => array(
									'original_id'       => array(
										'type'        => 'integer',
										'minimum'     => 1,
										'description' => __( 'ID of the original string (wp_trp_original_strings), as returned by list-post-translations and search-translations.', 'translatepress-mcp-ability' ),
									),
									'dictionary_id'     => array(
										'type'        => 'integer',
										'minimum'     => 1,
										'description' => __( 'ID of the row in this language\'s dictionary table.', 'translatepress-mcp-ability' ),
									),
									'translated'        => array(
										'type'        => 'string',
										'description' => __( 'The translation. Empty string resets the string to not_translated.', 'translatepress-mcp-ability' ),
									),
									'status'            => array(
										'type'        => 'string',
										'enum'        => array_keys( self::STATUS_INPUT ),
										'default'     => 'human',
										'description' => __( 'Translation state to store. "human" (= human_reviewed) by default; "machine" (= machine_translated). The other names exist so an "old" value can be written back unchanged. Ignored (not_translated) when "translated" is empty.', 'translatepress-mcp-ability' ),
									),
									'expected_original' => array(
										'type'        => 'string',
										'description' => __( 'Optional guard: the item is rejected unless the stored original text equals this exactly.', 'translatepress-mcp-ability' ),
									),
								),
								'required'             => array( 'translated' ),
								'additionalProperties' => false,
							),
						),
						'dry_run'        => array(
							'type'        => 'boolean',
							'default'     => true,
							'description' => __( 'Default true: report what would change without writing.', 'translatepress-mcp-ability' ),
						),
						'confirm'        => array(
							'type'        => 'boolean',
							'description' => __( 'Must be true when dry_run is false.', 'translatepress-mcp-ability' ),
						),
						'expected_count' => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'description' => __( 'Optional guard: when writing, the number of items that would be written (created or updated) must equal this, otherwise nothing is written. Take it from the dry run\'s "summary.to_write".', 'translatepress-mcp-ability' ),
						),
					),
					'required'             => array( 'items' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'language'        => array( 'type' => 'string' ),
						'dry_run'         => array( 'type' => 'boolean' ),
						'summary'         => array( 'type' => 'object' ),
						'items'           => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
						'rejected'        => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
						'linked_post_ids' => array( 'type' => 'array', 'items' => array( 'type' => 'integer' ) ),
					),
				),
				'execute_callback'    => array( __CLASS__, 'cb_save_translations' ),
				'permission_callback' => array( Plugin::class, 'permission_translate' ),
				'meta'                => Plugin::meta( false, false, true ),
			)
		);
	}

	// ---------------------------------------------------------------------
	// Callbacks
	// ---------------------------------------------------------------------

	public static function cb_save_translations( $input ) {
		global $wpdb;
		$input    = is_array( $input ) ? $input : array();
		$language = Plugin::resolve_language( $input );
		if ( is_wp_error( $language ) ) {
			return $language;
		}
		$dict = Plugin::dictionary_table( $language );
		if ( ! $dict ) {
			return new \WP_Error( 'no_dictionary_table', sprintf( /* translators: %s: language code */ __( 'TranslatePress has no dictionary table for "%s" yet. View a page in that language once so TranslatePress creates it.', 'translatepress-mcp-ability' ), $language ) );
		}
		$items = isset( $input['items'] ) && is_array( $input['items'] ) ? array_values( $input['items'] ) : array();
		if ( ! $items ) {
			return new \WP_Error( 'missing_items', __( 'Provide "items": a non-empty array of {original_id or dictionary_id, translated}.', 'translatepress-mcp-ability' ) );
		}
		if ( count( $items ) > self::MAX_ITEMS ) {
			return new \WP_Error( 'too_many_items', sprintf( /* translators: %d: limit */ __( 'At most %d items per call.', 'translatepress-mcp-ability' ), self::MAX_ITEMS ) );
		}
		$dry_run = ! array_key_exists( 'dry_run', $input ) || false !== $input['dry_run'];

		$query     = Plugin::component( 'query' );
		$originals = Plugin::table_if_exists( $query->get_table_name_for_original_strings() );

		$plan     = array();
		$rejected = array();
		$targets  = array();
		foreach ( $items as $index => $item ) {
			$entry = self::plan_item( is_array( $item ) ? $item : array(), (int) $index, $dict, $originals );
			if ( isset( $entry['error'] ) ) {
				$rejected[] = $entry;
				continue;
			}
			// Two items aimed at the same string would race each other.
			$key = null !== $entry['dictionary_id'] ? 'd' . $entry['dictionary_id'] : 'o' . $entry['original'];
			if ( isset( $targets[ $key ] ) ) {
				$rejected[] = self::reject( (int) $index, 'duplicate_item', __( 'Another item in this call already targets the same string.', 'translatepress-mcp-ability' ) );
				continue;
			}
			$targets[ $key ] = true;
			$plan[]          = $entry;
		}

		$to_write = array_values( array_filter( $plan, static fn( $e ) => 'unchanged' !== $e['action'] ) );
		$out      = array(
			'language'        => $language,
			'dry_run'         => $dry_run,
			'summary'         => array(
				'received'  => count( $items ),
				'to_write'  => count( $to_write ),
				'create'    => count( array_filter( $plan, static fn( $e ) => 'create' === $e['action'] ) ),
				'update'    => count( array_filter( $plan, static fn( $e ) => 'update' === $e['action'] ) ),
				'unchanged' => count( $plan ) - count( $to_write ),
				'rejected'  => count( $rejected ),
			),
			'items'           => array(),
			'rejected'        => $rejected,
			'linked_post_ids' => array(),
		);

		if ( $dry_run ) {
			foreach ( $plan as $entry ) {
				$out['items'][] = self::public_entry( $entry );
			}
			$out['linked_post_ids'] = self::linked_post_ids( $plan );
			return $out;
		}

		if ( true !== ( $input['confirm'] ?? null ) ) {
			return new \WP_Error( 'confirm_required', __( 'Writing needs "confirm": true together with "dry_run": false. Run without dry_run=false first to see what would change.', 'translatepress-mcp-ability' ) );
		}
		if ( array_key_exists( 'expected_count', $input ) && (int) $input['expected_count'] !== count( $to_write ) ) {
			return new \WP_Error(
				'count_mismatch',
				sprintf( /* translators: 1: expected, 2: actual */ __( 'expected_count is %1$d but %2$d items would be written. Nothing was written; run the dry run again.', 'translatepress-mcp-ability' ), (int) $input['expected_count'], count( $to_write ) )
			);
		}

		// 1. Create the rows TranslatePress has not recorded in this language yet.
		$create = array_values( array_filter( $to_write, static fn( $e ) => 'create' === $e['action'] ) );
		if ( $create ) {
			$query->insert_strings( array_map( static fn( $e ) => $e['original'], $create ), $language );
		}
		$update = array();
		foreach ( $plan as $i => $entry ) {
			if ( 'create' !== $entry['action'] ) {
				continue;
			}
			$row = self::find_row_by_original( $dict, $entry['original'], $entry['original_id'] );
			if ( ! $row ) {
				$plan[ $i ]['action'] = 'failed';
				$plan[ $i ]['failure'] = __( 'TranslatePress did not create a dictionary row for this string.', 'translatepress-mcp-ability' );
				continue;
			}
			$plan[ $i ]['dictionary_id'] = (int) $row->id;
			$plan[ $i ]['block_type']    = (int) ( $row->block_type ?? 0 );
		}

		// 2. Save like the translation editor does.
		foreach ( $plan as $entry ) {
			if ( in_array( $entry['action'], array( 'create', 'update' ), true ) ) {
				$update[] = array(
					'id'         => (int) $entry['dictionary_id'],
					'original'   => $entry['original'],
					'translated' => $entry['new']['translated'],
					'status'     => (int) $entry['new_status'],
					'block_type' => (int) $entry['block_type'],
				);
			}
		}
		if ( $update ) {
			$query->update_strings( $update, $language, array( 'id', 'translated', 'status', 'block_type' ) );
			$query->remove_possible_duplicates( $update, $language, 'regular' );
			do_action( 'trp_save_editor_translations_regular_strings', array( $language => $update ), Plugin::settings() );
		}

		// 3. Read back.
		$ids  = array_values( array_filter( array_map( static fn( $e ) => (int) $e['dictionary_id'], $plan ) ) );
		$back = array();
		if ( $ids ) {
			$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT id, translated, status FROM `{$dict}` WHERE id IN ({$placeholders})", $ids ) ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$back[ (int) $r->id ] = $r;
			}
		}
		$written = 0;
		foreach ( $plan as $i => $entry ) {
			if ( in_array( $entry['action'], array( 'create', 'update' ), true ) ) {
				$r = $back[ (int) $entry['dictionary_id'] ] ?? null;
				$ok = $r && (string) ( $r->translated ?? '' ) === $entry['new']['translated'] && (int) $r->status === (int) $entry['new_status'];
				$plan[ $i ]['new'] = array(
					'translated' => $r ? (string) ( $r->translated ?? '' ) : null,
					'status'     => $r ? Plugin::status_label( $r->status ) : null,
				);
				if ( $ok ) {
					$written++;
				} else {
					$plan[ $i ]['action']  = 'failed';
					$plan[ $i ]['failure'] = __( 'The value read back after saving differs from the value written.', 'translatepress-mcp-ability' );
				}
			}
			$out['items'][] = self::public_entry( $plan[ $i ] );
		}
		$out['summary']['written'] = $written;
		$out['summary']['failed']  = count( array_filter( $plan, static fn( $e ) => 'failed' === $e['action'] ) );
		$out['linked_post_ids']    = self::linked_post_ids( $plan );
		return $out;
	}

	// ---------------------------------------------------------------------
	// Helpers
	// ---------------------------------------------------------------------

	/**
	 * Resolves one input item to its dictionary row (or the original it would
	 * be created from) and the value that would be stored.
	 */
	private static function plan_item( array $item, int $index, string $dict, string $originals ): array {
		global $wpdb;
		$has_original   = ! empty( $item['original_id'] );
		$has_dictionary = ! empty( $item['dictionary_id'] );
		if ( $has_original === $has_dictionary ) {
			return self::reject( $index, 'reference_required', __( 'Give exactly one of "original_id" or "dictionary_id".', 'translatepress-mcp-ability' ) );
		}
		if ( ! array_key_exists( 'translated', $item ) || ! is_scalar( $item['translated'] ) ) {
			return self::reject( $index, 'translated_required', __( 'Give "translated" (an empty string resets the translation).', 'translatepress-mcp-ability' ) );
		}

		$row         = null;
		$original    = null;
		$original_id = null;
		if ( $has_dictionary ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, original, translated, status, block_type, original_id FROM `{$dict}` WHERE id = %d", (int) $item['dictionary_id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! $row ) {
				return self::reject( $index, 'dictionary_row_not_found', __( 'No row with this dictionary_id exists in this language.', 'translatepress-mcp-ability' ) );
			}
			$original    = (string) $row->original;
			$original_id = null === $row->original_id || 0 === (int) $row->original_id ? null : (int) $row->original_id;
		} else {
			if ( ! $originals ) {
				return self::reject( $index, 'original_not_found', __( 'TranslatePress has no original strings table yet.', 'translatepress-mcp-ability' ) );
			}
			$original_id = (int) $item['original_id'];
			$text        = $wpdb->get_var( $wpdb->prepare( "SELECT original FROM `{$originals}` WHERE id = %d", $original_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( null === $text ) {
				return self::reject( $index, 'original_not_found', __( 'No original string exists with this original_id.', 'translatepress-mcp-ability' ) );
			}
			$original = (string) $text;
			$row      = self::find_row_by_original( $dict, $original, $original_id );
		}

		if ( $row && Plugin::BLOCK_TYPE_DEPRECATED === (int) ( $row->block_type ?? 0 ) ) {
			return self::reject( $index, 'deprecated_row', __( 'This row is a retired translation block; TranslatePress no longer uses it.', 'translatepress-mcp-ability' ) );
		}
		if ( array_key_exists( 'expected_original', $item ) && (string) $item['expected_original'] !== $original ) {
			$rejection             = self::reject( $index, 'original_mismatch', __( 'The stored original text differs from "expected_original"; nothing was changed for this item.', 'translatepress-mcp-ability' ) );
			$rejection['original'] = $original;
			return $rejection;
		}

		$input_text = (string) $item['translated'];
		$translated = self::sanitize( $input_text );
		$status_key = (string) ( $item['status'] ?? 'human' );
		if ( ! isset( self::STATUS_INPUT[ $status_key ] ) ) {
			return self::reject( $index, 'invalid_status', __( 'Unknown status.', 'translatepress-mcp-ability' ) );
		}
		$status = '' === $translated ? 0 : self::STATUS_INPUT[ $status_key ];
		if ( '' !== $translated && 0 === $status ) {
			return self::reject( $index, 'status_conflict', __( 'status "not_translated" needs an empty "translated".', 'translatepress-mcp-ability' ) );
		}

		$old_translated = $row ? (string) ( $row->translated ?? '' ) : null;
		$old_status     = $row ? (int) $row->status : null;
		if ( ! $row ) {
			$action = '' === $translated ? 'unchanged' : 'create';
		} elseif ( $old_translated === $translated && $old_status === $status ) {
			$action = 'unchanged';
		} else {
			$action = 'update';
		}

		return array(
			'index'         => $index,
			'action'        => $action,
			'original_id'   => $original_id ?? ( $row && ! empty( $row->original_id ) ? (int) $row->original_id : null ),
			'dictionary_id' => $row ? (int) $row->id : null,
			'original'      => $original,
			'block_type'    => $row ? (int) ( $row->block_type ?? 0 ) : 0,
			'sanitized'     => $translated !== $input_text,
			'new_status'    => $status,
			'old'           => array(
				'translated' => $old_translated,
				'status'     => null === $old_status ? 'not_translated' : Plugin::status_label( $old_status ),
				'exists'     => (bool) $row,
			),
			'new'           => array(
				'translated' => $translated,
				'status'     => Plugin::status_label( $status ),
			),
		);
	}

	/**
	 * The live dictionary row for an original text. TranslatePress looks rows
	 * up by original text, so a row whose original_id is 0 still counts. The
	 * text is compared in PHP: the column's collation may be case-insensitive.
	 */
	private static function find_row_by_original( string $dict, string $original, ?int $original_id ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, original, translated, status, block_type, original_id FROM `{$dict}` WHERE original = %s AND COALESCE(block_type, 0) <> %d ORDER BY id ASC", $original, Plugin::BLOCK_TYPE_DEPRECATED ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = array_values( array_filter( $rows, static fn( $r ) => (string) $r->original === $original ) );
		if ( ! $rows ) {
			return null;
		}
		if ( null !== $original_id ) {
			foreach ( $rows as $r ) {
				if ( (int) $r->original_id === $original_id ) {
					return $r;
				}
			}
		}
		return $rows[0];
	}

	/** Same sanitising as TranslatePress's editor save. */
	private static function sanitize( string $text ): string {
		if ( filter_var( $text, FILTER_VALIDATE_URL ) ) {
			return (string) esc_url_raw( $text );
		}
		return function_exists( 'trp_sanitize_string' ) ? (string) trp_sanitize_string( $text ) : (string) wp_kses_post( trim( $text ) );
	}

	private static function reject( int $index, string $code, string $message ): array {
		return array(
			'index'   => $index,
			'error'   => $code,
			'message' => $message,
		);
	}

	private static function public_entry( array $entry ): array {
		$public = array(
			'index'         => $entry['index'],
			'action'        => $entry['action'],
			'original_id'   => $entry['original_id'],
			'dictionary_id' => $entry['dictionary_id'],
			'original'      => $entry['original'],
			'old'           => $entry['old'],
			'new'           => $entry['new'],
			'sanitized'     => $entry['sanitized'],
		);
		if ( isset( $entry['failure'] ) ) {
			$public['failure'] = $entry['failure'];
		}
		return $public;
	}

	/** Posts whose content or title contains one of the strings (for page-cache purging). */
	private static function linked_post_ids( array $plan ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( static fn( $e ) => (int) ( $e['original_id'] ?? 0 ), $plan ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$meta = Plugin::table_if_exists( Plugin::component( 'query' )->get_table_name_for_original_meta() );
		if ( ! $meta ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$posts        = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_value FROM `{$meta}` WHERE meta_key = 'post_parent_id' AND original_id IN ({$placeholders})", $ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$posts        = array_map( 'intval', $posts );
		sort( $posts );
		return $posts;
	}
}
