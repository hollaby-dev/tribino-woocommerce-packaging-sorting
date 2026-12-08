<?php
/**
 * Error raised when a rule bundle cannot be used.
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Rules;

/**
 * Codes: unreadable, invalid_json, unsupported_format, hash_mismatch, wrong_obligation.
 */
final class BundleError extends \RuntimeException {

	/**
	 * Machine-readable code.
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
