<?php
/**
 * Materials and wording of the packaging plugin (T223).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Packaging;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never printed: the screens show their own escaped texts (T403).

use Cfb\Emballage\Rules\BundleError;
use Cfb\Emballage\Rules\BundleLoader;

/**
 * Reads `packaging.texts.json` (written by tools/woo-packaging-data.ts): the closed list of
 * packaging materials (families of Decision 97/129/EC, provisional until the implementing act of
 * PPWR Article 12(6)), their labels and the texts of each rule in English and German (the keys of
 * the Shopify admin), and the wording of the Info-tri block and of the parcel line. No material
 * and no rule text is written in the code.
 */
final class PackagingData {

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
	 * @param array $data Decoded `packaging.texts.json`.
	 */
	public function __construct( array $data ) {
		$this->data = $data;
	}

	/**
	 * Reads and checks `packaging.texts.json` (format and SHA-256 of the canonical JSON).
	 *
	 * @param string $file Path.
	 * @return self
	 * @throws BundleError When the file is missing, not JSON, of another format or altered.
	 */
	public static function fromFile( string $file ): self {
		$raw = is_readable( $file ) ? file_get_contents( $file ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file of the plugin.
		if ( false === $raw ) {
			throw new BundleError( 'unreadable', 'Packaging data not readable: ' . basename( $file ) );
		}
		$objects = json_decode( $raw );
		$data    = json_decode( $raw, true );
		if ( ! $objects instanceof \stdClass || ! is_array( $data ) ) {
			throw new BundleError( 'invalid_json', 'Packaging data is not a JSON object' );
		}
		if ( self::FORMAT !== ( $data['format'] ?? null ) || ! is_array( $data['materials']['codes'] ?? null ) || ! is_array( $data['labels']['en'] ?? null ) ) {
			throw new BundleError( 'unsupported_format', 'Packaging data format not supported' );
		}
		$hash = $data['hash'] ?? null;
		unset( $objects->hash );
		if ( ! is_string( $hash ) || ! hash_equals( hash( 'sha256', BundleLoader::canonicalJson( $objects ) ), $hash ) ) {
			throw new BundleError( 'hash_mismatch', 'Packaging data hash does not match its content' );
		}
		return new self( $data );
	}

	/**
	 * Material codes, in the order of the list.
	 *
	 * @return string[] Codes.
	 */
	public function materials(): array {
		return array_values( array_map( 'strval', (array) $this->data['materials']['codes'] ) );
	}

	/**
	 * "Information requested from the manufacturer": not a material, counted as missing.
	 *
	 * @return string Code.
	 */
	public function requested(): string {
		return (string) ( $this->data['materials']['requested'] ?? 'requested' );
	}

	/**
	 * Version of the list, copied into each product (T214 knows what to map).
	 *
	 * @return string Version.
	 */
	public function materialsVersion(): string {
		return (string) ( $this->data['materials']['version'] ?? '' );
	}

	/**
	 * A material of the list, or the requested code.
	 *
	 * @param string $code Code.
	 * @return bool True when allowed.
	 */
	public function isMaterial( string $code ): bool {
		return $code === $this->requested() || in_array( $code, $this->materials(), true );
	}

	/**
	 * Language of the admin texts: German for a German admin, else English.
	 *
	 * @param string $locale Locale of the user.
	 * @return string `en` or `de`.
	 */
	public function adminLang( string $locale ): string {
		$lang = strtolower( substr( $locale, 0, 2 ) );
		return isset( $this->data['labels'][ $lang ] ) ? $lang : 'en';
	}

	/**
	 * Label of a material in a language (else English, else the code).
	 *
	 * @param string $code Code.
	 * @param string $lang Language.
	 * @return string Label.
	 */
	public function materialLabel( string $code, string $lang ): string {
		return (string) ( $this->data['labels'][ $lang ][ $code ] ?? $this->data['labels']['en'][ $code ] ?? $code );
	}

	/**
	 * Text of a rule for the regulation screen (`rule`, `asks`, `note`, `where`), null without one.
	 *
	 * @param string $lang Language.
	 * @param string $kind Kind.
	 * @param string $id   Rule id or jurisdiction.
	 * @return string|null Text.
	 */
	public function regulation( string $lang, string $kind, string $id ): ?string {
		$t = $this->data['regulation'][ $lang ][ $kind ][ $id ] ?? $this->data['regulation']['en'][ $kind ][ $id ] ?? null;
		return is_string( $t ) ? $t : null;
	}

	/**
	 * Wording for customers in a language, else in English, placeholders filled in.
	 *
	 * @param string $lang   Language.
	 * @param string $key    `none` or `parcel`.
	 * @param array  $params Name => value.
	 * @return array Array( 'text', 'lang' ).
	 */
	public function storefront( string $lang, string $key, array $params = array() ): array {
		$text = $this->data['storefront'][ $lang ][ $key ] ?? null;
		$used = $lang;
		if ( ! is_string( $text ) ) {
			$text = (string) ( $this->data['storefront']['en'][ $key ] ?? $key );
			$used = 'en';
		}
		foreach ( $params as $name => $value ) {
			$text = str_replace( '{' . $name . '}', (string) $value, $text );
		}
		return array(
			'text' => $text,
			'lang' => $used,
		);
	}
}
