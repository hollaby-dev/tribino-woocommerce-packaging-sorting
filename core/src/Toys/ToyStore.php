<?php
/**
 * Toy data of a product (T206).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Toys;

use Cfb\Emballage\Admin\AttributeSchema;
use Cfb\Emballage\Woo\CartInput;

/**
 * Stored as the attributes of the rules (`_cfb_toy`, `_cfb_toy_warnings`... JSON values, as
 * every attribute of the plugins: docs/03-woocommerce.md 2.2), on the product (a variable
 * product: on the parent, for all its variations).
 */
final class ToyStore {

	/** Field of the toy => attribute of the rules (keymap of @cfb/rules). */
	const KEYS = array(
		'toy'                 => 'toy',
		'warnings'            => 'toy_warnings',
		'minAgeMonths'        => 'toy_min_age_months',
		'maxAgeMonths'        => 'toy_max_age_months',
		'chemicalMinAgeYears' => 'toy_chemical_min_age_years',
		'otherWarnings'       => 'toy_other_warnings',
		'placedOnMarket'      => 'toy_placed_on_market_date',
		'dataCarrier'         => 'toy_data_carrier',
		'uniqueId'            => 'toy_unique_product_identifier',
	);

	/**
	 * Toy data of a product (empty fields: null; no data: `toy` false).
	 *
	 * @param \WC_Product $product Product.
	 * @return array Toy.
	 */
	public static function read( $product ): array {
		$out = array();
		foreach ( self::KEYS as $field => $attr ) {
			$v             = CartInput::decodeAttribute( $product->get_meta( AttributeSchema::metaKey( $attr ), true, 'edit' ) );
			$out[ $field ] = $v;
		}
		return self::shape( $out );
	}

	/**
	 * Raw values to the shape of a toy.
	 *
	 * @param array $raw Field => value.
	 * @return array Toy.
	 */
	public static function shape( array $raw ): array {
		$text = static function ( $v ): ?string {
			return is_scalar( $v ) && '' !== trim( (string) $v ) ? trim( (string) $v ) : null;
		};
		$num  = static function ( $v ) {
			return is_int( $v ) || is_float( $v ) ? $v : null;
		};
		return array(
			'toy'                 => true === ( $raw['toy'] ?? null ),
			'warnings'            => array_values( array_filter( (array) ( $raw['warnings'] ?? array() ), 'is_string' ) ),
			'minAgeMonths'        => $num( $raw['minAgeMonths'] ?? null ),
			'maxAgeMonths'        => $num( $raw['maxAgeMonths'] ?? null ),
			'chemicalMinAgeYears' => $num( $raw['chemicalMinAgeYears'] ?? null ),
			'otherWarnings'       => $text( $raw['otherWarnings'] ?? null ),
			'placedOnMarket'      => $text( $raw['placedOnMarket'] ?? null ),
			'dataCarrier'         => $text( $raw['dataCarrier'] ?? null ),
			'uniqueId'            => $text( $raw['uniqueId'] ?? null ),
		);
	}

	/**
	 * Writes the toy data (saved by the caller); a field without value is removed.
	 *
	 * @param \WC_Product $product Product.
	 * @param array       $toy     Toy.
	 */
	public static function write( $product, array $toy ): void {
		foreach ( self::KEYS as $field => $attr ) {
			$v     = $toy[ $field ] ?? null;
			$empty = null === $v || false === $v || array() === $v || '' === $v;
			if ( $empty ) {
				$product->delete_meta_data( AttributeSchema::metaKey( $attr ) );
			} else {
				$product->update_meta_data( AttributeSchema::metaKey( $attr ), AttributeSchema::encode( $v ) );
			}
		}
	}
}
