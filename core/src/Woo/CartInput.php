<?php
/**
 * Engine input from a WooCommerce cart (docs/03-woocommerce.md 2.1 and 2.2).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Woo;

/**
 * Reads the cart, the customer and the tax settings once per calculation and gives the
 * engine input, the tax treatment of each line and the context of `FeeAdapter::plan()`.
 *
 * Product attributes: private meta `_cfb_<attribute>` holding the value as JSON
 * (`"de-einweg"`, `6`, `true`, `["GHS02"]`), so that numbers, booleans and lists keep their
 * type in postmeta, which stores strings. A value that is not valid JSON is read as a plain
 * string. A variation takes its own meta first, then the one of its parent product.
 */
class CartInput {

	/**
	 * Prefix of the product meta that hold the attributes.
	 */
	const META_PREFIX = '_cfb_';

	/**
	 * Text domain of the shared core (renamed per plugin by the build, T121).
	 */
	const TEXT_DOMAIN = 'tribino';

	/**
	 * Engine input, lines and context of the cart.
	 *
	 * @param \WC_Cart $cart Cart.
	 * @return array Array( 'input' => EngineInput, 'lines' => line id => tax treatment, 'context' => plan context ).
	 */
	public function build( $cart ): array {
		$items = array();
		foreach ( $cart->get_cart() as $key => $item ) {
			$items[ (string) $key ] = array( $item['data'] ?? null, (int) ( $item['quantity'] ?? 0 ) );
		}
		return $this->buildItems( $items );
	}

	/**
	 * Engine input for products shown one at a time (product page): one line of quantity 1 per
	 * product, line id `p<product id>`, same customer, taxes and attributes as the cart.
	 *
	 * @param \WC_Product[] $products Products or variations.
	 * @return array See build().
	 */
	public function forProducts( array $products ): array {
		$items = array();
		foreach ( $products as $product ) {
			$items[ 'p' . $product->get_id() ] = array( $product, 1 );
		}
		return $this->buildItems( $items );
	}

	/**
	 * Engine input for a cart of the admin preview (T321): line id => array( product,
	 * quantity ), delivered to a chosen country, without a customer session. Tax rates are
	 * those of that country (`WC_Tax::find_rates`), as for a customer with that address.
	 *
	 * @param array  $items   Line id => array( product, quantity ).
	 * @param string $country Delivery country.
	 * @param string $state    Delivery state, '' when none.
	 * @param string $postcode Delivery postcode, '' when none (nation of a UK order, T138).
	 * @return array See build().
	 */
	public function forPlace( array $items, string $country, string $state = '', string $postcode = '' ): array {
		return $this->buildItems(
			$items,
			array(
				'country'  => strtoupper( $country ),
				'state'    => $state,
				'postcode' => $postcode,
			)
		);
	}

	/**
	 * Engine input from line id => array( product, quantity ).
	 *
	 * @param array      $items Items.
	 * @param array|null $place Array( 'country', 'state' ) instead of the customer (preview).
	 * @return array See build().
	 */
	private function buildItems( array $items, ?array $place = null ): array {
		$customer = null === $place ? WC()->customer : null;
		$taxes    = wc_tax_enabled();
		$digits   = (int) wc_get_price_decimals();
		$rates    = array();
		$found    = array();
		$rate_of  = static function ( string $tax_class ) use ( &$rates, &$found, $customer, $place ): string {
			if ( ! isset( $rates[ $tax_class ] ) ) {
				$found[ $tax_class ] = null === $place ? \WC_Tax::get_rates( $tax_class, $customer ) : \WC_Tax::find_rates(
					array(
						'country'   => $place['country'],
						'state'     => $place['state'],
						'postcode'  => $place['postcode'] ?? '',
						'city'      => '',
						'tax_class' => $tax_class,
					)
				);
				$rates[ $tax_class ] = self::percentOf( $found[ $tax_class ] );
			}
			return $rates[ $tax_class ];
		};
		$lines    = array();
		$treat    = array();
		foreach ( $items as $key => list( $product, $quantity ) ) {
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}
			if ( $quantity <= 0 ) {
				continue;
			}
			$class         = (string) $product->get_tax_class();
			$taxable       = $taxes && $product->is_taxable();
			$attributes    = $this->attributes( $product );
			$treat[ $key ] = array(
				'taxable'  => $taxable,
				'taxClass' => $class,
				// Kept with the fee for the export (T120): what the order line was when it was placed.
				'item'     => array(
					'index'      => count( $lines ),
					'productId'  => (string) $product->get_id(),
					'sku'        => (string) $product->get_sku(),
					'quantity'   => $quantity,
					'attributes' => $attributes,
				),
			);
			$lines[]       = array(
				'lineId'         => (string) $key,
				'variantId'      => (string) $product->get_id(),
				'quantity'       => $quantity,
				'unitPriceCents' => self::minorOf( $product->get_price(), $digits ),
				'taxRatePercent' => $taxable ? $rate_of( $class ) : '0',
				'attributes'     => $attributes,
			);
		}
		$input = array(
			'date'                => \Cfb\Emballage\Clock::today(),
			'channel'             => 'online',
			'destination'         => null === $place ? self::destination( $customer ) : self::address( $place['country'], $place['state'], $place['postcode'] ?? '' ),
			'market'              => self::address( WC()->countries->get_base_country(), WC()->countries->get_base_state(), WC()->countries->get_base_postcode() ),
			'presentmentCurrency' => get_woocommerce_currency(),
			'presentmentDigits'   => $digits,
			'pricesIncludeTax'    => wc_prices_include_tax(),
			'lines'               => $lines,
		);
		if ( $taxes ) {
			$input['standardTaxRatePercent'] = $rate_of( '' );
		}
		$context = array(
			'pricesIncludeTax' => $input['pricesIncludeTax'],
			'taxEnabled'       => $taxes,
			'rates'            => $rates,
			'language'         => strtolower( substr( determine_locale(), 0, 2 ) ),
			'digits'           => $digits,
			/* translators: 1: name of a fee such as "Deposit", 2: tax rate such as "19%". */
			'nameWithRate'     => __( '%1$s (%2$s)', 'tribino' ),
			'formatRate'       => static function ( string $percent ): string {
				/* translators: %s: tax rate in percent, such as 19 or 5.5. */
				return sprintf( __( '%s%%', 'tribino' ), wc_format_localized_decimal( $percent ) );
			},
		);
		return array(
			'input'   => $input,
			'lines'   => $treat,
			'context' => $context,
		);
	}

	/**
	 * Attributes of a product: its `_cfb_*` meta, then those of its parent.
	 *
	 * @param \WC_Product $product Product or variation.
	 * @return array Attribute => value.
	 */
	public function attributes( $product ): array {
		$own = self::attributesFromMeta( self::metaPairs( $product ) );
		if ( ! $product->get_parent_id() ) {
			return $own;
		}
		$parent = wc_get_product( $product->get_parent_id() );
		return $parent ? $own + self::attributesFromMeta( self::metaPairs( $parent ) ) : $own;
	}

	/**
	 * Meta of a product as key => value pairs.
	 *
	 * @param \WC_Product $product Product.
	 * @return array List of array( key, value ).
	 */
	private static function metaPairs( $product ): array {
		$pairs = array();
		foreach ( $product->get_meta_data() as $meta ) {
			$data    = $meta->get_data();
			$pairs[] = array( (string) $data['key'], $data['value'] );
		}
		return $pairs;
	}

	/**
	 * Attributes from meta pairs: `_cfb_<attribute>` only, first one wins. Pure.
	 *
	 * @param array $pairs List of array( key, value ).
	 * @return array Attribute => value.
	 */
	public static function attributesFromMeta( array $pairs ): array {
		$out = array();
		$len = strlen( self::META_PREFIX );
		foreach ( $pairs as $pair ) {
			list( $key, $value ) = $pair;
			if ( strlen( $key ) <= $len || 0 !== strncmp( $key, self::META_PREFIX, $len ) ) {
				continue;
			}
			$name = substr( $key, $len );
			if ( array_key_exists( $name, $out ) ) {
				continue;
			}
			$decoded = self::decodeAttribute( $value );
			if ( null !== $decoded ) {
				$out[ $name ] = $decoded;
			}
		}
		return $out;
	}

	/**
	 * Value of an attribute meta: JSON scalar or list of scalars, else the plain string;
	 * null (attribute absent) for an empty value or a JSON object. Pure.
	 *
	 * @param mixed $raw Stored value.
	 * @return mixed String, number, boolean, list, or null.
	 */
	public static function decodeAttribute( $raw ) {
		if ( is_bool( $raw ) || is_int( $raw ) || is_float( $raw ) ) {
			return $raw;
		}
		if ( is_array( $raw ) ) {
			return self::isScalarList( $raw ) ? array_values( $raw ) : null;
		}
		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return null;
		}
		$value = json_decode( $raw, true );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return $raw;
		}
		if ( is_array( $value ) ) {
			return self::isScalarList( $value ) ? $value : null;
		}
		return $value;
	}

	/**
	 * Whether a value is a list of scalars.
	 *
	 * @param array $value Array.
	 * @return bool True for array( "a", "b" ).
	 */
	private static function isScalarList( array $value ): bool {
		if ( array_values( $value ) !== $value ) {
			return false;
		}
		foreach ( $value as $v ) {
			if ( ! is_scalar( $v ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Total rate in percent of WooCommerce tax rates (`WC_Tax::get_rates`): simple rates add
	 * up, a compound rate applies on top. Pure.
	 *
	 * @param array $rates Rate id => array( 'rate' => float, 'compound' => 'yes'|'no' ).
	 * @return string Decimal string, at most 4 decimals ("19", "8.875").
	 */
	public static function percentOf( array $rates ): string {
		$simple   = 0.0;
		$compound = array();
		foreach ( $rates as $r ) {
			$rate = (float) ( $r['rate'] ?? 0 );
			if ( 'yes' === ( $r['compound'] ?? 'no' ) ) {
				$compound[] = $rate;
			} else {
				$simple += $rate;
			}
		}
		$factor = 1 + $simple / 100;
		foreach ( $compound as $c ) {
			$factor *= 1 + $c / 100;
		}
		return FeeAdapter::rateText( sprintf( '%.4F', max( 0.0, ( $factor - 1 ) * 100 ) ) );
	}

	/**
	 * Decimal price to minor units (informative for the engine: no legal amount).
	 *
	 * @param mixed $price  Price as entered.
	 * @param int   $digits Digits of the currency.
	 * @return int Minor units, 0 when empty.
	 */
	private static function minorOf( $price, int $digits ): int {
		return is_numeric( $price ) ? max( 0, (int) round( (float) $price * ( 10 ** $digits ) ) ) : 0;
	}

	/**
	 * Delivery address: the pickup point when the customer picks the order up (case T8 of
	 * A1-consigne-2.md 13), else the shipping country, else the billing country (store without
	 * shipping). Pickup point = the taxable address WooCommerce uses for local pickup: the store
	 * address for the legacy method, the location address for the checkout block's pickup.
	 *
	 * @param \WC_Customer|null $customer Customer.
	 * @return array|null Address, null when unknown.
	 */
	private static function destination( $customer ): ?array {
		if ( ! $customer ) {
			return null;
		}
		if ( function_exists( 'wc_get_chosen_shipping_method_ids' ) && self::isPickup( wc_get_chosen_shipping_method_ids() ) ) {
			list( $country, $state, $postcode ) = array_pad( (array) $customer->get_taxable_address(), 3, '' );
			return self::address( $country, $state, $postcode );
		}
		if ( '' !== (string) $customer->get_shipping_country() ) {
			return self::address( $customer->get_shipping_country(), $customer->get_shipping_state(), $customer->get_shipping_postcode() );
		}
		return self::address( $customer->get_billing_country(), $customer->get_billing_state(), $customer->get_billing_postcode() );
	}

	/**
	 * Whether the chosen shipping methods are a local pickup, with the same test and filters as
	 * `WC_Customer::get_taxable_address()`, so that the deposit follows the tax.
	 *
	 * @param string[] $chosen Chosen shipping method ids (`local_pickup`, `flat_rate`, ...).
	 * @return bool
	 */
	public static function isPickup( array $chosen ): bool {
		if ( true !== apply_filters( 'woocommerce_apply_base_tax_for_local_pickup', true ) ) {
			return false;
		}
		$pickup = apply_filters( 'woocommerce_local_pickup_methods', array( 'legacy_local_pickup', 'local_pickup', 'pickup_location' ) );
		return count( array_intersect( $chosen, (array) $pickup ) ) > 0;
	}

	/**
	 * Engine address, null without country. WooCommerce has no state for the United Kingdom: a
	 * postcode in Wales without doubt gives the nation `WLS` (rule `GB-WLS`, T138), any other UK
	 * postcode none (national rule, same amount). The postcode is the merchant's own order data,
	 * read on the store's server only; it never leaves it.
	 *
	 * @param mixed $country  Country code.
	 * @param mixed $state    State code.
	 * @param mixed $postcode Postcode.
	 * @return array|null Address.
	 */
	public static function address( $country, $state, $postcode = '' ): ?array {
		$country = strtoupper( (string) $country );
		if ( '' === $country ) {
			return null;
		}
		$a = array( 'country' => $country );
		if ( '' !== (string) $state ) {
			$a['province'] = (string) $state;
		} elseif ( 'GB' === $country && \Cfb\Emballage\Engine\UkPostcode::walesCertain( (string) $postcode ) ) {
			$a['province'] = 'WLS';
		}
		return $a;
	}
}
