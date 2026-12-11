<?php
/**
 * save-gettext-translations: translations of theme and plugin interface
 * strings (gettext), saved the way TranslatePress's own translation editor
 * saves them (TRP_Editor_Api_Gettext_Strings::gettext_save_translations()):
 * trp_sanitize_string() on the text, status human_reviewed (or
 * not_translated when empty), TRP_Gettext_Insert_Update::update_gettext_strings()
 * with the columns id, translated and status, then the
 * trp_save_editor_translations_gettext_strings action.
 *
 * Rows are addressed by their own id, never by original_id: live data has
 * rows whose original_id points to a different text (see
 * list-gettext-translations, original_from_original_id).
 *
 * update_gettext_strings() is an INSERT ... ON DUPLICATE KEY UPDATE keyed
 * on id, so an id that does not exist would create a partial row. Every id
 * is therefore checked against the table before anything is written.
 *
 * On SQLite (WordPress Studio, Playground) this update statement works
 * (measured 2026-12-11), but TranslatePress's gettext INSERT
 * (insert_gettext_strings(), ... ON DUPLICATE KEY UPDATE id =
 * LAST_INSERT_ID(id)) fails, so TranslatePress never records gettext rows
 * there and there is usually nothing to translate.
 */

namespace TRPMCPAbility;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class GettextWrites {

	const MAX_ITEMS = 100;

	public static function register(): void {
		$ns = Plugin::CATEGORY;

		wp_register_ability(
			"{$ns}/save-gettext-translations",
			array(
				'label'               => __( 'Save theme and plugin string translations', 'translatepress-mcp-ability' ),
				'description'         => __( 'Saves translations of theme and plugin interface strings (gettext) in one language, the way TranslatePress\'s own translation editor saves them. Identify each string by "id", the row id returned by list-gettext-translations for that language; pass "expected_original" with the original text as a guard (strongly recommended: a row whose original_id points to a different text is reported by list-gettext-translations as original_from_original_id). Plural forms are separate rows (plural_form 0, 1, ...); translate each. The default language is allowed: TranslatePress can replace interface texts there too. Runs as a dry run unless dry_run=false and confirm=true. Each result returns {old, new}; calling the verb again with the "old" values (status included) undoes the change. Text is sanitised like the editor does (scripts removed, HTML filtered, surrounding whitespace trimmed). An empty "translated" clears the row to not_translated; if the theme or plugin ships its own translation file for that language, TranslatePress fills the row from it again (translated_in_language_file) the next time the string is rendered. On SQLite databases (WordPress Studio, Playground) TranslatePress cannot record gettext strings at all, so list-gettext-translations is usually empty there and there is nothing to save. TranslatePress does not purge page caches when translations change, and neither does this verb.', 'translatepress-mcp-ability' ),
				'category'            => $ns,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'language'       => array(
							'type'        => 'string',
							'description' => __( 'Language code; the default language is allowed. Optional when exactly one translation language exists besides the default.', 'translatepress-mcp-ability' ),
						),
						'items'          => array(
							'type'        => 'array',
							'minItems'    => 1,
							'maxItems'    => self::MAX_ITEMS,
							'description' => __( 'Up to 100 strings.', 'translatepress-mcp-ability' ),
							'items'       => array(
								'type'                 => 'object',
								'properties'           => array(
									'id'                => array(
										'type'        => 'integer',
										'minimum'     => 1,
										'description' => __( 'Row id in this language\'s gettext table, as returned by list-gettext-translations.', 'translatepress-mcp-ability' ),
									),
									'translated'        => array(
										'type'        => 'string',
										'description' => __( 'The translation. Empty string clears the row (not_translated).', 'translatepress-mcp-ability' ),
									),
									'status'            => array(
										'type'        => 'string',
										'enum'        => array_keys( Writes::STATUS_INPUT ),
										'default'     => 'human',
										'description' => __( 'Translation state to store. "human" (= human_reviewed) by default, as TranslatePress\'s editor stores it. The other names exist so an "old" value can be written back unchanged. Ignored (not_translated) when "translated" is empty.', 'translatepress-mcp-ability' ),
									),
									'expected_original' => array(
										'type'        => 'string',
										'description' => __( 'Guard: the item is rejected unless the row\'s original text equals this exactly.', 'translatepress-mcp-ability' ),
									),
								),
								'required'             => array( 'id', 'translated' ),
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
							'description' => __( 'Optional guard: when writing, the number of items that would be written must equal this, otherwise nothing is written. Take it from the dry run\'s "summary.to_write".', 'translatepress-mcp-ability' ),
						),
					),
					'required'             => array( 'items' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'language' => array( 'type' => 'string' ),
						'dry_run'  => array( 'type' => 'boolean' ),
						'summary'  => array( 'type' => 'object' ),
						'items'    => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
						'rejected' => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
					),
				),
				'execute_callback'    => array( __CLASS__, 'cb_save' ),
				'permission_callback' => array( Plugin::class, 'permission_translate' ),
				'meta'                => Plugin::meta( false, false, true ),
			)
		);
	}

	public static function cb_save( $input ) {
		global $wpdb;
		$input    = is_array( $input ) ? $input : array();
		$language = Plugin::resolve_language( $input, true );
		if ( is_wp_error( $language ) ) {
			return $language;
		}
		$table = Plugin::gettext_table( $language );
		if ( ! $table ) {
			return new \WP_Error( 'no_gettext_table', sprintf( /* translators: %s: language code */ __( 'TranslatePress has no gettext table for "%s" yet. View a page in that language once so TranslatePress creates it.', 'translatepress-mcp-ability' ), $language ) );
		}
		$items = isset( $input['items'] ) && is_array( $input['items'] ) ? array_values( $input['items'] ) : array();
		if ( ! $items || count( $items ) > self::MAX_ITEMS ) {
			return new \WP_Error( 'invalid_items', __( 'Provide 1 to 100 items.', 'translatepress-mcp-ability' ) );
		}
		$dry_run = ! array_key_exists( 'dry_run', $input ) || false !== $input['dry_run'];

		$plan     = array();
		$rejected = array();
		$seen     = array();
		foreach ( $items as $index => $item ) {
			$entry = self::plan_item( is_array( $item ) ? $item : array(), (int) $index, $table );
			if ( isset( $entry['error'] ) ) {
				$rejected[] = $entry;
				continue;
			}
			if ( isset( $seen[ $entry['id'] ] ) ) {
				$rejected[] = self::reject( (int) $index, 'duplicate_item', __( 'Another item in this call already targets the same row.', 'translatepress-mcp-ability' ) );
				continue;
			}
			$seen[ $entry['id'] ] = true;
			$plan[]               = $entry;
		}

		$to_write = array_values( array_filter( $plan, static fn( $e ) => 'update' === $e['action'] ) );
		$out      = array(
			'language' => $language,
			'dry_run'  => $dry_run,
			'summary'  => array(
				'received'  => count( $items ),
				'to_write'  => count( $to_write ),
				'unchanged' => count( $plan ) - count( $to_write ),
				'rejected'  => count( $rejected ),
			),
			'items'    => array(),
			'rejected' => $rejected,
		);

		if ( $dry_run ) {
			$out['items'] = array_map( array( __CLASS__, 'public_entry' ), $plan );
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

		if ( $to_write ) {
			$query  = Plugin::component( 'query' );
			$writer = ( $query && method_exists( $query, 'get_query_component' ) ) ? $query->get_query_component( 'gettext_insert_update' ) : null;
			if ( ! $writer || ! method_exists( $writer, 'update_gettext_strings' ) ) {
				return new \WP_Error( 'gettext_writer_missing', __( 'TranslatePress\'s gettext writer (TRP_Gettext_Insert_Update::update_gettext_strings) is not available in this version. Nothing was written.', 'translatepress-mcp-ability' ) );
			}
			// The same rows the editor builds; only id, translated and status
			// are written, the rest is for the action's listeners.
			$rows = array();
			foreach ( $to_write as $entry ) {
				$rows[] = array(
					'id'          => $entry['id'],
					'original'    => $entry['original'],
					'translated'  => $entry['new']['translated'],
					'domain'      => $entry['domain'],
					'status'      => $entry['new_status'],
					'plural_form' => $entry['plural_form'],
					'context'     => $entry['context'],
				);
			}
			$ok = $writer->update_gettext_strings( $rows, $language, array( 'id', 'translated', 'status' ) );
			if ( ! $ok ) {
				return new \WP_Error( 'gettext_write_failed', __( 'TranslatePress\'s gettext save statement failed. Nothing was written.', 'translatepress-mcp-ability' ) );
			}
			do_action( 'trp_save_editor_translations_gettext_strings', array( $language => $rows ), Plugin::settings() );
		}

		// Read back.
		$ids  = array_map( static fn( $e ) => (int) $e['id'], $plan );
		$back = array();
		if ( $ids ) {
			$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT id, translated, status FROM `{$table}` WHERE id IN ({$placeholders})", $ids ) ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$back[ (int) $r->id ] = $r;
			}
		}
		$written = 0;
		foreach ( $plan as $i => $entry ) {
			if ( 'update' === $entry['action'] ) {
				$r  = $back[ $entry['id'] ] ?? null;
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
		return $out;
	}

	private static function plan_item( array $item, int $index, string $table ): array {
		global $wpdb;
		$id = isset( $item['id'] ) ? (int) $item['id'] : 0;
		if ( $id <= 0 ) {
			return self::reject( $index, 'id_required', __( 'Give "id": the row id from list-gettext-translations.', 'translatepress-mcp-ability' ) );
		}
		if ( ! array_key_exists( 'translated', $item ) || ! is_string( $item['translated'] ) ) {
			return self::reject( $index, 'translated_required', __( 'Give "translated" (empty string to clear).', 'translatepress-mcp-ability' ) );
		}
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row ) {
			return self::reject( $index, 'row_not_found', __( 'No gettext row with this id exists in this language. Row ids differ between languages; take them from list-gettext-translations for the same language.', 'translatepress-mcp-ability' ) );
		}
		$original = (string) $row->original;
		if ( array_key_exists( 'expected_original', $item ) && (string) $item['expected_original'] !== $original ) {
			$rejection             = self::reject( $index, 'original_mismatch', __( 'The row\'s original text differs from "expected_original"; nothing was changed for this item.', 'translatepress-mcp-ability' ) );
			$rejection['id']       = $id;
			$rejection['original'] = $original;
			return $rejection;
		}

		$input_text = $item['translated'];
		$translated = function_exists( 'trp_sanitize_string' ) ? (string) trp_sanitize_string( $input_text ) : (string) wp_kses_post( trim( $input_text ) );
		$status_key = (string) ( $item['status'] ?? 'human' );
		if ( ! isset( Writes::STATUS_INPUT[ $status_key ] ) ) {
			return self::reject( $index, 'invalid_status', __( 'Unknown status.', 'translatepress-mcp-ability' ) );
		}
		$status = '' === $translated ? 0 : Writes::STATUS_INPUT[ $status_key ];
		if ( '' !== $translated && 0 === $status ) {
			return self::reject( $index, 'status_conflict', __( 'status "not_translated" needs an empty "translated".', 'translatepress-mcp-ability' ) );
		}

		$old_translated = (string) ( $row->translated ?? '' );
		$old_status     = (int) ( $row->status ?? 0 );
		return array(
			'index'       => $index,
			'action'      => ( $old_translated === $translated && $old_status === $status ) ? 'unchanged' : 'update',
			'id'          => $id,
			'original'    => $original,
			'domain'      => (string) ( $row->domain ?? '' ),
			'plural_form' => (int) ( $row->plural_form ?? 0 ),
			'context'     => isset( $row->context ) ? (string) $row->context : '',
			'sanitized'   => $translated !== $input_text,
			'new_status'  => $status,
			'old'         => array(
				'translated' => $old_translated,
				'status'     => Plugin::status_label( $old_status ),
			),
			'new'         => array(
				'translated' => $translated,
				'status'     => Plugin::status_label( $status ),
			),
		);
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
			'index'       => $entry['index'],
			'action'      => $entry['action'],
			'id'          => $entry['id'],
			'original'    => $entry['original'],
			'domain'      => $entry['domain'],
			'plural_form' => $entry['plural_form'],
			'old'         => $entry['old'],
			'new'         => $entry['new'],
			'sanitized'   => $entry['sanitized'],
		);
		if ( isset( $entry['failure'] ) ) {
			$public['failure'] = $entry['failure'];
		}
		return $public;
	}
}
