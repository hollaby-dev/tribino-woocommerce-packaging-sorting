<?php
/**
 * CSV of the monthly export, byte for byte the one of the Shopify app.
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Export;

/**
 * Port of `toCsv` (`packages/shopify-core/src/export/format.ts`): separator and decimal mark of
 * the language of the merchant (`;` and comma in German, French, Dutch... as Excel expects
 * them, `,` and point in English), UTF-8 with BOM, CRLF, text cells that would start a formula
 * neutralized. Columns and labels: `export` of the rule bundle (`export-schema.json` and the
 * `export.column.*` texts). Pure.
 */
final class Csv {

	/**
	 * Languages for which Excel expects the semicolon and the decimal comma.
	 */
	const SEMICOLON = array( 'de', 'fr', 'nl', 'it', 'es', 'pt', 'da', 'sv', 'fi', 'nb', 'no', 'pl', 'cs', 'sk', 'hu', 'ro', 'hr', 'lt', 'lv', 'et', 'sl', 'bg', 'el' );

	/**
	 * Language of a locale ("de_DE" gives "de").
	 *
	 * @param string $locale Locale.
	 * @return string Language.
	 */
	private static function lang( string $locale ): string {
		$parts = preg_split( '/[-_]/', strtolower( $locale ) );
		return (string) ( $parts[0] ?? '' );
	}

	/**
	 * Separator and decimal mark of a locale.
	 *
	 * @param string $locale Locale.
	 * @return array Array( 'separator' => ',' or ';', 'decimal' => '.' or ',' ).
	 */
	public static function format( string $locale ): array {
		return in_array( self::lang( $locale ), self::SEMICOLON, true ) ? array(
			'separator' => ';',
			'decimal'   => ',',
		) : array(
			'separator' => ',',
			'decimal'   => '.',
		);
	}

	/**
	 * Label of a column in the language of the locale, else English, else its key.
	 *
	 * @param array  $column Array( 'key', 'type', 'label' ).
	 * @param array  $labels Label key => language => text.
	 * @param string $locale Locale.
	 * @return string Label.
	 */
	public static function label( array $column, array $labels, string $locale ): string {
		$lang = self::lang( $locale );
		$lang = '' === $lang ? 'en' : $lang;
		return (string) ( $labels[ $column['label'] ][ $lang ] ?? $labels[ $column['label'] ]['en'] ?? $column['key'] );
	}

	/**
	 * CSV of rows.
	 *
	 * @param array  $rows    Rows, column key => value.
	 * @param array  $columns Columns.
	 * @param array  $labels  Label key => language => text.
	 * @param string $locale  Locale of the merchant.
	 * @return string CSV.
	 */
	public static function toCsv( array $rows, array $columns, array $labels, string $locale ): string {
		$f     = self::format( $locale );
		$sep   = $f['separator'];
		$esc   = static function ( string $v ) use ( $sep ): string {
			return false !== strpos( $v, $sep ) || preg_match( '/["\r\n]/', $v ) ? '"' . str_replace( '"', '""', $v ) . '"' : $v;
		};
		$out   = array();
		$out[] = implode(
			$sep,
			array_map(
				static function ( array $c ) use ( $esc, $labels, $locale ): string {
					return $esc( self::label( $c, $labels, $locale ) );
				},
				$columns
			)
		);
		foreach ( $rows as $r ) {
			$cells = array();
			foreach ( $columns as $c ) {
				$v = $r[ $c['key'] ] ?? null;
				if ( null === $v || '' === $v ) {
					$cells[] = '';
				} elseif ( 'decimal' === $c['type'] ) {
					$cells[] = self::replaceFirst( '.', $f['decimal'], self::jsString( $v ) );
				} elseif ( 'integer' === $c['type'] ) {
					$cells[] = self::jsString( $v );
				} else {
					$s       = self::jsString( $v );
					$cells[] = $esc( preg_match( '/^[=+\-@\t\r]/', $s ) ? "'" . $s : $s );
				}
			}
			$out[] = implode( $sep, $cells );
		}
		return "\u{FEFF}" . implode( "\r\n", $out ) . "\r\n";
	}

	/**
	 * `String(value)` of JavaScript for a cell.
	 *
	 * @param mixed $v Value.
	 * @return string Text.
	 */
	private static function jsString( $v ): string {
		if ( is_bool( $v ) ) {
			return $v ? 'true' : 'false';
		}
		if ( is_float( $v ) && floor( $v ) === $v && abs( $v ) < 1e15 ) {
			return (string) (int) $v;
		}
		return (string) $v;
	}

	/**
	 * First occurrence replaced, as `String.prototype.replace` with a string pattern.
	 *
	 * @param string $search  Searched.
	 * @param string $replace Replacement.
	 * @param string $subject Text.
	 * @return string Text.
	 */
	private static function replaceFirst( string $search, string $replace, string $subject ): string {
		$at = strpos( $subject, $search );
		return false === $at ? $subject : substr_replace( $subject, $replace, $at, strlen( $search ) );
	}
}
