<?php
/**
 * Engine input of a cart for the US retail delivery fees (docs/apps/A4-frais-livraison-us.md 9).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\DeliveryFee;

use Cfb\Emballage\Woo\CartInput;

/**
 * The cart input of the shared core, with what a delivery fee needs on top:
 * - no delivery, no fee: local pickup and curbside (A4 9 case 6), a cart of products that are not
 *   shipped, a customer exempt from tax (case 11), and an address not known yet (the deposit
 *   estimates on the country of the store; a delivery fee waits for the address);
 * - the amounts of the Minnesota threshold: what the customer pays for each line, before tax and
 *   after discounts, plus the shipping before tax (168E.01, "shipping included");
 * - the attributes of the products: `taxable` from their tax settings and the exemptions
 *   (Exemptions::attributesFor()).
 *
 * The fee is per order: a line enters the engine with quantity 1 and its whole amount, so the
 * threshold adds up exact cents. `adjust()` is pure and tested by PHPUnit.
 */
class DeliveryCart extends CartInput {

	/**
	 * Exemption field of each state.
	 *
	 * @var array
	 */
	private $fields;

	/**
	 * Groups of the merchant, or a callable that returns them (read once, when the cart needs them).
	 *
	 * @var array|callable
	 */
	private $groups;

	/**
	 * Cart input of one plugin.
	 *
	 * @param array          $fields State => exemption field (Exemptions::fields()).
	 * @param array|callable $groups Groups (Exemptions::groups()).
	 */
	public function __construct( array $fields, $groups ) {
		$this->fields = $fields;
		$this->groups = $groups;
	}

	/**
	 * Engine input, lines and context of the cart.
	 *
	 * @param \WC_Cart $cart Cart.
	 * @return array See CartInput::build().
	 */
	public function build( $cart ): array {
		$built  = parent::build( $cart );
		$digits = (int) wc_get_price_decimals();
		$items  = array();
		foreach ( $cart->get_cart() as $key => $item ) {
			$product                = $item['data'] ?? null;
			$items[ (string) $key ] = array(
				'totalCents' => self::minor( $item['line_total'] ?? 0, $digits ),
				'delivered'  => $product instanceof \WC_Product && $product->needs_shipping(),
			);
		}
		$customer       = WC()->customer;
		$chosen         = function_exists( 'wc_get_chosen_shipping_method_ids' ) ? (array) wc_get_chosen_shipping_method_ids() : array();
		$built['input'] = self::adjust(
			$built['input'],
			$items,
			array(
				'shippingCents'  => self::minor( $cart->get_shipping_total(), $digits ),
				'pickup'         => self::isPickupChoice( $chosen, (array) apply_filters( 'woocommerce_local_pickup_methods', array( 'legacy_local_pickup', 'local_pickup', 'pickup_location' ) ) ),
				'exemptCustomer' => $customer && $customer->get_is_vat_exempt(),
			)
		);
		return $built;
	}

	/**
	 * Engine input of a delivery fee from the cart input of the core. Pure.
	 *
	 * @param array $input EngineInput of CartInput.
	 * @param array $items Line id => array( 'totalCents' => int, 'delivered' => bool ).
	 * @param array $cart  Array( 'shippingCents' => int, 'pickup' => bool, 'exemptCustomer' => bool ).
	 * @return array EngineInput.
	 */
	public static function adjust( array $input, array $items, array $cart ): array {
		unset( $input['market'] );
		$lines = array();
		foreach ( $input['lines'] as $l ) {
			$item = $items[ $l['lineId'] ] ?? null;
			if ( null === $item || empty( $item['delivered'] ) ) {
				continue;
			}
			$l['quantity']       = 1;
			$l['unitPriceCents'] = max( 0, (int) $item['totalCents'] );
			$lines[]             = $l;
		}
		$input['lines']         = $lines;
		$input['shippingCents'] = max( 0, (int) ( $cart['shippingCents'] ?? 0 ) );
		if ( ! empty( $cart['pickup'] ) || ! empty( $cart['exemptCustomer'] ) || array() === $lines ) {
			$input['destination'] = null;
		}
		return $input;
	}

	/**
	 * Whether the chosen shipping methods are a pickup (curbside included), whatever the tax
	 * settings say: a pickup is never a delivery. Pure.
	 *
	 * @param string[] $chosen Chosen shipping method ids.
	 * @param string[] $pickup Pickup method ids (`woocommerce_local_pickup_methods`).
	 * @return bool
	 */
	public static function isPickupChoice( array $chosen, array $pickup ): bool {
		return array() !== array_intersect( $chosen, $pickup );
	}

	/**
	 * Attributes of a product: its own meta, `taxable` and the exemptions of its groups.
	 *
	 * @param \WC_Product $product Product or variation.
	 * @return array Attribute => value.
	 */
	public function attributes( $product ): array {
		if ( is_callable( $this->groups ) ) {
			$this->groups = (array) call_user_func( $this->groups );
		}
		$own    = parent::attributes( $product );
		$parent = $product->get_parent_id() ? wc_get_product( $product->get_parent_id() ) : null;
		$base   = $parent instanceof \WC_Product ? $parent : $product;
		$cats   = array_map( 'intval', (array) $base->get_category_ids() );
		foreach ( $cats as $cat ) {
			$cats = array_merge( $cats, array_map( 'intval', (array) get_ancestors( $cat, 'product_cat', 'taxonomy' ) ) );
		}
		$facts = array(
			'taxStatus'  => (string) $product->get_tax_status(),
			'taxClass'   => (string) $product->get_tax_class(),
			'categories' => array_values( array_unique( $cats ) ),
			'tags'       => array_map( 'intval', (array) $base->get_tag_ids() ),
		);
		return Exemptions::attributesFor( $own, $facts, $this->fields, $this->groups );
	}

	/**
	 * Decimal amount to minor units.
	 *
	 * @param mixed $amount Amount.
	 * @param int   $digits Digits of the currency.
	 * @return int Minor units, 0 when not a number.
	 */
	private static function minor( $amount, int $digits ): int {
		return is_numeric( $amount ) ? max( 0, (int) round( (float) $amount * ( 10 ** $digits ) ) ) : 0;
	}
}
