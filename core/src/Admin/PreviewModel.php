<?php
/**
 * Figures of the cart preview of the admin (T321, docs/03-woocommerce.md 3.15).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Admin;

use Cfb\Emballage\Engine\Money;

/**
 * What the cart of the preview shows (A1-consigne.md 3.4, E4): product lines with their VAT,
 * the fee lines exactly as `FeeAdapter::plan()` adds them to the real cart (name, net, VAT,
 * total, in the order of the cart), the part of each fee that comes from each product ("24 x 0.25"), the totals, the
 * warnings of the engine and the products without the attribute that triggers the fee.
 * No amount, rate or text here: they come from the engine, the plan and the tax rates. Pure.
 *
 * Product VAT: the price as entered with tax keeps its gross amount in every country
 * (WooCommerce default, `woocommerce_adjust_non_base_location_prices`) and contains the VAT
 * of the line (`Money::splitGross`, half up, as `WC_Cart_Totals` per line); a price entered
 * without tax gets the VAT on top (`Money::taxOnNet`).
 */
final class PreviewModel {

	/**
	 * Cart of the preview.
	 *
	 * @param array  $input     Engine input (`CartInput::forPlace()['input']`).
	 * @param array  $effects   Effects of `Evaluator::evaluate()` on that input.
	 * @param array  $fees      Fees of `FeeAdapter::plan()` on those effects.
	 * @param array  $titles    Line id => product title.
	 * @param string $attribute Attribute without which a product pays no fee (`container`).
	 * @return array Array(
	 *     'lines'       => list of array( 'lineId', 'title', 'quantity', 'unitCents', 'totalCents', 'taxCents', 'ratePercent', 'missing' => bool ),
	 *     'fees'        => list of array( 'name', 'netCents', 'taxCents', 'totalCents', 'ratePercent', 'taxable', 'parts' => list of array( 'lineId', 'title', 'quantity', 'unitCents', 'totalCents', 'currency' ) ),
	 *     'warnings'    => list of array( 'code', 'lineId', 'title', 'ruleId', 'attribute', 'behavior' ),
	 *     'totals'      => array( 'productsCents', 'depositCents', 'taxCents', 'totalCents' ),
	 *     'includeTax'  => bool,
	 * ).
	 */
	public static function compute( array $input, array $effects, array $fees, array $titles, string $attribute = 'container' ): array {
		$include  = ! empty( $input['pricesIncludeTax'] );
		$lines    = array();
		$products = 0;
		$tax      = 0;
		$total    = 0;
		foreach ( (array) ( $input['lines'] ?? array() ) as $l ) {
			$id     = (string) $l['lineId'];
			$rate   = (string) ( $l['taxRatePercent'] ?? '0' );
			$amount = Money::multiplyMinor( (int) $l['unitPriceCents'], (int) $l['quantity'] );
			$vat    = 0;
			if ( '0' !== $rate && $amount > 0 ) {
				$vat = $include ? Money::splitGross( $amount, $rate )['tax'] : Money::taxOnNet( $amount, $rate );
			}
			$gross    = $include ? $amount : Money::sumMinor( array( $amount, $vat ) );
			$products = Money::sumMinor( array( $products, $amount ) );
			$tax      = Money::sumMinor( array( $tax, $vat ) );
			$total    = Money::sumMinor( array( $total, $gross ) );
			$value    = $l['attributes'][ $attribute ] ?? null;
			$lines[]  = array(
				'lineId'      => $id,
				'title'       => (string) ( $titles[ $id ] ?? $id ),
				'quantity'    => (int) $l['quantity'],
				'unitCents'   => (int) $l['unitPriceCents'],
				'totalCents'  => $amount,
				'taxCents'    => $vat,
				'ratePercent' => $rate,
				'missing'     => null === $value || '' === $value || array() === $value,
			);
		}
		$deposit = 0;
		$out     = array();
		foreach ( $fees as $f ) {
			$d     = (array) ( $f['detail'] ?? array() );
			$parts = array();
			foreach ( (array) ( $d['rules'] ?? array() ) as $r ) {
				$line    = null === ( $r['lineId'] ?? null ) ? '' : (string) $r['lineId'];
				$parts[] = array(
					'lineId'     => $line,
					'title'      => '' === $line ? '' : (string) ( $titles[ $line ] ?? $line ),
					'quantity'   => (int) $r['quantity'],
					'unitCents'  => (int) $r['unitAmountCents'],
					'totalCents' => Money::multiplyMinor( (int) $r['unitAmountCents'], (int) $r['quantity'] ),
					'currency'   => (string) ( $r['currency'] ?? '' ),
				);
			}
			$fee_total = (int) ( $d['totalCents'] ?? 0 );
			$deposit   = Money::sumMinor( array( $deposit, $fee_total ) );
			$tax       = Money::sumMinor( array( $tax, (int) ( $d['taxCents'] ?? 0 ) ) );
			$total     = Money::sumMinor( array( $total, $fee_total ) );
			$out[]     = array(
				'name'        => (string) $f['name'],
				'netCents'    => (int) ( $d['netCents'] ?? $f['amountCents'] ?? 0 ),
				'taxCents'    => (int) ( $d['taxCents'] ?? 0 ),
				'totalCents'  => $fee_total,
				'ratePercent' => (string) ( $f['ratePercent'] ?? '0' ),
				'taxable'     => ! empty( $f['taxable'] ),
				'parts'       => $parts,
			);
		}
		// Order of the cart: WooCommerce sorts the fees by amount, largest first
		// (`WC_Cart_Fees::sort_fees_callback`); same amount: order of the plan.
		$order = array_keys( $out );
		usort(
			$order,
			static function ( int $a, int $b ) use ( $out ): int {
				return array( $out[ $b ]['netCents'], $a ) <=> array( $out[ $a ]['netCents'], $b );
			}
		);
		$out      = array_map(
			static function ( int $i ) use ( $out ): array {
				return $out[ $i ];
			},
			$order
		);
		$warnings = array();
		$seen     = array();
		foreach ( $effects as $e ) {
			if ( 'warning' !== ( $e['kind'] ?? null ) ) {
				continue;
			}
			$line = null === ( $e['lineId'] ?? null ) ? '' : (string) $e['lineId'];
			$key  = ( $e['code'] ?? '' ) . "\0" . $line . "\0" . ( $e['ruleId'] ?? '' );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$warnings[]   = array(
				'code'      => (string) ( $e['code'] ?? '' ),
				'lineId'    => $line,
				'title'     => '' === $line ? '' : (string) ( $titles[ $line ] ?? $line ),
				'ruleId'    => (string) ( $e['ruleId'] ?? '' ),
				'attribute' => (string) ( $e['attribute'] ?? '' ),
				'behavior'  => (string) ( $e['behavior'] ?? '' ),
			);
		}
		return array(
			'lines'      => $lines,
			'fees'       => $out,
			'warnings'   => $warnings,
			'totals'     => array(
				'productsCents' => $products,
				'depositCents'  => $deposit,
				'taxCents'      => $tax,
				'totalCents'    => $total,
			),
			'includeTax' => $include,
		);
	}

	/**
	 * Product lines of the preview from the request: up to 5, quantity 1 to 99, unknown ids
	 * and empty rows dropped, the same product twice added up. Pure.
	 *
	 * @param mixed $ids        Product ids asked (`p[]`).
	 * @param mixed $quantities Quantities asked (`q[]`).
	 * @return array List of array( int id, int quantity ).
	 */
	public static function rows( $ids, $quantities ): array {
		$ids        = is_array( $ids ) ? array_values( $ids ) : array();
		$quantities = is_array( $quantities ) ? array_values( $quantities ) : array();
		$out        = array();
		foreach ( $ids as $i => $raw ) {
			$id = is_scalar( $raw ) && ctype_digit( (string) $raw ) ? (int) $raw : 0;
			if ( $id <= 0 ) {
				continue;
			}
			$q = isset( $quantities[ $i ] ) && is_scalar( $quantities[ $i ] ) && is_numeric( $quantities[ $i ] ) ? (int) $quantities[ $i ] : 1;
			$q = max( 1, min( 99, $q ) );
			if ( isset( $out[ $id ] ) ) {
				$out[ $id ][1] = min( 99, $out[ $id ][1] + $q );
				continue;
			}
			if ( count( $out ) >= 5 ) {
				break;
			}
			$out[ $id ] = array( $id, $q );
		}
		return array_values( $out );
	}
}
