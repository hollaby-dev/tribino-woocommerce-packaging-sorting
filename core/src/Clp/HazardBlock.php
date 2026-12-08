<?php
/**
 * "Hazard information" block of the product page (T331, A3-clp.md 5 and 20).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Clp;

/**
 * Pure (escaping only). Under the title, the substances named on the label (Article 18(3)(b),
 * T374). Order of Article 17(1): pictograms and signal word first, always
 * visible; then, in a fold, the H, P and EUH statements, the UFI, the other required languages
 * (one fold each, titled with the name of the language in that language), the nominal quantity
 * and the supplier, the manufacturer and the EU responsible person when the GPSR block is on,
 * the link to the SDS. Real text, `lang` on every language and on a text given in English, the
 * colour of the theme (no grey, no opacity), pictograms as images with their official name.
 */
final class HazardBlock {

	/** Width of the screen under which `auto` folds the statements (A3-clp.md 5). */
	const FOLD_BELOW = 750;

	/**
	 * Language shown and languages under the selector.
	 *
	 * @param string   $country   Delivery country (ISO), '' when unknown.
	 * @param array    $by_country Languages of the CLP rule: country => array( 'languages', 'choice' ).
	 * @param array    $settings  Settings.
	 * @param string   $shop_lang Language of the store.
	 * @param string[] $available Languages of the tables.
	 * @return array Array( 'shown' => string, 'others' => string[] ).
	 */
	public static function languagesFor( string $country, array $by_country, array $settings, string $shop_lang, array $available ): array {
		$shop = in_array( $shop_lang, $available, true ) ? $shop_lang : 'en';
		if ( 'manual' === ( $settings['languages'] ?? 'auto' ) && array() !== (array) ( $settings['list'] ?? array() ) ) {
			$list = array_values( array_intersect( (array) $settings['list'], $available ) );
			if ( array() !== $list ) {
				$l = Label::languages( $list, false, $shop );
				return array(
					'shown'  => $l['shown'],
					'others' => $l['others'],
				);
			}
		}
		$rule = $by_country[ strtoupper( $country ) ] ?? null;
		if ( ! is_array( $rule ) || array() === (array) ( $rule['languages'] ?? array() ) ) {
			return array(
				'shown'  => $shop,
				'others' => array(),
			);
		}
		$required = array_values( array_intersect( (array) $rule['languages'], $available ) );
		if ( array() === $required ) {
			return array(
				'shown'  => $shop,
				'others' => array(),
			);
		}
		$choice = '' !== (string) ( $settings['choice'] ?? '' ) ? (string) $settings['choice'] : null;
		$one    = 'one' === (string) ( $rule['choice'] ?? 'all' );
		$l      = Label::languages( $required, $one, $shop, $choice );
		return array(
			'shown'  => $l['shown'],
			'others' => $l['others'],
		);
	}

	/**
	 * The block.
	 *
	 * @param string  $id       Id of the block.
	 * @param array   $sheet    Normalised sheet (SheetValidator).
	 * @param array   $langs    Result of languagesFor().
	 * @param array   $info     Array( 'nominal' => string, 'sdsUrl' => ?string, 'title' => string,
	 *                          'assets' => address of the SVG files, 'for' => ?string (variations),
	 *                          'supplier' => supplier of the sheet, '' for that of the settings,
	 *                          'names' => substances named on the label, SheetForm::identifiers() ).
	 * @param array   $settings Settings.
	 * @param ClpData $data     Tables.
	 * @return string HTML.
	 */
	public static function html( string $id, array $sheet, array $langs, array $info, array $settings, ClpData $data ): string {
		$lang  = $langs['shown'];
		$label = Label::render( $sheet, $lang, $data );
		$open  = (string) ( $settings['open'] ?? 'auto' );
		$h     = '<section class="cfb-clp" id="' . esc_attr( $id ) . '" lang="' . esc_attr( $lang ) . '" aria-labelledby="' . esc_attr( $id . '-title' ) . '"';
		$h    .= null !== ( $info['variations'] ?? null ) ? ' data-cfb-variations="' . esc_attr( (string) $info['variations'] ) . '"' : '';
		$h    .= '>';
		$h    .= '<h2 class="cfb-clp__title" id="' . esc_attr( $id . '-title' ) . '">' . esc_html( (string) $info['title'] ) . '</h2>';
		if ( null !== ( $info['for'] ?? null ) ) {
			$h .= '<p class="cfb-clp__for" id="' . esc_attr( $id . '-for' ) . '">' . esc_html( (string) $info['for'] ) . '</p>';
		}
		$h  .= self::contains( $id, (array) ( $info['names'] ?? array() ), $lang, $data );
		$h  .= self::head( $id, $label, (string) $info['assets'] );
		$h  .= '<details class="cfb-clp__fold" id="' . esc_attr( $id . '-fold' ) . '"' . ( 'closed' === $open ? '' : ' open' ) . ( 'auto' === $open ? ' data-cfb-fold="auto"' : '' ) . '>';
		$sum = $data->ui( $lang, 'statements' );
		$h  .= '<summary class="cfb-clp__summary" id="' . esc_attr( $id . '-summary' ) . '"' . self::langAttr( $sum['lang'], $lang ) . '>' . esc_html( $sum['text'] ) . '</summary>';
		$h  .= self::statements( $id, $label, $lang, ! empty( $settings['showUfi'] ) );
		foreach ( (array) $langs['others'] as $other ) {
			$oid  = $id . '-' . $other;
			$olab = Label::render( $sheet, $other, $data );
			$h   .= '<details class="cfb-clp__lang" id="' . esc_attr( $oid ) . '" lang="' . esc_attr( $other ) . '">';
			$h   .= '<summary class="cfb-clp__summary" id="' . esc_attr( $oid . '-summary' ) . '">' . esc_html( $data->languageName( $other ) ) . '</summary>';
			$h   .= self::head( $oid, $olab, (string) $info['assets'] ) . self::statements( $oid, $olab, $other, false );
			$h   .= '</details>';
		}
		$h .= self::facts( $id, $lang, $info, $settings, $data );
		$h .= '</details></section>';
		if ( 'auto' === $open ) {
			$h .= '<script id="' . esc_attr( $id . '-fold-script' ) . '">(function(d){if(d&&window.matchMedia&&window.matchMedia("(max-width:' . ( self::FOLD_BELOW - 1 ) . 'px)").matches){d.open=false;}})(document.getElementById(' . wp_json_encode( $id . '-fold' ) . '));</script>';
		}
		return $h;
	}

	/**
	 * Substances named on the label (CLP Article 18(3)(b), A3-clp-2.md 33), in the language shown
	 * only (chemical names are not translated): the official sentence of EUH208 of that language
	 * cut at the first full stop after the part to fill in ("Contains linalool, citral.",
	 * "linalool, citral-t tartalmaz."). Without an EUH208 text, the names alone.
	 *
	 * @param string   $id    Id base.
	 * @param string[] $names Names.
	 * @param string   $lang  Language shown.
	 * @param ClpData  $data  Tables.
	 * @return string HTML.
	 */
	private static function contains( string $id, array $names, string $lang, ClpData $data ): string {
		$names = array_values( array_filter( array_map( 'strval', $names ), 'strlen' ) );
		if ( array() === $names ) {
			return '';
		}
		$list = implode( ', ', $names );
		$text = $list;
		$euh  = $data->text( 'EUH208', $lang );
		$in   = $lang;
		if ( null !== $euh && 1 === preg_match( SheetValidator::FILL_IN, (string) $euh['text'], $m, PREG_OFFSET_CAPTURE ) ) {
			$before = substr( (string) $euh['text'], 0, (int) $m[0][1] );
			$after  = explode( '.', substr( (string) $euh['text'], (int) $m[0][1] + strlen( (string) $m[0][0] ) ) )[0];
			$text   = $before . $list . $after . '.';
			$in     = (string) $euh['lang'];
		}
		return '<p class="cfb-clp__contains" id="' . esc_attr( $id . '-contains' ) . '"' . self::langAttr( $in, $lang ) . '>' . esc_html( $text ) . '</p>';
	}

	/**
	 * Pictograms and signal word.
	 *
	 * @param string $id     Id base.
	 * @param array  $label  Label of Label::render().
	 * @param string $assets Address of the SVG files.
	 * @return string HTML.
	 */
	private static function head( string $id, array $label, string $assets ): string {
		if ( array() === $label['pictograms'] && null === $label['signal'] ) {
			return '';
		}
		$h = '<p class="cfb-clp__head" id="' . esc_attr( $id . '-head' ) . '">';
		foreach ( $label['pictograms'] as $p ) {
			$h .= '<img class="cfb-clp__picto" src="' . esc_url( $assets . strtolower( (string) $p['code'] ) . '.svg' ) . '" alt="' . esc_attr( (string) $p['alt'] ) . '" width="56" height="56" loading="lazy" decoding="async" id="' . esc_attr( $id . '-' . strtolower( (string) $p['code'] ) ) . '">';
		}
		if ( null !== $label['signal'] ) {
			$h .= '<strong class="cfb-clp__signal" id="' . esc_attr( $id . '-signal' ) . '">' . esc_html( (string) $label['signal'] ) . '</strong>';
		}
		return $h . '</p>';
	}

	/**
	 * H, P, EUH and the UFI.
	 *
	 * @param string $id   Id base.
	 * @param array  $label Label.
	 * @param string $lang Language of the block.
	 * @param bool   $ufi  Show the UFI.
	 * @return string HTML.
	 */
	private static function statements( string $id, array $label, string $lang, bool $ufi ): string {
		$h = '';
		foreach ( array( 'h', 'p', 'euh' ) as $fam ) {
			if ( array() === $label[ $fam ] ) {
				continue;
			}
			$h .= '<ul class="cfb-clp__list" id="' . esc_attr( $id . '-' . $fam ) . '">';
			foreach ( $label[ $fam ] as $n => $line ) {
				$h .= '<li id="' . esc_attr( $id . '-' . $fam . '-' . $n ) . '"' . self::langAttr( (string) $line['lang'], $lang ) . '><span class="cfb-clp__code" id="' . esc_attr( $id . '-' . $fam . '-' . $n . '-code' ) . '">' . esc_html( (string) $line['code'] ) . '</span> ' . esc_html( (string) $line['text'] ) . '</li>';
			}
			$h .= '</ul>';
		}
		if ( $ufi && null !== $label['ufi'] && '' !== (string) $label['ufi'] ) {
			// The sheet keeps the normalised form "UFI: XXXX-..." (SheetValidator::normalizeUfi, as the
			// Shopify app): the prefix is written once, never twice (T353).
			$code = (string) preg_replace( '/^\s*UFI\s*:\s*/i', '', (string) $label['ufi'] );
			$h   .= '<p class="cfb-clp__ufi" id="' . esc_attr( $id . '-ufi' ) . '">UFI: ' . esc_html( $code ) . '</p>';
		}
		return $h;
	}

	/**
	 * Nominal quantity, supplier, GPSR, SDS.
	 *
	 * @param string  $id       Id base.
	 * @param string  $lang     Language.
	 * @param array   $info     Info.
	 * @param array   $settings Settings.
	 * @param ClpData $data     Tables.
	 * @return string HTML.
	 */
	private static function facts( string $id, string $lang, array $info, array $settings, ClpData $data ): string {
		$rows = array();
		if ( '' !== trim( (string) ( $info['nominal'] ?? '' ) ) ) {
			$rows['contents'] = $data->ui( $lang, 'contents', array( 'quantity' => trim( (string) $info['nominal'] ) ) );
		}
		$supplier = '' !== (string) ( $info['supplier'] ?? '' ) ? (string) $info['supplier'] : Settings::supplierLine( $settings );
		if ( '' !== $supplier ) {
			$rows['supplier'] = self::named( $data->ui( $lang, 'supplier' ), $supplier );
		}
		$h   = self::rows( $id, $lang, $rows + self::gpsrRows( $lang, $settings, $data ) );
		$url = (string) ( $info['sdsUrl'] ?? '' );
		if ( '' !== $url && 1 === preg_match( '#^https?://#i', $url ) ) {
			$sds = $data->ui( $lang, 'sds' );
			$h  .= '<p class="cfb-clp__fact" id="' . esc_attr( $id . '-sds' ) . '"><a href="' . esc_url( $url ) . '" id="' . esc_attr( $id . '-sds-link' ) . '"' . self::langAttr( $sds['lang'], $lang ) . '>' . esc_html( $sds['text'] ) . '</a></p>';
		}
		return $h;
	}

	/**
	 * Manufacturer and EU responsible person when the GPSR block is on (GPSR Article 19 a, b).
	 *
	 * @param string  $lang     Language.
	 * @param array   $settings Settings.
	 * @param ClpData $data     Tables.
	 * @return array Key => wording.
	 */
	private static function gpsrRows( string $lang, array $settings, ClpData $data ): array {
		$gpsr = (array) ( $settings['gpsr'] ?? array() );
		$rows = array();
		if ( empty( $gpsr['enabled'] ) ) {
			return $rows;
		}
		if ( '' !== trim( (string) ( $gpsr['manufacturer'] ?? '' ) ) ) {
			$rows['manufacturer'] = self::named( $data->ui( $lang, 'manufacturer' ), str_replace( "\n", ', ', (string) $gpsr['manufacturer'] ) );
		}
		if ( '' !== trim( (string) ( $gpsr['euResponsible'] ?? '' ) ) ) {
			$rows['eu'] = self::named( $data->ui( $lang, 'eu_responsible' ), str_replace( "\n", ', ', (string) $gpsr['euResponsible'] ) );
		}
		return $rows;
	}

	/**
	 * Lines of facts.
	 *
	 * @param string $id   Id base.
	 * @param string $lang Language of the block.
	 * @param array  $rows Key => wording.
	 * @return string HTML.
	 */
	private static function rows( string $id, string $lang, array $rows ): string {
		$h = '';
		foreach ( $rows as $key => $r ) {
			$h .= '<p class="cfb-clp__fact" id="' . esc_attr( $id . '-' . $key ) . '"' . self::langAttr( $r['lang'], $lang ) . '>' . esc_html( $r['text'] ) . '</p>';
		}
		return $h;
	}

	/**
	 * Product safety block alone, for a product without a hazard sheet (A3-clp.md 21): the
	 * manufacturer and the EU responsible person of the settings. '' when the GPSR block is off
	 * or empty. The caller shows it to customers in the EU only.
	 *
	 * @param string  $id       Id of the block.
	 * @param string  $lang     Language (that of the store).
	 * @param array   $title    Array( 'text', 'lang' ).
	 * @param array   $settings Settings.
	 * @param ClpData $data     Tables.
	 * @return string HTML.
	 */
	public static function gpsr( string $id, string $lang, array $title, array $settings, ClpData $data ): string {
		$rows = self::gpsrRows( $lang, $settings, $data );
		if ( array() === $rows ) {
			return '';
		}
		$h  = '<section class="cfb-clp cfb-clp--gpsr" id="' . esc_attr( $id ) . '" lang="' . esc_attr( $lang ) . '" aria-labelledby="' . esc_attr( $id . '-title' ) . '">';
		$h .= '<h2 class="cfb-clp__title" id="' . esc_attr( $id . '-title' ) . '"' . self::langAttr( (string) $title['lang'], $lang ) . '>' . esc_html( (string) $title['text'] ) . '</h2>';
		$h .= self::rows( $id, $lang, $rows );
		return $h . '</section>';
	}

	/**
	 * "Supplier: value".
	 *
	 * @param array  $ui    Wording of ClpData::ui().
	 * @param string $value Value.
	 * @return array Wording.
	 */
	private static function named( array $ui, string $value ): array {
		return array(
			'text' => $ui['text'] . ': ' . $value,
			'lang' => $ui['lang'],
		);
	}

	/**
	 * `lang` attribute when a text is in another language than the block.
	 *
	 * @param string $text_lang Language of the text.
	 * @param string $lang      Language of the block.
	 * @return string Attribute.
	 */
	private static function langAttr( string $text_lang, string $lang ): string {
		return $text_lang !== $lang ? ' lang="' . esc_attr( $text_lang ) . '"' : '';
	}

	/**
	 * Style: the colour and font of the theme, pictograms of 48 px at least, summaries of 44 px.
	 *
	 * @return string CSS.
	 */
	public static function css(): string {
		return '.cfb-clp{margin:1.5em 0;padding:1em;border:2px solid currentColor;border-radius:4px;clear:both;overflow-wrap:anywhere;max-width:100%;box-sizing:border-box}'
			. '.cfb-clp__title{margin:0 0 .5em;font-size:1.25em}'
			. '.cfb-clp__head{display:flex;flex-wrap:wrap;align-items:center;gap:.5em;margin:0 0 .5em}'
			. '.cfb-clp__picto{width:56px;height:56px;min-width:48px}'
			. '.cfb-clp__signal{font-size:1.2em;text-transform:none}'
			. '.cfb-clp__summary{display:list-item;min-height:44px;padding:.6em 0;box-sizing:border-box;cursor:pointer;font-weight:600}'
			. '.cfb-clp__summary:focus-visible{outline:2px solid currentColor;outline-offset:2px}'
			. '.cfb-clp__list{margin:.5em 0 .5em 1.25em;padding:0}'
			. '.cfb-clp__list li{margin:.25em 0}'
			. '.cfb-clp__code{font-weight:600}'
			. '.cfb-clp__lang{margin:.5em 0}'
			. '.cfb-clp__fact,.cfb-clp__ufi,.cfb-clp__for,.cfb-clp__contains{margin:.5em 0}'
			. '.cfb-clp-cart{margin:0 0 1em}';
	}
}
