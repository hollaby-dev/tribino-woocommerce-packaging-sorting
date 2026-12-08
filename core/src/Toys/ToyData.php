<?php
/**
 * Official toy warnings and wording of the block (T206).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Toys;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never printed: the screens show their own escaped texts (T403).

use Cfb\Emballage\Rules\BundleError;
use Cfb\Emballage\Rules\BundleLoader;

/**
 * Reads `toys.texts.json` (written by tools/woo-toys-data.ts from the files of the Shopify app):
 * the wording of Annex V part B of Directive 2009/48/EC in 23 languages, that of Annex III of
 * Regulation (EU) 2025/2509 in 24, the checks of Article 11(1) and the wording of the block (ages,
 * passport) in the languages of the EU. No value of the law is written in the code.
 */
final class ToyData {

	const FORMAT = 1;

	/** Regimes: the directive, then the regulation. */
	const DIRECTIVE  = '2009';
	const REGULATION = '2030';

	/**
	 * Decoded file.
	 *
	 * @var array
	 */
	private $data;

	/**
	 * Data already checked.
	 *
	 * @param array $data Decoded `toys.texts.json`.
	 */
	public function __construct( array $data ) {
		$this->data = $data;
	}

	/**
	 * Reads and checks `toys.texts.json` (format and SHA-256 of the canonical JSON).
	 *
	 * @param string $file Path.
	 * @return self
	 * @throws BundleError When the file is missing, not JSON, of another format or altered.
	 */
	public static function fromFile( string $file ): self {
		$raw = is_readable( $file ) ? file_get_contents( $file ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file of the plugin.
		if ( false === $raw ) {
			throw new BundleError( 'unreadable', 'Toy warnings not readable: ' . basename( $file ) );
		}
		$objects = json_decode( $raw );
		$data    = json_decode( $raw, true );
		if ( ! $objects instanceof \stdClass || ! is_array( $data ) ) {
			throw new BundleError( 'invalid_json', 'Toy warnings are not a JSON object' );
		}
		if ( self::FORMAT !== ( $data['format'] ?? null ) || ! is_array( $data['directive']['en'] ?? null ) || ! is_array( $data['controls']['codes']['valeurs'] ?? null ) ) {
			throw new BundleError( 'unsupported_format', 'Toy warnings format not supported' );
		}
		$hash = $data['hash'] ?? null;
		unset( $objects->hash );
		if ( ! is_string( $hash ) || ! hash_equals( hash( 'sha256', BundleLoader::canonicalJson( $objects ) ), $hash ) ) {
			throw new BundleError( 'hash_mismatch', 'Toy warnings hash does not match their content' );
		}
		return new self( $data );
	}

	/**
	 * Consolidated text of the directive read (`02009L0048-20260829`).
	 *
	 * @return string
	 */
	public function version(): string {
		return (string) ( $this->data['version'] ?? '' );
	}

	/**
	 * Checks of Article 11(1) (`controles.json`).
	 *
	 * @return array Controls.
	 */
	public function controls(): array {
		return (array) $this->data['controls'];
	}

	/**
	 * Warning codes, in the order of Annex V part B.
	 *
	 * @return string[] Codes.
	 */
	public function codes(): array {
		return array_values( (array) $this->data['controls']['codes']['valeurs'] );
	}

	/**
	 * Languages with the official wording of a regime.
	 *
	 * @param string $regime DIRECTIVE or REGULATION.
	 * @return string[] Languages.
	 */
	public function languages( string $regime ): array {
		return array_keys( (array) ( $this->data[ self::REGULATION === $regime ? 'regulation' : 'directive' ] ?? array() ) );
	}

	/**
	 * Official wording of a warning, `{age}` filled in ("..." without age); null when the
	 * language or the code is missing.
	 *
	 * @param string   $code   Code.
	 * @param string   $lang   Language.
	 * @param int|null $age    Age of the chemical toy warning, in years.
	 * @param string   $regime Regime.
	 * @return string|null Text.
	 */
	public function text( string $code, string $lang, ?int $age, string $regime ): ?string {
		$t = $this->data[ self::REGULATION === $regime ? 'regulation' : 'directive' ][ $lang ]['warnings'][ $code ] ?? null;
		return is_string( $t ) ? str_replace( '{age}', null === $age ? '...' : (string) $age, $t ) : null;
	}

	/**
	 * Word before the warnings (Article 11(2)), with a capital letter; null without the language.
	 *
	 * @param string $lang   Language.
	 * @param int    $count  Number of warnings.
	 * @param string $regime Regime.
	 * @return string|null Word.
	 */
	public function word( string $lang, int $count, string $regime ): ?string {
		if ( self::REGULATION === $regime ) {
			$w = $this->data['regulation'][ $lang ]['word'] ?? null;
		} else {
			$w = $this->data['directive'][ $lang ][ $count > 1 ? 'many' : 'one' ] ?? null;
		}
		if ( ! is_string( $w ) || '' === $w ) {
			return null;
		}
		return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( mb_substr( $w, 0, 1, 'UTF-8' ), 'UTF-8' ) . mb_substr( $w, 1, null, 'UTF-8' ) : ucfirst( $w );
	}

	/**
	 * Wording of the block in a language, else in English, placeholders filled in.
	 *
	 * @param string $lang   Language.
	 * @param string $key    Key (`age_min`, `passport_link`...).
	 * @param array  $params Name => value.
	 * @return array Array( 'text', 'lang' ).
	 */
	public function ui( string $lang, string $key, array $params = array() ): array {
		$text = $this->data['ui'][ $lang ][ $key ] ?? null;
		$used = $lang;
		if ( ! is_string( $text ) ) {
			$text = (string) ( $this->data['ui']['en'][ $key ] ?? $key );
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

	/**
	 * An age in months as the packaging writes it: years for a whole number of years, else
	 * months, with the plural form of the language (rule `plural` of each locale, as the theme
	 * block of the Shopify app).
	 *
	 * @param string $lang   Language.
	 * @param int    $months Age in months.
	 * @return array Array( 'text', 'lang' ).
	 */
	public function age( string $lang, int $months ): array {
		$unit = 'months';
		$n    = $months;
		if ( $months >= 12 && 0 === $months % 12 ) {
			$unit = 'years';
			$n    = intdiv( $months, 12 );
		}
		$rule = $this->ui( $lang, 'plural' );
		$cat  = self::pluralCategory( $rule['text'], $n );
		return $this->ui( $rule['lang'], $unit . '_' . $cat, array( 'count' => $n ) );
	}

	/**
	 * Plural category (CLDR) of a number for a rule of the locales.
	 *
	 * @param string $rule Rule (`one`, `one_mod10`, `one_few_mod10`, `one_mod100`, `ro`, `mt`).
	 * @param int    $n    Number.
	 * @return string `one`, `two`, `few`, `many` or `other`.
	 */
	public static function pluralCategory( string $rule, int $n ): string {
		$n10  = $n % 10;
		$n100 = $n % 100;
		switch ( $rule ) {
			case 'one_mod10':
				return 1 === $n10 && 11 !== $n100 ? 'one' : 'other';
			case 'one_few_mod10':
				if ( 1 === $n10 && 11 !== $n100 ) {
					return 'one';
				}
				return $n10 >= 2 && $n10 <= 4 && ( $n100 < 12 || $n100 > 14 ) ? 'few' : 'other';
			case 'one_mod100':
				return 1 === $n100 ? 'one' : 'other';
			case 'ro':
				if ( 1 === $n ) {
					return 'one';
				}
				return 0 === $n || ( $n100 >= 1 && $n100 <= 19 ) ? 'few' : 'other';
			case 'mt':
				if ( 1 === $n ) {
					return 'one';
				}
				if ( 2 === $n ) {
					return 'two';
				}
				if ( 0 === $n || ( $n100 >= 3 && $n100 <= 10 ) ) {
					return 'few';
				}
				return $n100 >= 11 && $n100 <= 19 ? 'many' : 'other';
			default:
				return 1 === $n ? 'one' : 'other';
		}
	}
}
