<?php
/**
 * Rendering of display texts, port of packages/engine/src/render.ts.
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Engine;

/**
 * Pure functions shared by the product page badge, the admin preview and the tests.
 * Template syntax (catalogue `texts` of the bundle):
 * - `{attribute}`: the value; a list is joined the way of the language ("lead and DEHP");
 * - `{attribute|one|many}`: `one` when the attribute holds a single value, `many` otherwise.
 * A `{name}` missing from the data stays as it is (`{montant}` is filled by the caller).
 */
final class Render {

	/**
	 * Conjunction before the last item of a list, per language; other languages: commas only.
	 */
	const AND_WORDS = array(
		'en' => 'and',
		'de' => 'und',
		'fr' => 'et',
		'nl' => 'en',
		'sv' => 'och',
		'da' => 'og',
		'nb' => 'og',
		'fi' => 'ja',
		'es' => 'y',
		'it' => 'e',
		'pt' => 'e',
		'pl' => 'i',
	);

	/**
	 * Joins items the way of the language ("a, b and c").
	 *
	 * @param string[] $items Items.
	 * @param string   $lang  Language code.
	 * @return string Joined text.
	 */
	public static function joinList( array $items, string $lang ): string {
		$items = array_values( $items );
		if ( count( $items ) < 2 || ! isset( self::AND_WORDS[ $lang ] ) ) {
			return implode( ', ', $items );
		}
		$last = array_pop( $items );
		return implode( ', ', $items ) . ' ' . self::AND_WORDS[ $lang ] . ' ' . $last;
	}

	/**
	 * Renders a template with the product data of a display effect.
	 *
	 * @param string $template Template of the bundle.
	 * @param array  $data     Product data, attribute name to value.
	 * @param string $lang     Language code.
	 * @return string Rendered text.
	 */
	public static function renderText( string $template, array $data, string $lang ): string {
		return (string) preg_replace_callback(
			'/\{([a-z0-9_]+)(?:\|([^|}]*)\|([^}]*))?\}/',
			static function ( array $m ) use ( $data, $lang ): string {
				$name = $m[1];
				if ( ! array_key_exists( $name, $data ) || null === $data[ $name ] ) {
					return $m[0];
				}
				$v = $data[ $name ];
				if ( isset( $m[2] ) ) {
					return ( is_array( $v ) ? count( $v ) : 1 ) === 1 ? $m[2] : (string) $m[3];
				}
				return is_array( $v ) ? self::joinList( array_map( array( self::class, 'jsString' ), $v ), $lang ) : self::jsString( $v );
			},
			$template,
			-1,
			$count,
			PREG_UNMATCHED_AS_NULL
		);
	}

	/**
	 * String(value) of JavaScript: true gives "true", a list gives "a,b".
	 *
	 * @param mixed $v Attribute value.
	 * @return string Text.
	 */
	public static function jsString( $v ): string {
		if ( is_bool( $v ) ) {
			return $v ? 'true' : 'false';
		}
		if ( is_array( $v ) ) {
			return implode( ',', array_map( array( self::class, 'jsString' ), $v ) );
		}
		if ( null === $v ) {
			return 'null';
		}
		return (string) $v;
	}
}
