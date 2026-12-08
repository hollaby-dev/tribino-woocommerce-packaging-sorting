<?php
/**
 * Checks of the toy warnings (T206), port of packages/jouets (validate.ts, record.ts).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Toys;

/**
 * Pure. Ages and the combinations of warnings forbidden by Article 11(1) of Directive
 * 2009/48/EC (errors block the save; warnings and notes do not), then the data of Regulation
 * (EU) 2025/2509: date of placing on the market, digital product passport, regime of a day.
 * Same answers as the Shopify app, checked case by case on tests/fixtures/toys-cases.json
 * (tools/woo-toys-cases.ts). An issue is array( 'code', 'params' => name => string ).
 *
 * A toy is array( 'toy' => bool, 'warnings' => codes, 'minAgeMonths', 'maxAgeMonths',
 * 'chemicalMinAgeYears' (int|float|null), 'otherWarnings' => ?string, 'placedOnMarket',
 * 'dataCarrier', 'uniqueId' => ?string ).
 */
final class ToyValidator {

	/**
	 * Known codes kept once, in the order of Annex V; ages kept when they are numbers.
	 *
	 * @param array $input    Toy.
	 * @param array $controls Controls of ToyData.
	 * @return array Array( 'data' => toy, 'unknown' => typed codes, 'duplicates' => codes ).
	 */
	public static function normalize( array $input, array $controls ): array {
		$known      = (array) $controls['codes']['valeurs'];
		$seen       = array();
		$unknown    = array();
		$duplicates = array();
		foreach ( (array) ( $input['warnings'] ?? array() ) as $raw ) {
			$raw  = trim( (string) $raw );
			$code = strtolower( $raw );
			if ( '' === $code ) {
				continue;
			}
			if ( ! in_array( $code, $known, true ) ) {
				$unknown[] = $raw;
			} elseif ( isset( $seen[ $code ] ) ) {
				$duplicates[] = $code;
			} else {
				$seen[ $code ] = true;
			}
		}
		$other = trim( (string) ( $input['otherWarnings'] ?? '' ) );
		return array(
			'data'       => array(
				'toy'                 => true === ( $input['toy'] ?? null ),
				'warnings'            => array_values(
					array_filter(
						$known,
						static function ( $c ) use ( $seen ) {
							return isset( $seen[ $c ] );
						}
					)
				),
				'minAgeMonths'        => self::num( $input['minAgeMonths'] ?? null ),
				'maxAgeMonths'        => self::num( $input['maxAgeMonths'] ?? null ),
				'chemicalMinAgeYears' => self::num( $input['chemicalMinAgeYears'] ?? null ),
				'otherWarnings'       => '' !== $other ? $other : null,
			),
			'unknown'    => $unknown,
			'duplicates' => $duplicates,
		);
	}

	/**
	 * Why a warning cannot be ticked with these ages and warnings (Article 11(1)): an error
	 * code, or null when it is allowed. Greys out the box of the form.
	 *
	 * @param string $code     Code.
	 * @param array  $data     Normalised toy.
	 * @param array  $controls Controls.
	 * @return string|null Code of the reason.
	 */
	public static function blockedReason( string $code, array $data, array $controls ): ?string {
		$point1 = (array) $controls['moins_de_36_mois']['codes'];
		$months = (int) $controls['moins_de_36_mois']['mois'];
		$infant = (array) $controls['categories_moins_de_36_mois']['codes'];
		$min    = $data['minAgeMonths'];
		$max    = $data['maxAgeMonths'];
		if ( in_array( $code, $point1, true ) ) {
			if ( null !== $min && $min < $months ) {
				return 'under_36_months_min_age';
			}
			if ( null !== $max && $max < $months ) {
				return 'under_36_months_max_age';
			}
			if ( array() !== array_intersect( $data['warnings'], $infant ) ) {
				return 'under_36_months_with_infant_category';
			}
		}
		if ( in_array( $code, $infant, true ) ) {
			if ( null !== $min && $min >= $months ) {
				return 'infant_category_min_age';
			}
			if ( array() !== array_intersect( $data['warnings'], $point1 ) ) {
				return 'under_36_months_with_infant_category';
			}
		}
		return null;
	}

	/**
	 * Checks a toy.
	 *
	 * @param array $input    Toy.
	 * @param array $controls Controls.
	 * @return array Array( 'ok' => no error, 'data' => normalised toy, 'errors', 'warnings', 'notes' ).
	 */
	public static function validate( array $input, array $controls ): array {
		$n        = self::normalize( $input, $controls );
		$data     = $n['data'];
		$errors   = array();
		$warnings = array();
		$notes    = array();
		if ( ! $data['toy'] ) {
			return self::result( $data, $errors, $warnings, $notes );
		}
		$months = (string) $controls['moins_de_36_mois']['mois'];
		foreach ( $n['unknown'] as $code ) {
			$errors[] = self::issue( 'unknown_warning', array( 'code' => $code ) );
		}
		foreach ( $n['duplicates'] as $code ) {
			$warnings[] = self::issue( 'duplicate_warning', array( 'code' => $code ) );
		}

		// Ages: whole numbers from 0, the minimum under the maximum.
		$ages_ok = true;
		foreach ( array(
			'min'      => $data['minAgeMonths'],
			'max'      => $data['maxAgeMonths'],
			'chemical' => $data['chemicalMinAgeYears'],
		) as $field => $v ) {
			if ( ! self::isAge( $v ) ) {
				$errors[] = self::issue(
					'age_invalid',
					array(
						'field' => $field,
						'value' => self::str( $v ),
					)
				);
				$ages_ok  = false;
			}
		}
		$min = $data['minAgeMonths'];
		$max = $data['maxAgeMonths'];
		if ( $ages_ok && null !== $min && null !== $max && $min > $max ) {
			$errors[] = self::issue(
				'age_range',
				array(
					'min' => self::str( $min ),
					'max' => self::str( $max ),
				)
			);
		}
		if ( null === $min && null === $max ) {
			$warnings[] = self::issue( 'age_missing' );
		}

		// Article 11(1): each ticked warning in conflict with the age or another warning; a pair
		// in conflict gives one error, read from the warning of point 1.
		if ( $ages_ok ) {
			$point1   = (array) $controls['moins_de_36_mois']['codes'];
			$infant   = (array) $controls['categories_moins_de_36_mois']['codes'];
			$reported = array();
			foreach ( $data['warnings'] as $code ) {
				$reason = self::blockedReason( $code, $data, $controls );
				if ( null === $reason || isset( $reported[ $reason ] ) ) {
					continue;
				}
				$reported[ $reason ] = true;
				$params              = array(
					'code'   => $code,
					'months' => $months,
					'min'    => null === $min ? '' : self::str( $min ),
					'max'    => null === $max ? '' : self::str( $max ),
				);
				if ( 'under_36_months_with_infant_category' === $reason ) {
					$params['code']  = self::first( $data['warnings'], $point1 );
					$params['other'] = self::first( $data['warnings'], $infant );
				}
				$errors[] = self::issue( $reason, $params );
			}
		}

		$both = (array) $controls['formules_au_choix']['codes'];
		if ( array() === array_diff( $both, $data['warnings'] ) ) {
			$warnings[] = self::issue( 'both_point_1_wordings', array( 'kept' => (string) $both[0] ) );
		}

		// Point 4: age set by the manufacturer, consistent with the minimum age of the user.
		$chemical = (string) $controls['age_fabricant']['code'];
		$years    = $data['chemicalMinAgeYears'];
		if ( in_array( $chemical, $data['warnings'], true ) ) {
			if ( null === $years || $years < 1 ) {
				$errors[] = self::issue( 'chemical_age_missing' );
			} elseif ( $ages_ok && null !== $min && $min < $years * 12 ) {
				$errors[] = self::issue(
					'chemical_age_conflict',
					array(
						'years' => self::str( $years ),
						'min'   => self::str( $min ),
					)
				);
			}
		} elseif ( null !== $years ) {
			$warnings[] = self::issue( 'chemical_age_unused' );
		}

		// Point 1: short indication of the hazard (it may be in the instructions for use).
		if ( array() !== array_intersect( $data['warnings'], (array) $controls['indication_du_danger']['codes'] ) && null === $data['otherWarnings'] ) {
			$notes[] = self::issue( 'hazard_indication' );
		}
		return self::result( $data, $errors, $warnings, $notes );
	}

	/**
	 * Whether a string is a date YYYY-MM-DD.
	 *
	 * @param string $s Text.
	 * @return bool
	 */
	public static function isIsoDate( string $s ): bool {
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m ) ) {
			return false;
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/**
	 * Whether a string is an https address with a host name.
	 *
	 * @param string $s Text.
	 * @return bool
	 */
	public static function isHttpsUrl( string $s ): bool {
		return 1 === preg_match( '#^https://[^\s/]+\.[^\s]+$#i', $s );
	}

	/**
	 * Regime of a day: the regulation from its date, except for a toy placed on the market
	 * before it (Article 57(1)), which keeps the directive. Without a date: the directive.
	 *
	 * @param string|null $placed          Date of placing on the market.
	 * @param string      $today           YYYY-MM-DD.
	 * @param string|null $regulation_date First day of the regulation.
	 * @return string ToyData::DIRECTIVE or ToyData::REGULATION.
	 */
	public static function regime( ?string $placed, string $today, ?string $regulation_date ): string {
		if ( null === $regulation_date || '' === $regulation_date || $today < $regulation_date ) {
			return ToyData::DIRECTIVE;
		}
		if ( null !== $placed && self::isIsoDate( $placed ) && $placed < $regulation_date ) {
			return ToyData::DIRECTIVE;
		}
		return ToyData::REGULATION;
	}

	/**
	 * What the customer sees of the passport: the data carrier (https), else the identifier.
	 *
	 * @param array $toy Toy.
	 * @return string `data_carrier`, `identifier` or `missing`.
	 */
	public static function passportStatus( array $toy ): string {
		$carrier = (string) ( $toy['dataCarrier'] ?? '' );
		if ( '' !== $carrier && self::isHttpsUrl( $carrier ) ) {
			return 'data_carrier';
		}
		return '' !== (string) ( $toy['uniqueId'] ?? '' ) ? 'identifier' : 'missing';
	}

	/**
	 * Whether the toy will need a passport: not when placed on the market before the regulation.
	 *
	 * @param array       $toy             Toy.
	 * @param string|null $regulation_date First day of the regulation.
	 * @return bool
	 */
	public static function needsPassport( array $toy, ?string $regulation_date ): bool {
		$placed = (string) ( $toy['placedOnMarket'] ?? '' );
		return ! ( null !== $regulation_date && '' !== $regulation_date && '' !== $placed && self::isIsoDate( $placed ) && $placed < $regulation_date );
	}

	/**
	 * First day the form shows the passport unasked: 1 January of the year before the regulation.
	 *
	 * @param string|null $regulation_date First day of the regulation.
	 * @return string|null YYYY-MM-DD.
	 */
	public static function passportUiFrom( ?string $regulation_date ): ?string {
		if ( null === $regulation_date || ! self::isIsoDate( $regulation_date ) ) {
			return null;
		}
		return ( (int) substr( $regulation_date, 0, 4 ) - 1 ) . '-01-01';
	}

	/**
	 * Checks of the data of the regulation: date and address readable (errors); when it applies,
	 * minimum age (warning); when it applies or the form shows the passport, missing passport
	 * (warning: a missing passport never hides the safety warnings).
	 *
	 * @param array       $toy             Toy.
	 * @param string      $regime          Regime of the day.
	 * @param bool        $passport        The form shows the passport.
	 * @param string|null $regulation_date First day of the regulation.
	 * @return array Array( 'errors', 'warnings' ).
	 */
	public static function recordIssues( array $toy, string $regime, bool $passport, ?string $regulation_date ): array {
		$errors   = array();
		$warnings = array();
		$placed   = (string) ( $toy['placedOnMarket'] ?? '' );
		$carrier  = (string) ( $toy['dataCarrier'] ?? '' );
		if ( '' !== $placed && ! self::isIsoDate( $placed ) ) {
			$errors[] = self::issue( 'placed_date_invalid', array( 'value' => $placed ) );
		}
		if ( '' !== $carrier && ! self::isHttpsUrl( $carrier ) ) {
			$errors[] = self::issue( 'data_carrier_not_https', array( 'value' => $carrier ) );
		}
		if ( ToyData::REGULATION === $regime && null === ( $toy['minAgeMonths'] ?? null ) ) {
			$warnings[] = self::issue( 'age_min_required' );
		}
		$shown = ToyData::REGULATION === $regime || ( $passport && self::needsPassport( $toy, $regulation_date ) );
		if ( $shown && 'missing' === self::passportStatus( $toy ) ) {
			$warnings[] = self::issue( 'passport_missing' );
		}
		return array(
			'errors'   => $errors,
			'warnings' => $warnings,
		);
	}

	/**
	 * An issue.
	 *
	 * @param string $code   Code.
	 * @param array  $params Name => string.
	 * @return array Issue.
	 */
	private static function issue( string $code, array $params = array() ): array {
		return array(
			'code'   => $code,
			'params' => $params,
		);
	}

	/**
	 * Result of validate().
	 *
	 * @param array $data     Toy.
	 * @param array $errors   Errors.
	 * @param array $warnings Warnings.
	 * @param array $notes    Notes.
	 * @return array Result.
	 */
	private static function result( array $data, array $errors, array $warnings, array $notes ): array {
		return array(
			'ok'       => array() === $errors,
			'data'     => $data,
			'errors'   => $errors,
			'warnings' => $warnings,
			'notes'    => $notes,
		);
	}

	/**
	 * A number (int or float, not NaN), else null.
	 *
	 * @param mixed $v Value.
	 * @return int|float|null
	 */
	private static function num( $v ) {
		return ( is_int( $v ) || ( is_float( $v ) && ! is_nan( $v ) ) ) ? $v : null;
	}

	/**
	 * Null, or a whole number from 0.
	 *
	 * @param int|float|null $v Value.
	 * @return bool
	 */
	private static function isAge( $v ): bool {
		return null === $v || ( ( is_int( $v ) || floor( $v ) === $v ) && $v >= 0 );
	}

	/**
	 * A number as JavaScript writes it (36, 1.5, -1).
	 *
	 * @param int|float $v Number.
	 * @return string Text.
	 */
	private static function str( $v ): string {
		return is_float( $v ) && floor( $v ) === $v && abs( $v ) < 1e15 ? (string) (int) $v : (string) $v;
	}

	/**
	 * First warning of a list that belongs to a group.
	 *
	 * @param string[] $warnings Warnings.
	 * @param string[] $group    Group.
	 * @return string Code.
	 */
	private static function first( array $warnings, array $group ): string {
		foreach ( $warnings as $w ) {
			if ( in_array( $w, $group, true ) ) {
				return $w;
			}
		}
		return '';
	}
}
