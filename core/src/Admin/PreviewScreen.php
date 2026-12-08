<?php
/**
 * Cart preview of the admin (T321, docs/03-woocommerce.md 3.15).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Admin;

use Cfb\Emballage\Engine\Evaluator;
use Cfb\Emballage\Engine\Money;
use Cfb\Emballage\Setup\SetupModel;
use Cfb\Emballage\Woo\CartInput;
use Cfb\Emballage\Woo\DisplayAdapter;
use Cfb\Emballage\Woo\FeeAdapter;

/**
 * "Preview a cart" (A1-consigne.md 3.4, E4): a delivery country among the chosen ones, 1 to 5
 * products and their quantities; the cart lines, the deposit lines as the real cart adds them
 * (same engine, same `FeeAdapter::plan()`), the VAT of each line, the total, and the notice of
 * the product page. Works before the activation: the rules of the chosen countries are used
 * even when nothing is charged yet. A plain GET form: nothing is written.
 */
final class PreviewScreen {

	/**
	 * Most products offered with a container, and without one.
	 */
	const MAX_WITH    = 50;
	const MAX_WITHOUT = 20;

	/**
	 * Rule bundle, or a function that gives it.
	 *
	 * @var array|callable
	 */
	private $bundle;

	/**
	 * Prefix, `[a-z0-9_]`.
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * Plugin name.
	 *
	 * @var string
	 */
	private $name;

	/**
	 * Settings of the setup (`countries`, `activatedAt`).
	 *
	 * @var array
	 */
	private $settings;

	/**
	 * Options of the product page notice (DisplayAdapter).
	 *
	 * @var array
	 */
	private $options;

	/**
	 * Preview of one plugin.
	 *
	 * @param array|callable $bundle   Rule bundle.
	 * @param string         $prefix   Prefix.
	 * @param string         $name     Plugin name.
	 * @param array          $settings Settings of the setup.
	 * @param array          $options  Options of the product page notice.
	 */
	public function __construct( $bundle, string $prefix, string $name, array $settings, array $options = array() ) {
		$this->bundle   = $bundle;
		$this->prefix   = $prefix;
		$this->name     = $name;
		$this->settings = $settings;
		$this->options  = $options;
	}

	/**
	 * Hooks the screen.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ), 61 );
	}

	/**
	 * Slug of the screen.
	 *
	 * @param string $prefix Prefix.
	 * @return string Slug.
	 */
	public static function slugOf( string $prefix ): string {
		return str_replace( '_', '-', $prefix ) . '-preview';
	}

	/**
	 * Adds the screen under WooCommerce.
	 */
	public function menu(): void {
		/* translators: %s: plugin name. */
		$menu = sprintf( __( '%s preview', 'tribino' ), $this->name );
		add_submenu_page( 'woocommerce', __( 'Preview a cart', 'tribino' ), $menu, 'manage_woocommerce', self::slugOf( $this->prefix ), array( $this, 'render' ) );
	}

	/**
	 * Bundle.
	 *
	 * @return array Bundle.
	 */
	private function bundle(): array {
		return is_callable( $this->bundle ) ? (array) call_user_func( $this->bundle ) : $this->bundle;
	}

	/**
	 * Rules of the chosen countries, before or after the activation.
	 *
	 * @return array Rules.
	 */
	private function rules(): array {
		$settings                = $this->settings;
		$settings['activatedAt'] = 'preview';
		return SetupModel::billableRules( (array) ( $this->bundle()['rules'] ?? array() ), $settings );
	}

	/**
	 * URL of a step of the setup.
	 *
	 * @param string $step Step.
	 * @return string URL.
	 */
	private function setupUrl( string $step ): string {
		return add_query_arg(
			array(
				'page' => str_replace( '_', '-', $this->prefix ),
				'step' => $step,
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Products the preview offers: those with a container (variations of a variable product
	 * one by one), then some without, by title.
	 *
	 * @return array Array( 'with' => id => title, 'without' => id => title ).
	 */
	private static function catalogue(): array {
		global $wpdb;
		$key = AttributeSchema::metaKey( 'container' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- read once per screen; no API lists products by a private meta with their variations.
		$ids  = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE m.meta_key = %s AND m.meta_value <> '' AND p.post_type IN ('product', 'product_variation') AND p.post_status IN ('publish', 'private') ORDER BY p.post_title, p.ID LIMIT 200", $key ) );
		$with = array();
		foreach ( array_map( 'intval', (array) $ids ) as $id ) {
			$p = wc_get_product( $id );
			if ( ! $p ) {
				continue;
			}
			$list = $p->is_type( 'variable' ) ? array_filter( array_map( 'wc_get_product', array_slice( $p->get_children(), 0, 10 ) ) ) : array( $p );
			foreach ( $list as $item ) {
				if ( count( $with ) >= self::MAX_WITH ) {
					break 2;
				}
				if ( $item->is_type( 'variable' ) || '' === (string) $item->get_price() ) {
					continue;
				}
				$with[ $item->get_id() ] = wp_strip_all_tags( $item->get_name() );
			}
		}
		$without = array();
		$others  = wc_get_products(
			array(
				'limit'      => self::MAX_WITHOUT + count( $with ),
				'status'     => array( 'publish' ),
				'type'       => array( 'simple' ),
				'orderby'    => 'title',
				'order'      => 'ASC',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one query per screen, limited.
					array(
						'key'     => $key,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);
		foreach ( $others as $p ) {
			if ( count( $without ) >= self::MAX_WITHOUT ) {
				break;
			}
			if ( ! isset( $with[ $p->get_id() ] ) && '' !== (string) $p->get_price() ) {
				$without[ $p->get_id() ] = wp_strip_all_tags( $p->get_name() );
			}
		}
		return array(
			'with'    => $with,
			'without' => $without,
		);
	}

	/**
	 * Amount as the store shows it ("1,50 €"), as text.
	 *
	 * @param int    $minor    Minor units.
	 * @param string $currency Currency.
	 * @return string Text.
	 */
	private static function money( int $minor, string $currency ): string {
		return html_entity_decode( wp_strip_all_tags( wc_price( (float) Money::formatMinor( $minor, wc_get_price_decimals() ), array( 'currency' => $currency ) ) ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Rate as the store writes it ("19 %").
	 *
	 * @param string $percent Rate.
	 * @return string Text.
	 */
	private static function rate( string $percent ): string {
		/* translators: %s: tax rate in percent, such as 19 or 5.5. */
		return sprintf( __( '%s%%', 'tribino' ), wc_format_localized_decimal( $percent ) );
	}

	/**
	 * Country name.
	 *
	 * @param string $code Code.
	 * @return string Name.
	 */
	private static function countryName( string $code ): string {
		$names = WC()->countries ? WC()->countries->get_countries() : array();
		return (string) ( $names[ $code ] ?? $code );
	}

	/**
	 * The screen.
	 */
	public function render(): void {
		$id = str_replace( '_', '-', $this->prefix ) . '-preview';
		echo '<div class="wrap" id="' . esc_attr( $id ) . '">';
		echo '<h1 id="' . esc_attr( $id . '-title' ) . '">' . esc_html__( 'Preview a cart', 'tribino' ) . '</h1>';
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			echo '<div class="notice notice-error" id="' . esc_attr( $id . '-denied' ) . '"><p id="' . esc_attr( $id . '-denied-text' ) . '">' . esc_html__( 'You are not allowed to see the store settings.', 'tribino' ) . '</p></div></div>';
			return;
		}
		$countries = array_values( (array) ( $this->settings['countries'] ?? array() ) );
		if ( array() === $countries ) {
			echo '<div class="notice notice-info inline" id="' . esc_attr( $id . '-no-country' ) . '"><p id="' . esc_attr( $id . '-no-country-text' ) . '">' . esc_html__( 'Choose the countries you sell to first: the preview shows the deposit of those countries.', 'tribino' ) . ' <a id="' . esc_attr( $id . '-no-country-link' ) . '" href="' . esc_url( $this->setupUrl( 'countries' ) ) . '">' . esc_html__( 'Choose countries', 'tribino' ) . '</a></p></div></div>';
			return;
		}
		echo '<p id="' . esc_attr( $id . '-intro' ) . '">' . esc_html__( 'Choose a delivery country and up to 5 products: you see the deposit lines, their VAT and the total as the cart will show them, and the text next to the price on the product page.', 'tribino' ) . '</p>';
		if ( empty( $this->settings['activatedAt'] ) ) {
			echo '<div class="notice notice-info inline" id="' . esc_attr( $id . '-inactive' ) . '"><p id="' . esc_attr( $id . '-inactive-text' ) . '">' . esc_html__( 'Nothing is charged yet: this is what your customers will pay once the deposit is active.', 'tribino' ) . ' <a id="' . esc_attr( $id . '-inactive-link' ) . '" href="' . esc_url( $this->setupUrl( 'activate' ) ) . '">' . esc_html__( 'Activate the deposit', 'tribino' ) . '</a></p></div>';
		}
		$catalogue = self::catalogue();
		if ( array() === $catalogue['with'] && array() === $catalogue['without'] ) {
			echo '<div class="notice notice-info inline" id="' . esc_attr( $id . '-empty' ) . '"><p id="' . esc_attr( $id . '-empty-text' ) . '">' . esc_html__( 'No products with a price yet. Add your drinks, then come back to preview a cart.', 'tribino' ) . ' <a id="' . esc_attr( $id . '-empty-link' ) . '" href="' . esc_url( admin_url( 'post-new.php?post_type=product' ) ) . '">' . esc_html__( 'Add a product', 'tribino' ) . '</a></p></div></div>';
			return;
		}
		if ( array() === $catalogue['with'] ) {
			// Free edition (T403): no assistant by group, the container is set on each product.
			$pro    = \Cfb\Emballage\Core::pro();
			$wizard = $pro ? admin_url( 'admin.php?page=' . str_replace( '_', '-', $this->prefix ) . '-attributes' ) : admin_url( 'edit.php?post_type=product' );
			echo '<div class="notice notice-warning inline" id="' . esc_attr( $id . '-no-container' ) . '"><p id="' . esc_attr( $id . '-no-container-text' ) . '">' . esc_html__( 'No product has a container yet: no deposit would be charged.', 'tribino' ) . ' <a id="' . esc_attr( $id . '-no-container-link' ) . '" href="' . esc_url( $wizard ) . '">' . esc_html( $pro ? __( 'Assign containers by group', 'tribino' ) : __( 'Set the container on each product', 'tribino' ) ) . '</a></p></div>';
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only form: nothing is written.
		$asked = isset( $_GET['country'] ) && is_string( $_GET['country'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_GET['country'] ) ) ) : '';
		$base  = WC()->countries->get_base_country();
		if ( ! in_array( $asked, $countries, true ) ) {
			$asked = in_array( $base, $countries, true ) ? $base : $countries[0];
		}
		// Any product that can go in a cart may be asked, also beyond the lists: it is added to them.
		$rows = array();
		// Unslashed and sanitized for Plugin Check (T403); PreviewModel::rows() then keeps digits only.
		$asked = isset( $_GET['p'] ) ? map_deep( wp_unslash( $_GET['p'] ), 'sanitize_text_field' ) : null;
		$qty   = isset( $_GET['q'] ) ? map_deep( wp_unslash( $_GET['q'] ), 'sanitize_text_field' ) : null;
		foreach ( PreviewModel::rows( $asked, $qty ) as $r ) {
			$product = wc_get_product( $r[0] );
			if ( ! $product || $product->is_type( 'variable' ) || '' === (string) $product->get_price() ) {
				continue;
			}
			$group = '' === (string) $product->get_meta( AttributeSchema::metaKey( 'container' ), true ) && ( ! $product->get_parent_id() || '' === (string) get_post_meta( $product->get_parent_id(), AttributeSchema::metaKey( 'container' ), true ) ) ? 'without' : 'with';
			if ( ! isset( $catalogue['with'][ $r[0] ] ) && ! isset( $catalogue['without'][ $r[0] ] ) ) {
				$catalogue[ $group ][ $r[0] ] = wp_strip_all_tags( $product->get_name() );
			}
			$rows[] = $r;
		}
		if ( ! isset( $_GET['p'] ) ) {
			$first = array_key_first( array() === $catalogue['with'] ? $catalogue['without'] : $catalogue['with'] );
			$rows  = array( array( (int) $first, 1 ) );
		}
		if ( isset( $_GET['remove'] ) && is_scalar( $_GET['remove'] ) && isset( $rows[ (int) $_GET['remove'] ] ) ) {
			array_splice( $rows, (int) $_GET['remove'], 1 );
		}
		$add = isset( $_GET['add'] ) && count( $rows ) < 5;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$this->renderForm( $id, $countries, $asked, $catalogue, $rows, $add );
		if ( array() === $rows ) {
			echo '<p id="' . esc_attr( $id . '-pick' ) . '">' . esc_html__( 'Choose a product to see its deposit.', 'tribino' ) . '</p></div>';
			return;
		}
		$this->renderCart( $id, $asked, $rows );
		echo '</div>';
	}

	/**
	 * Country, products and quantities.
	 *
	 * @param string $id        Id prefix.
	 * @param array  $countries Chosen countries.
	 * @param string $country   Country shown.
	 * @param array  $catalogue Products offered.
	 * @param array  $rows      Rows: array( id, quantity ).
	 * @param bool   $add       Whether to add an empty row.
	 */
	private function renderForm( string $id, array $countries, string $country, array $catalogue, array $rows, bool $add ): void {
		// Phones: one block per product row, the product choice on its own full line.
		echo '<style id="' . esc_attr( $id . '-form-style' ) . '">@media screen and (max-width:782px){#' . esc_attr( $id ) . '-rows thead{display:none}#' . esc_attr( $id ) . '-rows tr,#' . esc_attr( $id ) . '-rows td{display:block;width:auto}#' . esc_attr( $id ) . '-rows td[data-colname]::before{content:attr(data-colname);display:block;font-weight:600;margin-bottom:4px}}#' . esc_attr( $id ) . '-pages li{margin-bottom:1em}#' . esc_attr( $id ) . '-pages p{margin:.25em 0}</style>';
		echo '<form method="get" id="' . esc_attr( $id . '-form' ) . '">';
		echo '<input type="hidden" name="page" id="' . esc_attr( $id . '-page' ) . '" value="' . esc_attr( self::slugOf( $this->prefix ) ) . '">';
		echo '<p id="' . esc_attr( $id . '-country-row' ) . '"><label for="' . esc_attr( $id . '-country' ) . '" id="' . esc_attr( $id . '-country-label' ) . '">' . esc_html__( 'Delivery country', 'tribino' ) . '</label> ';
		echo '<select name="country" id="' . esc_attr( $id . '-country' ) . '">';
		foreach ( $countries as $c ) {
			echo '<option value="' . esc_attr( $c ) . '" id="' . esc_attr( $id . '-country-' . strtolower( $c ) ) . '"' . selected( $country, $c, false ) . '>' . esc_html( self::countryName( $c ) ) . '</option>';
		}
		echo '</select></p>';
		$shown = $add ? array_merge( $rows, array( array( 0, 1 ) ) ) : $rows;
		echo '<table class="widefat" id="' . esc_attr( $id . '-rows' ) . '" style="max-width:48em"><thead id="' . esc_attr( $id . '-rows-head' ) . '"><tr id="' . esc_attr( $id . '-rows-head-row' ) . '">';
		echo '<th scope="col" id="' . esc_attr( $id . '-col-product' ) . '">' . esc_html__( 'Product', 'tribino' ) . '</th>';
		echo '<th scope="col" id="' . esc_attr( $id . '-col-quantity' ) . '" style="width:7em">' . esc_html__( 'Quantity', 'tribino' ) . '</th>';
		echo '<th scope="col" id="' . esc_attr( $id . '-col-remove' ) . '" style="width:7em"><span class="screen-reader-text" id="' . esc_attr( $id . '-col-remove-text' ) . '">' . esc_html__( 'Remove', 'tribino' ) . '</span></th>';
		echo '</tr></thead><tbody id="' . esc_attr( $id . '-rows-body' ) . '">';
		foreach ( $shown as $i => list( $pid, $quantity ) ) {
			$row = $id . '-row-' . $i;
			echo '<tr id="' . esc_attr( $row ) . '"><td id="' . esc_attr( $row . '-product-cell' ) . '" data-colname="' . esc_attr__( 'Product', 'tribino' ) . '">';
			/* translators: %d: row number. */
			echo '<label class="screen-reader-text" for="' . esc_attr( $row . '-product' ) . '" id="' . esc_attr( $row . '-product-label' ) . '">' . esc_html( sprintf( __( 'Product %d', 'tribino' ), $i + 1 ) ) . '</label>';
			echo '<select name="p[]" id="' . esc_attr( $row . '-product' ) . '" style="width:100%;max-width:100%">';
			if ( 0 === $pid ) {
				echo '<option value="" id="' . esc_attr( $row . '-product-none' ) . '">' . esc_html__( 'Choose a product', 'tribino' ) . '</option>';
			}
			foreach ( array(
				'with'    => __( 'With a container', 'tribino' ),
				'without' => __( 'Without a container (no deposit)', 'tribino' ),
			) as $group => $label ) {
				if ( array() === $catalogue[ $group ] ) {
					continue;
				}
				echo '<optgroup label="' . esc_attr( $label ) . '" id="' . esc_attr( $row . '-product-' . $group ) . '">';
				foreach ( $catalogue[ $group ] as $value => $title ) {
					echo '<option value="' . esc_attr( (string) $value ) . '" id="' . esc_attr( $row . '-product-' . $value ) . '"' . selected( $pid, $value, false ) . '>' . esc_html( $title ) . '</option>';
				}
				echo '</optgroup>';
			}
			echo '</select></td><td id="' . esc_attr( $row . '-quantity-cell' ) . '" data-colname="' . esc_attr__( 'Quantity', 'tribino' ) . '">';
			/* translators: %d: row number. */
			echo '<label class="screen-reader-text" for="' . esc_attr( $row . '-quantity' ) . '" id="' . esc_attr( $row . '-quantity-label' ) . '">' . esc_html( sprintf( __( 'Quantity of product %d', 'tribino' ), $i + 1 ) ) . '</label>';
			echo '<input type="number" name="q[]" min="1" max="99" step="1" style="width:5em" id="' . esc_attr( $row . '-quantity' ) . '" value="' . esc_attr( (string) $quantity ) . '"></td>';
			echo '<td id="' . esc_attr( $row . '-remove-cell' ) . '">';
			if ( count( $shown ) > 1 ) {
				echo '<button type="submit" class="button-link" name="remove" value="' . esc_attr( (string) $i ) . '" id="' . esc_attr( $row . '-remove' ) . '">' . esc_html__( 'Remove', 'tribino' ) . '</button>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p id="' . esc_attr( $id . '-actions' ) . '"><button type="submit" class="button button-primary" id="' . esc_attr( $id . '-update' ) . '">' . esc_html__( 'Show the cart', 'tribino' ) . '</button> ';
		if ( count( $shown ) < 5 ) {
			echo '<button type="submit" class="button" name="add" value="1" id="' . esc_attr( $id . '-add' ) . '">' . esc_html__( 'Add a product', 'tribino' ) . '</button>';
		} else {
			echo '<span class="description" id="' . esc_attr( $id . '-max' ) . '">' . esc_html__( 'At most 5 products.', 'tribino' ) . '</span>';
		}
		echo '</p></form>';
	}

	/**
	 * Cart, warnings and product page text.
	 *
	 * @param string $id      Id prefix.
	 * @param string $country Delivery country.
	 * @param array  $rows    Rows: array( id, quantity ).
	 */
	private function renderCart( string $id, string $country, array $rows ): void {
		$items  = array();
		$titles = array();
		$single = array();
		foreach ( $rows as $i => list( $pid, $quantity ) ) {
			$product = wc_get_product( $pid );
			if ( ! $product ) {
				continue;
			}
			$items[ 'l' . $i ]  = array( $product, $quantity );
			$titles[ 'l' . $i ] = wp_strip_all_tags( $product->get_name() );
			$single[ 'u' . $i ] = array( $product, 1 );
		}
		try {
			$rules   = $this->rules();
			$input   = new CartInput();
			$built   = $input->forPlace( $items, $country );
			$effects = Evaluator::evaluate( $built['input'], $rules );
			$fees    = FeeAdapter::plan( $effects, $built['lines'], $built['context'] );
			$model   = PreviewModel::compute( $built['input'], $effects, $fees, $titles );
			$unit    = $input->forPlace( $single, $country );
			$notes   = Evaluator::evaluate( $unit['input'], $rules );
		} catch ( \Throwable $e ) {
			echo '<div class="notice notice-error inline" id="' . esc_attr( $id . '-error' ) . '" role="alert"><p id="' . esc_attr( $id . '-error-text' ) . '">' . esc_html__( 'The preview could not be calculated. Reload the page; if it happens again, contact support.', 'tribino' ) . '</p></div>';
			return;
		}
		$currency = (string) $built['input']['presentmentCurrency'];
		$money    = static function ( int $minor ) use ( $currency ): string {
			return self::money( $minor, $currency );
		};
		/* translators: %s: country name. */
		echo '<h2 id="' . esc_attr( $id . '-cart-title' ) . '">' . esc_html( sprintf( __( 'Cart delivered to %s', 'tribino' ), self::countryName( $country ) ) ) . '</h2>';
		echo '<table class="widefat striped" id="' . esc_attr( $id . '-cart' ) . '" style="max-width:48em"><thead id="' . esc_attr( $id . '-cart-head' ) . '"><tr id="' . esc_attr( $id . '-cart-head-row' ) . '">';
		echo '<th scope="col" id="' . esc_attr( $id . '-cart-col-item' ) . '">' . esc_html__( 'Line', 'tribino' ) . '</th>';
		echo '<th scope="col" id="' . esc_attr( $id . '-cart-col-amount' ) . '" style="text-align:right">' . esc_html__( 'Amount', 'tribino' ) . '</th>';
		echo '<th scope="col" id="' . esc_attr( $id . '-cart-col-vat' ) . '">' . esc_html__( 'VAT', 'tribino' ) . '</th>';
		echo '</tr></thead><tbody id="' . esc_attr( $id . '-cart-body' ) . '">';
		$vat = function ( int $tax, string $rate, bool $taxable ) use ( $money ): string {
			if ( ! $taxable || '0' === $rate ) {
				return __( 'No VAT', 'tribino' );
			}
			/* translators: 1: tax amount, 2: tax rate such as "19 %". */
			return sprintf( __( '%1$s (%2$s)', 'tribino' ), $money( $tax ), self::rate( $rate ) );
		};
		foreach ( $model['lines'] as $i => $l ) {
			$row = $id . '-line-' . $i;
			echo '<tr id="' . esc_attr( $row ) . '"><td id="' . esc_attr( $row . '-name' ) . '">' . esc_html( $l['title'] );
			/* translators: 1: quantity, 2: unit price. */
			echo '<br id="' . esc_attr( $row . '-br' ) . '"><span class="description" id="' . esc_attr( $row . '-detail' ) . '">' . esc_html( sprintf( __( '%1$d x %2$s', 'tribino' ), $l['quantity'], $money( $l['unitCents'] ) ) ) . '</span>';
			if ( $l['missing'] ) {
				$parent = (int) wp_get_post_parent_id( (int) $rows[ $i ][0] );
				$link   = get_edit_post_link( $parent > 0 ? $parent : (int) $rows[ $i ][0] );
				echo '<br id="' . esc_attr( $row . '-missing-br' ) . '"><strong id="' . esc_attr( $row . '-missing' ) . '">' . esc_html__( 'No container: no deposit is charged on this product.', 'tribino' ) . '</strong> <a id="' . esc_attr( $row . '-missing-link' ) . '" href="' . esc_url( (string) $link ) . '">' . esc_html__( 'Set its container', 'tribino' ) . '</a>';
			}
			echo '</td><td id="' . esc_attr( $row . '-amount' ) . '" data-cents="' . esc_attr( (string) $l['totalCents'] ) . '" style="text-align:right;white-space:nowrap">' . esc_html( $money( $l['totalCents'] ) ) . '</td>';
			echo '<td id="' . esc_attr( $row . '-vat' ) . '" data-cents="' . esc_attr( (string) $l['taxCents'] ) . '">' . esc_html( $vat( $l['taxCents'], $l['ratePercent'], true ) ) . '</td></tr>';
		}
		foreach ( $model['fees'] as $i => $f ) {
			$row = $id . '-fee-' . $i;
			echo '<tr id="' . esc_attr( $row ) . '"><td id="' . esc_attr( $row . '-name' ) . '"><strong id="' . esc_attr( $row . '-label' ) . '">' . esc_html( $f['name'] ) . '</strong>';
			echo '<ul id="' . esc_attr( $row . '-parts' ) . '" style="margin:.25em 0 0">';
			foreach ( $f['parts'] as $j => $p ) {
				$text = sprintf(
					/* translators: 1: quantity, 2: unit deposit, 3: total. */
					__( '%1$d x %2$s = %3$s', 'tribino' ),
					$p['quantity'],
					self::money( $p['unitCents'], '' === $p['currency'] ? $currency : $p['currency'] ),
					self::money( $p['totalCents'], '' === $p['currency'] ? $currency : $p['currency'] )
				);
				echo '<li id="' . esc_attr( $row . '-part-' . $j ) . '" class="description">' . esc_html( '' === $p['title'] ? $text : $p['title'] . ': ' . $text ) . '</li>';
			}
			$shown = $model['includeTax'] ? $f['totalCents'] : $f['netCents'];
			echo '</ul></td><td id="' . esc_attr( $row . '-amount' ) . '" data-cents="' . esc_attr( (string) $shown ) . '" data-net-cents="' . esc_attr( (string) $f['netCents'] ) . '" style="text-align:right;white-space:nowrap">' . esc_html( $money( $shown ) ) . '</td>';
			echo '<td id="' . esc_attr( $row . '-vat' ) . '" data-cents="' . esc_attr( (string) $f['taxCents'] ) . '">' . esc_html( $vat( $f['taxCents'], $f['ratePercent'], $f['taxable'] ) ) . '</td></tr>';
		}
		echo '</tbody><tfoot id="' . esc_attr( $id . '-cart-foot' ) . '">';
		$foot = array(
			'total'   => array( __( 'Total', 'tribino' ), $model['totals']['totalCents'] ),
			'deposit' => array( __( 'Of which deposit', 'tribino' ), $model['totals']['depositCents'] ),
			'tax'     => array( $model['includeTax'] ? __( 'Of which VAT', 'tribino' ) : __( 'VAT added', 'tribino' ), $model['totals']['taxCents'] ),
		);
		foreach ( $foot as $key => list( $label, $amount ) ) {
			echo '<tr id="' . esc_attr( $id . '-' . $key ) . '"><th scope="row" id="' . esc_attr( $id . '-' . $key . '-label' ) . '">' . esc_html( $label ) . '</th><td id="' . esc_attr( $id . '-' . $key . '-amount' ) . '" data-cents="' . esc_attr( (string) $amount ) . '" style="text-align:right;white-space:nowrap">' . ( 'total' === $key ? '<strong id="' . esc_attr( $id . '-total-strong' ) . '">' . esc_html( $money( $amount ) ) . '</strong>' : esc_html( $money( $amount ) ) ) . '</td><td id="' . esc_attr( $id . '-' . $key . '-vat' ) . '"></td></tr>';
		}
		echo '</tfoot></table>';
		if ( array() === $model['fees'] ) {
			/* translators: %s: country name. */
			echo '<p id="' . esc_attr( $id . '-no-fee' ) . '">' . esc_html( sprintf( __( 'No deposit on this cart in %s.', 'tribino' ), self::countryName( $country ) ) ) . '</p>';
		}
		$this->renderWarnings( $id, $model['warnings'], $country );
		$this->renderNotices( $id, $notes, $unit, $rows, $titles, $country );
	}

	/**
	 * Warnings of the engine, in plain words.
	 *
	 * @param string $id       Id prefix.
	 * @param array  $warnings Warnings of PreviewModel.
	 * @param string $country  Delivery country.
	 */
	private function renderWarnings( string $id, array $warnings, string $country ): void {
		$texts = array();
		foreach ( $warnings as $w ) {
			$who = '' === $w['title'] ? '' : $w['title'] . ': ';
			switch ( $w['code'] ) {
				case 'out_of_system':
					$texts[] = $who . ( 'block' === $w['behavior']
						/* translators: %s: country name. */
						? sprintf( __( 'the container is marked for another country: the order cannot be placed in %s.', 'tribino' ), self::countryName( $country ) )
						/* translators: %s: country name. */
						: sprintf( __( 'the container is marked for another country: no deposit in %s.', 'tribino' ), self::countryName( $country ) ) );
					break;
				case 'missing_attribute':
				case 'invalid_data':
					$texts[] = $who . __( 'the container data is incomplete or not valid, so no deposit is charged. Check the Deposit fields of the product.', 'tribino' );
					break;
				case 'currency_mismatch':
					$texts[] = __( 'The deposit of this country is in another currency than your store: nothing is charged.', 'tribino' );
					break;
				case 'destination_unknown':
					break;
				default:
					/* translators: %s: code of the warning. */
					$texts[] = $who . sprintf( __( 'check the product data (%s).', 'tribino' ), $w['code'] );
			}
		}
		$texts = array_values( array_unique( $texts ) );
		if ( array() === $texts ) {
			return;
		}
		echo '<div class="notice notice-warning inline" id="' . esc_attr( $id . '-warnings' ) . '"><ul id="' . esc_attr( $id . '-warnings-list' ) . '">';
		foreach ( $texts as $i => $t ) {
			echo '<li id="' . esc_attr( $id . '-warning-' . $i ) . '">' . esc_html( $t ) . '</li>';
		}
		echo '</ul></div>';
	}

	/**
	 * Notice of each product page, for one unit, as the store shows it.
	 *
	 * @param string $id      Id prefix.
	 * @param array  $effects Effects of the one-unit lines.
	 * @param array  $built   Input of the one-unit lines.
	 * @param array  $rows    Rows: array( id, quantity ).
	 * @param array  $titles  Line id => title.
	 * @param string $country Delivery country.
	 */
	private function renderNotices( string $id, array $effects, array $built, array $rows, array $titles, string $country ): void {
		$bundle = $this->bundle();
		$rules  = $this->rules();
		$money  = static function ( int $minor, string $currency ): string {
			return self::money( $minor, $currency );
		};
		echo '<h2 id="' . esc_attr( $id . '-page-title' ) . '">' . esc_html__( 'On the product page', 'tribino' ) . '</h2>';
		echo '<style id="' . esc_attr( $id . '-style' ) . '">' . DisplayAdapter::css() . '</style>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- constant CSS of the plugin.
		echo '<ul id="' . esc_attr( $id . '-pages' ) . '">';
		foreach ( $rows as $i => list( $pid ) ) {
			$product = wc_get_product( $pid );
			if ( ! $product ) {
				continue;
			}
			$row     = $id . '-page-' . $i;
			$notices = DisplayAdapter::notices(
				$effects,
				'u' . $i,
				$rules,
				(array) ( $bundle['texts'] ?? array() ),
				array(
					'language'   => $built['context']['language'],
					'lead'       => $this->options['lead'] ?? null,
					'priceCents' => (int) round( (float) wc_get_price_to_display( $product ) * ( 10 ** wc_get_price_decimals() ) ),
					'money'      => $money,
				)
			);
			echo '<li id="' . esc_attr( $row ) . '"><strong id="' . esc_attr( $row . '-name' ) . '">' . esc_html( (string) ( $titles[ 'l' . $i ] ?? '' ) ) . '</strong>';
			if ( array() === $notices ) {
				/* translators: %s: country name. */
				echo '<p class="description" id="' . esc_attr( $row . '-none' ) . '">' . esc_html( sprintf( __( 'No deposit text for this product in %s.', 'tribino' ), self::countryName( $country ) ) ) . '</p>';
			} else {
				echo '<p class="cfb-notice" id="' . esc_attr( $row . '-notice' ) . '">' . DisplayAdapter::innerHtml( $notices, $row . '-notice', __( 'More information', 'tribino' ), $this->options ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- innerHtml() escapes each part.
			}
			$parent = $product->get_parent_id() ? wc_get_product( $product->get_parent_id() ) : $product;
			if ( $parent && 'publish' === $parent->get_status() ) {
				$url = $product->get_permalink();
				echo '<p id="' . esc_attr( $row . '-view-row' ) . '"><a id="' . esc_attr( $row . '-view' ) . '" href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html__( 'See on my store', 'tribino' ) . '<span class="screen-reader-text" id="' . esc_attr( $row . '-view-new' ) . '"> ' . esc_html__( '(opens in a new tab)', 'tribino' ) . '</span></a></p>';
			} else {
				echo '<p class="description" id="' . esc_attr( $row . '-view-off' ) . '">' . esc_html__( 'Not published on the store yet.', 'tribino' ) . '</p>';
			}
			echo '</li>';
		}
		echo '</ul>';
	}
}
