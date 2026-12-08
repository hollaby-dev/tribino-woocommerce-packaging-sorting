<?php
/**
 * Error raised by Money, with the same codes as packages/engine/src/money.ts.
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Engine;

/**
 * Invalid amount, rounding or digits. Codes: invalid_decimal, negative, not_integer,
 * unsafe_integer, invalid_rounding, invalid_digits.
 */
final class MoneyError extends \InvalidArgumentException {

	/**
	 * Machine-readable code, identical to MoneyError.code in TypeScript.
	 *
	 * @var string
	 */
	public $error_code;

	/**
	 * Creates the error.
	 *
	 * @param string $error_code Code of the error.
	 * @param string $message    Message for the developer.
	 */
	public function __construct( string $error_code, string $message ) {
		parent::__construct( $message );
		$this->error_code = $error_code;
	}
}
