<?php
/**
 * Fee effects of the engine as WooCommerce cart fees (docs/03-woocommerce.md 2.1).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Woo;

use Cfb\Emballage\Engine\Evaluator;
use Cfb\Emballage\Engine\Money;

/**
 * One cart fee per label and tax rate, added in `woocommerce_cart_calculate_fees`: the hook
 * runs for the classic checkout and for the checkout block (Store API), so both get the same
 * fees, computed on the server.
 *
 * A WooCommerce fee has one tax class. A deposit that follows the rate of the product
 * (`taxMode: follow_product`, Pfand) therefore gives one fee per rate among the lines it
 * comes from: "Deposit (19 %)" and "Deposit (7 %)" in a mixed cart. `add_fee` takes a net
 * amount: with prices entered with tax, the legal gross amount of the whole group is split
 * into the VAT it contains and the rest, never container by container (100 cans at 0.21 net
 * would make 24.99 instead of 25.00). WooCommerce computes the VAT of a fee on its net
 * amount, which misses the gross amount by a cent for about one quantity in six (51 cans at
 * 0.25 and 19 %): the adapter sets the VAT of its fees to the contained VAT, in the cart
 * (`woocommerce_cart_totals_get_fees_from_cart_taxes`) and each time the order recalculates
 * it (`woocommerce_order_item_after_calculate_taxes`: Store API checkout, admin).
 *
 * `plan()` is pure and tested by PHPUnit without WordPress; the other methods are the glue to
 * WooCommerce, tested end to end on wp-env (T116).
 */
final class FeeAdapter {

	/**
	 * Meta of the order fee item: rule ids, comma separated (same key as the spike W1).
	 */
	const META_RULES = '_cfb_rule';

	/**
	 * Meta of the order fee item: detail of the fee as JSON (rules, quantities, amounts).
	 */
	const META_DETAIL = '_cfb_fee';

	/**
	 * Property of the cart fee object that carries the detail up to the order.
	 */
	const FEE_PROP = 'cfb_detail';

	/**
	 * Rules of the plugin, or a callable that returns them.
	 *
	 * @var array|callable
	 */
	private $rules;

	/**
	 * Builds the engine input from the cart.
	 *
	 * @var CartInput
	 */
	private $cart_input;

	/**
	 * Wires the adapter to the rules of a plugin.
	 *
	 * @param array|callable $rules      CompiledRule list, or a callable that returns it (lazy load).
	 * @param CartInput|null $cart_input Engine input builder; default: attributes in `_cfb_*` product meta.
	 */
	public function __construct( $rules, ?CartInput $cart_input = null ) {
		$this->rules      = $rules;
		$this->cart_input = $cart_input ?? new CartInput();
	}

	/**
	 * Hooks the adapter into WooCommerce.
	 */
	public function register(): void {
		add_action( 'woocommerce_cart_calculate_fees', array( $this, 'onCalculateFees' ) );
		add_filter( 'woocommerce_cart_totals_get_fees_from_cart_taxes', array( __CLASS__, 'cartFeeTaxes' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order_fee_item', array( $this, 'onCreateOrderFeeItem' ), 10, 4 );
		add_action( 'woocommerce_order_item_after_calculate_taxes', array( __CLASS__, 'orderFeeTaxes' ) );
	}

	/**
	 * VAT of our fees in the cart: the VAT contained in the legal gross amount
	 * (`woocommerce_cart_totals_get_fees_from_cart_taxes`, amounts in minor units).
	 *
	 * @param array  $taxes Rate id => tax, minor units, unrounded.
	 * @param object $fee   Fee of WC_Cart_Totals, with the cart fee in `object`.
	 * @return array Taxes.
	 */
	public static function cartFeeTaxes( $taxes, $fee ) {
		$detail = isset( $fee->object ) && is_object( $fee->object ) ? ( $fee->object->{self::FEE_PROP} ?? null ) : null;
		return is_array( $taxes ) && is_array( $detail ) ? self::exactTaxes( $taxes, $detail, null ) : $taxes;
	}

	/**
	 * VAT of our fee lines when the order recalculates its taxes (Store API checkout, admin
	 * "Recalculate"): the VAT contained in the legal gross amount, unless the merchant has
	 * changed the amount of the line.
	 *
	 * @param \WC_Order_Item $item Order item whose taxes were just calculated.
	 */
	public static function orderFeeTaxes( $item ): void {
		if ( ! $item instanceof \WC_Order_Item_Fee ) {
			return;
		}
		$detail = json_decode( (string) $item->get_meta( self::META_DETAIL ), true );
		if ( ! is_array( $detail ) ) {
			return;
		}
		$taxes = $item->get_taxes();
		$total = is_array( $taxes ) && isset( $taxes['total'] ) && is_array( $taxes['total'] ) ? $taxes['total'] : array();
		$exact = self::exactTaxes( $total, $detail, (string) $item->get_total() );
		if ( $exact !== $total ) {
			$item->set_taxes( array( 'total' => $exact ) );
		}
	}

	/**
	 * Taxes with the contained VAT of the fee, when there is exactly one tax rate (a VAT); several
	 * rates (US state and county) are left to WooCommerce. Pure.
	 *
	 * @param array       $taxes  Rate id => tax.
	 * @param array       $detail Detail of the fee (see plan()).
	 * @param string|null $total  Net amount of the order line in major units, checked against
	 *                            the detail; null in the cart, where taxes are in minor units.
	 * @return array Taxes.
	 */
	public static function exactTaxes( array $taxes, array $detail, ?string $total ): array {
		if ( 1 !== count( $taxes ) || empty( $detail['taxable'] ) || ! isset( $detail['taxCents'], $detail['netCents'] ) ) {
			return $taxes;
		}
		$digits = (int) ( $detail['digits'] ?? 2 );
		$tax    = (int) $detail['taxCents'];
		if ( null !== $total ) {
			if ( ! is_numeric( $total ) || abs( (float) $total * ( 10 ** $digits ) - (int) $detail['netCents'] ) > 0.001 ) {
				return $taxes;
			}
			$tax = (float) Money::formatMinor( $tax, $digits );
		}
		$id = array_keys( $taxes )[0];
		return array( $id => $tax );
	}

	/**
	 * Adds the fees of the cart (`woocommerce_cart_calculate_fees`).
	 *
	 * @param \WC_Cart $cart Cart being calculated.
	 */
	public function onCalculateFees( $cart ): void {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}
		$rules = is_callable( $this->rules ) ? call_user_func( $this->rules ) : $this->rules;
		if ( empty( $rules ) ) {
			return;
		}
		$built   = $this->cart_input->build( $cart );
		$effects = Evaluator::evaluate( $built['input'], $rules );
		$fees    = self::plan( $effects, $built['lines'], $built['context'] );
		foreach ( $fees as $fee ) {
			$cart->fees_api()->add_fee(
				array(
					'id'           => $fee['id'],
					'name'         => $fee['name'],
					'amount'       => $fee['amount'],
					'taxable'      => $fee['taxable'],
					'tax_class'    => $fee['taxClass'],
					self::FEE_PROP => $fee['detail'],
				)
			);
		}
	}

	/**
	 * Writes the traceability meta on the order fee line. Called by the classic checkout and
	 * by the Store API (`OrderController::create_order_fee_lines`): one hook for both.
	 *
	 * @param \WC_Order_Item_Fee $item    Order fee line being created.
	 * @param string             $fee_key Fee id in the cart.
	 * @param object             $fee     Cart fee.
	 * @param \WC_Order          $order   Order.
	 */
	public function onCreateOrderFeeItem( $item, $fee_key, $fee, $order ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- signature of the hook.
		if ( ! is_object( $fee ) || empty( $fee->{self::FEE_PROP} ) || ! is_array( $fee->{self::FEE_PROP} ) ) {
			return;
		}
		$detail = $fee->{self::FEE_PROP};
		$item->add_meta_data( self::META_RULES, implode( ',', array_values( array_unique( array_column( $detail['rules'], 'ruleId' ) ) ) ), true );
		$item->add_meta_data( self::META_DETAIL, wp_json_encode( $detail ), true );
	}

	/**
	 * Cart fees from the effects of the engine. Pure.
	 *
	 * Grouping: one fee per label (in the language of the store) and per tax treatment of the
	 * lines it comes from (not taxable, or taxable at a rate). `exempt`, or taxes off in the
	 * store: not taxable. `taxable`: standard class. `follow_product`: class of the source
	 * line, not taxable when the product is not (tax status "none"). Two classes at the same
	 * rate make one fee (same VAT, one line less on the receipt). The rate is added to the name
	 * only when a label has more than one fee, because WooCommerce wants unique names.
	 *
	 * Amount: with prices entered with tax (`pricesIncludeTax`), the effects are gross and
	 * the taxable group is split by `Money::splitGross` (contained VAT, half_up). With prices
	 * entered without tax, an effect with `netOfTax` (legal amount with tax) adds its gross
	 * amount to the same split; the others are net, VAT on top.
	 *
	 * @param array $effects Effects of `Evaluator::evaluate`.
	 * @param array $lines   Line id => array( 'taxable' => bool, 'taxClass' => string, 'item' =>
	 *                       optional order line kept for the export ).
	 * @param array $context Array( 'pricesIncludeTax' => bool, 'taxEnabled' => bool,
	 *                       'rates' => class => percent string, 'language' => 'de',
	 *                       'digits' => int, 'nameWithRate' => '%1$s (%2$s)',
	 *                       'formatRate' => callable( string ): string ).
	 * @return array Fees: id, name, amount (decimal string), amountCents, taxable, taxClass,
	 *               ratePercent, detail (digits, netCents, taxCents, totalCents, labels, rules).
	 */
	public static function plan( array $effects, array $lines, array $context ): array {
		$include = ! array_key_exists( 'pricesIncludeTax', $context ) || false !== $context['pricesIncludeTax'];
		$taxes   = ! array_key_exists( 'taxEnabled', $context ) || false !== $context['taxEnabled'];
		$rates   = $context['rates'] ?? array();
		$groups  = array();
		$notes   = array();
		foreach ( $effects as $e ) {
			if ( 'invoice_note' === ( $e['kind'] ?? null ) && isset( $e['ruleId'], $e['textRef'] ) ) {
				$notes[ $e['ruleId'] ] = $e['textRef'];
			}
		}
		foreach ( $effects as $e ) {
			if ( 'fee' !== ( $e['kind'] ?? null ) ) {
				continue;
			}
			list( $taxable, $class ) = self::taxTreatment( $e, $lines, $taxes );
			$rate                    = $taxable ? self::rateText( $rates[ $class ] ?? '0' ) : '0';
			$label                   = self::label( $e['label'] ?? array(), (string) ( $context['language'] ?? 'en' ) );
			$key                     = $label . "\0" . ( $taxable ? 'taxable' : 'none' ) . "\0" . $rate;
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'key'      => $key,
					'label'    => $label,
					'labels'   => $e['label'] ?? array(),
					'taxable'  => $taxable,
					'taxClass' => $taxable ? $class : '',
					'rate'     => $rate,
					'gross'    => 0,
					'net'      => 0,
					'rules'    => array(),
				);
			}
			$g     = &$groups[ $key ];
			$total = Money::multiplyMinor( $e['unitAmountCents'], $e['quantity'] );
			if ( ! $taxable ) {
				$g['net'] = Money::sumMinor( array( $g['net'], $total ) );
			} elseif ( $include ) {
				$g['gross'] = Money::sumMinor( array( $g['gross'], $total ) );
			} elseif ( isset( $e['netOfTax'] ) ) {
				$g['gross'] = Money::sumMinor( array( $g['gross'], $e['netOfTax']['grossCents'] ) );
			} else {
				$g['net'] = Money::sumMinor( array( $g['net'], $total ) );
			}
			$g['rules'][] = self::ruleDetail( $e, $notes, $lines );
			unset( $g );
		}
		$per_label = array_count_values( array_column( $groups, 'label' ) );
		$names     = array();
		$fees      = array();
		foreach ( $groups as $g ) {
			$split = $g['gross'] > 0 ? Money::splitGross( $g['gross'], $g['rate'] ) : array(
				'net' => 0,
				'tax' => 0,
			);
			$net   = Money::sumMinor( array( $g['net'], $split['net'] ) );
			$tax   = $g['taxable'] ? Money::sumMinor( array( $split['tax'], Money::taxOnNet( $g['net'], $g['rate'] ) ) ) : 0;
			$name  = $per_label[ $g['label'] ] > 1 ? self::nameWithRate( $g['label'], $g['rate'], $context ) : $g['label'];
			$base  = $name;
			for ( $n = 2; isset( $names[ $name ] ); $n++ ) {
				$name = "$base ($n)";
			}
			$names[ $name ] = true;
			$digits         = (int) ( $context['digits'] ?? 2 );
			$fees[]         = array(
				'id'          => 'cfb-' . substr( hash( 'sha256', $g['key'] ), 0, 12 ),
				'name'        => $name,
				'amount'      => Money::formatMinor( $net, $digits ),
				'amountCents' => $net,
				'taxable'     => $g['taxable'],
				'taxClass'    => $g['taxClass'],
				'ratePercent' => $g['rate'],
				'detail'      => array(
					'format'      => 1,
					'digits'      => $digits,
					'netCents'    => $net,
					'taxCents'    => $tax,
					'totalCents'  => Money::sumMinor( array( $net, $tax ) ),
					'ratePercent' => $g['rate'],
					'taxClass'    => $g['taxClass'],
					'taxable'     => $g['taxable'],
					'labels'      => $g['labels'],
					'rules'       => $g['rules'],
				),
			);
		}
		return $fees;
	}

	/**
	 * Whether the fee is taxable, and its tax class.
	 *
	 * @param array $e     Fee effect.
	 * @param array $lines Line id => array( 'taxable' => bool, 'taxClass' => string ).
	 * @param bool  $taxes Whether taxes are on in the store.
	 * @return array Array( bool taxable, string class ).
	 */
	private static function taxTreatment( array $e, array $lines, bool $taxes ): array {
		$mode = $e['taxMode'] ?? 'exempt';
		if ( ! $taxes || 'exempt' === $mode ) {
			return array( false, '' );
		}
		if ( 'taxable' === $mode ) {
			return array( true, '' );
		}
		$line = null === ( $e['lineId'] ?? null ) ? null : ( $lines[ $e['lineId'] ] ?? null );
		if ( null === $line ) {
			// Fee per order, or line unknown: standard class, like `taxable`.
			return array( true, '' );
		}
		return array( false !== ( $line['taxable'] ?? true ), (string) ( $line['taxClass'] ?? '' ) );
	}

	/**
	 * Label in the language of the store, else English, else the first one.
	 *
	 * @param array  $labels   Language => text.
	 * @param string $language Two-letter language.
	 * @return string Label.
	 */
	public static function label( array $labels, string $language ): string {
		foreach ( array( $language, 'en' ) as $l ) {
			if ( isset( $labels[ $l ] ) && '' !== $labels[ $l ] ) {
				return (string) $labels[ $l ];
			}
		}
		$first = reset( $labels );
		return false === $first ? '' : (string) $first;
	}

	/**
	 * Name of a fee whose label is shared by several rates: "Pfand (19 %)".
	 *
	 * @param string $label   Label.
	 * @param string $rate    Rate in percent.
	 * @param array  $context See plan().
	 * @return string Name.
	 */
	private static function nameWithRate( string $label, string $rate, array $context ): string {
		$format = isset( $context['formatRate'] ) && is_callable( $context['formatRate'] )
			? call_user_func( $context['formatRate'], $rate )
			: $rate . ' %';
		return sprintf( (string) ( $context['nameWithRate'] ?? '%1$s (%2$s)' ), $label, $format );
	}

	/**
	 * Rate as a canonical decimal string ("19.0000" gives "19", "5.50" gives "5.5").
	 *
	 * @param mixed $rate Rate in percent.
	 * @return string Decimal string.
	 */
	public static function rateText( $rate ): string {
		$text = trim( (string) $rate );
		if ( ! preg_match( '/^\d+(\.\d+)?$/', $text ) ) {
			return '0';
		}
		if ( false !== strpos( $text, '.' ) ) {
			$text = rtrim( rtrim( $text, '0' ), '.' );
		}
		$text = ltrim( $text, '0' );
		return '' === $text || '.' === $text[0] ? '0' . $text : $text;
	}

	/**
	 * What the order keeps of one effect, for the export (T120) and the e-mail (T119): the
	 * mention the rule asks for on the invoice (`invoiceTextRef`) is kept with the fee, so the
	 * e-mail says what applied when the order was placed.
	 *
	 * The order line the effect comes from (`line`: position in the cart, product, SKU, quantity,
	 * attributes) is kept too: the export (T120) reads the containers of the line as they were
	 * when the order was placed, not as the product says later.
	 *
	 * @param array $e     Fee effect.
	 * @param array $notes Rule id => text ref of its `invoice_note` effect.
	 * @param array $lines Line id => treatment, with `item` when the cart gives it.
	 * @return array Detail.
	 */
	private static function ruleDetail( array $e, array $notes, array $lines ): array {
		$d = array(
			'ruleId'          => $e['ruleId'],
			'ruleVersion'     => $e['ruleVersion'],
			'exportField'     => $e['exportField'] ?? '',
			'lineId'          => $e['lineId'] ?? null,
			'quantity'        => $e['quantity'],
			'unitAmountCents' => $e['unitAmountCents'],
			'currency'        => $e['currency'] ?? '',
			'estimated'       => ! empty( $e['estimated'] ),
		);
		if ( isset( $e['netOfTax'] ) ) {
			$d['netOfTax'] = $e['netOfTax'];
		}
		if ( isset( $e['conversion'] ) ) {
			$d['conversion'] = $e['conversion'];
		}
		if ( isset( $notes[ $e['ruleId'] ] ) ) {
			$d['invoiceTextRef'] = $notes[ $e['ruleId'] ];
		}
		$line = null === ( $e['lineId'] ?? null ) ? null : ( $lines[ $e['lineId'] ]['item'] ?? null );
		if ( is_array( $line ) ) {
			$d['line'] = $line;
		}
		return $d;
	}
}
