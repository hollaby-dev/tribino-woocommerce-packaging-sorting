<?php
/**
 * States of the US retail delivery fee plugin, read from its rules (docs/apps/A4-frais-livraison-us.md).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\DeliveryFee;

/**
 * Pure. One state per rule of the bundle (`US-CO` gives `CO`): the answers, the screens and the
 * exemptions follow the rules the plugin embeds, never a list written in the code. The amount in
 * force and the next change are read from the schedule of the rule; a day without a schedule
 * entry charges nothing (the Colorado amount is published before April 15 for July 1, and the
 * plugin never extrapolates it).
 *
 * The small retailer thresholds are not part of the rule format: the merchant declares whether he
 * owes the fee (`../regles/frais-livraison-us.md` 1.3 and 2.2). They are kept here, with their
 * source, only for the one-line help of the starting questions.
 */
final class States {

	/**
	 * Small retailer threshold of each state, as the help of the starting question says it:
	 * amount in USD of retail sales in the state the previous calendar year, whether the fee is
	 * owed above it (`over`, Colorado: exempt at 500,000 or less) or from it (`at_least`,
	 * Minnesota: exempt under 1,000,000), and its source.
	 */
	const REGISTRATION = array(
		'CO' => array(
			'amount'     => '500,000',
			'comparison' => 'over',
			'source'     => 'https://leg.colorado.gov/bills/sb23-143',
		),
		'MN' => array(
			'amount'     => '1,000,000',
			'comparison' => 'at_least',
			'source'     => 'https://www.revisor.mn.gov/statutes/cite/168E/full',
		),
	);

	/**
	 * State code of a rule (`US-CO` gives `CO`), null for a rule outside the United States.
	 *
	 * @param array $rule CompiledRule.
	 * @return string|null Two letters.
	 */
	public static function stateOf( array $rule ): ?string {
		$j = (string) ( $rule['jurisdiction'] ?? '' );
		return 1 === preg_match( '/^US-([A-Z]{2})$/', $j, $m ) ? $m[1] : null;
	}

	/**
	 * Rule of each state, in the order of the bundle; the first rule of a state wins.
	 *
	 * @param array $rules CompiledRule list.
	 * @return array State => CompiledRule.
	 */
	public static function rulesByState( array $rules ): array {
		$out = array();
		foreach ( $rules as $rule ) {
			$state = is_array( $rule ) ? self::stateOf( $rule ) : null;
			if ( null !== $state && ! isset( $out[ $state ] ) && ! empty( $rule['fee'] ) ) {
				$out[ $state ] = $rule;
			}
		}
		return $out;
	}

	/**
	 * Schedule entry in force on a day, null when none (not yet published, or before the start).
	 *
	 * @param array  $rule CompiledRule.
	 * @param string $day  YYYY-MM-DD.
	 * @return array|null Array( 'amount' => '0.31', 'from' => ?string, 'to' => ?string ).
	 */
	public static function amountOn( array $rule, string $day ): ?array {
		if ( ! self::ruleInForce( $rule, $day ) ) {
			return null;
		}
		foreach ( (array) ( $rule['fee']['schedule'] ?? array() ) as $e ) {
			if ( isset( $e['when'] ) ) {
				continue;
			}
			$from = $e['from'] ?? null;
			$to   = $e['to'] ?? null;
			if ( ( null === $from || $from <= $day ) && ( null === $to || $day <= $to ) ) {
				return array(
					'amount' => (string) $e['amount'],
					'from'   => $from,
					'to'     => $to,
				);
			}
		}
		return null;
	}

	/**
	 * Next change of the amount after a day: the day after the end of the entry in force, with the
	 * amount of that day when it is already published. Before the start of the rule: its first day.
	 *
	 * @param array  $rule CompiledRule.
	 * @param string $day  YYYY-MM-DD.
	 * @return array|null Array( 'date' => YYYY-MM-DD, 'amount' => ?string, 'ends' => bool ), null
	 *                    when no change is planned. `ends`: the fee stops that day (end of the rule).
	 */
	public static function nextChange( array $rule, string $day ): ?array {
		$from = $rule['validFrom'] ?? null;
		if ( null !== $from && $day < $from ) {
			$first = self::amountOn( $rule, $from );
			return array(
				'date'   => $from,
				'amount' => null === $first ? null : $first['amount'],
				'ends'   => false,
			);
		}
		$now  = self::amountOn( $rule, $day );
		$to   = null === $now ? null : $now['to'];
		$end  = $rule['validTo'] ?? null;
		$next = null === $to ? null : self::dayAfter( $to );
		if ( null !== $end && ( null === $next || $end < $next ) ) {
			return array(
				'date'   => self::dayAfter( $end ),
				'amount' => null,
				'ends'   => true,
			);
		}
		if ( null === $next ) {
			return null;
		}
		$then = self::amountOn( $rule, $next );
		return array(
			'date'   => $next,
			'amount' => null === $then ? null : $then['amount'],
			'ends'   => false,
		);
	}

	/**
	 * Order threshold of a rule (Minnesota: 100.00 USD, shipping included), null without.
	 *
	 * @param array $rule CompiledRule.
	 * @return array|null Array( 'amount' => '100.00', 'includeShipping' => bool ).
	 */
	public static function threshold( array $rule ): ?array {
		$t = $rule['fee']['orderThreshold'] ?? null;
		if ( ! is_array( $t ) || ! isset( $t['amount'] ) ) {
			return null;
		}
		return array(
			'amount'          => (string) $t['amount'],
			'includeShipping' => ! empty( $t['includeShipping'] ),
		);
	}

	/**
	 * Whether the rule is in force on a day.
	 *
	 * @param array  $rule CompiledRule.
	 * @param string $day  YYYY-MM-DD.
	 * @return bool
	 */
	private static function ruleInForce( array $rule, string $day ): bool {
		$from = $rule['validFrom'] ?? null;
		$to   = $rule['validTo'] ?? null;
		return ( null === $from || $from <= $day ) && ( null === $to || $day <= $to );
	}

	/**
	 * Day after a day.
	 *
	 * @param string $day YYYY-MM-DD.
	 * @return string YYYY-MM-DD.
	 */
	public static function dayAfter( string $day ): string {
		$d = \DateTimeImmutable::createFromFormat( '!Y-m-d', $day, new \DateTimeZone( 'UTC' ) );
		return false === $d ? $day : $d->modify( '+1 day' )->format( 'Y-m-d' );
	}
}
