<?php
/**
 * Product attributes a plugin asks for, and how a form value becomes a stored value
 * (docs/03-woocommerce.md 2.2).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Admin;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never printed: the screens show their own escaped texts (T403).

/**
 * Pure. A field: `type` (`choice`, `integer`, `boolean`, `text`, `list`, `date`), `label`,
 * optional `options` (value => label, for `choice`), `min` and `max` (for `integer`; `max` is
 * the length for `text`, 500 by default), `help`. A `list` is typed as items separated by
 * semicolons or new lines (never commas: chemical names such as "1,3-Butadiene" have some) and
 * stored as a JSON list; a `list` with `options` (value => label) takes only those values, one
 * box each in the wizard (toy warnings, T396); a `date` is YYYY-MM-DD.
 * Values are stored as JSON in `_cfb_<key>` (read by `Woo\CartInput`).
 */
final class AttributeSchema {

	/**
	 * Fields, key => definition.
	 *
	 * @var array
	 */
	private $fields;

	/**
	 * Checks the definitions.
	 *
	 * @param array $fields Key => definition.
	 * @throws \InvalidArgumentException On an unknown type, a choice without options or a bad key.
	 */
	public function __construct( array $fields ) {
		foreach ( $fields as $key => $f ) {
			if ( ! is_string( $key ) || ! preg_match( '/^[a-z][a-z0-9_]*$/', $key ) ) {
				throw new \InvalidArgumentException( 'attribute key must be snake_case: ' . $key );
			}
			if ( ! in_array( $f['type'] ?? null, array( 'choice', 'integer', 'boolean', 'text', 'list', 'date' ), true ) ) {
				throw new \InvalidArgumentException( "unknown type for $key" );
			}
			if ( 'choice' === $f['type'] && empty( $f['options'] ) ) {
				throw new \InvalidArgumentException( "choice without options: $key" );
			}
		}
		$this->fields = $fields;
	}

	/**
	 * Field definitions.
	 *
	 * @return array Key => definition.
	 */
	public function fields(): array {
		return $this->fields;
	}

	/**
	 * Meta key of an attribute.
	 *
	 * @param string $key Attribute.
	 * @return string `_cfb_<key>`.
	 */
	public static function metaKey( string $key ): string {
		return '_cfb_' . $key;
	}

	/**
	 * Value of a form field. Empty: `clear` (the meta is deleted, the attribute is absent).
	 * `boolean` takes yes/no, 1/0, true/false, on; false clears (an absent attribute is false
	 * for the engine, whose conditions test `true`).
	 *
	 * @param string $key Attribute.
	 * @param mixed  $raw Form value.
	 * @return array Array( 'ok' => bool, 'value' => mixed, 'clear' => bool, 'error' => string code ).
	 */
	public function parse( string $key, $raw ): array {
		if ( ! isset( $this->fields[ $key ] ) ) {
			return self::error( 'unknown_attribute' );
		}
		$f    = $this->fields[ $key ];
		$text = is_scalar( $raw ) ? trim( (string) $raw ) : '';
		if ( '' === $text ) {
			return self::clear();
		}
		switch ( $f['type'] ) {
			case 'choice':
				foreach ( array_keys( $f['options'] ) as $option ) {
					if ( (string) $option === $text ) {
						return self::value( $option );
					}
				}
				return self::error( 'not_an_option' );
			case 'integer':
				if ( ! preg_match( '/^\d{1,9}$/', $text ) ) {
					return self::error( 'not_an_integer' );
				}
				$n = (int) $text;
				if ( ( isset( $f['min'] ) && $n < $f['min'] ) || ( isset( $f['max'] ) && $n > $f['max'] ) ) {
					return self::error( 'out_of_range' );
				}
				return self::value( $n );
			case 'boolean':
				$t = strtolower( $text );
				if ( in_array( $t, array( 'yes', '1', 'true', 'on' ), true ) ) {
					return self::value( true );
				}
				if ( in_array( $t, array( 'no', '0', 'false', 'off' ), true ) ) {
					return self::clear();
				}
				return self::error( 'not_a_boolean' );
			case 'list':
				$items = array();
				foreach ( preg_split( '/[;\n\r]+/', $text ) as $item ) {
					$item = trim( $item );
					if ( '' !== $item && ! in_array( $item, $items, true ) ) {
						$items[] = $item;
					}
				}
				foreach ( $items as $item ) {
					if ( strlen( $item ) > 200 ) {
						return self::error( 'too_long' );
					}
				}
				if ( count( $items ) > 20 ) {
					return self::error( 'too_many' );
				}
				if ( isset( $f['options'] ) && array() !== array_diff( $items, array_map( 'strval', array_keys( $f['options'] ) ) ) ) {
					return self::error( 'not_an_option' );
				}
				return array() === $items ? self::clear() : self::value( $items );
			case 'date':
				if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $text, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
					return self::error( 'not_a_date' );
				}
				return self::value( $text );
			default:
				return strlen( $text ) > (int) ( $f['max'] ?? 500 ) ? self::error( 'too_long' ) : self::value( $text );
		}
	}

	/**
	 * Stored form of a value: JSON, as `Woo\CartInput::decodeAttribute` reads it.
	 *
	 * @param mixed $value Value.
	 * @return string JSON.
	 */
	public static function encode( $value ): string {
		return (string) json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- pure, runs without WordPress in PHPUnit.
	}

	/**
	 * Form text of a stored value (for the edit field).
	 *
	 * @param mixed $value Decoded value.
	 * @return string Text.
	 */
	public static function formText( $value ): string {
		if ( true === $value ) {
			return 'yes';
		}
		if ( is_array( $value ) ) {
			return implode( '; ', array_map( 'strval', array_filter( $value, 'is_scalar' ) ) );
		}
		if ( null === $value || false === $value ) {
			return '';
		}
		return (string) $value;
	}

	/**
	 * A valid value.
	 *
	 * @param mixed $value Value.
	 * @return array Result.
	 */
	private static function value( $value ): array {
		return array(
			'ok'    => true,
			'value' => $value,
			'clear' => false,
			'error' => '',
		);
	}

	/**
	 * Clears the attribute.
	 *
	 * @return array Result.
	 */
	private static function clear(): array {
		return array(
			'ok'    => true,
			'value' => null,
			'clear' => true,
			'error' => '',
		);
	}

	/**
	 * An invalid value.
	 *
	 * @param string $code Error code.
	 * @return array Result.
	 */
	private static function error( string $code ): array {
		return array(
			'ok'    => false,
			'value' => null,
			'clear' => false,
			'error' => $code,
		);
	}
}
