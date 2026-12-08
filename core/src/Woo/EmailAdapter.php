<?php
/**
 * Fee and invoice mention in the order e-mails (docs/03-woocommerce.md 2.4).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Woo;

use Cfb\Emballage\Engine\Money;
use Cfb\Emballage\Engine\Render;

/**
 * The fee lines already show in the totals of every order e-mail (they are order lines). This
 * adapter adds, below the order table, what the rules ask for on the invoice: the amount of
 * each fee included in the total ("Deposit (single-use) included in the total: 13.25 EUR")
 * and the mention of the rule ("The deposit is refunded when the empty container is
 * returned."), in the language of the e-mail.
 *
 * Two paths, because WooCommerce has two e-mail editors: the action
 * `woocommerce_email_order_meta` (classic templates, and the block e-mail template, which calls
 * it too), and the order meta `_cfb_invoice_note` (plain text) that the personalization tag
 * `woocommerce/order-custom-field` of the block editor reads. The meta is written each time
 * the order is saved (`woocommerce_before_order_object_save`): classic checkout, checkout
 * block (Store API), order created or recalculated in the admin, one hook for all of them.
 *
 * Source of the amounts: the fee lines of the order that carry `_cfb_fee` (T116), with their
 * real total and tax (a fee changed by hand by the merchant shows its new amount). Source of
 * the mentions: the text ref kept with the fee (`invoiceTextRef`), rendered from the texts of
 * the bundle. A mention whose template still needs data the order does not have (`{...}`) is
 * left out: never a raw placeholder in front of a customer.
 *
 * `summary()`, `html()` and `plain()` are pure and tested by PHPUnit without WordPress.
 */
final class EmailAdapter {

	/**
	 * Order meta read by the personalization tag `woocommerce/order-custom-field`.
	 */
	const META_NOTE = '_cfb_invoice_note';

	/**
	 * Rule bundle (`texts`), or a callable that returns it.
	 *
	 * @var array|callable
	 */
	private $bundle;

	/**
	 * Prefix of ids (`cfb_consigne`).
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * Wires the e-mail mention to the bundle of a plugin.
	 *
	 * @param array|callable $bundle Bundle of BundleLoader, or a callable that returns it.
	 * @param string         $prefix Prefix, `[a-z0-9_]`.
	 */
	public function __construct( $bundle, string $prefix ) {
		$this->bundle = $bundle;
		$this->prefix = $prefix;
	}

	/**
	 * Hooks the mention into the order e-mails and the order meta.
	 */
	public function register(): void {
		add_action( 'woocommerce_email_order_meta', array( $this, 'renderEmail' ), 20, 4 );
		add_action( 'woocommerce_before_order_object_save', array( $this, 'onOrderSave' ) );
	}

	/**
	 * What the e-mail says, from the fee lines of an order. Pure.
	 *
	 * Totals: one per label (the rates of a label are added: "Pfand (19 %)" and "Pfand (7 %)"
	 * make one "Pfand"), label in the language of the e-mail, else the name of the fee (orders
	 * placed before T119). Mentions: once each, in the order of the fees.
	 *
	 * @param array  $fees     List of array( 'name' => string, 'grossCents' => int,
	 *                         'detail' => decoded `_cfb_fee` ).
	 * @param array  $texts    Text ref => language => template (bundle `texts`).
	 * @param string $language Two-letter language of the e-mail.
	 * @return array Array( 'totals' => list of array( 'label', 'cents', 'digits' ),
	 *               'notes' => list of string ).
	 */
	public static function summary( array $fees, array $texts, string $language ): array {
		$totals = array();
		$refs   = array();
		foreach ( $fees as $fee ) {
			$detail = $fee['detail'] ?? null;
			if ( ! is_array( $detail ) || ! isset( $detail['rules'] ) || ! is_array( $detail['rules'] ) ) {
				continue;
			}
			$label = FeeAdapter::label( is_array( $detail['labels'] ?? null ) ? $detail['labels'] : array(), $language );
			if ( '' === $label ) {
				$label = self::baseName( (string) ( $fee['name'] ?? '' ) );
			}
			if ( ! isset( $totals[ $label ] ) ) {
				$totals[ $label ] = array(
					'label'  => $label,
					'cents'  => 0,
					'digits' => (int) ( $detail['digits'] ?? 2 ),
				);
			}
			$totals[ $label ]['cents'] = Money::sumMinor( array( $totals[ $label ]['cents'], (int) ( $fee['grossCents'] ?? 0 ) ) );
			foreach ( $detail['rules'] as $rule ) {
				if ( is_array( $rule ) && isset( $rule['invoiceTextRef'] ) && is_string( $rule['invoiceTextRef'] ) ) {
					$refs[ $rule['invoiceTextRef'] ] = true;
				}
			}
		}
		$notes = array();
		foreach ( array_keys( $refs ) as $ref ) {
			$template = FeeAdapter::label( is_array( $texts[ $ref ] ?? null ) ? $texts[ $ref ] : array(), $language );
			$text     = trim( Render::renderText( $template, array(), $language ) );
			if ( '' !== $text && ! preg_match( '/\{[a-z0-9_]+/', $text ) && ! in_array( $text, $notes, true ) ) {
				$notes[] = $text;
			}
		}
		return array(
			'totals' => array_values(
				array_filter(
					$totals,
					static function ( array $t ): bool {
						return $t['cents'] > 0;
					}
				)
			),
			'notes'  => $notes,
		);
	}

	/**
	 * HTML of the mention for an HTML e-mail, `id` on each element. Empty when there is nothing
	 * to say. Pure.
	 *
	 * @param array    $summary Result of summary().
	 * @param callable $money   ( int cents, int digits ): string, safe HTML of an amount.
	 * @param string   $dom_id  Id of the block.
	 * @param string   $format  Translated "%1$s included in the total: %2$s".
	 * @return string HTML.
	 */
	public static function html( array $summary, callable $money, string $dom_id, string $format ): string {
		if ( empty( $summary['totals'] ) && empty( $summary['notes'] ) ) {
			return '';
		}
		$id  = self::attr( $dom_id );
		$out = '<div id="' . $id . '" class="cfb-email-note" style="margin:0 0 24px;">';
		foreach ( $summary['totals'] as $i => $t ) {
			$n       = $i + 1;
			$amount  = '<strong id="' . $id . '-total-' . $n . '-amount">' . call_user_func( $money, $t['cents'], $t['digits'] ) . '</strong>';
			$parts   = explode( '%2$s', sprintf( $format, self::text( $t['label'] ), '%2$s' ), 2 );
			$content = count( $parts ) === 2 ? $parts[0] . $amount . $parts[1] : $parts[0] . ' ' . $amount;
			$out    .= '<p id="' . $id . '-total-' . $n . '" class="cfb-email-note__total" style="margin:0 0 6px;">' . $content . '</p>';
		}
		foreach ( $summary['notes'] as $i => $note ) {
			$out .= '<p id="' . $id . '-note-' . ( $i + 1 ) . '" class="cfb-email-note__mention" style="margin:0 0 6px;">' . self::text( $note ) . '</p>';
		}
		return $out . '</div>';
	}

	/**
	 * Lines of the mention as plain text (plain e-mail, order meta). Pure.
	 *
	 * @param array    $summary Result of summary().
	 * @param callable $money   ( int cents, int digits ): string, plain text of an amount.
	 * @param string   $format  Translated "%1$s included in the total: %2$s".
	 * @return string Text, one line each, empty when there is nothing to say.
	 */
	public static function plain( array $summary, callable $money, string $format ): string {
		$lines = array();
		foreach ( $summary['totals'] as $t ) {
			$lines[] = sprintf( $format, $t['label'], call_user_func( $money, $t['cents'], $t['digits'] ) );
		}
		foreach ( $summary['notes'] as $note ) {
			$lines[] = $note;
		}
		return implode( "\n", $lines );
	}

	/**
	 * Name of a fee without the rate added when a label has several fees ("Pfand (19 %)").
	 *
	 * @param string $name Fee name.
	 * @return string Name.
	 */
	private static function baseName( string $name ): string {
		return (string) preg_replace( '/\s*\(\s*[0-9]+(?:[.,][0-9]+)?\s*%\s*\)(?:\s*\([0-9]+\))?$/u', '', $name );
	}

	/**
	 * Escaped attribute, without WordPress (PHPUnit).
	 *
	 * @param string $value Value.
	 * @return string Escaped.
	 */
	private static function attr( string $value ): string {
		return htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	/**
	 * Escaped text, without WordPress (PHPUnit).
	 *
	 * @param string $value Text.
	 * @return string Escaped.
	 */
	private static function text( string $value ): string {
		return htmlspecialchars( $value, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	/**
	 * Bundle of the plugin.
	 *
	 * @return array Bundle.
	 */
	private function bundle(): array {
		if ( is_callable( $this->bundle ) ) {
			$this->bundle = call_user_func( $this->bundle );
		}
		return is_array( $this->bundle ) ? $this->bundle : array();
	}

	/**
	 * Summary of an order, in the current language (the e-mail switches to the language of
	 * its recipient before rendering).
	 *
	 * @param \WC_Order $order Order.
	 * @return array Result of summary().
	 */
	public function summaryOf( $order ): array {
		$fees = array();
		foreach ( $order->get_items( 'fee' ) as $item ) {
			$raw = $item->get_meta( FeeAdapter::META_DETAIL );
			if ( '' === $raw || null === $raw ) {
				continue;
			}
			$detail = json_decode( (string) $raw, true );
			if ( ! is_array( $detail ) ) {
				continue;
			}
			$digits = (int) ( $detail['digits'] ?? 2 );
			$gross  = Money::sumMinor(
				array(
					Money::toMinor(
						wc_format_decimal( $item->get_total() ),
						array(
							'mode'   => 'half_up',
							'digits' => $digits,
						)
					),
					Money::toMinor(
						wc_format_decimal( $item->get_total_tax() ),
						array(
							'mode'   => 'half_up',
							'digits' => $digits,
						)
					),
				)
			);
			$fees[] = array(
				'name'       => $item->get_name(),
				'grossCents' => $gross,
				'detail'     => $detail,
			);
		}
		if ( ! $fees ) {
			return array(
				'totals' => array(),
				'notes'  => array(),
			);
		}
		$bundle = $this->bundle();
		return self::summary( $fees, is_array( $bundle['texts'] ?? null ) ? $bundle['texts'] : array(), strtolower( substr( get_locale(), 0, 2 ) ) );
	}

	/**
	 * Translated format of a total line.
	 *
	 * @return string Format.
	 */
	private static function format(): string {
		/* translators: 1: fee label, such as "Deposit (single-use)"; 2: amount with currency. */
		return __( '%1$s included in the total: %2$s', 'tribino' );
	}

	/**
	 * Amount as plain text in the currency of the order.
	 *
	 * @param \WC_Order $order Order.
	 * @return callable Formatter.
	 */
	private static function plainMoney( $order ): callable {
		return static function ( int $cents, int $digits ) use ( $order ): string {
			$html = wc_price(
				Money::formatMinor( $cents, $digits ),
				array(
					'currency' => $order->get_currency(),
					'decimals' => $digits,
				)
			);
			return trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) );
		};
	}

	/**
	 * Prints the mention in an order e-mail (`woocommerce_email_order_meta`).
	 *
	 * @param \WC_Order $order         Order.
	 * @param bool      $sent_to_admin Whether the e-mail goes to the store.
	 * @param bool      $plain_text    Whether the e-mail is plain text.
	 * @param object    $email         E-mail.
	 */
	public function renderEmail( $order, $sent_to_admin = false, $plain_text = false, $email = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed,Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- signature of the action.
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$summary = $this->summaryOf( $order );
		if ( $plain_text ) {
			$text = self::plain( $summary, self::plainMoney( $order ), self::format() );
			if ( '' !== $text ) {
				echo "\n" . esc_html( $text ) . "\n\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped.
			}
			return;
		}
		$money = static function ( int $cents, int $digits ) use ( $order ): string {
			return wc_price(
				Money::formatMinor( $cents, $digits ),
				array(
					'currency' => $order->get_currency(),
					'decimals' => $digits,
				)
			);
		};
		echo self::html( $summary, $money, str_replace( '_', '-', $this->prefix ) . '-email-note', esc_html( self::format() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- texts escaped by html(), amounts by wc_price.
	}

	/**
	 * Keeps the mention in the order meta `_cfb_invoice_note`, before each save of the order
	 * (`woocommerce_before_order_object_save`), in the language of the store.
	 *
	 * @param \WC_Order $order Order being saved.
	 */
	public function onOrderSave( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$text = self::plain( $this->summaryOf( $order ), self::plainMoney( $order ), self::format() );
		$old  = (string) $order->get_meta( self::META_NOTE );
		if ( '' === $text ) {
			if ( '' !== $old ) {
				$order->delete_meta_data( self::META_NOTE );
			}
			return;
		}
		if ( $text !== $old ) {
			$order->update_meta_data( self::META_NOTE, $text );
		}
	}
}
