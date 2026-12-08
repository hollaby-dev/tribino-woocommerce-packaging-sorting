<?php
/**
 * UK postcode, without the table of the nations (T138, port of packages/engine/src/uk-postcode.ts).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Engine;

/**
 * WooCommerce has no state for the United Kingdom, so a UK address reaches the engine without a
 * nation: the national rule `gb-drs-2027` applies (`unknownSubdivision: apply`, same 20 p in the
 * four nations). Only Wales changes the rule (`gb-wls-drs-2027`, glass at 0 p, own operator, the
 * export by nation): like the Shopify point of sale (T297), the nation is set only when the
 * postcode is in Wales without doubt. Border areas (CH, LL, NP, SY, HR3, HR5, LD7, LD8) stay
 * without nation, never blocking. Same cases as the TypeScript (`tests/fixtures/uk-wales-cases.json`,
 * read by both test suites).
 */
final class UkPostcode {

	/**
	 * Outward code (`SW1A` of `SW1A 1AA`); a partial code is taken as is.
	 *
	 * @param string $postcode Postcode as typed.
	 * @return string|null Outward code, null when not a UK postcode.
	 */
	public static function outwardCode( string $postcode ): ?string {
		$s = strtoupper( (string) preg_replace( '/\s+/', '', $postcode ) );
		if ( 1 === preg_match( '/^[A-Z]{1,2}(?:\d[A-Z]?|\d\d)\d[A-Z]{2}$/', $s ) ) {
			return substr( $s, 0, -3 );
		}
		return 1 === preg_match( '/^[A-Z]{1,2}(?:\d[A-Z]?|\d\d)$/', $s ) ? $s : null;
	}

	/**
	 * Wales without doubt: areas CF, SA and LD except LD7 and LD8 (districts across the border).
	 *
	 * @param string|null $postcode Postcode.
	 * @return bool
	 */
	public static function walesCertain( ?string $postcode ): bool {
		$o = null === $postcode ? null : self::outwardCode( $postcode );
		return null !== $o && 1 === preg_match( '/^(?:CF|SA|LD)\d/', $o ) && 'LD7' !== $o && 'LD8' !== $o;
	}
}
