<?php
/**
 * A refused part of a product save, without the green "Product updated" next to it (T397).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Admin;

/**
 * WooCommerce shows the refusal in red at the top of the edit screen, but WordPress also adds
 * its green "Product updated." (`message=1` in the redirect): two notices that say opposite
 * things. Once a refusal is added, the redirect after the save loses its `message` argument, so
 * only the red notice is left, and it says what was kept.
 */
final class SaveRefusal {

	/**
	 * Adds a refusal to the next screen.
	 *
	 * @param string $message Refusal, in plain language.
	 */
	public static function add( string $message ): void {
		\WC_Admin_Meta_Boxes::add_error( $message );
		if ( false === has_filter( 'redirect_post_location', array( self::class, 'location' ) ) ) {
			add_filter( 'redirect_post_location', array( self::class, 'location' ) );
		}
	}

	/**
	 * The redirect after the save, without its `message` argument. Pure.
	 *
	 * @param mixed $location Redirect URL.
	 * @return string URL.
	 */
	public static function location( $location ): string {
		$url = (string) $location;
		$url = (string) preg_replace( '/([?&])message=[^&#]*&/', '$1', $url );
		return (string) preg_replace( '/[?&]message=[^&#]*(?=#|$)/', '', $url );
	}
}
