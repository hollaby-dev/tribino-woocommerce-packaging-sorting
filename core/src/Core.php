<?php
/**
 * Shared core of the cfb WooCommerce plugins.
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage;

/**
 * Version and platform requirements of the shared core.
 */
final class Core {

	/**
	 * Version of the shared core, embedded in every plugin.
	 */
	const VERSION = '0.1.0';

	/**
	 * Lowest PHP version the plugins run on (WooCommerce marketplace minimum).
	 */
	const MIN_PHP = '7.4';

	/**
	 * Whether a PHP version can run the plugins.
	 *
	 * @param string $php_version A PHP version such as PHP_VERSION.
	 * @return bool True when the version is at least MIN_PHP.
	 */
	public static function supportsPhp( string $php_version ): bool {
		return version_compare( $php_version, self::MIN_PHP, '>=' );
	}

	/**
	 * Paid edition (T403, docs/03-woocommerce-3.md 3.38): its classes, such as the bulk assistant,
	 * are absent from the free edition built by tools/woo-build.ts. Screens that keep a function in
	 * both editions word their help for the edition they run in.
	 *
	 * @return bool True in the paid edition.
	 */
	public static function pro(): bool {
		return class_exists( __NAMESPACE__ . '\\Admin\\AttributeWizard' );
	}

	/**
	 * Loads the translations of the shared core for the current locale
	 * (`languages/tribino-<locale>.l10n.php`, PHP translation files of WordPress 6.5+).
	 * Called by each plugin on `init`.
	 */
	public static function loadTextdomain(): void {
		// The packaging (T223) and delivery fee (T227) strings have their own file: each stays under 100 KB.
		foreach ( array( 'tribino-', 'tribino-packaging-', 'tribino-delivery-fee-' ) as $file ) {
			load_textdomain( 'tribino', dirname( __DIR__ ) . '/languages/' . $file . determine_locale() . '.mo' );
		}
	}
}
