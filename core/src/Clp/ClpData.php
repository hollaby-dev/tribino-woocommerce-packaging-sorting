<?php
/**
 * Official CLP tables of the plugin (T170).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Clp;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never printed: the screens show their own escaped texts (T403).

use Cfb\Emballage\Rules\BundleError;
use Cfb\Emballage\Rules\BundleLoader;

/**
 * Hazard (H, EUH) and precautionary (P) statements and signal words of the 24 EU languages
 * (Regulation (EC) 1272/2008, Annexes III and IV), form checks and pictogram alternative texts:
 * `rules/clp.texts.json` written by tools/woo-clp-data.ts from packages/rules/texts/clp, the same
 * files as the Shopify app. No text of the law in the code. Port of `clpText`, `clpFamily` and
 * `normalizeClpCode` of packages/rules/src/clp-texts.ts.
 */
final class ClpData {

	const FORMAT = 1;

	/**
	 * Decoded file.
	 *
	 * @var array
	 */
	private $data;

	/**
	 * Data already checked.
	 *
	 * @param array $data Decoded `clp.texts.json`.
	 */
	public function __construct( array $data ) {
		$this->data = $data;
	}

	/**
	 * Reads and checks `clp.texts.json` (format and SHA-256 of the canonical JSON).
	 *
	 * @param string $file Path.
	 * @return self
	 * @throws BundleError When the file is missing, not JSON, of another format or altered.
	 */
	public static function fromFile( string $file ): self {
		$raw = is_readable( $file ) ? file_get_contents( $file ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file of the plugin.
		if ( false === $raw ) {
			throw new BundleError( 'unreadable', 'CLP tables not readable: ' . basename( $file ) );
		}
		$objects = json_decode( $raw );
		$data    = json_decode( $raw, true );
		if ( ! $objects instanceof \stdClass || ! is_array( $data ) ) {
			throw new BundleError( 'invalid_json', 'CLP tables are not a JSON object' );
		}
		if ( self::FORMAT !== ( $data['format'] ?? null ) || ! is_array( $data['tables']['en'] ?? null ) ) {
			throw new BundleError( 'unsupported_format', 'CLP tables format not supported' );
		}
		$hash = $data['hash'] ?? null;
		unset( $objects->hash );
		if ( ! is_string( $hash ) || ! hash_equals( hash( 'sha256', BundleLoader::canonicalJson( $objects ) ), $hash ) ) {
			throw new BundleError( 'hash_mismatch', 'CLP tables hash does not match their content' );
		}
		return new self( $data );
	}

	/**
	 * Version of the consolidated text (`02008R1272-20260701`).
	 *
	 * @return string
	 */
	public function version(): string {
		return (string) ( $this->data['version'] ?? '' );
	}

	/**
	 * Languages with a table.
	 *
	 * @return string[]
	 */
	public function languages(): array {
		return array_keys( (array) $this->data['tables'] );
	}

	/**
	 * Thresholds and lists of the form checks (`controles.json`).
	 *
	 * @return array
	 */
	public function controls(): array {
		return (array) ( $this->data['controls'] ?? array() );
	}

	/**
	 * Signal words of a language, `null` when the language has none.
	 *
	 * @param string $lang Language.
	 * @return array|null Array( 'danger' => string, 'attention' => string ).
	 */
	public function mentions( string $lang ): ?array {
		$m = $this->data['tables'][ $lang ]['mentions'] ?? null;
		return is_array( $m ) ? $m : null;
	}

	/**
	 * Name of a language in that language ("Nederlands"), the code when unknown.
	 *
	 * @param string $lang Language.
	 * @return string Name.
	 */
	public function languageName( string $lang ): string {
		return (string) ( $this->data['names'][ $lang ] ?? $lang );
	}

	/**
	 * Wording of the block in a language (English when the language has none), values filled in.
	 *
	 * @param string $lang   Language.
	 * @param string $key    `statements`, `other_languages`, `contents`, `supplier`, `manufacturer`,
	 *                       `eu_responsible`, `sds`, `cart_title` or `cart_hint`.
	 * @param array  $params Name => value ("{quantity}").
	 * @return array Array( 'text' => string, 'lang' => language of the text ).
	 */
	public function ui( string $lang, string $key, array $params = array() ): array {
		$text = $this->data['ui'][ $lang ][ $key ] ?? null;
		$from = $lang;
		if ( ! is_string( $text ) ) {
			$text = (string) ( $this->data['ui']['en'][ $key ] ?? $key );
			$from = 'en';
		}
		foreach ( $params as $name => $value ) {
			$text = str_replace( '{' . $name . '}', (string) $value, $text );
		}
		return array(
			'text' => $text,
			'lang' => $from,
		);
	}

	/**
	 * Signal words of all languages.
	 *
	 * @return array Lang => mentions.
	 */
	public function allMentions(): array {
		$out = array();
		foreach ( (array) $this->data['tables'] as $lang => $t ) {
			if ( is_array( $t['mentions'] ?? null ) ) {
				$out[ $lang ] = $t['mentions'];
			}
		}
		return $out;
	}

	/**
	 * Alternative text of a pictogram (its official name), English when the language has none.
	 *
	 * @param string $code GHS01 to GHS09.
	 * @param string $lang Language.
	 * @return string
	 */
	public function pictogramAlt( string $code, string $lang ): string {
		$p = $this->data['pictograms'][ $code ] ?? array();
		return (string) ( $p[ $lang ] ?? $p['en'] ?? $code );
	}

	/**
	 * Family of a normalised code.
	 *
	 * @param string $code Code.
	 * @return string `h`, `euh` or `p`.
	 */
	public static function codeFamily( string $code ): string {
		if ( 0 === strpos( $code, 'EUH' ) ) {
			return 'euh';
		}
		return 0 === strpos( $code, 'H' ) ? 'h' : 'p';
	}

	/**
	 * Code as written on an SDS or in the OJ ("EUH 014", "P302 + P352") -> key of the tables.
	 *
	 * @param string $raw Code.
	 * @return string
	 */
	public static function normalizeCode( string $raw ): string {
		$s = (string) preg_replace( '/\s+/u', '', trim( $raw ) );
		if ( 0 === stripos( $s, 'euh' ) ) {
			return 'EUH' . substr( $s, 3 );
		}
		if ( '' !== $s && ( 'h' === $s[0] || 'p' === $s[0] ) ) {
			return strtoupper( $s[0] ) . substr( $s, 1 );
		}
		return $s;
	}

	/**
	 * Official text of a code in a language; without text in that language, the English text,
	 * marked `fallback` (shown in English with a warning to the merchant, never translated).
	 *
	 * @param string $raw_code Code.
	 * @param string $lang     Language.
	 * @return array|null Array( 'code', 'text', 'lang', 'fallback' ), null when unknown in both.
	 */
	public function text( string $raw_code, string $lang ): ?array {
		$code = self::normalizeCode( $raw_code );
		$fam  = self::codeFamily( $code );
		$own  = $this->data['tables'][ $lang ][ $fam ][ $code ] ?? null;
		if ( is_string( $own ) ) {
			return array(
				'code'     => $code,
				'text'     => $own,
				'lang'     => $lang,
				'fallback' => false,
			);
		}
		$en = $this->data['tables']['en'][ $fam ][ $code ] ?? null;
		return is_string( $en ) ? array(
			'code'     => $code,
			'text'     => $en,
			'lang'     => 'en',
			'fallback' => true,
		) : null;
	}
}
