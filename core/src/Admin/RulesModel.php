<?php
/**
 * Rules screen of the deposit plugin (T323): the rules of the chosen countries, read from the
 * sub-bundle only.
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Admin;

/**
 * Port of `rulesView` of the Shopify screen E8 (`apps/admin/src/routes/consigne/rules-data.ts`,
 * T081), limited to the countries the merchant chose (the others are listed at step 1).
 * Everything comes from the rules: amounts, containers, VAT, dates, versions, sources; the
 * screen only translates the codes. Pure, tested by PHPUnit.
 */
final class RulesModel {

	/**
	 * Country of a jurisdiction (`GB-WLS` is shown under `GB`).
	 *
	 * @param string $jurisdiction Jurisdiction.
	 * @return string Country code.
	 */
	public static function countryOf( string $jurisdiction ): string {
		return strtoupper( substr( $jurisdiction, 0, 2 ) );
	}

	/**
	 * Whether a rule is in force on a day.
	 *
	 * @param array  $rule CompiledRule.
	 * @param string $day  YYYY-MM-DD.
	 * @return bool In force.
	 */
	private static function inForce( array $rule, string $day ): bool {
		$to = $rule['validTo'] ?? null;
		return (string) $rule['validFrom'] <= $day && ( null === $to || $day <= (string) $to );
	}

	/**
	 * What the screen shows of a rule.
	 *
	 * @param array  $rule  CompiledRule.
	 * @param string $today YYYY-MM-DD.
	 * @return array Sheet: id, version, label (language => text), amounts (list of container,
	 *               amount), currency, amountSource, taxMode, includesVat, vat (rates in force
	 *               today: standard, reduced, or null), placements, typeMention, proof, source,
	 *               extraSources, verifiedOn, validFrom, validTo, replaces.
	 */
	public static function sheet( array $rule, string $today ): array {
		$fee     = (array) ( $rule['fee'] ?? array() );
		$meta    = (array) ( $rule['meta'] ?? array() );
		$amounts = array();
		foreach ( (array) ( $fee['schedule'] ?? array() ) as $entry ) {
			$codes = ( 'container' === ( $entry['when']['attribute'] ?? null ) ) ? (array) ( $entry['when']['values'] ?? array() ) : array( '' );
			foreach ( $codes as $code ) {
				$amounts[] = array(
					'container' => (string) $code,
					'amount'    => (string) $entry['amount'],
				);
			}
		}
		$vat = null;
		foreach ( (array) ( $fee['vatRates'] ?? array() ) as $r ) {
			if ( (string) ( $r['from'] ?? '' ) <= $today && ( null === ( $r['to'] ?? null ) || $today <= (string) $r['to'] ) ) {
				$vat = array(
					'standard' => isset( $r['standard'] ) ? (string) $r['standard'] : null,
					'reduced'  => isset( $r['reduced'] ) ? (string) $r['reduced'] : null,
				);
			}
		}
		$extra = array_values(
			array_filter(
				(array) ( $meta['extraSources'] ?? array() ),
				static function ( $u ): bool {
					return is_string( $u ) && 0 === strpos( $u, 'https://' );
				}
			)
		);
		return array(
			'id'           => (string) $rule['id'],
			'version'      => (int) $rule['version'],
			'label'        => (array) ( $fee['label'] ?? array() ),
			'amounts'      => $amounts,
			'currency'     => isset( $fee['currency'] ) ? (string) $fee['currency'] : null,
			'amountSource' => isset( $meta['amountSource'] ) ? (string) $meta['amountSource'] : null,
			'taxMode'      => isset( $fee['taxMode'] ) ? (string) $fee['taxMode'] : null,
			'includesVat'  => ! empty( $fee['amountIncludesTax'] ) || ! empty( $meta['amountIncludesVat'] ),
			'vat'          => $vat,
			'placements'   => array_values( (array) ( $rule['display']['placements'] ?? array() ) ),
			'typeMention'  => isset( $meta['display']['typeMention']['text'] ) ? (string) $meta['display']['typeMention']['text'] : null,
			'proof'        => isset( $meta['proof'] ) ? (string) $meta['proof'] : null,
			'source'       => (string) ( $meta['source'] ?? '' ),
			'extraSources' => $extra,
			'verifiedOn'   => (string) ( $meta['verifiedOn'] ?? '' ),
			'validFrom'    => (string) $rule['validFrom'],
			'validTo'      => isset( $rule['validTo'] ) ? (string) $rule['validTo'] : null,
			'replaces'     => isset( $meta['replaces']['version'] ) ? (int) $meta['replaces']['version'] : null,
		);
	}

	/**
	 * Label of a sheet in a language, then English, then the first one, then the id.
	 *
	 * @param array  $sheet    Sheet.
	 * @param string $language Two letters.
	 * @return string Label.
	 */
	public static function label( array $sheet, string $language ): string {
		$labels = $sheet['label'];
		if ( isset( $labels[ $language ] ) ) {
			return (string) $labels[ $language ];
		}
		if ( isset( $labels['en'] ) ) {
			return (string) $labels['en'];
		}
		return $labels ? (string) reset( $labels ) : $sheet['id'];
	}

	/**
	 * The chosen countries, each with its rules in force, its planned changes and the rules
	 * being prepared (`pending`: not complete, never applied).
	 *
	 * @param array    $rules     CompiledRule of the sub-bundle (all statuses).
	 * @param array    $pending   `pending` of the sub-bundle.
	 * @param string[] $countries Chosen countries, in the order of the settings.
	 * @param string   $today     YYYY-MM-DD.
	 * @return array List of array( 'country', 'current' => sheets, 'upcoming' => list of
	 *               array( 'kind' => 'starts'|'version'|'ends', 'date', 'sheet' ), 'pending' =>
	 *               list of array( 'id', 'version', 'validFrom', 'missing', 'source' ) ).
	 */
	public static function view( array $rules, array $pending, array $countries, string $today ): array {
		$out = array();
		foreach ( $countries as $country ) {
			$mine     = array_values(
				array_filter(
					$rules,
					static function ( array $r ) use ( $country ): bool {
						return self::countryOf( (string) $r['jurisdiction'] ) === $country;
					}
				)
			);
			$current  = array();
			$upcoming = array();
			foreach ( $mine as $r ) {
				$status = $r['meta']['status'] ?? null;
				if ( 'active' === $status && self::inForce( $r, $today ) ) {
					$current[] = self::sheet( $r, $today );
				}
			}
			$current_ids = array_column( $current, 'id' );
			foreach ( $mine as $r ) {
				$status = $r['meta']['status'] ?? null;
				if ( in_array( $status, array( 'active', 'planned' ), true ) && (string) $r['validFrom'] > $today ) {
					$upcoming[] = array(
						'kind'  => in_array( (string) $r['id'], $current_ids, true ) ? 'version' : 'starts',
						'date'  => (string) $r['validFrom'],
						'sheet' => self::sheet( $r, (string) $r['validFrom'] ),
					);
				}
			}
			$starting = array_map(
				static function ( array $u ): string {
					return $u['sheet']['id'];
				},
				$upcoming
			);
			foreach ( $current as $s ) {
				if ( null !== $s['validTo'] && ! in_array( $s['id'], $starting, true ) ) {
					$upcoming[] = array(
						'kind'  => 'ends',
						'date'  => $s['validTo'],
						'sheet' => $s,
					);
				}
			}
			usort(
				$upcoming,
				static function ( array $a, array $b ): int {
					return strcmp( $a['date'], $b['date'] );
				}
			);
			$prepared = array();
			foreach ( $pending as $p ) {
				if ( self::countryOf( (string) ( $p['jurisdiction'] ?? '' ) ) !== $country ) {
					continue;
				}
				$prepared[] = array(
					'id'        => (string) $p['id'],
					'version'   => (int) ( $p['version'] ?? 0 ),
					'validFrom' => isset( $p['validFrom'] ) ? (string) $p['validFrom'] : null,
					'missing'   => array_values( (array) ( $p['missing'] ?? array() ) ),
					'source'    => (string) ( $p['meta']['source'] ?? '' ),
				);
			}
			$out[] = array(
				'country'  => $country,
				'current'  => $current,
				'upcoming' => $upcoming,
				'pending'  => $prepared,
			);
		}
		return $out;
	}
}
