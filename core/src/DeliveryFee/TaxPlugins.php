<?php
/**
 * Tax plugins that may already add the retail delivery fee (docs/apps/A4-frais-livraison-us.md 3
 * step 3, 9 case 12).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\DeliveryFee;

/**
 * Pure. Known tax plugins by folder (the main file may be renamed, the folder is the slug of the
 * plugin): AvaTax for WooCommerce computes both fees (Avalara, A4 1.1; the WooCommerce request
 * "Colorado Delivery Fee Double Total" comes from it), WooCommerce Tax (formerly part of
 * WooCommerce Shipping & Tax, `woocommerce-services`) is not verified (A4 15 question 3), so it
 * is warned about too. WooCommerce Tax has a filter that switches its own Colorado fee on
 * (`wc_services_apply_us_co_retail_delivery_fee`, version 2.8.7 of 2025-01-20, default amount
 * 0.28 USD: docs/marketing/A4-frais-livraison-us.md 3): when some code hooks it, the store
 * charges the Colorado fee twice, and the warning says so. The plugin warns and asks for a
 * confirmation; it never switches the other plugin off.
 */
final class TaxPlugins {

	/**
	 * Folder of the plugin => product name (a brand, not translated).
	 */
	const KNOWN = array(
		'woocommerce-avatax'   => 'AvaTax',
		'woocommerce-tax'      => 'WooCommerce Tax',
		'woocommerce-services' => 'WooCommerce Tax',
	);

	/**
	 * Filters by which a known tax plugin adds a state fee itself: filter => array( plugin name,
	 * state ).
	 */
	const FEE_FILTERS = array(
		'wc_services_apply_us_co_retail_delivery_fee' => array( 'WooCommerce Tax', 'CO' ),
	);

	/**
	 * States whose fee an active tax plugin adds for sure, because its filter is hooked.
	 *
	 * @param string[] $detected Names given by detect().
	 * @param string[] $hooked   Filters of FEE_FILTERS that have a callback on this site.
	 * @return array State => plugin name.
	 */
	public static function addedFees( array $detected, array $hooked ): array {
		$out = array();
		foreach ( self::FEE_FILTERS as $filter => $what ) {
			if ( in_array( $filter, $hooked, true ) && in_array( $what[0], $detected, true ) ) {
				$out[ $what[1] ] = $what[0];
			}
		}
		return $out;
	}

	/**
	 * Filters of FEE_FILTERS hooked on this site (read once plugins are loaded).
	 *
	 * @return string[] Filters.
	 */
	public static function hookedFilters(): array {
		$out = array();
		foreach ( array_keys( self::FEE_FILTERS ) as $filter ) {
			if ( has_filter( $filter ) ) {
				$out[] = $filter;
			}
		}
		return $out;
	}

	/**
	 * Names of the known tax plugins among the active ones.
	 *
	 * @param string[] $active Active plugin files (`woocommerce-avatax/woocommerce-avatax.php`).
	 * @return string[] Product names, without duplicates, in the order of KNOWN.
	 */
	public static function detect( array $active ): array {
		$folders = array();
		foreach ( $active as $file ) {
			if ( is_string( $file ) && false !== strpos( $file, '/' ) ) {
				$folders[ strtolower( strstr( $file, '/', true ) ) ] = true;
			}
		}
		$out = array();
		foreach ( self::KNOWN as $folder => $name ) {
			if ( isset( $folders[ $folder ] ) && ! in_array( $name, $out, true ) ) {
				$out[] = $name;
			}
		}
		return $out;
	}

	/**
	 * Active plugins of the site, network-wide ones included.
	 *
	 * @return string[] Plugin files.
	 */
	public static function active(): array {
		$active = (array) get_option( 'active_plugins', array() );
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		return array_values( array_filter( $active, 'is_string' ) );
	}
}
