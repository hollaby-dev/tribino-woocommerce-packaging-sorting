<?php
/**
 * Error raised by the evaluator, with the same codes as packages/engine/src/evaluate.ts.
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Engine;

/**
 * Invalid input of the engine. Codes: invalid_date, invalid_quantity.
 */
final class EngineError extends \InvalidArgumentException {

	/**
	 * Machine-readable code, identical to EngineError.code in TypeScript.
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
