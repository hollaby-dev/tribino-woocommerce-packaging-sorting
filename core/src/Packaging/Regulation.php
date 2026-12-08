<?php
/**
 * "Where the rules stand" of the packaging plugin (T223).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Packaging;

/**
 * Pure port of apps/admin/src/routes/emballage/regulation-data.ts (T212), read from the rule bundle
 * of the plugin: one item per rule, its status and date. A `planned` rule with a trigger (an EU
 * implementing act not yet adopted) has NO date: the screen says "Date not yet set by the EU" and
 * shows the legal floor as the earliest possible date, never as the date (marketing
 * docs/marketing/B1-emballage.md 2.4). Months and article are read from the text of the
 * calculation (`+ 24 mois`, `art. 12(1)`), as apps/admin/scripts/build.ts does. No date, URL or
 * duration in this code.
 */
final class Regulation {

	/**
	 * Months after the act and article read from the calculation of a trigger.
	 *
	 * @param array $trigger `meta.trigger` of a rule.
	 * @return array Array( 'url', 'months', 'article' ), nulls when absent.
	 */
	public static function trigger( array $trigger ): array {
		$calc = (string) ( $trigger['calculation'] ?? '' );
		return array(
			'url'     => is_string( $trigger['url'] ?? null ) ? $trigger['url'] : null,
			'months'  => 1 === preg_match( '/\+\s*(\d{1,3})\s*mois/', $calc, $m ) ? (int) $m[1] : null,
			'article' => 1 === preg_match( '/art\.\s*(\d+(?:\(\d+\))*)/', $calc, $a ) ? $a[1] : null,
		);
	}

	/**
	 * One item per rule (rules `to_verify` left out: nothing claimed without a checked source):
	 * `pending_act` (floor, months, article, url), `starts` (date), `since` (date, until),
	 * `ended` (date). EU first, then the countries; in each, the nearest date first.
	 *
	 * @param array  $rules Rules of the bundle.
	 * @param string $today Day.
	 * @return array Items: array( 'kind', 'rule', ... ).
	 */
	public static function items( array $rules, string $today ): array {
		$by_id = array();
		foreach ( $rules as $r ) {
			if ( 'to_verify' !== ( $r['meta']['status'] ?? '' ) ) {
				$by_id[ $r['id'] ][] = $r;
			}
		}
		$items = array();
		foreach ( $by_id as $versions ) {
			$r       = self::current( $versions, $today );
			$from    = (string) $r['validFrom'];
			$to      = isset( $r['validTo'] ) && is_string( $r['validTo'] ) ? $r['validTo'] : null;
			$trigger = $r['meta']['trigger'] ?? null;
			if ( 'planned' === ( $r['meta']['status'] ?? '' ) && is_array( $trigger ) ) {
				$items[] = array(
					'kind'  => 'pending_act',
					'rule'  => $r,
					'floor' => $from,
				) + self::trigger( $trigger );
			} elseif ( $from > $today ) {
				$items[] = array(
					'kind' => 'starts',
					'rule' => $r,
					'date' => $from,
				);
			} elseif ( null !== $to && $to < $today ) {
				$items[] = array(
					'kind' => 'ended',
					'rule' => $r,
					'date' => $to,
				);
			} else {
				$items[] = array(
					'kind'  => 'since',
					'rule'  => $r,
					'date'  => $from,
					'until' => $to,
				);
			}
		}
		usort(
			$items,
			static function ( array $a, array $b ): int {
				$ja = (string) $a['rule']['jurisdiction'];
				$jb = (string) $b['rule']['jurisdiction'];
				$da = 'pending_act' === $a['kind'] ? $a['floor'] : $a['date'];
				$db = 'pending_act' === $b['kind'] ? $b['floor'] : $b['date'];
				return array( 'EU' === $ja ? 0 : 1, $ja, $da, $a['rule']['id'] ) <=> array( 'EU' === $jb ? 0 : 1, $jb, $db, $b['rule']['id'] );
			}
		);
		return $items;
	}

	/**
	 * Version to show: in force today, else the next one, else the latest.
	 *
	 * @param array  $versions Versions of one rule.
	 * @param string $today    Day.
	 * @return array Rule.
	 */
	private static function current( array $versions, string $today ): array {
		usort(
			$versions,
			static function ( $a, $b ): int {
				return (int) $a['version'] <=> (int) $b['version'];
			}
		);
		$now  = null;
		$next = null;
		foreach ( $versions as $v ) {
			$to = $v['validTo'] ?? null;
			if ( $v['validFrom'] <= $today && ( null === $to || $today <= $to ) ) {
				$now = $v;
			}
			if ( $v['validFrom'] > $today && ( null === $next || $v['validFrom'] < $next['validFrom'] ) ) {
				$next = $v;
			}
		}
		return $now ?? $next ?? $versions[ count( $versions ) - 1 ];
	}
}
