<?php
/**
 * "Hazard information" block of a validated sheet (T170, port of packages/clp/src/label.ts).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Clp;

/**
 * Elements of art. 17(1) d) to h) in the order of the article, then the UFI (art. 25(7)), in one
 * language: official texts only, never translated by the plugin (a code without text in the
 * language is shown in English, `fallback`). Supplier, nominal quantity and product identifier
 * come from the product and the store.
 */
final class Label {

	/**
	 * Label of a sheet in a language.
	 *
	 * @param array   $sheet `sheet` of SheetValidator::validate().
	 * @param string  $lang  Language.
	 * @param ClpData $data  Tables.
	 * @return array Array( 'lang', 'pictograms' => [ code, alt ], 'signal', 'h', 'p', 'euh' => lines, 'ufi' ).
	 */
	public static function render( array $sheet, string $lang, ClpData $data ): array {
		$fill_ins = (array) ( $sheet['fillIns'] ?? array() );
		$line     = static function ( string $code ) use ( $data, $lang, $fill_ins ): array {
			$t    = (array) $data->text( $code, $lang );
			$text = (string) $t['text'];
			if ( isset( $fill_ins[ $code ] ) ) {
				$text = (string) preg_replace( SheetValidator::FILL_IN, str_replace( array( '\\', '$' ), array( '\\\\', '\\$' ), (string) $fill_ins[ $code ] ), $text, 1 );
			}
			return array(
				'code'     => $code,
				'text'     => $text,
				'lang'     => $t['lang'],
				'fallback' => $t['fallback'],
			);
		};
		$mentions = $data->mentions( $lang ) ?? $data->mentions( 'en' );
		$signal   = $sheet['signal'] ?? null;
		return array(
			'lang'       => $lang,
			'pictograms' => array_map(
				static function ( $code ) use ( $data, $lang ) {
					return array(
						'code' => $code,
						'alt'  => $data->pictogramAlt( $code, $lang ),
					);
				},
				(array) ( $sheet['pictograms'] ?? array() )
			),
			'signal'     => null === $signal || null === $mentions ? null : (string) $mentions[ $signal ],
			'h'          => array_map( $line, (array) ( $sheet['h'] ?? array() ) ),
			'p'          => array_map( $line, (array) ( $sheet['p'] ?? array() ) ),
			'euh'        => array_map( $line, (array) ( $sheet['euh'] ?? array() ) ),
			'ufi'        => $sheet['ufi'] ?? null,
		);
	}

	/**
	 * Language shown and languages offered under a selector, from the languages of the CLP rule
	 * of the country and the language of the store. All required (BE: fr, nl, de): the store's
	 * first, the others under the selector. One suffices (LU: de or fr): the store's when it is
	 * one of them, else the merchant's choice, else the first; the others stay offered.
	 *
	 * @param string[]    $required     Languages of the country.
	 * @param bool        $one_suffices One of them is enough.
	 * @param string      $shop_lang    Language of the store.
	 * @param string|null $choice       Merchant's choice.
	 * @return array Array( 'shown' => string, 'others' => string[], 'allRequired' => bool ).
	 */
	public static function languages( array $required, bool $one_suffices, string $shop_lang, ?string $choice = null ): array {
		$pick = null;
		if ( $one_suffices && null !== $choice && in_array( $choice, $required, true ) ) {
			$pick = $choice;
		} elseif ( in_array( $shop_lang, $required, true ) ) {
			$pick = $shop_lang;
		} else {
			$pick = (string) reset( $required );
		}
		return array(
			'shown'       => $pick,
			'others'      => array_values(
				array_filter(
					$required,
					static function ( $l ) use ( $pick ) {
						return $l !== $pick;
					}
				)
			),
			'allRequired' => ! $one_suffices,
		);
	}
}
