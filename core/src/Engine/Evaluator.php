<?php
/**
 * Rule evaluator, port of packages/engine/src/evaluate.ts.
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Engine;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never printed: the screens show their own escaped texts (T403).

/**
 * Pure function: no I/O, no clock, no dependency (01-architecture.md 4.3). Same input, same
 * output as the TypeScript engine, effect by effect and in the same order.
 *
 * Input, rules and effects are the decoded JSON of the TypeScript types (`EngineInput`,
 * `CompiledRule`, `Effect`), as associative arrays with the same camelCase keys. A field
 * that TypeScript leaves undefined is an absent key here, or null.
 *
 * Never an assumption: a missing or invalid attribute gives `missing_attribute`, an unknown
 * destination an estimate on the country of the market (`destination_unknown`), another
 * currency the policy of the rule (`currency_mismatch` when nothing is charged).
 */
final class Evaluator {

	const ISO_DATE = '/^\d{4}-\d{2}-\d{2}/';

	const KIND_ORDER = array(
		'fee'          => 0,
		'display'      => 1,
		'invoice_note' => 2,
		'warning'      => 3,
	);

	/**
	 * Applies the rules in force to the cart and returns the effects, sorted.
	 *
	 * @param array $input EngineInput.
	 * @param array $rules CompiledRule list.
	 * @return array Effect list.
	 */
	public static function evaluate( array $input, array $rules ): array {
		$day = self::dayOf( $input['date'] ?? null );
		self::checkLines( $input['lines'] );
		$effects = array();
		foreach ( $rules as $rule ) {
			if ( ! in_array( $input['channel'], $rule['channels'], true ) ) {
				continue;
			}
			if ( ! self::inWindow( $day, $rule['validFrom'], $rule['validTo'] ?? null ) ) {
				continue;
			}
			$address   = 'shop' === $rule['base'] ? ( $input['origin'] ?? null ) : ( $input['destination'] ?? null );
			$estimated = false;
			if ( 'destination' === $rule['base'] && ! $address && ! empty( $input['market'] ) ) {
				$address   = $input['market'];
				$estimated = true;
			}
			$in_jurisdiction = self::matchesJurisdiction( $rule, $address );
			// Outside the country of the marking (T241): only a rule that declares it.
			$outside    = ( ! $in_jurisdiction && 'destination' === $rule['base'] && $address && self::has( $rule, 'outOfSystem' ) )
				? self::outOfSystemBehavior( $rule['outOfSystem'], $address['country'], $input['outOfSystem'] ?? null )
				: null;
			$everywhere = ! empty( $rule['display']['everywhere'] );
			if ( ! $in_jurisdiction && null === $outside && ! $everywhere ) {
				continue;
			}
			$lines = array();
			foreach ( $input['lines'] as $l ) {
				if ( $l['quantity'] > 0 && self::isSelected( $rule, $l ) ) {
					$lines[] = $l;
				}
			}
			if ( array() === $lines ) {
				continue;
			}
			$outside_warning = null === $outside ? array() : array(
				array(
					'kind'     => 'warning',
					'code'     => 'out_of_system',
					'ruleId'   => $rule['id'],
					'behavior' => $outside,
				),
			);
			if ( ! $in_jurisdiction && 'charge' !== $outside ) {
				$shown   = $everywhere ? self::displayEffects( $rule, $lines, $input, $address, false ) : array();
				$effects = array_merge( $effects, $shown, $outside_warning );
				continue;
			}
			$out      = ! empty( $rule['fee'] ) ? self::ruleFees( $rule, $rule['fee'], $day, $input, $lines ) : array(
				'fees'     => array(),
				'warnings' => array(),
			);
			$fees     = $out['fees'];
			$warnings = array_merge( $out['warnings'], $outside_warning );
			if ( $estimated ) {
				foreach ( $fees as $i => $f ) {
					$fees[ $i ]['estimated'] = true;
				}
				$warnings[] = array(
					'kind'   => 'warning',
					'code'   => 'destination_unknown',
					'ruleId' => $rule['id'],
				);
			}
			$by_country = $estimated && isset( $rule['display']['languages']['byCountry'] );
			$shown      = self::displayEffects( $rule, $lines, $input, $address, $by_country );
			$effects    = array_merge( $effects, $fees, $shown, self::invoiceNotes( $rule, $fees, $lines ), $warnings );
		}
		return self::sortEffects( $effects );
	}

	/**
	 * Lines that the Validation refuses at checkout (T254, T258): those selected by a rule for
	 * which `evaluate` returns `out_of_system` with `block`.
	 *
	 * @param array $input EngineInput.
	 * @param array $rules CompiledRule list.
	 * @return string[] Line ids, sorted.
	 */
	public static function blockedLineIds( array $input, array $rules ): array {
		$day      = self::dayOf( $input['date'] ?? null );
		$blocking = array();
		foreach ( self::evaluate( $input, $rules ) as $e ) {
			if ( 'warning' === $e['kind'] && 'out_of_system' === $e['code'] && 'block' === ( $e['behavior'] ?? null ) ) {
				$blocking[ $e['ruleId'] ] = true;
			}
		}
		$ids = array();
		foreach ( $rules as $rule ) {
			if ( ! isset( $blocking[ $rule['id'] ] ) || ! in_array( $input['channel'], $rule['channels'], true ) || ! self::inWindow( $day, $rule['validFrom'], $rule['validTo'] ?? null ) ) {
				continue;
			}
			foreach ( $input['lines'] as $l ) {
				if ( $l['quantity'] > 0 && self::isSelected( $rule, $l ) ) {
					$ids[ $l['lineId'] ] = true;
				}
			}
		}
		$ids = array_map( 'strval', array_keys( $ids ) );
		sort( $ids, SORT_STRING );
		return $ids;
	}

	/**
	 * Rule enabled by the merchant (`settings.jurisdictions.active`): its jurisdiction, one of
	 * its sub-jurisdictions, one of its countries, or the country of a nation rule (T297).
	 *
	 * @param array    $rule   CompiledRule (jurisdiction, subJurisdictions, countries).
	 * @param string[] $active Active jurisdictions.
	 * @return bool True when enabled.
	 */
	public static function ruleEnabled( array $rule, array $active ): bool {
		$j = $rule['jurisdiction'];
		foreach ( $active as $a ) {
			$dash = strpos( $j, '-' );
			if ( $a === $j
				|| ( false !== $dash && substr( $j, 0, $dash ) === $a )
				|| in_array( $a, $rule['subJurisdictions'] ?? array(), true )
				|| in_array( $a, $rule['countries'] ?? array(), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Behaviour outside the country of the marking for a delivery country (A1-consigne-2.md
	 * 10.2): the choice of the merchant for this country; otherwise the default of the rule
	 * when it is `charge`; otherwise the default of the merchant; otherwise that of the rule.
	 * A choice the rule does not allow gives its default.
	 *
	 * @param array      $spec    Field `outOfSystem` of the rule (default, options).
	 * @param string     $country Delivery country.
	 * @param array|null $choice  Choice of the merchant (default, byCountry).
	 * @return string Behaviour: charge, do_not_charge or block.
	 */
	public static function outOfSystemBehavior( array $spec, string $country, ?array $choice ): string {
		$wanted = $choice['byCountry'][ $country ] ?? ( 'charge' === $spec['default'] ? 'charge' : ( $choice['default'] ?? $spec['default'] ) );
		return in_array( $wanted, $spec['options'], true ) ? $wanted : $spec['default'];
	}

	/**
	 * Condition true on the attributes. `inList` is checked only when the caller gives the
	 * list (`lists`): without it, the condition holds (checked in the admin).
	 *
	 * @param array      $attrs  Attributes of the line.
	 * @param array      $c      Condition.
	 * @param string     $suffix Suffix of the container slot.
	 * @param array|null $lists  External lists, name to items.
	 * @return bool True when the condition holds.
	 */
	public static function matchesCondition( array $attrs, array $c, string $suffix = '', ?array $lists = null ): bool {
		$key = $c['attribute'] . $suffix;
		if ( ! array_key_exists( $key, $attrs ) ) {
			return false;
		}
		$v     = $attrs[ $key ];
		$items = is_array( $v ) ? array_values( $v ) : array( $v );
		if ( self::has( $c, 'values' ) ) {
			$found = false;
			foreach ( $items as $x ) {
				if ( self::jsIncludes( $c['values'], $x ) ) {
					$found = true;
					break;
				}
			}
			if ( ! $found ) {
				return false;
			}
		}
		if ( self::has( $c, 'min' ) || self::has( $c, 'max' ) ) {
			if ( ! self::isNumber( $v ) ) {
				return false;
			}
			if ( self::has( $c, 'min' ) && $v < $c['min'] ) {
				return false;
			}
			if ( self::has( $c, 'max' ) && $v > $c['max'] ) {
				return false;
			}
		}
		if ( self::has( $c, 'minItems' ) && count( $items ) < $c['minItems'] ) {
			return false;
		}
		if ( self::has( $c, 'before' ) && ! ( is_string( $v ) && preg_match( self::ISO_DATE, $v ) && strcmp( substr( $v, 0, 10 ), $c['before'] ) < 0 ) ) {
			return false;
		}
		$list = self::has( $c, 'inList' ) && null !== $lists && isset( $lists[ $c['inList'] ] ) ? $lists[ $c['inList'] ] : null;
		if ( null !== $list ) {
			foreach ( $items as $x ) {
				if ( ! is_string( $x ) || ! in_array( $x, $list, true ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Compares two effects in the order of the TypeScript engine.
	 *
	 * @param array $a Effect.
	 * @param array $b Effect.
	 * @return int Negative, zero or positive.
	 */
	public static function compareEffects( array $a, array $b ): int {
		$k = self::KIND_ORDER[ $a['kind'] ] - self::KIND_ORDER[ $b['kind'] ];
		if ( 0 !== $k ) {
			return $k;
		}
		$ka = self::sortKey( $a );
		$kb = self::sortKey( $b );
		$n  = count( $ka );
		for ( $i = 0; $i < $n; $i++ ) {
			$c = self::cmp( $ka[ $i ], $kb[ $i ] );
			if ( 0 !== $c ) {
				return $c;
			}
		}
		return 0;
	}

	/**
	 * Stable sort (usort is stable only from PHP 8.0; Array.prototype.sort is stable).
	 *
	 * @param array $effects Effects.
	 * @return array Sorted effects.
	 */
	private static function sortEffects( array $effects ): array {
		$indexed = array();
		foreach ( array_values( $effects ) as $i => $e ) {
			$indexed[] = array( $i, $e );
		}
		usort(
			$indexed,
			static function ( array $x, array $y ): int {
				$c = self::compareEffects( $x[1], $y[1] );
				return 0 !== $c ? $c : $x[0] - $y[0];
			}
		);
		return array_map(
			static function ( array $x ): array {
				return $x[1];
			},
			$indexed
		);
	}

	/**
	 * Sort key of an effect.
	 *
	 * @param array $e Effect.
	 * @return array Key parts.
	 */
	private static function sortKey( array $e ): array {
		switch ( $e['kind'] ) {
			case 'fee':
				return array( $e['ruleId'], $e['lineId'], $e['unitAmountCents'] );
			case 'display':
				return array( $e['ruleId'], $e['variantId'], $e['placement'] );
			case 'invoice_note':
				return array( $e['ruleId'], $e['lineId'] );
			default:
				return array( $e['ruleId'], $e['lineId'] ?? null, $e['code'], $e['attribute'] ?? ( $e['condition'] ?? null ) );
		}
	}

	/**
	 * Compares two key parts like the TypeScript engine (null first).
	 *
	 * @param mixed $a Part.
	 * @param mixed $b Part.
	 * @return int Negative, zero or positive.
	 */
	private static function cmp( $a, $b ): int {
		if ( self::jsEquals( $a, $b ) ) {
			return 0;
		}
		if ( null === $a ) {
			return -1;
		}
		if ( null === $b ) {
			return 1;
		}
		if ( self::isNumber( $a ) && self::isNumber( $b ) ) {
			return $a < $b ? -1 : 1;
		}
		return strcmp( (string) $a, (string) $b ) < 0 ? -1 : 1;
	}

	/**
	 * Day of an ISO date or date-time.
	 *
	 * @param mixed $date Date given by the caller.
	 * @return string Day, YYYY-MM-DD.
	 * @throws EngineError When not an ISO date.
	 */
	private static function dayOf( $date ): string {
		if ( ! is_string( $date ) || ! preg_match( self::ISO_DATE, $date ) ) {
			throw new EngineError( 'invalid_date', 'not an ISO date: ' . self::jsonText( $date ) );
		}
		return substr( $date, 0, 10 );
	}

	/**
	 * Day inside inclusive bounds; a missing bound is open.
	 *
	 * @param string      $day  Day.
	 * @param string|null $from First day.
	 * @param string|null $to   Last day.
	 * @return bool True inside.
	 */
	private static function inWindow( string $day, $from, $to ): bool {
		if ( null !== $from && strcmp( $day, $from ) < 0 ) {
			return false;
		}
		if ( null !== $to && strcmp( $day, $to ) > 0 ) {
			return false;
		}
		return true;
	}

	/**
	 * Address inside the jurisdiction of the rule.
	 *
	 * @param array      $rule    CompiledRule.
	 * @param array|null $address Address (country, province).
	 * @return bool True inside.
	 */
	private static function matchesJurisdiction( array $rule, $address ): bool {
		if ( ! $address ) {
			return false;
		}
		$country  = $address['country'];
		$province = $address['province'] ?? '';
		$code     = '' !== $province ? "$country-$province" : $country;
		if ( false !== strpos( $rule['jurisdiction'], '-' ) ) {
			return $code === $rule['jurisdiction'];
		}
		if ( self::has( $rule, 'countries' ) ) {
			return in_array( $country, $rule['countries'], true );
		}
		if ( $country !== $rule['jurisdiction'] ) {
			return false;
		}
		if ( self::has( $rule, 'subJurisdictions' ) ) {
			return in_array( $code, $rule['subJurisdictions'], true ) || ( '' === $province && 'apply' === ( $rule['unknownSubdivision'] ?? null ) );
		}
		return true;
	}

	/**
	 * True when the attribute read by the condition is absent or of an unusable type.
	 *
	 * @param array  $attrs  Attributes of the line.
	 * @param array  $c      Condition.
	 * @param string $suffix Suffix of the container slot.
	 * @return bool True when missing.
	 */
	private static function isMissing( array $attrs, array $c, string $suffix ): bool {
		$key = $c['attribute'] . $suffix;
		if ( ! array_key_exists( $key, $attrs ) ) {
			return true;
		}
		return ( self::has( $c, 'min' ) || self::has( $c, 'max' ) ) && ! self::isNumber( $attrs[ $key ] );
	}

	/**
	 * Line selected by the rule (all, any, exclude).
	 *
	 * @param array $rule CompiledRule.
	 * @param array $line EngineLine.
	 * @return bool True when selected.
	 */
	private static function isSelected( array $rule, array $line ): bool {
		$s = $rule['selection'];
		$a = self::attributes( $line );
		foreach ( $s['exclude'] ?? array() as $c ) {
			if ( self::matchesCondition( $a, $c ) ) {
				return false;
			}
		}
		if ( self::has( $s, 'all' ) ) {
			foreach ( $s['all'] as $c ) {
				if ( ! self::matchesCondition( $a, $c ) ) {
					return false;
				}
			}
		}
		if ( ! empty( $s['any'] ) ) {
			foreach ( $s['any'] as $c ) {
				if ( self::matchesCondition( $a, $c ) ) {
					return true;
				}
			}
			return false;
		}
		return true;
	}

	/**
	 * First entry of the schedule that matches (date window, condition on the slot).
	 *
	 * @param array  $fee    FeeSpec.
	 * @param string $day    Day.
	 * @param array  $attrs  Attributes of the line.
	 * @param string $suffix Suffix of the container slot.
	 * @return array|null Schedule entry.
	 */
	private static function scheduleEntry( array $fee, string $day, array $attrs, string $suffix ): ?array {
		foreach ( $fee['schedule'] as $e ) {
			if ( self::inWindow( $day, $e['from'] ?? null, $e['to'] ?? null ) && ( ! self::has( $e, 'when' ) || self::matchesCondition( $attrs, $e['when'], $suffix ) ) ) {
				return $e;
			}
		}
		return null;
	}

	/**
	 * Containers per unit sold: positive integer, 1 when the attribute is absent; null if invalid.
	 *
	 * @param array  $rule   CompiledRule.
	 * @param array  $line   EngineLine.
	 * @param string $suffix Suffix of the container slot.
	 * @return int|null Containers per unit.
	 */
	private static function multiplierOf( array $rule, array $line, string $suffix ): ?int {
		if ( empty( $rule['multiplier'] ) ) {
			return 1;
		}
		$attrs = self::attributes( $line );
		$key   = $rule['multiplier'] . $suffix;
		if ( ! array_key_exists( $key, $attrs ) ) {
			return 1;
		}
		$v = $attrs[ $key ];
		if ( ! self::isInteger( $v ) || $v < 1 ) {
			return null;
		}
		return (int) $v;
	}

	/**
	 * Fee effect of a rule.
	 *
	 * @param array       $rule              CompiledRule.
	 * @param array       $fee               FeeSpec.
	 * @param string|null $line_id           Line, null for an order fee.
	 * @param int         $quantity          Quantity.
	 * @param int         $unit_amount_cents Unit amount.
	 * @return array FeeEffect.
	 */
	private static function feeEffect( array $rule, array $fee, $line_id, int $quantity, int $unit_amount_cents ): array {
		return array(
			'kind'            => 'fee',
			'ruleId'          => $rule['id'],
			'ruleVersion'     => $rule['version'],
			'lineId'          => $line_id,
			'quantity'        => $quantity,
			'unitAmountCents' => $unit_amount_cents,
			'currency'        => $fee['currency'],
			'taxMode'         => $fee['taxMode'],
			'label'           => $fee['label'],
			'exportField'     => $rule['export']['field'] ?? '',
			'estimated'       => false,
		);
	}

	/**
	 * Per-unit fees of a rule, merged per line and unit amount.
	 *
	 * @param array  $rule  CompiledRule.
	 * @param array  $fee   FeeSpec.
	 * @param string $day   Day.
	 * @param array  $lines Selected lines.
	 * @return array Array( 'fees' => FeeEffect[], 'warnings' => WarningEffect[] ).
	 */
	private static function unitFees( array $rule, array $fee, string $day, array $lines ): array {
		$rounding   = Money::parseRounding( $fee['rounding'] );
		$out        = array();
		$warnings   = array();
		$when_conds = array();
		foreach ( $fee['schedule'] as $e ) {
			if ( self::has( $e, 'when' ) ) {
				$when_conds[] = $e['when'];
			}
		}
		foreach ( $lines as $line ) {
			$attrs = self::attributes( $line );
			foreach ( $rule['slots'] ?? array( '' ) as $suffix ) {
				$entry = self::scheduleEntry( $fee, $day, $attrs, $suffix );
				if ( null === $entry ) {
					$missing     = array();
					$slot_unused = '' !== $suffix;
					foreach ( $when_conds as $c ) {
						if ( self::isMissing( $attrs, $c, $suffix ) ) {
							$missing[ $c['attribute'] . $suffix ] = true;
						}
						if ( array_key_exists( $c['attribute'] . $suffix, $attrs ) ) {
							$slot_unused = false;
						}
					}
					$missing = array_map( 'strval', array_keys( $missing ) );
					sort( $missing, SORT_STRING );
					if ( array() !== $missing && ! $slot_unused ) {
						$warnings[] = array(
							'kind'      => 'warning',
							'code'      => 'missing_attribute',
							'ruleId'    => $rule['id'],
							'lineId'    => $line['lineId'],
							'attribute' => $missing[0],
						);
					}
					continue;
				}
				$per_unit = self::multiplierOf( $rule, $line, $suffix );
				if ( null === $per_unit ) {
					$warnings[] = array(
						'kind'      => 'warning',
						'code'      => 'missing_attribute',
						'ruleId'    => $rule['id'],
						'lineId'    => $line['lineId'],
						'attribute' => ( $rule['multiplier'] ?? '' ) . $suffix,
					);
					continue;
				}
				$quantity = Money::multiplyMinor( $line['quantity'], $per_unit );
				if ( 0 === $quantity ) {
					continue;
				}
				$unit = Money::toMinor( $entry['amount'], $rounding );
				$key  = $line['lineId'] . "\0" . $unit;
				if ( isset( $out[ $key ] ) ) {
					$out[ $key ]['quantity'] = Money::sumMinor( array( $out[ $key ]['quantity'], $quantity ) );
				} else {
					$out[ $key ] = self::feeEffect( $rule, $fee, $line['lineId'], $quantity, $unit );
				}
			}
		}
		return array(
			'fees'     => array_values( $out ),
			'warnings' => $warnings,
		);
	}

	/**
	 * Per-order fee of a rule, after the order threshold.
	 *
	 * @param array         $rule          CompiledRule.
	 * @param array         $fee           FeeSpec.
	 * @param string        $day           Day.
	 * @param array         $input         EngineInput.
	 * @param array         $lines         Selected lines.
	 * @param callable|null $to_presentment Conversion to the presentment currency.
	 * @return array FeeEffect list.
	 */
	private static function orderFee( array $rule, array $fee, string $day, array $input, array $lines, ?callable $to_presentment ): array {
		if ( array() === $lines ) {
			return array();
		}
		$rounding  = Money::parseRounding( $fee['rounding'] );
		$threshold = $fee['orderThreshold'] ?? null;
		if ( $threshold ) {
			$parts = array();
			foreach ( $lines as $l ) {
				$parts[] = Money::multiplyMinor( $l['unitPriceCents'], $l['quantity'] );
			}
			if ( ! empty( $threshold['includeShipping'] ) && isset( $input['shippingCents'] ) ) {
				$parts[] = $input['shippingCents'];
			}
			$base = Money::sumMinor( $parts );
			// Line prices are in the presentment currency: the threshold is converted to it.
			$rule_min = Money::toMinor( $threshold['amount'], $rounding );
			if ( $fee['currency'] === $input['presentmentCurrency'] ) {
				$min = $rule_min;
			} elseif ( null !== $to_presentment ) {
				$min = $to_presentment( $rule_min );
			} else {
				return array();
			}
			if ( '>=' === $threshold['comparison'] ? $base < $min : $base <= $min ) {
				return array();
			}
		}
		foreach ( $fee['schedule'] as $e ) {
			if ( self::inWindow( $day, $e['from'] ?? null, $e['to'] ?? null ) && ! self::has( $e, 'when' ) ) {
				return array( self::feeEffect( $rule, $fee, null, 1, Money::toMinor( $e['amount'], $rounding ) ) );
			}
		}
		return array();
	}

	/**
	 * Value of the declared type of the product datum.
	 *
	 * @param array $p ProductDatum.
	 * @param mixed $v Value.
	 * @return bool True when valid.
	 */
	private static function datumOk( array $p, $v ): bool {
		$values = $p['values'] ?? null;
		switch ( $p['type'] ) {
			case 'number':
				return self::isNumber( $v );
			case 'boolean':
				return is_bool( $v );
			case 'list':
				if ( ! is_array( $v ) ) {
					return false;
				}
				foreach ( $v as $x ) {
					if ( ! is_string( $x ) || ( null !== $values && ! in_array( $x, $values, true ) ) ) {
						return false;
					}
				}
				return true;
			case 'date':
				return is_string( $v ) && (bool) preg_match( self::ISO_DATE, $v );
			case 'choice':
				return is_string( $v ) && ( null === $values || in_array( $v, $values, true ) );
			default:
				return is_string( $v ) && '' !== $v;
		}
	}

	/**
	 * Warning `invalid_data` of a line.
	 *
	 * @param array  $rule     CompiledRule.
	 * @param array  $line     EngineLine.
	 * @param string $severity Refuse or warn.
	 * @param array  $what     Array( 'attribute' => ... ) or array( 'condition' => ... ).
	 * @return array WarningEffect.
	 */
	private static function invalid( array $rule, array $line, string $severity, array $what ): array {
		return array_merge(
			array(
				'kind'     => 'warning',
				'code'     => 'invalid_data',
				'ruleId'   => $rule['id'],
				'lineId'   => $line['lineId'],
				'severity' => $severity,
			),
			$what
		);
	}

	/**
	 * Product data of a line (value, otherwise declared default), then guards. Refused:
	 * required datum missing, of the wrong type, or `refuse` guard violated.
	 *
	 * @param array      $rule  CompiledRule.
	 * @param array      $line  EngineLine.
	 * @param array|null $lists External lists.
	 * @return array Array( 'data' => array, 'warnings' => array, 'refused' => bool ).
	 */
	private static function lineData( array $rule, array $line, ?array $lists ): array {
		$attrs    = self::attributes( $line );
		$data     = array();
		$warnings = array();
		$refused  = false;
		foreach ( $rule['productData'] ?? array() as $p ) {
			$v = $attrs[ $p['attribute'] ] ?? ( $p['default'] ?? null );
			if ( null === $v ) {
				if ( ! empty( $p['required'] ) ) {
					$warnings[] = array(
						'kind'      => 'warning',
						'code'      => 'missing_attribute',
						'ruleId'    => $rule['id'],
						'lineId'    => $line['lineId'],
						'attribute' => $p['attribute'],
					);
					$refused    = true;
				}
			} elseif ( ! self::datumOk( $p, $v ) ) {
				$warnings[] = self::invalid( $rule, $line, 'refuse', array( 'attribute' => $p['attribute'] ) );
				$refused    = true;
			} else {
				$data[ $p['attribute'] ] = $v;
			}
		}
		if ( $refused ) {
			return array(
				'data'     => $data,
				'warnings' => $warnings,
				'refused'  => true,
			);
		}
		$all   = array_replace( $attrs, $data );
		$holds = static function ( array $c ) use ( $all, $lists ): bool {
			return self::matchesCondition( $all, $c, '', $lists );
		};
		foreach ( $rule['conditions'] ?? array() as $c ) {
			if ( self::has( $c, 'when' ) && ! self::every( $c['when'], $holds ) ) {
				continue;
			}
			if ( ( self::has( $c, 'unless' ) && self::some( $c['unless'], $holds ) ) || self::every( $c['then'], $holds ) ) {
				continue;
			}
			$warnings[] = self::invalid( $rule, $line, $c['severity'], array( 'condition' => $c['id'] ) );
			if ( 'refuse' === $c['severity'] ) {
				$refused = true;
			}
		}
		return array(
			'data'     => $data,
			'warnings' => $warnings,
			'refused'  => $refused,
		);
	}

	/**
	 * Languages of a display: fixed, or by delivery country, or the fallback.
	 *
	 * @param array|null $spec    LanguageSpec.
	 * @param array|null $address Address.
	 * @return array|null Array( 'languages' => string[], 'choice' => 'all'|'one' ).
	 */
	private static function languagesFor( ?array $spec, $address ): ?array {
		if ( null === $spec ) {
			return null;
		}
		if ( self::has( $spec, 'fixed' ) ) {
			return array(
				'languages' => $spec['fixed'],
				'choice'    => 'all',
			);
		}
		if ( $address && isset( $spec['byCountry'][ $address['country'] ] ) ) {
			return $spec['byCountry'][ $address['country'] ];
		}
		return self::has( $spec, 'fallback' ) ? array(
			'languages' => $spec['fallback'],
			'choice'    => 'all',
		) : null;
	}

	/**
	 * Display effects of a rule, one per variant and placement.
	 *
	 * @param array      $rule      CompiledRule.
	 * @param array      $lines     Selected lines.
	 * @param array      $input     EngineInput.
	 * @param array|null $address   Address of the rule.
	 * @param bool       $estimated Languages chosen on an estimated country.
	 * @return array Effect list.
	 */
	private static function displayEffects( array $rule, array $lines, array $input, $address, bool $estimated ): array {
		if ( ! self::has( $rule, 'display' ) ) {
			return array();
		}
		$d         = $rule['display'];
		$with_data = self::has( $rule, 'productData' ) || self::has( $rule, 'conditions' ) || self::has( $d, 'variants' );
		$langs     = self::languagesFor( $d['languages'] ?? null, $address );
		$seen      = array();
		$out       = array();
		foreach ( $lines as $line ) {
			if ( isset( $seen[ $line['variantId'] ] ) ) {
				continue;
			}
			$seen[ $line['variantId'] ] = true;
			$text_ref                   = $d['textRef'];
			$data                       = null;
			if ( $with_data ) {
				$r   = self::lineData( $rule, $line, $input['lists'] ?? null );
				$out = array_merge( $out, $r['warnings'] );
				if ( $r['refused'] ) {
					continue;
				}
				$data = $r['data'];
				if ( self::has( $d, 'variants' ) ) {
					$key = (string) preg_replace_callback(
						'/\{([a-z0-9_]+)\}/',
						static function ( array $m ) use ( $data ): string {
							return isset( $data[ $m[1] ] ) ? Render::jsString( $data[ $m[1] ] ) : '';
						},
						$d['variants']['key']
					);
					if ( ! in_array( $key, $d['variants']['keys'], true ) ) {
						$out[] = self::invalid( $rule, $line, 'refuse', array( 'condition' => 'variant' ) );
						continue;
					}
					$text_ref = $d['textRef'] . '.' . $key;
				}
			}
			foreach ( $d['placements'] as $placement ) {
				$e = array(
					'kind'      => 'display',
					'ruleId'    => $rule['id'],
					'variantId' => $line['variantId'],
					'placement' => $placement,
					'textRef'   => $text_ref,
				);
				if ( array_key_exists( 'logo', $d ) ) {
					$e['logo'] = $d['logo'];
				}
				if ( null !== $data ) {
					$e['data'] = $data;
				}
				if ( null !== $langs ) {
					$e['languages']      = $langs['languages'];
					$e['languageChoice'] = $langs['choice'];
				}
				if ( $estimated ) {
					$e['estimated'] = true;
				}
				$out[] = $e;
			}
		}
		return $out;
	}

	/**
	 * Invoice notes of a rule: one per charged line, or per selected line without a fee.
	 *
	 * @param array $rule  CompiledRule.
	 * @param array $fees  Fee effects of the rule.
	 * @param array $lines Selected lines.
	 * @return array InvoiceNoteEffect list.
	 */
	private static function invoiceNotes( array $rule, array $fees, array $lines ): array {
		if ( ! self::has( $rule, 'invoice' ) ) {
			return array();
		}
		$ids = array();
		if ( ! empty( $rule['fee'] ) ) {
			foreach ( $fees as $f ) {
				if ( ! in_array( $f['lineId'], $ids, true ) ) {
					$ids[] = $f['lineId'];
				}
			}
		} else {
			foreach ( $lines as $l ) {
				$ids[] = $l['lineId'];
			}
		}
		$out = array();
		foreach ( $ids as $line_id ) {
			$out[] = array(
				'kind'    => 'invoice_note',
				'ruleId'  => $rule['id'],
				'lineId'  => $line_id,
				'textRef' => $rule['invoice']['textRef'],
			);
		}
		return $out;
	}

	/**
	 * Quantities are non-negative safe integers.
	 *
	 * @param array $lines EngineLine list.
	 * @throws EngineError Otherwise.
	 */
	private static function checkLines( array $lines ): void {
		foreach ( $lines as $l ) {
			$q = $l['quantity'] ?? null;
			if ( ! self::isInteger( $q ) || $q < 0 || $q > Money::MAX_SAFE ) {
				throw new EngineError( 'invalid_quantity', 'line ' . ( $l['lineId'] ?? '' ) . ': quantity must be a non-negative integer' );
			}
		}
	}

	/**
	 * Conversion allowed by the policy of the rule, or null when nothing can be charged.
	 *
	 * @param array $fee   FeeSpec.
	 * @param array $input EngineInput.
	 * @return array|null Array( 'rate' => string, 'toPresentment' => callable ).
	 */
	private static function conversionFor( array $fee, array $input ): ?array {
		$rate = $input['currencyRates'][ $fee['currency'] ] ?? null;
		if ( 'convert_round_up' !== ( $fee['currencyPolicy'] ?? 'ignore' ) || null === $rate ) {
			return null;
		}
		$from = array( 'digits' => Money::parseRounding( $fee['rounding'] )['digits'] );
		$to   = array(
			'mode'   => 'up',
			'digits' => $input['presentmentDigits'] ?? 2,
		);
		return array(
			'rate'          => $rate,
			'toPresentment' => static function ( int $minor ) use ( $rate, $from, $to ): int {
				return Money::convertMinor( $minor, $rate, $from, $to );
			},
		);
	}

	/**
	 * Converts a fee with one rounding up on its total, never per container (A1-consigne-2
	 * 10.6): quantity 1, converted amount, original detail in `conversion`.
	 *
	 * @param array  $f        FeeEffect.
	 * @param array  $c        Conversion.
	 * @param string $currency Presentment currency.
	 * @return array FeeEffect.
	 */
	private static function convertFee( array $f, array $c, string $currency ): array {
		return array_replace(
			$f,
			array(
				'quantity'        => 1,
				'unitAmountCents' => $c['toPresentment']( Money::multiplyMinor( $f['unitAmountCents'], $f['quantity'] ) ),
				'currency'        => $currency,
				'conversion'      => array(
					'fromCurrency'        => $f['currency'],
					'fromQuantity'        => $f['quantity'],
					'fromUnitAmountCents' => $f['unitAmountCents'],
					'rate'                => $c['rate'],
				),
			)
		);
	}

	/**
	 * VAT rate of the fee in a net-price catalogue, or null when missing.
	 *
	 * @param array      $fee   FeeSpec.
	 * @param array      $input EngineInput.
	 * @param array|null $line  Line of the fee.
	 * @return string|null Rate in percent.
	 */
	private static function feeTaxRate( array $fee, array $input, ?array $line ): ?string {
		if ( 'exempt' === $fee['taxMode'] ) {
			return '0';
		}
		if ( 'taxable' === $fee['taxMode'] ) {
			if ( isset( $input['standardTaxRatePercent'] ) ) {
				return $input['standardTaxRatePercent'];
			}
			$day = self::dayOf( $input['date'] );
			foreach ( $fee['vatRates'] ?? array() as $v ) {
				if ( self::inWindow( $day, $v['from'], $v['to'] ?? null ) ) {
					return $v['standard'];
				}
			}
			return null;
		}
		return $line['taxRatePercent'] ?? null;
	}

	/**
	 * Net-price catalogue and gross legal amount (A1-consigne-2 10.5): each fee goes to the
	 * net amount of its total, so that the VAT added on the line gives back the legal amount.
	 *
	 * @param array $rule  CompiledRule.
	 * @param array $fee   FeeSpec.
	 * @param array $input EngineInput.
	 * @param array $out   Array( 'fees', 'warnings' ).
	 * @return array Array( 'fees', 'warnings' ).
	 */
	private static function netOfTaxFees( array $rule, array $fee, array $input, array $out ): array {
		if ( false !== ( $input['pricesIncludeTax'] ?? null ) || true !== ( $fee['amountIncludesTax'] ?? null ) ) {
			return $out;
		}
		$by_id = array();
		foreach ( $input['lines'] as $l ) {
			$by_id[ $l['lineId'] ] = $l;
		}
		$fees     = array();
		$warnings = $out['warnings'];
		foreach ( $out['fees'] as $f ) {
			$line = null === $f['lineId'] ? null : ( $by_id[ $f['lineId'] ] ?? null );
			$rate = self::feeTaxRate( $fee, $input, $line );
			if ( null === $rate ) {
				$w = array(
					'kind'      => 'warning',
					'code'      => 'missing_attribute',
					'ruleId'    => $rule['id'],
					'attribute' => 'taxable' === $fee['taxMode'] ? 'standardTaxRatePercent' : 'taxRatePercent',
				);
				if ( null !== $f['lineId'] ) {
					$w['lineId'] = $f['lineId'];
				}
				$warnings[] = $w;
				continue;
			}
			$gross  = Money::multiplyMinor( $f['unitAmountCents'], $f['quantity'] );
			$split  = Money::netFromGross( $gross, $rate );
			$fees[] = array_replace(
				$f,
				array(
					'quantity'        => 1,
					'unitAmountCents' => $split['net'],
					'netOfTax'        => array(
						'grossCents'          => $gross,
						'taxCents'            => $split['tax'],
						'ratePercent'         => $rate,
						'fromQuantity'        => $f['quantity'],
						'fromUnitAmountCents' => $f['unitAmountCents'],
					),
				)
			);
		}
		return array(
			'fees'     => $fees,
			'warnings' => $warnings,
		);
	}

	/**
	 * Fees of a rule in the presentment currency, or the currency mismatch warning.
	 *
	 * @param array  $rule  CompiledRule.
	 * @param array  $fee   FeeSpec.
	 * @param string $day   Day.
	 * @param array  $input EngineInput.
	 * @param array  $lines Selected lines.
	 * @return array Array( 'fees', 'warnings' ).
	 */
	private static function ruleFees( array $rule, array $fee, string $day, array $input, array $lines ): array {
		$same_currency = $fee['currency'] === $input['presentmentCurrency'];
		$conversion    = $same_currency ? null : self::conversionFor( $fee, $input );
		$raw           = 'unit' === $fee['per']
			? self::unitFees( $rule, $fee, $day, $lines )
			: array(
				'fees'     => self::orderFee( $rule, $fee, $day, $input, $lines, null === $conversion ? null : $conversion['toPresentment'] ),
				'warnings' => array(),
			);
		if ( $same_currency ) {
			return self::netOfTaxFees( $rule, $fee, $input, $raw );
		}
		$policy = $fee['currencyPolicy'] ?? 'ignore';
		if ( null !== $conversion ) {
			$converted = array();
			foreach ( $raw['fees'] as $f ) {
				$converted[] = self::convertFee( $f, $conversion, $input['presentmentCurrency'] );
			}
			return self::netOfTaxFees(
				$rule,
				$fee,
				$input,
				array(
					'fees'     => $converted,
					'warnings' => $raw['warnings'],
				)
			);
		}
		$mismatch     = array(
			'kind'   => 'warning',
			'code'   => 'currency_mismatch',
			'ruleId' => $rule['id'],
			'policy' => $policy,
		);
		$would_charge = 'order' === $fee['per'] ? array() !== $lines : array() !== $raw['fees'];
		return array(
			'fees'     => array(),
			'warnings' => $would_charge ? array_merge( $raw['warnings'], array( $mismatch ) ) : $raw['warnings'],
		);
	}

	/**
	 * Attributes of a line (a JSON object `{}` decodes to an empty array).
	 *
	 * @param array $line EngineLine.
	 * @return array Attributes.
	 */
	private static function attributes( array $line ): array {
		return isset( $line['attributes'] ) && is_array( $line['attributes'] ) ? $line['attributes'] : array();
	}

	/**
	 * Key present with a value other than null (`x !== undefined` of TypeScript).
	 *
	 * @param array  $a   Array.
	 * @param string $key Key.
	 * @return bool True when set.
	 */
	private static function has( array $a, string $key ): bool {
		return array_key_exists( $key, $a ) && null !== $a[ $key ];
	}

	/**
	 * Number of JavaScript (not a boolean).
	 *
	 * @param mixed $v Value.
	 * @return bool True for int or float.
	 */
	private static function isNumber( $v ): bool {
		return is_int( $v ) || is_float( $v );
	}

	/**
	 * Number.isInteger of JavaScript.
	 *
	 * @param mixed $v Value.
	 * @return bool True for an integer, or a float without fraction.
	 */
	private static function isInteger( $v ): bool {
		return is_int( $v ) || ( is_float( $v ) && is_finite( $v ) && floor( $v ) === $v );
	}

	/**
	 * Strict equality of JavaScript (1 === 1.0, "1" !== 1).
	 *
	 * @param mixed $a Value.
	 * @param mixed $b Value.
	 * @return bool True when equal.
	 */
	private static function jsEquals( $a, $b ): bool {
		if ( self::isNumber( $a ) && self::isNumber( $b ) ) {
			return $a == $b; // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- 1 === 1.0 in JavaScript.
		}
		return $a === $b;
	}

	/**
	 * Array.prototype.includes of JavaScript.
	 *
	 * @param array $haystack List.
	 * @param mixed $x        Value.
	 * @return bool True when found.
	 */
	private static function jsIncludes( array $haystack, $x ): bool {
		foreach ( $haystack as $y ) {
			if ( self::jsEquals( $x, $y ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Every condition holds (true on an empty list).
	 *
	 * @param array    $conds Conditions.
	 * @param callable $holds Test.
	 * @return bool True when all hold.
	 */
	private static function every( array $conds, callable $holds ): bool {
		foreach ( $conds as $c ) {
			if ( ! $holds( $c ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * One condition at least holds.
	 *
	 * @param array    $conds Conditions.
	 * @param callable $holds Test.
	 * @return bool True when one holds.
	 */
	private static function some( array $conds, callable $holds ): bool {
		foreach ( $conds as $c ) {
			if ( $holds( $c ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * JSON text of a value for an error message, without WordPress.
	 *
	 * @param mixed $value Any value.
	 * @return string JSON text.
	 */
	private static function jsonText( $value ): string {
		$json = json_encode( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- the core runs without WordPress in PHPUnit.
		return false === $json ? gettype( $value ) : $json;
	}
}
