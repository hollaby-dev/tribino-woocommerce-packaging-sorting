<?php
/**
 * The two starting questions of the US retail delivery fee plugin and what they switch on
 * (docs/apps/A4-frais-livraison-us.md 3).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\DeliveryFee;

use Cfb\Emballage\Engine\Evaluator;
use Cfb\Emballage\Woo\FeeAdapter;

/**
 * Pure. One answer per state: `charge` (a line at checkout), `absorb` (the merchant pays the fee
 * himself: no line, the fee is still owed and reported), `exempt` (under the small retailer
 * threshold: nothing). No answer: nothing either. Answers are saved only when every state has
 * one, and a `charge` answer while a known tax plugin is active needs the merchant's explicit
 * confirmation that the tax plugin does not add the fee too (A4 9 case 12, 10 criterion 8).
 */
final class Answers {

	const CHARGE = 'charge';
	const ABSORB = 'absorb';
	const EXEMPT = 'exempt';
	const MODES  = array( self::CHARGE, self::ABSORB, self::EXEMPT );

	/**
	 * Answers of a stored option, null before the first save.
	 *
	 * @param mixed    $raw    Stored option.
	 * @param string[] $states States of the bundle.
	 * @return array|null Array( 'answers' => state => mode, 'taxPluginChecked' => bool, 'savedAt' => ?string ).
	 */
	public static function fromOption( $raw, array $states ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		return array(
			'answers'          => self::sanitize( (array) ( $raw['answers'] ?? array() ), $states ),
			'taxPluginChecked' => ! empty( $raw['taxPluginChecked'] ),
			'savedAt'          => is_string( $raw['savedAt'] ?? null ) ? $raw['savedAt'] : null,
		);
	}

	/**
	 * Answers kept: known states, known modes.
	 *
	 * @param array    $raw    State => mode, as posted.
	 * @param string[] $states States of the bundle.
	 * @return array State => mode, in the order of $states.
	 */
	public static function sanitize( array $raw, array $states ): array {
		$out = array();
		foreach ( $states as $state ) {
			$mode = isset( $raw[ $state ] ) && is_string( $raw[ $state ] ) ? $raw[ $state ] : '';
			if ( in_array( $mode, self::MODES, true ) ) {
				$out[ $state ] = $mode;
			}
		}
		return $out;
	}

	/**
	 * Why answers cannot be saved, empty when they can.
	 *
	 * @param array    $answers     State => mode (sanitized).
	 * @param string[] $states      States of the bundle.
	 * @param string[] $tax_plugins Names of the active tax plugins that may add the fee.
	 * @param bool     $checked     Whether the merchant confirmed that his tax plugin does not.
	 * @return string[] Codes among `missing:<state>` and `tax_plugin`.
	 */
	public static function problems( array $answers, array $states, array $tax_plugins, bool $checked ): array {
		$out = array();
		foreach ( $states as $state ) {
			if ( ! isset( $answers[ $state ] ) ) {
				$out[] = 'missing:' . $state;
			}
		}
		if ( array() !== $tax_plugins && ! $checked && in_array( self::CHARGE, $answers, true ) ) {
			$out[] = 'tax_plugin';
		}
		return $out;
	}

	/**
	 * Rules whose state has a given answer.
	 *
	 * @param array      $rules    CompiledRule list.
	 * @param array|null $settings See fromOption().
	 * @param string[]   $modes    Answers wanted.
	 * @return array CompiledRule list.
	 */
	public static function rulesIn( array $rules, ?array $settings, array $modes ): array {
		$answers = null === $settings ? array() : $settings['answers'];
		$out     = array();
		foreach ( $rules as $rule ) {
			$state = States::stateOf( $rule );
			if ( null !== $state && in_array( $answers[ $state ] ?? '', $modes, true ) ) {
				$out[] = $rule;
			}
		}
		return $out;
	}

	/**
	 * What a cart owes: the fee lines added at checkout (`charge`) and the fees the merchant pays
	 * himself (`absorb`, no line, kept for the report of T228). Same engine and same fee plan as
	 * the checkout (FeeAdapter), so the tests of the A4 table run on the real path.
	 *
	 * @param array      $input    EngineInput (see DeliveryCart).
	 * @param array      $lines    Line id => tax treatment (CartInput).
	 * @param array      $context  Plan context (CartInput).
	 * @param array      $rules    CompiledRule list of the plugin.
	 * @param array|null $settings See fromOption().
	 * @return array Array( 'charged' => fees of FeeAdapter::plan(), 'absorbed' => list of
	 *               array( 'ruleId', 'ruleVersion', 'amountCents', 'currency' ) ).
	 */
	public static function outcome( array $input, array $lines, array $context, array $rules, ?array $settings ): array {
		$charge   = Evaluator::evaluate( $input, self::rulesIn( $rules, $settings, array( self::CHARGE ) ) );
		$absorb   = Evaluator::evaluate( $input, self::rulesIn( $rules, $settings, array( self::ABSORB ) ) );
		$absorbed = array();
		foreach ( $absorb as $e ) {
			if ( 'fee' === ( $e['kind'] ?? null ) ) {
				$absorbed[] = array(
					'ruleId'      => $e['ruleId'],
					'ruleVersion' => $e['ruleVersion'],
					'amountCents' => (int) $e['unitAmountCents'] * (int) $e['quantity'],
					'currency'    => (string) ( $e['currency'] ?? '' ),
				);
			}
		}
		return array(
			'charged'  => FeeAdapter::plan( $charge, $lines, $context ),
			'absorbed' => $absorbed,
		);
	}
}
