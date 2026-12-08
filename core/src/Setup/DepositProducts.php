<?php
/**
 * Products that sell the deposit itself (docs/03-woocommerce.md 3.11).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Setup;

/**
 * Port of `isDepositProduct` of `packages/consigne-titles/src/analyze.ts` (T069): two drinks
 * shops in three sell the deposit as a product ("Dosenpfand", "Einwegpfand (0,25 EUR/Flasche)",
 * "Pant A - Can"); left on sale next to Leergo, the customer would pay it twice
 * (A1-consigne.md 3.3 step 0). The deposit word opens the title and is followed by nothing, an
 * amount, a bracket or a dash, or the title is short; merchandise ("hoodie 'pfandhaus'") and
 * drinks that mention the deposit ("Fritz-Kola 0,33 l inkl. Pfand") are not.
 *
 * Same answers as the TypeScript on the 300 annotated titles and the test cases
 * (tests/fixtures/deposit-titles.json, written by tools/woo-deposit-titles.ts). Pure.
 */
final class DepositProducts {

	/**
	 * Merchandise words (`MERCH` of the analyzer).
	 */
	const MERCH = '/(?<![\\p{L}\\p{N}])(?:t-?shirts?|shirts?|tee|hoodie|sweater|sweatshirt|longsleeve|socks|socken|cap|beanie|hat|tote|bag|beutel|jutebeutel|pin|badge|sticker|stickerpack|poster|print|kunstdruck|glass|glasses|glas|gl\x{00e4}ser|goblet|tumbler|mug|tasse|opener|\x{00f6}ffner|flaschen\x{00f6}ffner|cooler|koozie|holder|coaster|barmat|barmatte|voucher|gift ?card|gutschein|geschenkkarte|keyring|schl\x{00fc}sselanh\x{00e4}nger|straws|apron|towel|book|notebook|notizbuch)(?![\\p{L}\\p{N}])/iu';

	/**
	 * Deposit word at the head of the title (`DEPOSIT_HEAD` of the analyzer).
	 */
	const HEAD = '/^[ "\'(]*(?:\\p{L}*pfand|pant|pantti|deposit|statiegeld|kaucja|z\\x{00e1}loha|zaloha)(?![\\p{L}])(.*)$/iuD';

	/**
	 * Whether a product title is the deposit sold as a product.
	 *
	 * @param string $title Product title.
	 * @return bool Deposit product.
	 */
	public static function isDepositProduct( string $title ): bool {
		$text = self::normalize( $title );
		if ( '' === $text || preg_match( self::MERCH, $text ) ) {
			return false;
		}
		if ( ! preg_match( self::HEAD, $text, $m ) ) {
			return false;
		}
		$rest = trim( $m[1], ' ' );
		return '' === $rest || 1 === preg_match( '/^[(\\-\\x{2013}:0-9\\x{20ac}$\\x{00a3}]/u', $rest ) || count( explode( ' ', $text ) ) <= 4;
	}

	/**
	 * Whitespace of JavaScript's `\s` and `trim()` (WhiteSpace and LineTerminator). PCRE's `\s`
	 * under /u differs: it also takes U+0085 and U+180E and leaves out U+FEFF.
	 */
	const JS_SPACE = '[\\t\\n\\x{0b}\\f\\r \\x{a0}\\x{1680}\\x{2000}-\\x{200a}\\x{2028}\\x{2029}\\x{202f}\\x{205f}\\x{3000}\\x{feff}]';

	/**
	 * Same normalization as the analyzer: NFC, odd spaces, multiplication signs, one space.
	 * Afterwards the only JavaScript whitespace left is U+0020, so the patterns that read a
	 * normalized text write a plain space where the TypeScript writes `\s`.
	 *
	 * @param string $s Text.
	 * @return string Normalized text.
	 */
	public static function normalize( string $s ): string {
		if ( class_exists( '\\Normalizer' ) ) {
			$n = \Normalizer::normalize( $s, \Normalizer::FORM_C );
			$s = false === $n ? $s : $n;
		}
		$s = (string) preg_replace( '/[\\x{00a0}\\x{2009}\\x{202f}]/u', ' ', $s );
		$s = (string) preg_replace( '/[\\x{00d7}\\x{2715}\\x{2716}]/u', 'x', $s );
		$s = (string) preg_replace( '/' . self::JS_SPACE . '+/u', ' ', $s );
		return trim( $s, ' ' );
	}
}
