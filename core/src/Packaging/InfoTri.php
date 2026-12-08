<?php
/**
 * What a customer sees: the Info-tri block of the product page and the parcel line (T223).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Packaging;

use Cfb\Emballage\Engine\Evaluator;

/**
 * Pure. The rules decide, never a date or a country in the code: the copy of a product goes to the
 * rule evaluator as one cart line (attributes of the keymap) for the delivery country and the day;
 * a display effect of a rule that reads the Info-tri (`packaging_fr_info_tri` in its product data)
 * shows the block, with the heading of the rule text in the language the rule gives the country.
 * Today only `fr-triman-infotri` does that (France). Only rules with the status `active` are asked:
 * a `planned` rule (EU label, its date not yet set by the EU) shows nothing even past its legal
 * floor, until the rules are updated with the date of the act (T214).
 *
 * - The Info-tri lines are copied from the packaging by the merchant, never written by the plugin;
 *   an empty Info-tri is refused by the rule (`info-tri-recopiee`): nothing shown.
 * - Household glass beverage packaging is excluded by the rule: nothing shown.
 * - Sold loose: "Sans emballage" where the rule applies to a packaged product.
 */
final class InfoTri {

	/** Attribute of the Info-tri lines (keymap of @cfb/rules: emballage_info_tri). */
	const ATTRIBUTE = 'packaging_fr_info_tri';

	/**
	 * Rules that the storefront asks: `active` ones only.
	 *
	 * @param array $bundle Rule bundle.
	 * @return array Rules.
	 */
	public static function activeRules( array $bundle ): array {
		return array_values(
			array_filter(
				(array) ( $bundle['rules'] ?? array() ),
				static function ( $r ): bool {
					return 'active' === ( $r['meta']['status'] ?? '' );
				}
			)
		);
	}

	/**
	 * Display effect of an Info-tri rule for these attributes, or null.
	 *
	 * @param array  $rules      Rules.
	 * @param array  $attributes Attributes of the line.
	 * @param string $country    Delivery country, '' when unknown.
	 * @param string $date       Day (YYYY-MM-DD).
	 * @return array|null Effect.
	 */
	public static function effect( array $rules, array $attributes, string $country, string $date ): ?array {
		if ( '' === $country ) {
			return null;
		}
		$reading = array();
		foreach ( $rules as $r ) {
			foreach ( (array) ( $r['productData'] ?? array() ) as $d ) {
				if ( self::ATTRIBUTE === ( $d['attribute'] ?? '' ) ) {
					$reading[ $r['id'] ] = true;
				}
			}
		}
		$input = array(
			'date'        => $date,
			'channel'     => 'online',
			'destination' => array( 'country' => strtoupper( $country ) ),
			'lines'       => array(
				array(
					'lineId'         => 'cfb-packaging',
					'variantId'      => 'cfb-packaging',
					'quantity'       => 1,
					'unitPriceCents' => 0,
					'attributes'     => $attributes,
				),
			),
		);
		foreach ( Evaluator::evaluate( $input, $rules ) as $e ) {
			if ( 'display' === $e['kind'] && isset( $reading[ $e['ruleId'] ] ) ) {
				return $e;
			}
		}
		return null;
	}

	/**
	 * What the block shows for a copy, or null for nothing.
	 *
	 * @param array      $rules   Active rules.
	 * @param array|null $copy    Copy of the product (Templates::readCopy).
	 * @param string     $country Delivery country.
	 * @param string     $date    Day.
	 * @return array|null Array( 'textRef', 'lang', 'lines' => string[], 'none' => bool ).
	 */
	public static function decide( array $rules, ?array $copy, string $country, string $date ): ?array {
		if ( null === $copy ) {
			return null;
		}
		$none  = ! $copy['packaging'];
		$attrs = $none ? array(
			'packaging'            => true,
			self::ATTRIBUTE        => array( '-' ),
			'packaging_components' => array( 'probe:other' ),
		) : Templates::attributes( $copy );
		$e     = self::effect( $rules, $attrs, $country, $date );
		if ( null === $e ) {
			return null;
		}
		return array(
			'textRef' => (string) $e['textRef'],
			'lang'    => (string) ( $e['languages'][0] ?? 'fr' ),
			'lines'   => $none ? array() : array_values( $copy[ self::ATTRIBUTE ] ),
			'none'    => $none,
		);
	}

	/**
	 * Parcel line of the cart, or null: the box picked by the cart weight, when a rule shows its
	 * Info-tri for the delivery country.
	 *
	 * @param array      $rules   Active rules.
	 * @param array|null $box     Box of Shipping::pick().
	 * @param string     $country Delivery country.
	 * @param string     $date    Day.
	 * @return array|null Array( 'textRef', 'lang', 'name', 'lines' ).
	 */
	public static function parcel( array $rules, ?array $box, string $country, string $date ): ?array {
		if ( null === $box ) {
			return null;
		}
		$lines = Shipping::infoTriLines( $box );
		$e     = self::effect(
			$rules,
			array(
				'packaging'            => true,
				self::ATTRIBUTE        => $lines,
				'packaging_components' => array(),
			),
			$country,
			$date
		);
		if ( null === $e ) {
			return null;
		}
		return array(
			'textRef' => (string) $e['textRef'],
			'lang'    => (string) ( $e['languages'][0] ?? 'fr' ),
			'name'    => (string) $box['name'],
			'lines'   => $lines,
		);
	}

	/**
	 * Text of a rule in a language, else in English.
	 *
	 * @param array  $texts Texts of the bundle.
	 * @param string $ref   Key.
	 * @param string $lang  Language.
	 * @return array Array( 'text', 'lang' ).
	 */
	public static function text( array $texts, string $ref, string $lang ): array {
		if ( is_string( $texts[ $ref ][ $lang ] ?? null ) ) {
			return array(
				'text' => $texts[ $ref ][ $lang ],
				'lang' => $lang,
			);
		}
		return array(
			'text' => (string) ( $texts[ $ref ]['en'] ?? $ref ),
			'lang' => 'en',
		);
	}

	/**
	 * The block, apart from the description (`role="note"`, its own heading).
	 *
	 * @param string        $id       Id of the block.
	 * @param array         $shown    Result of decide().
	 * @param array         $texts    Texts of the bundle.
	 * @param PackagingData $data     Wording.
	 * @param string        $variants Names of the variations it covers ('' for all).
	 * @return string HTML.
	 */
	public static function html( string $id, array $shown, array $texts, PackagingData $data, string $variants = '' ): string {
		$lang    = $shown['lang'];
		$heading = self::text( $texts, $shown['textRef'], $lang );
		$h       = '<div class="cfb-packaging" id="' . esc_attr( $id ) . '" role="note" lang="' . esc_attr( $lang ) . '" aria-labelledby="' . esc_attr( $id . '-heading' ) . '">';
		$h      .= '<p class="cfb-packaging__heading" id="' . esc_attr( $id . '-heading' ) . '"' . self::langAttr( $heading['lang'], $lang ) . '><strong id="' . esc_attr( $id . '-heading-text' ) . '">' . esc_html( $heading['text'] ) . '</strong></p>';
		if ( '' !== $variants ) {
			$h .= '<p class="cfb-packaging__variants" id="' . esc_attr( $id . '-variants' ) . '">' . esc_html( $variants ) . '</p>';
		}
		if ( $shown['none'] ) {
			$none = $data->storefront( $lang, 'none' );
			$h   .= '<p class="cfb-packaging__none" id="' . esc_attr( $id . '-none' ) . '"' . self::langAttr( $none['lang'], $lang ) . '>' . esc_html( $none['text'] ) . '</p>';
		} else {
			$h .= '<ul class="cfb-packaging__lines" id="' . esc_attr( $id . '-lines' ) . '">';
			foreach ( array_values( $shown['lines'] ) as $n => $line ) {
				$h .= '<li id="' . esc_attr( $id . '-line-' . $n ) . '">' . esc_html( $line ) . '</li>';
			}
			$h .= '</ul>';
		}
		return $h . '</div>';
	}

	/**
	 * The parcel line of the cart.
	 *
	 * @param string        $id     Id.
	 * @param array         $parcel Result of parcel().
	 * @param array         $texts  Texts of the bundle.
	 * @param PackagingData $data   Wording.
	 * @return string HTML.
	 */
	public static function parcelHtml( string $id, array $parcel, array $texts, PackagingData $data ): string {
		$lang    = $parcel['lang'];
		$heading = self::text( $texts, $parcel['textRef'], $lang );
		$title   = $data->storefront( $lang, 'parcel', array( 'name' => $parcel['name'] ) );
		$h       = '<div class="cfb-packaging cfb-packaging--parcel" id="' . esc_attr( $id ) . '" role="note" lang="' . esc_attr( $lang ) . '" aria-labelledby="' . esc_attr( $id . '-title' ) . '">';
		$h      .= '<p class="cfb-packaging__heading" id="' . esc_attr( $id . '-title' ) . '"' . self::langAttr( $title['lang'], $lang ) . '><strong id="' . esc_attr( $id . '-title-text' ) . '">' . esc_html( $title['text'] ) . '</strong> <span class="cfb-packaging__source" id="' . esc_attr( $id . '-heading' ) . '"' . self::langAttr( $heading['lang'], $lang ) . '>(' . esc_html( $heading['text'] ) . ')</span></p>';
		$h      .= '<ul class="cfb-packaging__lines" id="' . esc_attr( $id . '-lines' ) . '">';
		foreach ( array_values( $parcel['lines'] ) as $n => $line ) {
			$h .= '<li id="' . esc_attr( $id . '-line-' . $n ) . '">' . esc_html( $line ) . '</li>';
		}
		return $h . '</ul></div>';
	}

	/**
	 * `lang` when a text falls back to another language than the block's.
	 *
	 * @param string $used  Language of the text.
	 * @param string $block Language of the block.
	 * @return string Attribute.
	 */
	private static function langAttr( string $used, string $block ): string {
		return $used !== $block ? ' lang="' . esc_attr( $used ) . '"' : '';
	}

	/**
	 * Style: theme colour and font, a rule on the left, no grey (contrast of the theme).
	 *
	 * @return string CSS.
	 */
	public static function css(): string {
		return '.cfb-packaging{margin:1rem 0;padding:.5rem 0 .5rem .75rem;border-left:3px solid currentColor;color:inherit;font-size:inherit;line-height:1.4;overflow-wrap:anywhere}'
			. '.cfb-packaging__heading,.cfb-packaging__variants,.cfb-packaging__none{margin:0 0 .25rem}'
			. '.cfb-packaging__lines{margin:0;padding:0 0 0 1.1rem}'
			. '.cfb-packaging__lines li{margin:0}';
	}
}
