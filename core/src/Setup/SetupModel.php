<?php
/**
 * Choices of the setup assistant, read in the rules (docs/03-woocommerce.md 3.10).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Setup;

/**
 * Pure functions behind the setup screen: which countries the rules cover, which ones to tick
 * for this store, which rules may charge, and the product attributes the merchant fills in
 * (read in the selections of the rules, never written in the code).
 */
final class SetupModel {

	/**
	 * Country of a jurisdiction (`GB-WLS` gives `GB`).
	 *
	 * @param string $jurisdiction Jurisdiction of a rule.
	 * @return string ISO 3166-1 alpha-2.
	 */
	public static function countryOf( string $jurisdiction ): string {
		return strtoupper( substr( $jurisdiction, 0, 2 ) );
	}

	/**
	 * Rule the merchant may choose: verified and in force (`active`), or verified and starting
	 * at a known date (`planned`, the UK from 2027-10-01, T138). Never `to_verify`.
	 *
	 * @param array $r Rule of the bundle.
	 * @return bool
	 */
	public static function isOffered( array $r ): bool {
		return in_array( $r['meta']['status'] ?? null, array( 'active', 'planned' ), true );
	}

	/**
	 * Countries with at least one rule to offer (`isOffered`): a planned country is chosen
	 * before its date to prepare the containers, the engine charges nothing before `validFrom`.
	 *
	 * @param array $rules Rules of the bundle.
	 * @return string[] Sorted country codes.
	 */
	public static function coveredCountries( array $rules ): array {
		$out = array();
		foreach ( $rules as $r ) {
			if ( self::isOffered( $r ) && is_string( $r['jurisdiction'] ?? null ) ) {
				$out[ self::countryOf( $r['jurisdiction'] ) ] = true;
			}
		}
		$out = array_keys( $out );
		sort( $out );
		return $out;
	}

	/**
	 * The country boxes of the first step: store country first (ticked when covered), then
	 * the covered countries the store sells or ships to (proposed, not ticked), then the
	 * others. A saved choice wins over the detection.
	 *
	 * @param string[]      $covered Covered countries.
	 * @param string        $base    Country of the store address.
	 * @param string[]      $selling Countries the store sells or ships to ([] when "all").
	 * @param string[]|null $saved   Countries saved before, null on a new install.
	 * @return array List of array( 'code' => string, 'checked' => bool, 'proposed' => bool ).
	 */
	public static function countryChoices( array $covered, string $base, array $selling, ?array $saved ): array {
		$rank = static function ( string $c ) use ( $base, $selling ): int {
			if ( $c === $base ) {
				return 0;
			}
			return in_array( $c, $selling, true ) ? 1 : 2;
		};
		$list = $covered;
		usort(
			$list,
			static function ( string $a, string $b ) use ( $rank ): int {
				return array( $rank( $a ), $a ) <=> array( $rank( $b ), $b );
			}
		);
		$out = array();
		foreach ( $list as $c ) {
			$out[] = array(
				'code'     => $c,
				'checked'  => null === $saved ? $c === $base : in_array( $c, $saved, true ),
				'proposed' => $c !== $base && in_array( $c, $selling, true ),
			);
		}
		return $out;
	}

	/**
	 * Keeps the covered countries of a submitted list, once, sorted.
	 *
	 * @param mixed    $asked   Submitted value.
	 * @param string[] $covered Covered countries.
	 * @return string[] Countries.
	 */
	public static function sanitizeCountries( $asked, array $covered ): array {
		$out = array_values( array_intersect( $covered, is_array( $asked ) ? array_map( 'strval', $asked ) : array() ) );
		sort( $out );
		return $out;
	}

	/**
	 * Rules that may charge: none before activation, then those of the chosen countries.
	 *
	 * @param array $rules    Rules of the bundle.
	 * @param array $settings Array( 'countries' => string[], 'activatedAt' => ?string ).
	 * @return array Rules.
	 */
	public static function billableRules( array $rules, array $settings ): array {
		if ( empty( $settings['activatedAt'] ) ) {
			return array();
		}
		$countries = (array) ( $settings['countries'] ?? array() );
		return array_values(
			array_filter(
				$rules,
				static function ( $r ) use ( $countries ): bool {
					return is_string( $r['jurisdiction'] ?? null ) && in_array( self::countryOf( $r['jurisdiction'] ), $countries, true );
				}
			)
		);
	}

	/**
	 * Countries in preparation (T138, B-selection.md 2.3): no rule of the country in force at
	 * the date, but one to offer that starts later. The deposit is charged from that day on,
	 * without any action; until then the merchant prepares the containers.
	 *
	 * @param array    $rules     Rules of the bundle.
	 * @param string[] $countries Countries (chosen, or offered at step 1).
	 * @param string   $today     YYYY-MM-DD.
	 * @return array Country => array( 'from' => YYYY-MM-DD, 'days' => int ), in the order of $countries.
	 */
	public static function preparing( array $rules, array $countries, string $today ): array {
		$out = array();
		foreach ( $countries as $country ) {
			$in_force = false;
			$from     = null;
			foreach ( $rules as $r ) {
				if ( ! self::isOffered( $r ) || ! is_string( $r['jurisdiction'] ?? null ) || self::countryOf( $r['jurisdiction'] ) !== $country ) {
					continue;
				}
				$start = is_string( $r['validFrom'] ?? null ) ? $r['validFrom'] : null;
				$end   = is_string( $r['validTo'] ?? null ) ? $r['validTo'] : null;
				if ( null !== $start && $start > $today ) {
					$from = null === $from || $start < $from ? $start : $from;
				} elseif ( null === $end || $end >= $today ) {
					$in_force = true;
				}
			}
			if ( ! $in_force && null !== $from ) {
				$days            = (int) round( ( strtotime( $from . ' 00:00:00 UTC' ) - strtotime( $today . ' 00:00:00 UTC' ) ) / 86400 );
				$out[ $country ] = array(
					'from' => $from,
					'days' => $days,
				);
			}
		}
		return $out;
	}

	/**
	 * Chosen countries whose deposit is set in another currency than the store's (T324).
	 *
	 * WooCommerce has one currency per store and no exchange rate in its core, so the engine
	 * charges nothing for such a rule (`currency_mismatch`, docs/03-woocommerce.md 3.12 T11):
	 * the merchant must be told, at step 3 and on the dashboard.
	 *
	 * @param array    $rules     Rules of the bundle.
	 * @param string[] $countries Chosen countries.
	 * @param string   $currency  Currency of the store.
	 * @param string   $today     YYYY-MM-DD: rules in force that day, or starting later.
	 * @return array Country => currencies of its deposit (sorted), in the order of $countries.
	 */
	public static function currencyMismatch( array $rules, array $countries, string $currency, string $today ): array {
		$out = array();
		foreach ( $countries as $country ) {
			$found = array();
			foreach ( $rules as $r ) {
				$fee_currency = $r['fee']['currency'] ?? null;
				if ( ! is_string( $fee_currency ) || ! is_string( $r['jurisdiction'] ?? null ) || self::countryOf( $r['jurisdiction'] ) !== $country ) {
					continue;
				}
				if ( ! self::isOffered( $r ) || ( null !== ( $r['validTo'] ?? null ) && (string) $r['validTo'] < $today ) ) {
					continue;
				}
				if ( strtoupper( $fee_currency ) !== strtoupper( $currency ) ) {
					$found[ strtoupper( $fee_currency ) ] = true;
				}
			}
			if ( $found ) {
				$codes = array_keys( $found );
				sort( $codes );
				$out[ $country ] = $codes;
			}
		}
		return $out;
	}

	/**
	 * Containers the rules of the chosen countries ask for, in the order of the catalogue.
	 *
	 * @param array    $rules      Rules of the bundle.
	 * @param array    $containers Catalogue: code => array( 'pays', 'usage', 'materiaux', 'volume_ml' ).
	 * @param string[] $countries  Chosen countries.
	 * @return string[] Container codes.
	 */
	public static function containersFor( array $rules, array $containers, array $countries ): array {
		$wanted = array();
		foreach ( $rules as $r ) {
			if ( ! is_string( $r['jurisdiction'] ?? null ) || ! in_array( self::countryOf( $r['jurisdiction'] ), $countries, true ) ) {
				continue;
			}
			foreach ( self::conditions( $r ) as $c ) {
				if ( preg_match( '/^container(_\d+)?$/', (string) ( $c['attribute'] ?? '' ) ) ) {
					foreach ( (array) ( $c['values'] ?? array() ) as $v ) {
						$wanted[ (string) $v ] = true;
					}
				}
			}
		}
		return array_values(
			array_filter(
				array_keys( $containers ),
				static function ( $code ) use ( $wanted ): bool {
					return isset( $wanted[ $code ] );
				}
			)
		);
	}

	/**
	 * Product attributes for the chosen countries: each container attribute of the selections
	 * (`container`, `container_2`) with its number per unit (multiplier of the rule and the same
	 * suffix), then the other attributes (`exempt`). Labels come from `$label`.
	 *
	 * @param array    $rules      Rules of the bundle.
	 * @param array    $containers Catalogue.
	 * @param string[] $countries  Chosen countries.
	 * @param callable $label      Function( string $kind, string $key ): string, kinds `attribute`
	 *                             (attribute key) and `container` (container code).
	 * @return array Definitions for AttributeSchema ([] when no country is chosen).
	 */
	public static function attributeDefinitions( array $rules, array $containers, array $countries, callable $label ): array {
		$codes = self::containersFor( $rules, $containers, $countries );
		if ( ! $codes ) {
			return array();
		}
		$options = array();
		foreach ( $codes as $code ) {
			$options[ $code ] = $label( 'container', $code );
		}
		$container_keys = array();
		$other          = array();
		$multiplier     = null;
		foreach ( $rules as $r ) {
			if ( ! is_string( $r['jurisdiction'] ?? null ) || ! in_array( self::countryOf( $r['jurisdiction'] ), $countries, true ) ) {
				continue;
			}
			$multiplier = $multiplier ?? ( is_string( $r['multiplier'] ?? null ) ? $r['multiplier'] : null );
			foreach ( self::conditions( $r ) as $c ) {
				$key = (string) ( $c['attribute'] ?? '' );
				if ( preg_match( '/^container(_\d+)?$/', $key ) ) {
					$container_keys[ $key ] = true;
				} elseif ( preg_match( '/^[a-z][a-z0-9_]*$/', $key ) ) {
					$other[ $key ] = $c['values'] ?? array();
				}
			}
		}
		ksort( $container_keys );
		$out = array();
		foreach ( array_keys( $container_keys ) as $key ) {
			$out[ $key ] = array(
				'type'    => 'choice',
				'label'   => $label( 'attribute', $key ),
				'options' => $options,
			);
			if ( null !== $multiplier ) {
				$per         = $multiplier . substr( $key, strlen( 'container' ) );
				$out[ $per ] = array(
					'type'  => 'integer',
					'label' => $label( 'attribute', $per ),
					'min'   => 1,
					'max'   => 200,
				);
			}
		}
		ksort( $other );
		foreach ( $other as $key => $values ) {
			$out[ $key ] = array(
				'type'  => array( true ) === array_values( (array) $values ) ? 'boolean' : 'text',
				'label' => $label( 'attribute', $key ),
			);
		}
		return $out;
	}

	/**
	 * Conditions of the selection of a rule (`all`, `any`, `exclude`).
	 *
	 * @param array $rule Rule.
	 * @return array Conditions.
	 */
	private static function conditions( array $rule ): array {
		$out = array();
		foreach ( array( 'all', 'any', 'exclude' ) as $k ) {
			foreach ( (array) ( $rule['selection'][ $k ] ?? array() ) as $c ) {
				if ( is_array( $c ) ) {
					$out[] = $c;
				}
			}
		}
		return $out;
	}
}
