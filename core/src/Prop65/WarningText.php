<?php
/**
 * Exact Prop 65 warning text of a product (27 CCR 25603), port of `warningText` of
 * packages/prop65/src/warning-text.ts (docs/03-woocommerce.md 3.13).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Prop65;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never printed: the screens show their own escaped texts (T403).

use Cfb\Emballage\Engine\Evaluator;
use Cfb\Emballage\Engine\Render;

/**
 * No wording and no legal date in this class: the product data go on a fictitious cart line
 * shipped to California, the engine picks the wording of the `us-ca-prop65-*` rules and applies
 * their checks, and the result is translated for the product screen (text, signal word to show
 * in bold, refusals and notices as codes with their values). Pure: the date and the OEHHA list
 * come from the caller. Same answers as the TypeScript generator on the shared cases
 * (tests/fixtures/prop65-warning-cases.json, written by tools/woo-prop65-cases.ts).
 */
final class WarningText {

	/**
	 * From this many chemicals on, advise to name one or two (A2-prop65.md 9, case 4).
	 */
	const MANY_CHEMICALS_ADVICE = 3;

	/**
	 * Request field => engine attribute (compiled names, keymap.ts of @cfb/rules).
	 */
	const ATTR = array(
		'effect'                => 'prop65_warning',
		'chemicals'             => 'prop65_substances',
		'cancerChemicals'       => 'prop65_cancer_substances',
		'reproductiveChemicals' => 'prop65_reproductive_substances',
		'label'                 => 'prop65_label',
		'variant'               => 'prop65_variant',
		'signalWord'            => 'prop65_signal_word',
		'manufactureDate'       => 'prop65_manufacture_date',
		'confirmedOffList'      => 'prop65_confirmed_off_list',
		'category25607'         => 'prop65_category_25607',
		'supplierText'          => 'prop65_free_text',
	);

	/**
	 * Rule checks => refusal codes. Any other `refus` check gives `rule_condition`.
	 */
	const CONDITION_REFUSALS = array(
		'substance-obligatoire'              => 'chemical_required',
		'substances-distinctes-obligatoires' => 'chemicals_per_effect_required',
		'court-ancien-transition'            => 'old_short_form_made_too_late',
		'court-ancien-mot-signal'            => 'old_short_form_signal_word',
		'variant'                            => 'wording_not_available',
	);

	const LINE_ID = 'prop65-preview';

	/**
	 * Request built from the engine attributes of a product (meta read by CartInput), the
	 * reverse of `attributes()`.
	 *
	 * @param array $attributes Engine attribute => value.
	 * @return array Request.
	 */
	public static function requestFromAttributes( array $attributes ): array {
		$req = array();
		foreach ( self::ATTR as $field => $attr ) {
			if ( array_key_exists( $attr, $attributes ) && null !== $attributes[ $attr ] ) {
				$req[ $field ] = $attributes[ $attr ];
			}
		}
		return $req;
	}

	/**
	 * Exact warning, or the reasons why there is none.
	 *
	 * @param array $req Request: `effect`, `chemicals`, `cancerChemicals`, `reproductiveChemicals`,
	 *                   `label`, `variant`, `signalWord`, `manufactureDate`, `confirmedOffList`,
	 *                   `category25607`, `supplierText` (all optional).
	 * @param array $ctx Context: `rules`, `texts` (bundle), `date` (YYYY-MM-DD), `list` (optional:
	 *                   `names`, `listedOn`).
	 * @return array `status` ok (`source`, `text`, `signalWord`, `body`, `textRef`, `ruleId`,
	 *               `ruleVersion`, `logo`, `notices`) or refused (`refusals`, `notices`); each issue
	 *               is `code`, `key`, `params`.
	 * @throws \InvalidArgumentException No prop65 rule, or a text missing from the bundle.
	 */
	public static function generate( array $req, array $ctx ): array {
		$rules = array_values(
			array_filter(
				(array) ( $ctx['rules'] ?? array() ),
				static function ( $r ) {
					return 'prop65' === ( $r['obligation'] ?? null );
				}
			)
		);
		if ( array() === $rules ) {
			throw new \InvalidArgumentException( 'warningText: no prop65 rule in the bundle' );
		}
		$list  = isset( $ctx['list'] ) && is_array( $ctx['list'] ) ? $ctx['list'] : null;
		$input = array(
			'date'                => (string) $ctx['date'],
			'channel'             => 'online',
			'destination'         => array(
				'country'  => 'US',
				'province' => 'CA',
			),
			'presentmentCurrency' => 'USD',
			'lines'               => array(
				array(
					'lineId'         => self::LINE_ID,
					'variantId'      => self::LINE_ID,
					'quantity'       => 1,
					'unitPriceCents' => 0,
					'attributes'     => self::attributes( $req ),
				),
			),
		);
		if ( null !== $list ) {
			$lists = array();
			foreach ( $rules as $r ) {
				foreach ( $r['conditions'] ?? array() as $c ) {
					foreach ( $c['then'] as $t ) {
						if ( isset( $t['inList'] ) ) {
							$lists[ $t['inList'] ] = array_values( array_map( 'strval', (array) ( $list['names'] ?? array() ) ) );
						}
					}
				}
			}
			$input['lists'] = $lists;
		}
		$effects  = Evaluator::evaluate( $input, $rules );
		$display  = null;
		$warnings = array();
		foreach ( $effects as $e ) {
			if ( 'display' === $e['kind'] && null === $display ) {
				$display = $e;
			} elseif ( 'warning' === $e['kind'] ) {
				$warnings[] = $e;
			}
		}
		$rule_id = null !== $display ? $display['ruleId'] : ( $warnings[0]['ruleId'] ?? null );
		$rule    = null;
		foreach ( $rules as $r ) {
			if ( $r['id'] === $rule_id ) {
				$rule = $r;
				break;
			}
		}
		$notices = self::listNotices( $req, $ctx, $rule );

		$off_list = false;
		foreach ( $warnings as $w ) {
			if ( 'invalid_data' === $w['code'] && 'warn' === ( $w['severity'] ?? null ) && self::isListCondition( $rules, $w ) ) {
				$off_list = true;
			}
		}
		if ( $off_list && null !== $list ) {
			$known   = array_flip( array_map( 'strval', (array) ( $list['names'] ?? array() ) ) );
			$missing = array_values(
				array_filter(
					self::named( $req ),
					static function ( $n ) use ( $known ) {
						return ! isset( $known[ $n ] );
					}
				)
			);
			array_unshift( $notices, self::issue( 'not_in_list', array( 'chemicals' => implode( ', ', $missing ) ) ) );
		}

		if ( null === $display ) {
			$refusals = array();
			foreach ( $warnings as $w ) {
				if ( 'missing_attribute' === $w['code'] || 'refuse' === ( $w['severity'] ?? null ) ) {
					$refusals[] = self::refusalFor( $w, $rules, $req );
				}
			}
			if ( array() === $refusals ) {
				$refusals[] = '' !== self::text( $req, 'category25607' ) ? self::issue( 'supplier_text_required' ) : self::issue( 'effect_required' );
			}
			return array(
				'status'   => 'refused',
				'refusals' => self::dedupe( $refusals ),
				'notices'  => $notices,
			);
		}

		$lang     = $display['languages'][0] ?? 'en';
		$template = $ctx['texts'][ $display['textRef'] ][ $lang ] ?? null;
		if ( null === $template ) {
			throw new \InvalidArgumentException( 'warningText: text ' . $display['textRef'] . ' (' . $lang . ') missing from the bundle' );
		}
		$text   = Render::renderText( (string) $template, (array) ( $display['data'] ?? array() ), $lang );
		$source = 'generated';
		foreach ( $rule['productData'] ?? array() as $p ) {
			if ( self::ATTR['supplierText'] === $p['attribute'] ) {
				$source = 'supplier_text';
			}
		}
		if ( 'supplier_text' === $source ) {
			$notices[] = self::issue( 'supplier_text_used' );
		}
		if ( 'court_ancien' === ( $display['data'][ self::ATTR['label'] ] ?? null ) ) {
			$before = self::before( self::findCondition( $rules, $display['ruleId'], 'court-ancien-transition' ) );
			if ( null !== $before ) {
				$notices[] = self::issue( 'old_short_form_allowed_until', array( 'date' => $before ) );
			}
		}
		$split = self::split( $text, self::signalWords( $rules ) );
		return array(
			'status'      => 'ok',
			'source'      => $source,
			'text'        => $text,
			'signalWord'  => $split['signalWord'],
			'body'        => $split['body'],
			'textRef'     => $display['textRef'],
			'ruleId'      => $display['ruleId'],
			'ruleVersion' => (int) ( $rule['version'] ?? 0 ),
			'logo'        => $display['logo'] ?? null,
			'notices'     => $notices,
		);
	}

	/**
	 * Signal words of the rules (product data values), longest first.
	 *
	 * @param array $rules Prop 65 rules.
	 * @return string[] Signal words.
	 */
	public static function signalWords( array $rules ): array {
		$words = array();
		foreach ( $rules as $r ) {
			foreach ( $r['productData'] ?? array() as $p ) {
				if ( self::ATTR['signalWord'] === $p['attribute'] ) {
					foreach ( $p['values'] ?? array() as $v ) {
						$words[ (string) $v ] = true;
					}
				}
			}
		}
		$words = array_keys( $words );
		usort(
			$words,
			static function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		return $words;
	}

	/**
	 * Issue with its translation key and values.
	 *
	 * @param string $code   Code.
	 * @param array  $params Values.
	 * @return array Issue.
	 */
	private static function issue( string $code, array $params = array() ): array {
		return array(
			'code'   => $code,
			'key'    => 'prop65.issue.' . $code,
			'params' => $params,
		);
	}

	/**
	 * Trimmed text of a request field ('' when absent).
	 *
	 * @param array  $req   Request.
	 * @param string $field Field.
	 * @return string Text.
	 */
	private static function text( array $req, string $field ): string {
		return isset( $req[ $field ] ) && is_scalar( $req[ $field ] ) ? trim( (string) $req[ $field ] ) : '';
	}

	/**
	 * Trimmed, non-empty names of a list field.
	 *
	 * @param array  $req   Request.
	 * @param string $field Field.
	 * @return string[] Names.
	 */
	private static function clean( array $req, string $field ): array {
		$out = array();
		foreach ( isset( $req[ $field ] ) && is_array( $req[ $field ] ) ? $req[ $field ] : array() as $s ) {
			$s = trim( (string) $s );
			if ( '' !== $s ) {
				$out[] = $s;
			}
		}
		return $out;
	}

	/**
	 * Request => engine attributes.
	 *
	 * @param array $req Request.
	 * @return array Attributes.
	 */
	private static function attributes( array $req ): array {
		$a = array();
		foreach ( array( 'effect', 'label', 'variant', 'signalWord', 'manufactureDate', 'category25607', 'supplierText' ) as $k ) {
			$v = self::text( $req, $k );
			if ( '' !== $v ) {
				$a[ self::ATTR[ $k ] ] = $v;
			}
		}
		foreach ( array( 'chemicals', 'cancerChemicals', 'reproductiveChemicals' ) as $k ) {
			$l = self::clean( $req, $k );
			if ( array() !== $l ) {
				$a[ self::ATTR[ $k ] ] = $l;
			}
		}
		if ( isset( $req['confirmedOffList'] ) && is_bool( $req['confirmedOffList'] ) ) {
			$a[ self::ATTR['confirmedOffList'] ] = $req['confirmedOffList'];
		}
		return $a;
	}

	/**
	 * YYYY-MM-DD plus n months, the day brought back to the end of the month.
	 *
	 * @param string $iso_date Date.
	 * @param int    $months   Months.
	 * @return string Date.
	 */
	public static function addMonths( string $iso_date, int $months ): string {
		list( $y, $m, $d ) = array_map( 'intval', explode( '-', substr( $iso_date, 0, 10 ) ) );
		$total             = $y * 12 + ( $m - 1 ) + $months;
		$year              = intdiv( $total, 12 );
		$month             = ( $total % 12 ) + 1;
		$last              = (int) gmdate( 't', gmmktime( 0, 0, 0, $month, 1, $year ) );
		return sprintf( '%04d-%02d-%02d', $year, $month, min( $d, $last ) );
	}

	/**
	 * Condition of a rule by id.
	 *
	 * @param array       $rules   Rules.
	 * @param string      $rule_id Rule id.
	 * @param string|null $id      Condition id.
	 * @return array|null Condition.
	 */
	private static function findCondition( array $rules, string $rule_id, ?string $id ): ?array {
		foreach ( $rules as $r ) {
			if ( $r['id'] === $rule_id ) {
				foreach ( $r['conditions'] ?? array() as $c ) {
					if ( ( $c['id'] ?? null ) === $id ) {
						return $c;
					}
				}
				return null;
			}
		}
		return null;
	}

	/**
	 * First `before` date of a condition.
	 *
	 * @param array|null $cond Condition.
	 * @return string|null Date.
	 */
	private static function before( ?array $cond ): ?string {
		foreach ( $cond['then'] ?? array() as $t ) {
			if ( isset( $t['before'] ) ) {
				return (string) $t['before'];
			}
		}
		return null;
	}

	/**
	 * Refusal for a warning of the engine.
	 *
	 * @param array $w     Warning effect.
	 * @param array $rules Rules.
	 * @param array $req   Request.
	 * @return array Issue.
	 */
	private static function refusalFor( array $w, array $rules, array $req ): array {
		if ( 'missing_attribute' === $w['code'] ) {
			$attribute = (string) ( $w['attribute'] ?? '' );
			if ( 'prop65_free_text' === $attribute ) {
				return self::issue( 'supplier_text_required' );
			}
			if ( 'prop65_warning' === $attribute ) {
				return self::issue( 'effect_required' );
			}
			return self::issue( 'invalid_value', array( 'field' => (string) ( $w['attribute'] ?? '' ) ) );
		}
		if ( ! isset( $w['condition'] ) ) {
			return self::issue( 'invalid_value', array( 'field' => (string) ( $w['attribute'] ?? '' ) ) );
		}
		$code = self::CONDITION_REFUSALS[ $w['condition'] ] ?? 'rule_condition';
		$cond = self::findCondition( $rules, $w['ruleId'], $w['condition'] );
		if ( 'old_short_form_made_too_late' === $code ) {
			$before = (string) self::before( $cond );
			return '' !== self::text( $req, 'manufactureDate' ) ? self::issue( $code, array( 'date' => $before ) ) : self::issue( 'manufacture_date_required', array( 'date' => $before ) );
		}
		if ( 'old_short_form_signal_word' === $code ) {
			$allowed = array();
			foreach ( $cond['then'] ?? array() as $t ) {
				foreach ( $t['values'] ?? array() as $v ) {
					$allowed[] = Render::jsString( $v );
				}
			}
			return self::issue( $code, array( 'allowed' => implode( ', ', $allowed ) ) );
		}
		if ( 'rule_condition' === $code ) {
			return self::issue( $code, array( 'condition' => (string) $w['condition'] ) );
		}
		return self::issue( $code );
	}

	/**
	 * Whether the warning comes from an OEHHA list check.
	 *
	 * @param array $rules Rules.
	 * @param array $w     Warning effect.
	 * @return bool List check.
	 */
	private static function isListCondition( array $rules, array $w ): bool {
		foreach ( self::findCondition( $rules, $w['ruleId'], $w['condition'] ?? null )['then'] ?? array() as $t ) {
			if ( isset( $t['inList'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Every chemical named, trimmed, without duplicates (what the OEHHA list is checked against).
	 *
	 * @param array $req Request.
	 * @return string[] Names.
	 */
	public static function named( array $req ): array {
		return array_values( array_unique( array_merge( self::clean( $req, 'chemicals' ), self::clean( $req, 'cancerChemicals' ), self::clean( $req, 'reproductiveChemicals' ) ) ) );
	}

	/**
	 * Notices about the OEHHA list and the number of chemicals.
	 *
	 * @param array      $req  Request.
	 * @param array      $ctx  Context.
	 * @param array|null $rule Rule of the result.
	 * @return array Issues.
	 */
	private static function listNotices( array $req, array $ctx, ?array $rule ): array {
		$names = self::named( $req );
		if ( array() === $names ) {
			return array();
		}
		$out  = array();
		$list = isset( $ctx['list'] ) && is_array( $ctx['list'] ) ? $ctx['list'] : null;
		if ( null === $list ) {
			$out[] = self::issue( 'list_not_checked' );
		}
		$months    = $rule['meta']['externalList']['enforceableAfterMonths'] ?? null;
		$listed_on = $list['listedOn'] ?? null;
		if ( null !== $months && is_array( $listed_on ) ) {
			foreach ( $names as $n ) {
				if ( ! isset( $listed_on[ $n ] ) ) {
					continue;
				}
				$from = self::addMonths( (string) $listed_on[ $n ], (int) $months );
				if ( strcmp( substr( (string) $ctx['date'], 0, 10 ), $from ) < 0 ) {
					$out[] = self::issue(
						'required_from',
						array(
							'chemical' => $n,
							'date'     => $from,
						)
					);
				}
			}
		}
		if ( count( $names ) > self::MANY_CHEMICALS_ADVICE ) {
			$out[] = self::issue( 'many_chemicals', array( 'count' => (string) count( $names ) ) );
		}
		return $out;
	}

	/**
	 * Signal word at the start of the text, and the rest.
	 *
	 * @param string   $text  Text.
	 * @param string[] $words Signal words, longest first.
	 * @return array `signalWord` (or null), `body`.
	 */
	private static function split( string $text, array $words ): array {
		foreach ( $words as $w ) {
			if ( 0 === strpos( $text, $w . ' ' ) ) {
				return array(
					'signalWord' => $w,
					'body'       => substr( $text, strlen( $w ) + 1 ),
				);
			}
		}
		return array(
			'signalWord' => null,
			'body'       => $text,
		);
	}

	/**
	 * Issues without duplicates (same code and values).
	 *
	 * @param array $issues Issues.
	 * @return array Issues.
	 */
	private static function dedupe( array $issues ): array {
		$seen = array();
		$out  = array();
		foreach ( $issues as $i ) {
			$k = $i['code'] . ':' . serialize( $i['params'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- key of a local set, never stored.
			if ( isset( $seen[ $k ] ) ) {
				continue;
			}
			$seen[ $k ] = true;
			$out[]      = $i;
		}
		return $out;
	}
}
