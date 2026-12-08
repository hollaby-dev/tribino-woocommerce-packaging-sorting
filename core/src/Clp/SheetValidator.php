<?php
/**
 * Form checks of a hazard sheet (T170, port of validateSheet of packages/clp/src/validate.ts).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Clp;

/**
 * Checks what the merchant copies from the SDS, never a classification (A3-clp.md 9 and 11):
 * one signal word, pictograms of Annex V, codes of the official tables in the right family,
 * fill-in of a statement (EUH208), more than six P, UFI format and check key. Thresholds and
 * lists from `controls()`, texts from the tables: no value of the law here. Same answers as the
 * TypeScript on the shared cases (tests/fixtures/clp-sheet-cases.json).
 */
final class SheetValidator {

	/**
	 * Placeholder of an official text ("Contains <name of sensitising substance>.").
	 */
	const FILL_IN = '/<[^<>]+>/';

	/**
	 * Tables.
	 *
	 * @var ClpData
	 */
	private $data;

	/**
	 * Validator on the tables of the plugin.
	 *
	 * @param ClpData $data Tables.
	 */
	public function __construct( ClpData $data ) {
		$this->data = $data;
	}

	/**
	 * Signal word as read -> `danger`, `attention`; `aucune`, `none` or '' -> null; false when unknown.
	 *
	 * @param string $raw Word in one of the 24 languages, or a value of `clp_signal_word`.
	 * @return string|null|false
	 */
	public function normalizeSignal( string $raw ) {
		$w = self::lower( trim( $raw ) );
		if ( '' === $w || 'aucune' === $w || 'none' === $w ) {
			return null;
		}
		if ( 'danger' === $w || 'attention' === $w ) {
			return $w;
		}
		foreach ( $this->data->allMentions() as $m ) {
			if ( self::lower( (string) $m['danger'] ) === $w ) {
				return 'danger';
			}
			if ( self::lower( (string) $m['attention'] ) === $w ) {
				return 'attention';
			}
		}
		return false;
	}

	/**
	 * "UFI: abcd-1234 efgh5678" -> "UFI: ABCD-1234-EFGH-5678"; null when not the Annex VIII format.
	 *
	 * @param string $raw UFI as typed.
	 * @return string|null
	 */
	public function normalizeUfi( string $raw ): ?string {
		$c      = $this->data->controls()['ufi'];
		$prefix = rtrim( (string) $c['prefixe'], ':' );
		$body   = (string) preg_replace( '/^' . preg_quote( $prefix, '/' ) . '\s*:?\s*/i', '', trim( $raw ) );
		$body   = strtoupper( (string) preg_replace( '/[\s-]/', '', $body ) );
		$length = (int) $c['caracteres'];
		if ( 1 !== preg_match( '/^[0-9A-Z]{' . $length . '}$/', $body ) ) {
			return null;
		}
		$size = intdiv( $length, (int) $c['groupes'] );
		return $c['prefixe'] . ' ' . implode( '-', str_split( $body, $size ) );
	}

	/**
	 * Check key of a well-formed UFI (ECHA developer manual, VAL002 and VAL003).
	 *
	 * @param string $ufi Normalised UFI.
	 * @return string|null `alphabet`, `checksum`, or null when consistent.
	 */
	public function ufiCheckError( string $ufi ): ?string {
		$c        = $this->data->controls()['ufi'];
		$alphabet = (string) $c['cle_de_controle']['alphabet'];
		$chars    = str_replace( '-', '', (string) preg_replace( '/^' . preg_quote( (string) $c['prefixe'], '/' ) . '\s*/', '', $ufi ) );
		$sum      = 0;
		foreach ( str_split( $chars ) as $i => $ch ) {
			$v = strpos( $alphabet, $ch );
			if ( false === $v ) {
				return 'alphabet';
			}
			$sum += ( $i + 1 ) * $v;
		}
		return 0 === $sum % (int) $c['cle_de_controle']['modulo'] ? null : 'checksum';
	}

	/**
	 * Nominal quantity in ml ("200 ml", "20 cl", "1,5 l"); null for a mass or an unreadable value.
	 *
	 * @param string|null $raw Quantity.
	 * @return float|null
	 */
	public static function nominalMl( ?string $raw ): ?float {
		if ( 1 !== preg_match( '/^\s*(\d+(?:[.,]\d+)?)\s*(ml|cl|dl|l)\b/i', (string) $raw, $m ) ) {
			return null;
		}
		$factor = array(
			'ml' => 1,
			'cl' => 10,
			'dl' => 100,
			'l'  => 1000,
		)[ strtolower( $m[2] ) ];
		return round( (float) str_replace( ',', '.', $m[1] ) * $factor * 1000 ) / 1000;
	}

	/**
	 * Checks a hazard sheet.
	 *
	 * @param array    $input Array( 'pictograms', 'signalWords', 'h', 'euh', 'p' => string[],
	 *                        'fillIns' => code => string, 'ufi', 'nominalQuantity', 'productType' => string ).
	 * @param string[] $langs Languages the block is shown in: a code without official text in one
	 *                        of them is reported (shown in English, never translated).
	 * @return array Array( 'ok' => bool, 'errors', 'warnings', 'notes' => issues, 'sheet' => normalised sheet ).
	 */
	public function validate( array $input, array $langs = array() ): array {
		$controls = $this->data->controls();
		$errors   = array();
		$warnings = array();
		$notes    = array();

		// One signal word (art. 20(3)).
		$signals = array();
		foreach ( (array) ( $input['signalWords'] ?? array() ) as $raw ) {
			$s = $this->normalizeSignal( (string) $raw );
			if ( false === $s ) {
				$errors[] = self::issue( 'signal_word_unknown', array( 'word' => trim( (string) $raw ) ) );
			} elseif ( null !== $s ) {
				$signals[ $s ] = true;
			}
		}
		if ( count( $signals ) > 1 ) {
			$errors[] = self::issue( 'signal_word_conflict' );
		}
		$signal = 1 === count( $signals ) ? (string) array_keys( $signals )[0] : null;

		// Pictograms of Annex V.
		$pictograms = array();
		foreach ( (array) ( $input['pictograms'] ?? array() ) as $raw ) {
			$code = (string) preg_replace( '/^GHS\s*/', 'GHS', strtoupper( trim( (string) $raw ) ) );
			if ( ! in_array( $code, (array) $controls['pictogrammes']['valeurs'], true ) ) {
				$errors[] = self::issue( 'pictogram_unknown', array( 'code' => trim( (string) $raw ) ) );
			} elseif ( ! in_array( $code, $pictograms, true ) ) {
				$pictograms[] = $code;
			}
		}

		// Codes: known in the official table, right family, no duplicate.
		$lists = array(
			'h'   => array(),
			'euh' => array(),
			'p'   => array(),
		);
		foreach ( array( 'h', 'euh', 'p' ) as $fam ) {
			foreach ( (array) ( $input[ $fam ] ?? array() ) as $raw ) {
				if ( '' === trim( (string) $raw ) ) {
					continue;
				}
				$code   = ClpData::normalizeCode( (string) $raw );
				$actual = ClpData::codeFamily( $code );
				if ( null === $this->data->text( $code, 'en' ) ) {
					$errors[] = self::issue( 'unknown_code', array( 'code' => $code ) );
					continue;
				}
				if ( $actual !== $fam ) {
					$errors[] = self::issue(
						'wrong_family',
						array(
							'code'   => $code,
							'family' => strtoupper( $fam ),
						)
					);
				}
				if ( in_array( $code, $lists[ $actual ], true ) ) {
					$warnings[] = self::issue( 'duplicate_code', array( 'code' => $code ) );
					continue;
				}
				$lists[ $actual ][] = $code;
			}
		}

		// Hazard classes: at least one H statement, except a mixture of art. 25(6) with EUH only.
		if ( ! $lists['h'] && ! $lists['euh'] ) {
			$errors[] = self::issue( 'no_hazard_statement' );
		}
		if ( $pictograms && ! $lists['h'] ) {
			$errors[] = self::issue( 'pictogram_without_statement', array( 'pictograms' => implode( ', ', $pictograms ) ) );
		}

		// Precedence of pictograms (art. 26(1)): a warning, the sheet copies the SDS.
		foreach ( (array) $controls['preseance_pictogrammes'] as $r ) {
			if ( in_array( $r['present'], $pictograms, true ) && in_array( $r['exclu'], $pictograms, true ) ) {
				$warnings[] = self::issue(
					'pictogram_precedence',
					array(
						'present'  => (string) $r['present'],
						'excluded' => (string) $r['exclu'],
						'scope'    => (string) $r['portee'],
						'source'   => (string) $r['source'],
					)
				);
			}
		}

		// Mandatory fill-in (EUH208: name of the substance).
		$all      = array_merge( $lists['h'], $lists['euh'], $lists['p'] );
		$fill_ins = array();
		$given    = (array) ( $input['fillIns'] ?? array() );
		foreach ( $all as $code ) {
			$en = $this->data->text( $code, 'en' );
			if ( 1 !== preg_match( self::FILL_IN, (string) $en['text'], $m ) ) {
				continue;
			}
			$value = trim( (string) ( $given[ $code ] ?? '' ) );
			if ( '' !== $value ) {
				$fill_ins[ $code ] = $value;
			} else {
				$errors[] = self::issue(
					'fill_in_missing',
					array(
						'code'        => $code,
						'placeholder' => $m[0],
					)
				);
			}
		}

		// Art. 28(3): more than six P (a combined code counts as one).
		$max = (int) $controls['conseils_p_max']['valeur'];
		if ( count( $lists['p'] ) > $max ) {
			$warnings[] = self::issue(
				'too_many_precautionary',
				array(
					'count' => (string) count( $lists['p'] ),
					'max'   => (string) $max,
				)
			);
		}

		// No official text in a language of the block (A3 9 case 8).
		foreach ( $langs as $lang ) {
			foreach ( $all as $code ) {
				$t = $this->data->text( $code, $lang );
				if ( null !== $t && $t['fallback'] ) {
					$warnings[] = self::issue(
						'no_official_text',
						array(
							'code' => $code,
							'lang' => $lang,
						)
					);
				}
			}
		}

		// UFI (Annex VIII, part A, 5.2).
		$ufi = null;
		$raw = isset( $input['ufi'] ) ? (string) $input['ufi'] : '';
		if ( '' !== trim( $raw ) ) {
			$ufi = $this->normalizeUfi( $raw );
			if ( null === $ufi ) {
				$errors[] = self::issue(
					'ufi_format',
					array(
						'ufi'    => trim( $raw ),
						'length' => (string) $controls['ufi']['caracteres'],
					)
				);
			} elseif ( null !== $this->ufiCheckError( $ufi ) ) {
				// Check key: a warning, the real label prevails (a typing error shows here).
				$warnings[] = self::issue( 'ufi_check', array( 'ufi' => $ufi ) );
			}
		}

		// Reminders without effect on publication.
		$quantity = isset( $input['nominalQuantity'] ) ? (string) $input['nominalQuantity'] : null;
		$ml       = self::nominalMl( $quantity );
		$small    = (int) $controls['petit_emballage_ml']['valeur'];
		if ( null !== $ml && $ml <= $small ) {
			$notes[] = self::issue(
				'small_package',
				array(
					'quantity' => trim( (string) $quantity ),
					'max'      => $small . ' ml',
				)
			);
		}
		if ( 1 === preg_match( '/cosm[eé]ti/iu', (string) ( $input['productType'] ?? '' ) ) ) {
			$notes[] = self::issue( 'cosmetics_regulation' );
		}

		return array(
			'ok'       => ! $errors,
			'errors'   => $errors,
			'warnings' => $warnings,
			'notes'    => $notes,
			'sheet'    => array(
				'pictograms' => $pictograms,
				'signal'     => $signal,
				'h'          => $lists['h'],
				'euh'        => $lists['euh'],
				'p'          => $lists['p'],
				'fillIns'    => $fill_ins,
				'ufi'        => $ufi,
				'nominalMl'  => $ml,
			),
		);
	}

	/**
	 * Issue with its translation key.
	 *
	 * @param string $code   Code.
	 * @param array  $params Parameters (strings).
	 * @return array
	 */
	private static function issue( string $code, array $params = array() ): array {
		return array(
			'code'   => $code,
			'key'    => 'clp.issue.' . $code,
			'params' => $params,
		);
	}

	/**
	 * Lower case of any language (toLocaleLowerCase of the TypeScript).
	 *
	 * @param string $s Text.
	 * @return string
	 */
	private static function lower( string $s ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
	}
}
