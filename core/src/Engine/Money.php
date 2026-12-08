<?php
/**
 * Money of the engine, port of packages/engine/src/money.ts.
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Engine;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never printed: the screens show their own escaped texts (T403).

/**
 * Amounts in integer minor units (cents), decimal strings in and out, exact integer
 * arithmetic, no float (01-architecture.md 4.2). Negative values are refused: a rule never
 * produces a negative fee. Integers stay under 2^53 - 1, the bound of the TypeScript engine,
 * so both implementations refuse the same amounts.
 *
 * A rounding is an array `array( 'mode' => 'half_up'|'up', 'digits' => int )`.
 */
final class Money {

	const MAX_DIGITS = 6;

	/**
	 * Number.MAX_SAFE_INTEGER of JavaScript.
	 */
	const MAX_SAFE = 9007199254740991;

	const DECIMAL = '/^(0|[1-9][0-9]*)(?:\.([0-9]+))?$/';

	/**
	 * Checks a number of decimal digits.
	 *
	 * @param mixed $digits Digits after the decimal point.
	 * @throws MoneyError When not an integer from 0 to MAX_DIGITS.
	 */
	private static function checkDigits( $digits ): void {
		if ( ! is_int( $digits ) || $digits < 0 || $digits > self::MAX_DIGITS ) {
			throw new MoneyError( 'invalid_digits', 'digits must be an integer from 0 to ' . self::MAX_DIGITS . ': ' . self::jsonText( $digits ) );
		}
	}

	/**
	 * Checks an amount or a quantity in minor units.
	 *
	 * @param mixed  $minor Value to check.
	 * @param string $what  Name used in the message.
	 * @throws MoneyError When not a non-negative safe integer.
	 */
	private static function checkMinor( $minor, string $what ): void {
		// A float without fraction is an integer in JavaScript (JSON "6.0"): same answer here.
		if ( is_float( $minor ) && is_finite( $minor ) && floor( $minor ) === $minor ) {
			if ( $minor < 0 ) {
				throw new MoneyError( 'negative', "$what must not be negative: $minor" );
			}
			if ( $minor > self::MAX_SAFE ) {
				throw new MoneyError( 'unsafe_integer', "$what is too large: $minor" );
			}
			return;
		}
		if ( ! is_int( $minor ) ) {
			throw new MoneyError( 'not_integer', "$what must be an integer: " . self::jsonText( $minor ) );
		}
		if ( $minor < 0 ) {
			throw new MoneyError( 'negative', "$what must not be negative: $minor" );
		}
		if ( $minor > self::MAX_SAFE ) {
			throw new MoneyError( 'unsafe_integer', "$what is too large: $minor" );
		}
	}

	/**
	 * Product of two non-negative integers, refused past PHP_INT_MAX (never a float).
	 *
	 * @param int $a First factor.
	 * @param int $b Second factor.
	 * @return int The product.
	 * @throws MoneyError On overflow.
	 */
	private static function mul( int $a, int $b ): int {
		if ( 0 !== $a && $b > intdiv( PHP_INT_MAX, $a ) ) {
			throw new MoneyError( 'unsafe_integer', 'amount is too large' );
		}
		return $a * $b;
	}

	/**
	 * Sum of two non-negative integers, refused past PHP_INT_MAX.
	 *
	 * @param int $a First term.
	 * @param int $b Second term.
	 * @return int The sum.
	 * @throws MoneyError On overflow.
	 */
	private static function add( int $a, int $b ): int {
		if ( $b > PHP_INT_MAX - $a ) {
			throw new MoneyError( 'unsafe_integer', 'amount is too large' );
		}
		return $a + $b;
	}

	/**
	 * Integer under the bound of the TypeScript engine.
	 *
	 * @param int $value Value to check.
	 * @return int The value.
	 * @throws MoneyError Past 2^53 - 1.
	 */
	private static function toSafe( int $value ): int {
		if ( $value > self::MAX_SAFE ) {
			throw new MoneyError( 'unsafe_integer', "amount is too large: $value" );
		}
		return $value;
	}

	/**
	 * 10 to the power n, as an integer.
	 *
	 * @param int $n Exponent, from 0 to 18.
	 * @return int The power.
	 */
	private static function pow10( int $n ): int {
		return (int) ( '1' . str_repeat( '0', $n ) );
	}

	/**
	 * Reads a positive decimal string ("0.25", "1", "0.2395") as an exact fraction.
	 *
	 * @param mixed $value Decimal string.
	 * @return int[] Array( numerator, denominator ).
	 * @throws MoneyError When not a positive decimal string.
	 */
	private static function parseFraction( $value ): array {
		if ( ! is_string( $value ) ) {
			throw new MoneyError( 'invalid_decimal', 'amount must be a decimal string, got ' . self::jsType( $value ) );
		}
		$text = trim( $value );
		if ( '' !== $text && '-' === $text[0] ) {
			throw new MoneyError( 'negative', "amount must not be negative: $value" );
		}
		if ( ! preg_match( self::DECIMAL, $text, $m ) ) {
			throw new MoneyError( 'invalid_decimal', 'not a decimal string: ' . self::jsonText( $value ) );
		}
		$frac   = isset( $m[2] ) ? $m[2] : '';
		$digits = $m[1] . $frac;
		if ( strlen( ltrim( $digits, '0' ) ) > 18 || strlen( $frac ) > 18 ) {
			throw new MoneyError( 'unsafe_integer', "amount is too large: $value" );
		}
		return array( (int) $digits, self::pow10( strlen( $frac ) ) );
	}

	/**
	 * JSON text of a value for an error message, without WordPress.
	 *
	 * @param mixed $value Any value.
	 * @return string JSON text.
	 */
	private static function jsonText( $value ): string {
		$json = json_encode( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- the core runs without WordPress in PHPUnit.
		return false === $json ? gettype( $value ) : $json;
	}

	/**
	 * Name of the JavaScript type of a value, for messages.
	 *
	 * @param mixed $value Any value.
	 * @return string The type.
	 */
	private static function jsType( $value ): string {
		if ( is_int( $value ) || is_float( $value ) ) {
			return 'number';
		}
		if ( is_bool( $value ) ) {
			return 'boolean';
		}
		return is_null( $value ) ? 'object' : gettype( $value );
	}

	/**
	 * Rounds num/den (positive) to an integer.
	 *
	 * @param int    $num  Numerator.
	 * @param int    $den  Denominator.
	 * @param string $mode Rounding mode, half_up or up.
	 * @return int The rounded quotient.
	 */
	private static function roundFraction( int $num, int $den, string $mode ): int {
		$q = intdiv( $num, $den );
		$r = $num % $den;
		if ( 0 === $r ) {
			return $q;
		}
		if ( 'up' === $mode ) {
			return $q + 1;
		}
		return $r >= $den - $r ? $q + 1 : $q;
	}

	/**
	 * Rounding of a rule: "half_up_2" gives half_up with 2 digits, "entier" half_up with 0.
	 *
	 * @param mixed $spec Field `arrondi` of a rule.
	 * @return array Rounding.
	 * @throws MoneyError On an unknown rounding.
	 */
	public static function parseRounding( $spec ): array {
		if ( 'entier' === $spec ) {
			return array(
				'mode'   => 'half_up',
				'digits' => 0,
			);
		}
		if ( ! is_string( $spec ) || ! preg_match( '/^(half_up|up)_([0-9])$/', $spec, $m ) ) {
			throw new MoneyError( 'invalid_rounding', 'unknown rounding: ' . self::jsonText( $spec ) );
		}
		$digits = (int) $m[2];
		self::checkDigits( $digits );
		return array(
			'mode'   => $m[1],
			'digits' => $digits,
		);
	}

	/**
	 * Decimal string to minor units, rounded (half_up to 2 digits by default).
	 *
	 * @param mixed      $value    Decimal string.
	 * @param array|null $rounding Rounding.
	 * @return int Minor units.
	 */
	public static function toMinor( $value, ?array $rounding = null ): int {
		$rounding = $rounding ?? array(
			'mode'   => 'half_up',
			'digits' => 2,
		);
		self::checkDigits( $rounding['digits'] );
		list( $num, $den ) = self::parseFraction( $value );
		return self::toSafe( self::roundFraction( self::mul( $num, self::pow10( $rounding['digits'] ) ), $den, $rounding['mode'] ) );
	}

	/**
	 * Minor units to a decimal string with `digits` digits (150 gives "1.50").
	 *
	 * @param mixed $minor  Minor units.
	 * @param mixed $digits Digits after the decimal point.
	 * @return string Decimal string.
	 */
	public static function formatMinor( $minor, $digits = 2 ): string {
		self::checkDigits( $digits );
		self::checkMinor( $minor, 'amount' );
		if ( 0 === $digits ) {
			return (string) $minor;
		}
		$s = str_pad( (string) $minor, $digits + 1, '0', STR_PAD_LEFT );
		return substr( $s, 0, -$digits ) . '.' . substr( $s, -$digits );
	}

	/**
	 * Unit amount times an integer quantity (pack of 6: 25 x 6 = 150).
	 *
	 * @param mixed $minor    Unit amount in minor units.
	 * @param mixed $quantity Quantity.
	 * @return int Product in minor units.
	 */
	public static function multiplyMinor( $minor, $quantity ): int {
		self::checkMinor( $minor, 'amount' );
		self::checkMinor( $quantity, 'quantity' );
		return self::toSafe( self::mul( $minor, $quantity ) );
	}

	/**
	 * Exact sum of amounts in minor units.
	 *
	 * @param array $amounts Amounts in minor units.
	 * @return int Sum.
	 */
	public static function sumMinor( array $amounts ): int {
		$total = 0;
		foreach ( $amounts as $a ) {
			self::checkMinor( $a, 'amount' );
			$total = self::add( $total, $a );
		}
		return self::toSafe( $total );
	}

	/**
	 * Currency conversion at the rate of the store (`rate`: units of the target currency for
	 * one unit of the source currency). Default: next cent up, never less than the legal
	 * minimum (A1-consigne-2 10.6).
	 *
	 * @param mixed      $minor Amount in minor units of the source currency.
	 * @param mixed      $rate  Decimal string.
	 * @param array|null $from  Array( 'digits' => int ) of the source currency.
	 * @param array|null $to    Rounding in the target currency.
	 * @return int Amount in minor units of the target currency.
	 */
	public static function convertMinor( $minor, $rate, ?array $from = null, ?array $to = null ): int {
		$from = $from ?? array( 'digits' => 2 );
		$to   = $to ?? array(
			'mode'   => 'up',
			'digits' => 2,
		);
		self::checkMinor( $minor, 'amount' );
		self::checkDigits( $from['digits'] );
		self::checkDigits( $to['digits'] );
		list( $r_num, $r_den ) = self::parseFraction( $rate );
		$num                   = self::mul( self::mul( $minor, $r_num ), self::pow10( $to['digits'] ) );
		$den                   = self::mul( $r_den, self::pow10( $from['digits'] ) );
		return self::toSafe( self::roundFraction( $num, $den, $to['mode'] ) );
	}

	/**
	 * VAT contained in a gross amount at `rate_percent` ("19", "7", "0", "25.5"), half_up,
	 * and net = gross - VAT: the sum always gives back the legal gross amount.
	 *
	 * @param mixed $gross_minor  Gross amount in minor units.
	 * @param mixed $rate_percent Rate in percent, decimal string.
	 * @return array Array( 'net' => int, 'tax' => int ).
	 */
	public static function splitGross( $gross_minor, $rate_percent ): array {
		self::checkMinor( $gross_minor, 'amount' );
		list( $r_num, $r_den ) = self::parseFraction( $rate_percent );
		$num                   = self::mul( $gross_minor, $r_num );
		$den                   = self::add( self::mul( 100, $r_den ), $r_num );
		$tax                   = self::toSafe( self::roundFraction( $num, $den, 'half_up' ) );
		return array(
			'net' => $gross_minor - $tax,
			'tax' => $tax,
		);
	}

	/**
	 * VAT added to a net amount at `rate_percent`, half_up.
	 *
	 * @param mixed $net_minor    Net amount in minor units.
	 * @param mixed $rate_percent Rate in percent, decimal string.
	 * @return int VAT in minor units.
	 */
	public static function taxOnNet( $net_minor, $rate_percent ): int {
		self::checkMinor( $net_minor, 'amount' );
		list( $r_num, $r_den ) = self::parseFraction( $rate_percent );
		return self::toSafe( self::roundFraction( self::mul( $net_minor, $r_num ), self::mul( 100, $r_den ), 'half_up' ) );
	}

	/**
	 * Net amount to charge in a net-price catalogue so that net + rounded VAT gives exactly
	 * the legal gross amount (A1-consigne-2 10.5, case T15); when no net amount fits, the
	 * smallest net amount whose gross amount exceeds the legal minimum.
	 *
	 * @param mixed $gross_minor  Legal gross amount in minor units.
	 * @param mixed $rate_percent Rate in percent, decimal string.
	 * @return array Array( 'net' => int, 'tax' => int ).
	 */
	public static function netFromGross( $gross_minor, $rate_percent ): array {
		self::checkMinor( $gross_minor, 'amount' );
		list( $r_num, $r_den ) = self::parseFraction( $rate_percent );
		$den                   = self::add( self::mul( 100, $r_den ), $r_num );
		$first                 = self::toSafe( self::roundFraction( self::mul( self::mul( $gross_minor, 100 ), $r_den ), $den, 'half_up' ) );
		foreach ( array( $first, $first - 1, $first + 1 ) as $net ) {
			if ( $net < 0 ) {
				continue;
			}
			$tax = self::taxOnNet( $net, $rate_percent );
			if ( $net + $tax === $gross_minor ) {
				return array(
					'net' => $net,
					'tax' => $tax,
				);
			}
		}
		for ( $net = max( 0, $first - 1 ); ; $net++ ) {
			$tax = self::taxOnNet( $net, $rate_percent );
			if ( $net + $tax >= $gross_minor ) {
				return array(
					'net' => $net,
					'tax' => $tax,
				);
			}
		}
	}
}
