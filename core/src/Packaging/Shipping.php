<?php
/**
 * Shipping packaging: boxes or bags picked by cart weight (T223).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Packaging;

/**
 * Pure port of apps/admin/src/routes/emballage/shipping-data.ts (T212): 1 to 3 boxes or bags, each
 * with its parts and a maximum cart weight in grams, and one default (above every limit, or cart
 * weight unknown). Ahead of the Shopify app, each part may carry its French Info-tri line, shown in
 * the cart line of France. Stored in the option `<prefix>_shipping`, boxes sorted by limit.
 */
final class Shipping {

	const FORMAT = 1;

	/** 1 to 3 shipping packagings (B-selection.md 4.3 point 2). */
	const MAX_BOXES = 3;

	/** Parts of a box at most. */
	const MAX_PARTS = 10;

	/** Weight units of WooCommerce (`woocommerce_weight_unit`) in grams. */
	const UNITS = array(
		'g'   => 1,
		'kg'  => 1000,
		'lbs' => 453.59237,
		'oz'  => 28.349523125,
	);

	/**
	 * Weight of the parcel (T350, `parcelWeight` of the Shopify app): `ships` false when nothing in
	 * the cart is shipped (digital products, services: no parcel line); an item that is not shipped
	 * does not count; a shipped item without a weight makes the weight unknown (null: the default
	 * box, never a box picked from the weighed items only).
	 *
	 * @param array $lines List of array( 'ships' => bool, 'grams' => grams of one unit or null, 'quantity' => int ).
	 * @return array Array( 'ships' => bool, 'grams' => int|null ).
	 */
	public static function parcelWeight( array $lines ): array {
		$ships   = false;
		$grams   = 0.0;
		$unknown = false;
		foreach ( $lines as $l ) {
			$qty = $l['quantity'] ?? 0;
			if ( empty( $l['ships'] ) || ! ( ( is_int( $qty ) || is_float( $qty ) ) && $qty > 0 ) ) {
				continue;
			}
			$ships = true;
			$g     = $l['grams'] ?? null;
			if ( ( is_int( $g ) || is_float( $g ) ) && is_finite( (float) $g ) && $g > 0 ) {
				$grams += $g * $qty;
			} else {
				$unknown = true;
			}
		}
		return array(
			'ships' => $ships,
			'grams' => $ships && ! $unknown ? (int) round( $grams ) : null,
		);
	}

	/**
	 * Box of a cart (port of `pickShippingPackaging`): the first, by increasing limit, whose limit
	 * (included) covers the weight; above every limit, or weight unknown (absent, not finite or
	 * 0 and below: a product without a weight weighs 0), the default. Null without any box.
	 *
	 * @param array|null     $config Configuration.
	 * @param int|float|null $grams  Cart weight in grams.
	 * @return array|null Box.
	 */
	public static function pick( ?array $config, $grams ): ?array {
		if ( null === $config || array() === (array) ( $config['boxes'] ?? array() ) ) {
			return null;
		}
		$boxes    = array_values( $config['boxes'] );
		$fallback = $boxes[ count( $boxes ) - 1 ];
		foreach ( $boxes as $b ) {
			if ( $b['id'] === $config['default'] ) {
				$fallback = $b;
				break;
			}
		}
		if ( ! ( is_int( $grams ) || is_float( $grams ) ) || ! is_finite( (float) $grams ) || $grams <= 0 ) {
			return $fallback;
		}
		$limited = array_values(
			array_filter(
				$boxes,
				static function ( $b ): bool {
					return null !== $b['max_grams'];
				}
			)
		);
		usort(
			$limited,
			static function ( $a, $b ): int {
				return $a['max_grams'] <=> $b['max_grams'];
			}
		);
		foreach ( $limited as $b ) {
			if ( $grams <= $b['max_grams'] ) {
				return $b;
			}
		}
		return $fallback;
	}

	/**
	 * Stored value read; null when absent or unreadable (the screen says which).
	 *
	 * @param mixed    $raw       Option value.
	 * @param string[] $materials Allowed codes (with "requested").
	 * @param string   $requested Code of "requested".
	 * @return array|null Configuration.
	 */
	public static function decode( $raw, array $materials, string $requested ): ?array {
		if ( ! is_array( $raw ) || self::FORMAT !== ( $raw['format'] ?? null ) || ! is_string( $raw['default'] ?? null ) ) {
			return null;
		}
		$list = $raw['boxes'] ?? null;
		if ( ! is_array( $list ) || array() === $list || count( $list ) > self::MAX_BOXES ) {
			return null;
		}
		$boxes = array();
		$found = false;
		foreach ( $list as $b ) {
			if ( ! is_array( $b ) || ! is_string( $b['id'] ?? null ) || ! is_string( $b['name'] ?? null ) || ! is_array( $b['parts'] ?? null ) ) {
				return null;
			}
			$max = $b['max_grams'] ?? null;
			if ( null !== $max && ( ! is_int( $max ) || $max <= 0 ) ) {
				return null;
			}
			$parts = array();
			foreach ( $b['parts'] as $p ) {
				if ( ! is_array( $p ) || ! is_string( $p['name'] ?? null ) || ! in_array( $p['material'] ?? null, $materials, true ) ) {
					return null;
				}
				$parts[] = array(
					'name'      => $p['name'],
					'material'  => $p['material'],
					'separable' => true === ( $p['separable'] ?? null ),
					'infoTri'   => is_string( $p['infoTri'] ?? null ) ? $p['infoTri'] : '',
				);
			}
			$found   = $found || $b['id'] === $raw['default'];
			$boxes[] = array(
				'id'        => $b['id'],
				'name'      => $b['name'],
				'max_grams' => $max,
				'parts'     => $parts,
				'missing'   => self::missingOf( $parts, $requested ),
			);
		}
		if ( ! $found ) {
			return null;
		}
		return array(
			'format'    => self::FORMAT,
			'default'   => $raw['default'],
			'boxes'     => $boxes,
			'materials' => is_string( $raw['materials'] ?? null ) ? $raw['materials'] : '',
		);
	}

	/**
	 * Parts "requested".
	 *
	 * @param array  $parts     Parts.
	 * @param string $requested Code.
	 * @return int Count.
	 */
	private static function missingOf( array $parts, string $requested ): int {
		$n = 0;
		foreach ( $parts as $p ) {
			$n += $requested === $p['material'] ? 1 : 0;
		}
		return $n;
	}

	/**
	 * Info-tri lines of a box, in the order of its parts.
	 *
	 * @param array $box Box.
	 * @return string[] Lines.
	 */
	public static function infoTriLines( array $box ): array {
		$out = array();
		foreach ( (array) $box['parts'] as $p ) {
			$line = Templates::line( (string) ( $p['infoTri'] ?? '' ) );
			if ( '' !== $line && ! Templates::incomplete( $line ) ) {
				$out[] = $line;
			}
		}
		return $out;
	}

	/**
	 * Grams in the unit of the store, as typed (3 decimals at most, decimal point).
	 *
	 * @param int|null $grams Grams.
	 * @param string   $unit  Unit.
	 * @return string Text.
	 */
	public static function weightText( ?int $grams, string $unit ): string {
		if ( null === $grams ) {
			return '';
		}
		$v = round( $grams / self::factor( $unit ), 3 );
		return floor( $v ) === $v ? (string) (int) $v : rtrim( rtrim( number_format( $v, 3, '.', '' ), '0' ), '.' );
	}

	/**
	 * Typed weight in whole grams: null when empty, NAN when unreadable or not above 0 (decimal
	 * comma accepted), as `parseWeight`.
	 *
	 * @param string $text Text.
	 * @param string $unit Unit.
	 * @return int|float|null Grams, NAN or null.
	 */
	public static function parseWeight( string $text, string $unit ) {
		$s = str_replace( ',', '.', trim( $text ) );
		if ( '' === $s ) {
			return null;
		}
		if ( 1 !== preg_match( '/^\d+(\.\d+)?$/', $s ) ) {
			return NAN;
		}
		$g = (int) round( (float) $s * self::factor( $unit ) );
		return $g > 0 ? $g : NAN;
	}

	/**
	 * Grams of a unit (unknown unit: kilogram, as the Shopify screen).
	 *
	 * @param string $unit Unit.
	 * @return float Factor.
	 */
	public static function factor( string $unit ): float {
		return (float) ( self::UNITS[ $unit ] ?? self::UNITS['kg'] );
	}

	/**
	 * Check of the form (port of `checkShipping`); `n` of the messages is the number on screen.
	 *
	 * @param array  $d         Draft: `boxes` (`id`, `name`, `max` as typed, `parts`), `default`.
	 * @param string $unit      Unit.
	 * @param string $requested Code of "requested".
	 * @return array Array( 'errors', 'warnings', 'ok' ).
	 */
	public static function check( array $d, string $unit, string $requested ): array {
		$errors   = array();
		$warnings = array();
		$boxes    = array_values( (array) $d['boxes'] );
		if ( count( $boxes ) > self::MAX_BOXES ) {
			$errors[] = self::issue( 'emballage.ship.issue.too_many', array( 'n' => (string) self::MAX_BOXES ) );
		}
		$names    = array();
		$limits   = array();
		$asked    = 0;
		$has_dflt = false;
		$lower    = static function ( string $s ): string {
			return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
		};
		foreach ( $boxes as $i => $b ) {
			$n        = (string) ( $i + 1 );
			$name     = trim( (string) $b['name'] );
			$has_dflt = $has_dflt || $b['id'] === $d['default'];
			if ( '' === $name ) {
				$errors[] = self::issue( 'emballage.ship.issue.name_missing', array( 'n' => $n ) );
			} elseif ( isset( $names[ $lower( $name ) ] ) ) {
				$errors[] = self::issue( 'emballage.ship.issue.name_taken', array( 'n' => $n ) );
			}
			$names[ $lower( $name ) ] = true;
			$g                        = self::parseWeight( (string) $b['max'], $unit );
			if ( is_float( $g ) && is_nan( $g ) ) {
				$errors[] = self::issue( 'emballage.ship.issue.weight_invalid', array( 'n' => $n ) );
			} elseif ( null === $g && $b['id'] !== $d['default'] ) {
				$errors[] = self::issue( 'emballage.ship.issue.weight_missing', array( 'n' => $n ) );
			} elseif ( null !== $g && isset( $limits[ $g ] ) ) {
				$errors[] = self::issue(
					'emballage.ship.issue.weight_same',
					array(
						'n' => $n,
						'm' => (string) ( $limits[ $g ] + 1 ),
					)
				);
			}
			if ( is_int( $g ) ) {
				$limits[ $g ] = $i;
			}
			$parts = array_values( (array) $b['parts'] );
			if ( array() === $parts ) {
				$errors[] = self::issue( 'emballage.ship.issue.parts_missing', array( 'n' => $n ) );
			}
			foreach ( $parts as $j => $p ) {
				$np = array(
					'n' => $n,
					'p' => (string) ( $j + 1 ),
				);
				if ( '' === trim( (string) $p['name'] ) ) {
					$errors[] = self::issue( 'emballage.ship.issue.part_name_missing', $np );
				}
				if ( '' === (string) $p['material'] ) {
					$errors[] = self::issue( 'emballage.ship.issue.part_material_missing', $np );
				}
				$asked += $requested === (string) $p['material'] ? 1 : 0;
			}
		}
		if ( array() !== $boxes && ! $has_dflt ) {
			$errors[] = self::issue( 'emballage.ship.issue.default_missing' );
		}
		if ( $asked > 0 ) {
			$warnings[] = self::issue( 1 === $asked ? 'emballage.ship.issue.requested.one' : 'emballage.ship.issue.requested', array( 'n' => (string) $asked ) );
		}
		return array(
			'errors'   => $errors,
			'warnings' => $warnings,
			'ok'       => array() === $errors,
		);
	}

	/**
	 * Checked draft to the stored value, boxes by increasing limit (none last); null without box.
	 *
	 * @param array  $d         Draft.
	 * @param string $unit      Unit.
	 * @param string $requested Code of "requested".
	 * @param string $version   Version of the material list.
	 * @return array|null Configuration.
	 */
	public static function fromDraft( array $d, string $unit, string $requested, string $version ): ?array {
		if ( array() === (array) $d['boxes'] ) {
			return null;
		}
		$boxes = array();
		foreach ( array_values( (array) $d['boxes'] ) as $b ) {
			$parts = array();
			foreach ( (array) $b['parts'] as $p ) {
				$parts[] = array(
					'name'      => trim( (string) $p['name'] ),
					'material'  => (string) $p['material'],
					'separable' => ! empty( $p['separable'] ),
					'infoTri'   => Templates::line( (string) ( $p['infoTri'] ?? '' ) ),
				);
			}
			$g       = self::parseWeight( (string) $b['max'], $unit );
			$boxes[] = array(
				'id'        => (string) $b['id'],
				'name'      => trim( (string) $b['name'] ),
				'max_grams' => is_int( $g ) ? $g : null,
				'parts'     => $parts,
				'missing'   => self::missingOf( $parts, $requested ),
			);
		}
		usort(
			$boxes,
			static function ( $a, $b ): int {
				return ( $a['max_grams'] ?? PHP_INT_MAX ) <=> ( $b['max_grams'] ?? PHP_INT_MAX );
			}
		);
		return array(
			'format'    => self::FORMAT,
			'default'   => (string) $d['default'],
			'boxes'     => $boxes,
			'materials' => $version,
		);
	}

	/**
	 * Draft of a stored value (weights in the unit of the store).
	 *
	 * @param array|null $c    Configuration.
	 * @param string     $unit Unit.
	 * @return array Draft.
	 */
	public static function draftOf( ?array $c, string $unit ): array {
		if ( null === $c ) {
			return array(
				'boxes'   => array(),
				'default' => '',
			);
		}
		$boxes = array();
		foreach ( $c['boxes'] as $b ) {
			$boxes[] = array(
				'id'    => $b['id'],
				'name'  => $b['name'],
				'max'   => self::weightText( $b['max_grams'], $unit ),
				'parts' => $b['parts'],
			);
		}
		return array(
			'boxes'   => $boxes,
			'default' => $c['default'],
		);
	}

	/**
	 * Steps the screen sums up: each limit, then the default (port of `shippingSteps`).
	 *
	 * @param array|null $c Configuration.
	 * @return array Array( 'steps' => list of array( 'box', 'upTo' ), 'fallback' => box or null ).
	 */
	public static function steps( ?array $c ): array {
		if ( null === $c ) {
			return array(
				'steps'    => array(),
				'fallback' => null,
			);
		}
		$steps = array();
		foreach ( $c['boxes'] as $b ) {
			if ( null !== $b['max_grams'] ) {
				$steps[] = array(
					'box'  => $b,
					'upTo' => $b['max_grams'],
				);
			}
		}
		usort(
			$steps,
			static function ( $a, $b ): int {
				return $a['upTo'] <=> $b['upTo'];
			}
		);
		return array(
			'steps'    => $steps,
			'fallback' => self::pick( $c, null ),
		);
	}

	/**
	 * An issue.
	 *
	 * @param string $key    Key.
	 * @param array  $params Params.
	 * @return array Issue.
	 */
	private static function issue( string $key, array $params = array() ): array {
		return array(
			'key'    => $key,
			'params' => $params,
		);
	}
}
