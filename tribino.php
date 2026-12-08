<?php
/**
 * Plugin Name: Tribino: Packaging Sorting Info for WooCommerce
 * Plugin URI: https://hollaby.com/tribino/
 * Description: Describe each packaging once, apply it to your products, and show customers how to sort it before purchase, apart from the product description: in France, the Info-tri copied from your packaging, and the parcel in the cart.
 * Version: 0.1.0
 * Requires at least: 7.0
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 11.2
 * WC tested up to: 11.3
 * Author: Hollaby
 * Author URI: https://hollaby.com/
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tribino
 * Domain Path: /core/languages
 *
 * Source file of the plugin: tools/woo-build.ts renames the namespace of the shared core
 * (Cfb\Emballage) for this plugin, embeds the core, its loader and the rule bundle, and
 * zips the result (docs/03-woocommerce.md 3.9). The obligation below is how the build knows the
 * rules of this plugin while the Shopify app declares none in its extensions (T223).
 *
 * @package Cfb\Emballage
 */

defined( 'ABSPATH' ) || exit;

require __DIR__ . '/core/autoload.php';

\Cfb\Emballage\Plugin::boot(
	array(
		'file'       => __FILE__,
		'obligation' => 'emballage-etiquette',
		'prefix'     => 'cfb_packaging',
		'name'       => 'Tribino',
		'packaging'  => true,
		'site'       => 'https://hollaby.com/tribino/',
		'help'       => array(
			'en' => 'https://hollaby.com/tribino/en/ppwr-packaging-label-date/',
			'de' => 'https://hollaby.com/tribino/de/ppwr-kennzeichnung-datum/',
		),
		'bundle'     => __DIR__ . '/rules/rules.bundle.json',
	)
);
