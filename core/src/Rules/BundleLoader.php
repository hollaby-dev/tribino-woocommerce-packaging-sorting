<?php
/**
 * Loader of the rule bundle embedded in a plugin.
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Rules;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never printed: the screens show their own escaped texts (T403).

/**
 * Reads `rules/rules.bundle.json` of a plugin (written by tools/woo-bundle.ts, T115), or the
 * full bundle of packages/rules (same hash rule), and refuses it when its SHA-256 does not
 * match its content: a file damaged in transit or edited by hand is never evaluated.
 *
 * The hash is the SHA-256 of the canonical JSON of the bundle without its `hash` field: keys
 * sorted, no spaces, strings as JSON.stringify writes them (canonicalJson of
 * packages/rules/src/compile.ts). The content is decoded twice: as objects to rebuild the
 * canonical text (an empty object stays `{}`), and as arrays for the engine.
 */
final class BundleLoader {

	/**
	 * Format of a plugin bundle (WOO_BUNDLE_FORMAT of tools/woo-bundle.ts).
	 */
	const PLUGIN_FORMAT = 1;

	/**
	 * Format of the rules inside (RULE_FORMAT of packages/rules/src/schema.ts).
	 */
	const RULES_FORMAT = 1;

	/**
	 * Loads and checks a bundle file.
	 *
	 * @param string      $file       Path of the JSON file.
	 * @param string|null $obligation Obligation the plugin expects (consigne, clp...), or null.
	 * @return array Bundle, as arrays (rules, templates, pending, texts, containers, hash...).
	 * @throws BundleError When unreadable, invalid, of another format, or when the hash or the obligation differ.
	 */
	public static function fromFile( string $file, ?string $obligation = null ): array {
		$json = is_readable( $file ) ? file_get_contents( $file ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file of the plugin.
		if ( false === $json ) {
			throw new BundleError( 'unreadable', "rule bundle not readable: $file" );
		}
		return self::fromJson( $json, $obligation );
	}

	/**
	 * Checks a bundle given as JSON text.
	 *
	 * @param string      $json       JSON text.
	 * @param string|null $obligation Obligation the plugin expects, or null.
	 * @return array Bundle, as arrays.
	 * @throws BundleError When invalid, of another format, or when the hash or the obligation differ.
	 */
	public static function fromJson( string $json, ?string $obligation = null ): array {
		$objects = json_decode( $json, false );
		$bundle  = json_decode( $json, true );
		if ( ! $objects instanceof \stdClass || ! is_array( $bundle ) ) {
			throw new BundleError( 'invalid_json', 'rule bundle is not a JSON object: ' . json_last_error_msg() );
		}
		$is_plugin = array_key_exists( 'obligation', $bundle );
		$format    = $bundle['format'] ?? null;
		$rules_fmt = $is_plugin ? ( $bundle['rulesFormat'] ?? null ) : $format;
		if ( ( $is_plugin && self::PLUGIN_FORMAT !== $format ) || self::RULES_FORMAT !== $rules_fmt ) {
			throw new BundleError( 'unsupported_format', 'rule bundle format not supported: ' . self::jsonText( $format ) . ', rules ' . self::jsonText( $rules_fmt ) );
		}
		foreach ( array( 'rules', 'templates', 'texts', 'containers' ) as $key ) {
			if ( ! array_key_exists( $key, $bundle ) || ! is_array( $bundle[ $key ] ) ) {
				throw new BundleError( 'unsupported_format', "rule bundle without $key" );
			}
		}
		$hash = $bundle['hash'] ?? null;
		unset( $objects->hash );
		if ( ! is_string( $hash ) || ! hash_equals( hash( 'sha256', self::canonicalJson( $objects ) ), $hash ) ) {
			throw new BundleError( 'hash_mismatch', 'rule bundle hash does not match its content' );
		}
		if ( null !== $obligation && ( $bundle['obligation'] ?? null ) !== $obligation ) {
			throw new BundleError( 'wrong_obligation', 'rule bundle of ' . self::jsonText( $bundle['obligation'] ?? null ) . ", expected $obligation" );
		}
		return $bundle;
	}

	/**
	 * JSON with sorted keys and no spaces, identical to canonicalJson of packages/rules.
	 *
	 * @param mixed $value Value decoded with objects (json_decode without assoc).
	 * @return string Canonical JSON.
	 */
	public static function canonicalJson( $value ): string {
		if ( is_array( $value ) ) {
			return '[' . implode( ',', array_map( array( self::class, 'canonicalJson' ), $value ) ) . ']';
		}
		if ( $value instanceof \stdClass ) {
			$props = get_object_vars( $value );
			$keys  = array_map( 'strval', array_keys( $props ) );
			sort( $keys, SORT_STRING );
			$parts = array();
			foreach ( $keys as $k ) {
				$parts[] = self::jsonText( $k ) . ':' . self::canonicalJson( $props[ $k ] );
			}
			return '{' . implode( ',', $parts ) . '}';
		}
		if ( is_float( $value ) && is_finite( $value ) && floor( $value ) === $value && abs( $value ) < 1e15 ) {
			return (string) (int) $value; // JSON.stringify(1.0) is "1".
		}
		if ( is_float( $value ) ) {
			// Shortest round-trip digits, like JavaScript, whatever serialize_precision the host sets.
			$previous = ini_set( 'serialize_precision', '-1' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restored at once.
			$json     = self::jsonText( $value );
			if ( false !== $previous ) {
				ini_set( 'serialize_precision', $previous ); // phpcs:ignore WordPress.PHP.IniSet.Risky
			}
			return $json;
		}
		return self::jsonText( $value );
	}

	/**
	 * JSON.stringify of a scalar: no escaping of "/" nor of non-ASCII characters.
	 *
	 * @param mixed $value Scalar.
	 * @return string JSON text.
	 */
	private static function jsonText( $value ): string {
		$json = json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- the core runs without WordPress in PHPUnit.
		return false === $json ? 'null' : $json;
	}
}
