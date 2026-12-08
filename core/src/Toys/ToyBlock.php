<?php
/**
 * "Toy safety warnings" block of the product page (T206, B-selection.md 6.4).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Toys;

/**
 * Pure (escaping only). Same content as the theme block of the Shopify app: in each language of
 * the delivery country, the word "Warning" (Article 11(2)) then the official wordings of the
 * ticked warnings; the "under 3" pictogram beside the text, never instead of it; the age of the
 * user; the warnings of the toy itself; under the regulation, the digital product passport.
 * Real text in the colour of the theme, `lang` on every language, an id on every element.
 */
final class ToyBlock {

	/** Extensions of a data carrier shown as an image (a QR code). */
	const IMAGES = array( 'png', 'jpg', 'jpeg', 'svg', 'webp', 'gif' );

	/**
	 * Languages of the block for a delivery country: all the languages of the country (rule
	 * `languages.byCountry`), or one of them (`choice` one: the language of the store if it is
	 * one, else the first). Outside the countries of the rule: none (nothing is shown).
	 *
	 * @param string   $country    Delivery country (ISO), '' when unknown.
	 * @param array    $by_country Country => array( 'languages', 'choice' ).
	 * @param string   $shop_lang  Language of the store.
	 * @param string[] $available  Languages with the wording of the regime.
	 * @return string[] Languages.
	 */
	public static function languagesFor( string $country, array $by_country, string $shop_lang, array $available ): array {
		$rule = $by_country[ strtoupper( $country ) ] ?? null;
		if ( ! is_array( $rule ) ) {
			return array();
		}
		$langs = array_values( array_intersect( (array) ( $rule['languages'] ?? array() ), $available ) );
		if ( array() === $langs ) {
			return array();
		}
		if ( 'one' === ( $rule['choice'] ?? 'all' ) ) {
			return array( in_array( $shop_lang, $langs, true ) ? $shop_lang : $langs[0] );
		}
		return $langs;
	}

	/**
	 * The block, '' when it has nothing to show.
	 *
	 * @param string   $id        Id of the block.
	 * @param array    $toy       Toy (ToyValidator), its warnings normalised.
	 * @param string[] $langs     Languages of languagesFor().
	 * @param string   $regime    Regime of the day.
	 * @param string   $shop_lang Language of the store (age, passport).
	 * @param ToyData  $data      Wording.
	 * @param string   $picto     Address of the "under 3" pictogram, '' to leave it out.
	 * @return string HTML.
	 */
	public static function html( string $id, array $toy, array $langs, string $regime, string $shop_lang, ToyData $data, string $picto ): string {
		$codes = (array) ( $toy['warnings'] ?? array() );
		$body  = '';
		foreach ( $langs as $lang ) {
			$items = array();
			foreach ( $codes as $code ) {
				if ( 'under_3_years' === $code && in_array( 'under_36_months', $codes, true ) ) {
					continue;
				}
				$age = 'chemical' === $code ? self::int( $toy['chemicalMinAgeYears'] ?? null ) : null;
				if ( 'chemical' === $code && null === $age ) {
					continue;
				}
				$t = $data->text( $code, $lang, $age, $regime );
				if ( null !== $t && '' !== $t ) {
					$items[] = rtrim( $t, '.' ) . '.';
				}
			}
			if ( array() === $items ) {
				continue;
			}
			$word  = (string) $data->word( $lang, count( $items ), $regime );
			$sep   = 'fr' === $lang ? ' :' : ':';
			$body .= '<p class="cfb-toy__warnings" id="' . esc_attr( $id . '-warnings-' . $lang ) . '" lang="' . esc_attr( $lang ) . '"><strong id="' . esc_attr( $id . '-word-' . $lang ) . '">' . esc_html( $word . $sep ) . '</strong> ' . esc_html( implode( ' ', $items ) ) . '</p>';
		}
		$age = self::ageText( $toy, $shop_lang, $data );
		if ( null !== $age ) {
			$body .= '<p class="cfb-toy__age" id="' . esc_attr( $id . '-age' ) . '" lang="' . esc_attr( $age['lang'] ) . '">' . esc_html( $age['text'] ) . '</p>';
		}
		$other = trim( (string) ( $toy['otherWarnings'] ?? '' ) );
		if ( '' !== $other ) {
			$body .= '<p class="cfb-toy__other" id="' . esc_attr( $id . '-other' ) . '">' . esc_html( $other ) . '</p>';
		}
		if ( ToyData::REGULATION === $regime ) {
			$body .= self::passport( $id, $toy, $shop_lang, $data );
		}
		if ( '' === $body ) {
			return '';
		}
		$h = '<div class="cfb-toy" id="' . esc_attr( $id ) . '" role="note">';
		if ( '' !== $picto && array() !== $langs && array() !== array_intersect( $codes, array( 'under_36_months', 'under_3_years' ) ) ) {
			$code = in_array( 'under_36_months', $codes, true ) ? 'under_36_months' : 'under_3_years';
			$alt  = $data->text( $code, $langs[0], null, $regime );
			$alt  = null !== $alt ? $alt : $data->ui( $langs[0], 'pictogram_alt' )['text'];
			$h   .= '<img class="cfb-toy__pictogram" id="' . esc_attr( $id . '-pictogram' ) . '" src="' . esc_url( $picto ) . '" alt="' . esc_attr( $alt ) . '" width="48" height="48" loading="lazy">';
		}
		return $h . '<div class="cfb-toy__body" id="' . esc_attr( $id . '-body' ) . '">' . $body . '</div></div>';
	}

	/**
	 * "Suitable from 3 years", "Suitable up to 18 months", "Suitable from 1 to 3 years".
	 *
	 * @param array   $toy  Toy.
	 * @param string  $lang Language.
	 * @param ToyData $data Wording.
	 * @return array|null Array( 'text', 'lang' ), null without age.
	 */
	public static function ageText( array $toy, string $lang, ToyData $data ): ?array {
		$min = self::int( $toy['minAgeMonths'] ?? null );
		$max = self::int( $toy['maxAgeMonths'] ?? null );
		if ( null !== $min && null !== $max ) {
			$a = $data->age( $lang, $min );
			return $data->ui(
				$a['lang'],
				'age_range',
				array(
					'min' => $a['text'],
					'max' => $data->age( $a['lang'], $max )['text'],
				)
			);
		}
		if ( null !== $min || null !== $max ) {
			$a = $data->age( $lang, (int) ( $min ?? $max ) );
			return $data->ui( $a['lang'], null !== $min ? 'age_min' : 'age_max', array( 'age' => $a['text'] ) );
		}
		return null;
	}

	/**
	 * Digital product passport: link (and QR image for an image address), product identifier.
	 *
	 * @param string  $id   Id base.
	 * @param array   $toy  Toy.
	 * @param string  $lang Language.
	 * @param ToyData $data Wording.
	 * @return string HTML.
	 */
	private static function passport( string $id, array $toy, string $lang, ToyData $data ): string {
		$h       = '';
		$carrier = trim( (string) ( $toy['dataCarrier'] ?? '' ) );
		if ( '' !== $carrier && ToyValidator::isHttpsUrl( $carrier ) ) {
			$link = $data->ui( $lang, 'passport_link' );
			$h   .= '<p class="cfb-toy__passport" id="' . esc_attr( $id . '-passport' ) . '"><a id="' . esc_attr( $id . '-passport-link' ) . '" href="' . esc_url( $carrier ) . '" target="_blank" rel="noopener"' . ( $link['lang'] !== $lang ? ' lang="' . esc_attr( $link['lang'] ) . '"' : '' ) . '>' . esc_html( $link['text'] ) . '</a>';
			$ext  = strtolower( (string) pathinfo( (string) wp_parse_url( $carrier, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
			if ( in_array( $ext, self::IMAGES, true ) ) {
				$h .= '<img class="cfb-toy__passport-code" id="' . esc_attr( $id . '-passport-code' ) . '" src="' . esc_url( $carrier ) . '" alt="' . esc_attr( $data->ui( $lang, 'passport_code_alt' )['text'] ) . '" width="96" height="96" loading="lazy">';
			}
			$h .= '</p>';
		}
		$uid = trim( (string) ( $toy['uniqueId'] ?? '' ) );
		if ( '' !== $uid ) {
			$t  = $data->ui( $lang, 'passport_id', array( 'id' => $uid ) );
			$h .= '<p class="cfb-toy__passport" id="' . esc_attr( $id . '-passport-id' ) . '"' . ( $t['lang'] !== $lang ? ' lang="' . esc_attr( $t['lang'] ) . '"' : '' ) . '>' . esc_html( $t['text'] ) . '</p>';
		}
		return $h;
	}

	/**
	 * A whole number from 0, else null.
	 *
	 * @param mixed $v Value.
	 * @return int|null
	 */
	private static function int( $v ): ?int {
		return ( is_int( $v ) || ( is_float( $v ) && floor( $v ) === $v ) ) && $v >= 0 ? (int) $v : null;
	}

	/**
	 * Style of the block (theme colour and size, a rule on the left, the pictogram beside).
	 *
	 * @return string CSS.
	 */
	public static function css(): string {
		return '.cfb-toy{display:flex;align-items:flex-start;gap:.75rem;margin:1rem 0;padding:.5rem 0 .5rem .75rem;border-left:3px solid currentColor;color:inherit;font-size:inherit;line-height:1.4}'
			. '.cfb-toy__pictogram{flex:0 0 auto;width:3rem;height:3rem}'
			. '.cfb-toy__body{flex:1 1 auto;min-width:0}'
			. '.cfb-toy__warnings{margin:0 0 .25rem}'
			. '.cfb-toy__age,.cfb-toy__other,.cfb-toy__passport{margin:.25rem 0 0}'
			. '.cfb-toy__passport-code{display:block;width:6rem;height:6rem;margin-top:.25rem}'
			. '.cfb-toy__passport a{color:inherit;text-decoration:underline}';
	}
}
