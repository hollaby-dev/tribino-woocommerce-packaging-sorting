<?php
/**
 * Products and variations a hazard sheet is attached to, and what is written on them (T330).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Clp;

/**
 * Pure. A sheet is attached to a product (its variations take it) or to single variations
 * (A3-clp.md 4). The product or variation carries the id of the sheet (`clp_sheet`) and the
 * `clp_*` attributes the rules read, stored like every engine attribute (`_cfb_<attribute>`,
 * Woo\CartInput): a variation reads its own values first, then those of its product.
 *
 * One sheet per product: a sheet is not attached to a product whose variations carry another
 * sheet, nor to a variation whose product carries another one (the values of the two sheets
 * would mix, attribute by attribute; A3-clp.md 9 case 11). Attaching to a product or variation
 * that carries another sheet at the same level replaces it.
 *
 * Rows of the catalogue: `id`, `parent` (0 for a product), `type` (`product`, `variation`),
 * `title`, `sku`, `cats` (category ids, of the product for a variation), `sheet` (id of the
 * attached sheet, 0), `nominal` (stored nominal quantity, ''), `attrs` (attribute values of a
 * variation).
 */
final class AttachPlan {

	const SHEET = 'clp_sheet';

	const NOMINAL = 'clp_nominal_quantity';

	/** Attributes a sheet writes; all removed when it is detached. */
	const ATTRIBUTES = array(
		'clp_sheet',
		'clp_hazardous',
		'clp_pictograms',
		'clp_signal_word',
		'clp_hazard_statements',
		'clp_euh_statements',
		'clp_precautionary_statements',
		'clp_ufi',
		'clp_sds_url',
	);

	/** Products or variations attached in one go (each row of the preview is a form field). */
	const MAX_TARGETS = 200;

	/**
	 * Quantity in a title or an option ("200 ml", "1,5 l", "500 g", "1 kg"), as `quantityIn` of
	 * packages/clp/src/alerts.ts.
	 *
	 * @param string $text Text.
	 * @return string|null "200 ml", or null.
	 */
	public static function quantityIn( string $text ): ?string {
		if ( 1 !== preg_match( '/(\d+(?:[.,]\d+)?)\s*(ml|cl|dl|l|g|kg)\b/i', $text, $m ) ) {
			return null;
		}
		return $m[1] . ' ' . strtolower( $m[2] );
	}

	/**
	 * Nominal quantity proposed for a product or variation: its stored value, else the first
	 * quantity in its attribute values, else in its title. A proposal, validated by the merchant.
	 *
	 * @param array $row Row of the catalogue.
	 * @return string Quantity, or ''.
	 */
	public static function proposal( array $row ): string {
		if ( '' !== trim( (string) ( $row['nominal'] ?? '' ) ) ) {
			return trim( (string) $row['nominal'] );
		}
		foreach ( array_merge( (array) ( $row['attrs'] ?? array() ), array( (string) ( $row['title'] ?? '' ) ) ) as $text ) {
			$q = self::quantityIn( (string) $text );
			if ( null !== $q ) {
				return $q;
			}
		}
		return '';
	}

	/**
	 * Attributes written for a validated sheet. Empty values are removed from the product.
	 *
	 * @param int         $sheet_id Id of the sheet.
	 * @param array       $sheet    Normalised sheet of SheetValidator.
	 * @param string|null $sds_url  Public address of the SDS when the merchant links it.
	 * @return array Attribute => value, null to remove.
	 */
	public static function values( int $sheet_id, array $sheet, ?string $sds_url ): array {
		$list = static function ( $v ): ?array {
			return is_array( $v ) && array() !== $v ? array_values( $v ) : null;
		};
		return array(
			'clp_sheet'                    => $sheet_id,
			'clp_hazardous'                => true,
			'clp_pictograms'               => $list( $sheet['pictograms'] ?? null ),
			'clp_signal_word'              => in_array( $sheet['signal'] ?? null, array( 'danger', 'attention' ), true ) ? $sheet['signal'] : 'aucune',
			'clp_hazard_statements'        => $list( $sheet['h'] ?? null ),
			'clp_euh_statements'           => $list( $sheet['euh'] ?? null ),
			'clp_precautionary_statements' => $list( $sheet['p'] ?? null ),
			'clp_ufi'                      => isset( $sheet['ufi'] ) && '' !== $sheet['ufi'] ? (string) $sheet['ufi'] : null,
			'clp_sds_url'                  => null !== $sds_url && '' !== $sds_url ? $sds_url : null,
		);
	}

	/**
	 * Attributes removed when a sheet is detached (the nominal quantity stays: it is the
	 * product's).
	 *
	 * @return array Attribute => null.
	 */
	public static function cleared(): array {
		return array_fill_keys( self::ATTRIBUTES, null );
	}

	/**
	 * Products and variations matching the filters: a product matches all the filters given
	 * (category, SKU prefix, words of the title) and takes its variations along; a variation of
	 * a product that does not match is chosen alone when it matches (its own SKU and title, the
	 * categories of its product).
	 *
	 * @param array $rows   Rows of the catalogue.
	 * @param array $filter Array( 'cat' => int, 'sku' => string, 'q' => string ).
	 * @return array List of targets: row + `variations` (rows of a product's variations).
	 */
	public static function select( array $rows, array $filter ): array {
		$cat = (int) ( $filter['cat'] ?? 0 );
		$sku = trim( (string) ( $filter['sku'] ?? '' ) );
		$q   = trim( (string) ( $filter['q'] ?? '' ) );
		if ( 0 === $cat && '' === $sku && '' === $q ) {
			return array();
		}
		$by_id    = array();
		$children = array();
		foreach ( $rows as $r ) {
			$by_id[ (int) $r['id'] ] = $r;
			if ( 'variation' === $r['type'] ) {
				$children[ (int) $r['parent'] ][] = $r;
			}
		}
		$matches = static function ( array $r, array $cats, string $own_sku ) use ( $cat, $sku, $q ): bool {
			if ( 0 !== $cat && ! in_array( $cat, array_map( 'intval', $cats ), true ) ) {
				return false;
			}
			if ( '' !== $sku && 0 !== strncasecmp( $own_sku, $sku, strlen( $sku ) ) ) {
				return false;
			}
			foreach ( '' === $q ? array() : (array) preg_split( '/\s+/u', $q ) as $word ) {
				if ( false === self::contains( (string) $r['title'], (string) $word ) ) {
					return false;
				}
			}
			return true;
		};
		$out     = array();
		$matched = array();
		foreach ( $rows as $r ) {
			if ( 'product' === $r['type'] && $matches( $r, (array) $r['cats'], (string) $r['sku'] ) ) {
				$matched[ (int) $r['id'] ] = true;
				$r['variations']           = $children[ (int) $r['id'] ] ?? array();
				$out[]                     = $r;
			}
		}
		foreach ( $rows as $r ) {
			if ( 'variation' !== $r['type'] || isset( $matched[ (int) $r['parent'] ] ) ) {
				continue;
			}
			$parent = $by_id[ (int) $r['parent'] ] ?? null;
			if ( null === $parent ) {
				continue;
			}
			$own_sku = '' !== (string) $r['sku'] ? (string) $r['sku'] : (string) $parent['sku'];
			if ( $matches( $r, (array) $parent['cats'], $own_sku ) ) {
				$r['variations'] = array();
				$out[]           = $r;
			}
		}
		return $out;
	}

	/**
	 * What attaching does to a target: `new`, `same` (already attached), `replaces` (another
	 * sheet at the same level, `from`), or `conflict` (`reason`: `variation_has_sheet`,
	 * `product_has_sheet`; never written).
	 *
	 * @param array $target   Target of select().
	 * @param array $rows     Rows of the catalogue.
	 * @param int   $sheet_id Sheet attached.
	 * @return array Array( 'status', 'from' => int, 'reason' => string ).
	 */
	public static function status( array $target, array $rows, int $sheet_id ): array {
		$other = static function ( $id ) use ( $sheet_id ): bool {
			return 0 !== (int) $id && $sheet_id !== (int) $id;
		};
		if ( 'product' === $target['type'] ) {
			foreach ( $rows as $r ) {
				if ( 'variation' === $r['type'] && (int) $r['parent'] === (int) $target['id'] && $other( $r['sheet'] ) ) {
					return array(
						'status' => 'conflict',
						'from'   => (int) $r['sheet'],
						'reason' => 'variation_has_sheet',
					);
				}
			}
		} else {
			foreach ( $rows as $r ) {
				if ( (int) $r['id'] === (int) $target['parent'] && $other( $r['sheet'] ) ) {
					return array(
						'status' => 'conflict',
						'from'   => (int) $r['sheet'],
						'reason' => 'product_has_sheet',
					);
				}
			}
		}
		if ( $sheet_id === (int) $target['sheet'] ) {
			return array(
				'status' => 'same',
				'from'   => 0,
				'reason' => '',
			);
		}
		return array(
			'status' => $other( $target['sheet'] ) ? 'replaces' : 'new',
			'from'   => (int) $target['sheet'],
			'reason' => '',
		);
	}

	/**
	 * Rows whose nominal quantity is asked for a target: the target itself, or the variations of
	 * a variable product (each has its own size).
	 *
	 * @param array $target Target of select().
	 * @return array Rows.
	 */
	public static function quantityRows( array $target ): array {
		return array() !== (array) ( $target['variations'] ?? array() ) ? $target['variations'] : array( $target );
	}

	/**
	 * Quantities the merchant changes: typed or proposed and different from the stored value.
	 * Any change needs the box "The quantities match the labels".
	 *
	 * @param array $targets    Targets kept.
	 * @param array $quantities Id => quantity sent.
	 * @return int Number of changes.
	 */
	public static function quantityChanges( array $targets, array $quantities ): int {
		$n = 0;
		foreach ( $targets as $t ) {
			foreach ( self::quantityRows( $t ) as $r ) {
				$sent = trim( (string) ( $quantities[ (int) $r['id'] ] ?? '' ) );
				if ( '' !== $sent && trim( (string) $r['nominal'] ) !== $sent ) {
					++$n;
				}
			}
		}
		return $n;
	}

	/**
	 * Groups of BulkJob to attach a sheet: each kept target gets the values of the sheet, and
	 * the nominal quantity sent for it or its variations (an emptied stored quantity is
	 * removed, an unchanged one is not written again).
	 *
	 * @param array $values     Values of values().
	 * @param array $targets    Targets kept (never a conflict).
	 * @param array $quantities Id => quantity sent.
	 * @return array Groups: list of array( 'values', 'ids' ).
	 */
	public static function groups( array $values, array $targets, array $quantities ): array {
		$groups = array();
		$add    = static function ( array $v, int $id ) use ( &$groups ): void {
			$key = (string) json_encode( $v ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- pure, runs without WordPress in PHPUnit.
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'values' => $v,
					'ids'    => array(),
				);
			}
			$groups[ $key ]['ids'][] = $id;
		};
		foreach ( $targets as $t ) {
			$own = $values;
			foreach ( self::quantityRows( $t ) as $r ) {
				$change = self::quantityChange( $r, $quantities );
				if ( (int) $r['id'] === (int) $t['id'] ) {
					if ( null !== $change ) {
						$own[ self::NOMINAL ] = $change['value'];
					}
				} elseif ( null !== $change ) {
					$add( array( self::NOMINAL => $change['value'] ), (int) $r['id'] );
				}
			}
			$add( $own, (int) $t['id'] );
		}
		return array_values( $groups );
	}

	/**
	 * Groups of BulkJob that detach a sheet from products and variations.
	 *
	 * @param int[] $ids Products and variations.
	 * @return array Groups.
	 */
	public static function detachGroups( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		return array() === $ids ? array() : array(
			array(
				'values' => self::cleared(),
				'ids'    => $ids,
			),
		);
	}

	/**
	 * Change of the nominal quantity of a row, or null when unchanged.
	 *
	 * @param array $row        Row.
	 * @param array $quantities Id => quantity sent.
	 * @return array|null Array( 'value' => string|null (null removes) ).
	 */
	private static function quantityChange( array $row, array $quantities ): ?array {
		if ( ! array_key_exists( (int) $row['id'], $quantities ) ) {
			return null;
		}
		$sent   = trim( (string) $quantities[ (int) $row['id'] ] );
		$stored = trim( (string) $row['nominal'] );
		if ( $sent === $stored ) {
			return null;
		}
		return array( 'value' => '' === $sent ? null : $sent );
	}

	/**
	 * Case-insensitive search of a word.
	 *
	 * @param string $haystack Text.
	 * @param string $needle   Word.
	 * @return bool
	 */
	private static function contains( string $haystack, string $needle ): bool {
		if ( '' === $needle ) {
			return true;
		}
		return function_exists( 'mb_stripos' ) ? false !== mb_stripos( $haystack, $needle, 0, 'UTF-8' ) : false !== stripos( $haystack, $needle );
	}
}
