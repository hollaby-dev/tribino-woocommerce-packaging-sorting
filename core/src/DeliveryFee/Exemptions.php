<?php
/**
 * Exempt products of the US retail delivery fee plugin: by category, tag, tax class or CSV
 * (docs/apps/A4-frais-livraison-us.md 4).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\DeliveryFee;

/**
 * The attributes the rules read (`packages/rules/data/frais-livraison/README.md`):
 * - `taxable`: the product is subject to the state sales tax, read from its tax status and tax
 *   class (A4 4: not one more thing to enter);
 * - the exemption attribute of each state, read from the `exclude` condition of its rule:
 *   Colorado `rdf_exempt` (true), Minnesota `rdf_mn_category` (food, drug and the other excluded
 *   values; `clothing` is counted toward the threshold even when not taxed).
 *
 * A product takes its own value first (product field or CSV, meta `_cfb_<attribute>`), then the
 * first group of the list it belongs to (category with its sub-categories, tag, tax class). Groups
 * are rules, not copies: a product added later to the "Food" category is exempt at once.
 *
 * Everything here is pure except groups() and saveGroups(), which read and write the option.
 */
final class Exemptions {

	/**
	 * Tax classes whose products are not taxed (WooCommerce "Zero rate").
	 */
	const NON_TAXABLE_CLASSES = array( 'zero-rate' );

	/**
	 * Name of the standard tax class in a group (WooCommerce stores it as '').
	 */
	const STANDARD_CLASS = 'standard';

	/**
	 * Kinds of group.
	 */
	const KINDS = array( 'category', 'tag', 'tax_class' );

	/**
	 * Most rows read from one CSV file.
	 */
	const MAX_ROWS = 5000;

	/**
	 * Words of a category or tag name and the Minnesota value they suggest (A4 3 step 4).
	 */
	const HINTS = array(
		'food'      => 'food',
		'grocery'   => 'food',
		'groceries' => 'food',
		'snack'     => 'food',
		'baby'      => 'baby_product',
		'infant'    => 'baby_product',
		'pharmacy'  => 'drug',
		'medicine'  => 'drug',
		'drug'      => 'drug',
		'vitamin'   => 'drug',
	);

	/**
	 * Option prefix.
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * Store of one plugin.
	 *
	 * @param string $prefix Prefix.
	 */
	public function __construct( string $prefix ) {
		$this->prefix = $prefix;
	}

	/**
	 * Groups saved by the merchant.
	 *
	 * @return array List of array( 'by', 'term', 'state', 'value' ).
	 */
	public function groups(): array {
		$out = array();
		foreach ( (array) get_option( $this->prefix . '_exemptions', array() ) as $g ) {
			if ( is_array( $g ) && in_array( $g['by'] ?? '', self::KINDS, true ) && isset( $g['term'], $g['state'], $g['value'] ) ) {
				$out[] = array(
					'by'    => (string) $g['by'],
					'term'  => (string) $g['term'],
					'state' => (string) $g['state'],
					'value' => $g['value'],
				);
			}
		}
		return $out;
	}

	/**
	 * Saves the groups.
	 *
	 * @param array $groups See groups().
	 * @return bool Whether the option holds them now.
	 */
	public function saveGroups( array $groups ): bool {
		$groups = array_values( $groups );
		return update_option( $this->prefix . '_exemptions', $groups, true ) || $this->groups() === $groups;
	}

	/**
	 * Exemption field of a rule: the attribute of its `exclude` condition that is not `taxable`.
	 *
	 * @param array $rule CompiledRule.
	 * @return array|null Array( 'attribute', 'type' => 'boolean'|'choice', 'excluded' => string[],
	 *                    'counted' => string[] ), null when the rule has none.
	 */
	public static function field( array $rule ): ?array {
		$sel = (array) ( $rule['selection'] ?? array() );
		foreach ( (array) ( $sel['exclude'] ?? array() ) as $c ) {
			$attr = (string) ( $c['attribute'] ?? '' );
			if ( '' === $attr || 'taxable' === $attr ) {
				continue;
			}
			$values = (array) ( $c['values'] ?? array() );
			if ( array( true ) === $values ) {
				return array(
					'attribute' => $attr,
					'type'      => 'boolean',
					'excluded'  => array(),
					'counted'   => array(),
				);
			}
			$counted = array();
			foreach ( array_merge( (array) ( $sel['any'] ?? array() ), (array) ( $sel['all'] ?? array() ) ) as $s ) {
				if ( ( $s['attribute'] ?? '' ) === $attr ) {
					$counted = array_merge( $counted, array_map( 'strval', (array) ( $s['values'] ?? array() ) ) );
				}
			}
			return array(
				'attribute' => $attr,
				'type'      => 'choice',
				'excluded'  => array_map( 'strval', $values ),
				'counted'   => array_values( array_unique( $counted ) ),
			);
		}
		return null;
	}

	/**
	 * Exemption field of each state.
	 *
	 * @param array $rules CompiledRule list.
	 * @return array State => field (see field()).
	 */
	public static function fields( array $rules ): array {
		$out = array();
		foreach ( States::rulesByState( $rules ) as $state => $rule ) {
			$f = self::field( $rule );
			if ( null !== $f ) {
				$out[ $state ] = $f;
			}
		}
		return $out;
	}

	/**
	 * Value of an answer for a field: true (Colorado exempt), a category code, or null (no
	 * exemption: the stored value is removed). Throws nothing: unknown gives `false`.
	 *
	 * @param array  $field See field().
	 * @param string $raw   Answer (`exempt`, `yes`, `food`, `none`...).
	 * @return mixed True, string, null, or false when not understood.
	 */
	public static function parseValue( array $field, string $raw ) {
		$v = strtolower( trim( $raw ) );
		if ( in_array( $v, array( '', 'none', 'no', 'false', '0' ), true ) ) {
			return null;
		}
		if ( 'boolean' === $field['type'] ) {
			return in_array( $v, array( 'exempt', 'yes', 'true', '1' ), true ) ? true : false;
		}
		return in_array( $v, array_merge( $field['excluded'], $field['counted'] ), true ) ? $v : false;
	}

	/**
	 * Attributes of a product for the rules: its own values, `taxable` from its tax settings, then
	 * the first group it belongs to for each state.
	 *
	 * @param array $own    Attributes of its `_cfb_*` meta.
	 * @param array $facts  Array( 'taxStatus' => string, 'taxClass' => string, 'categories' => int[]
	 *                      with their ancestors, 'tags' => int[] ).
	 * @param array $fields State => field (see fields()).
	 * @param array $groups See groups().
	 * @return array Attribute => value.
	 */
	public static function attributesFor( array $own, array $facts, array $fields, array $groups ): array {
		$out            = $own;
		$out['taxable'] = self::isTaxable( (string) ( $facts['taxStatus'] ?? '' ), (string) ( $facts['taxClass'] ?? '' ) );
		foreach ( $groups as $g ) {
			$field = $fields[ $g['state'] ] ?? null;
			if ( null === $field || array_key_exists( $field['attribute'], $out ) || ! self::belongs( $g, $facts ) ) {
				continue;
			}
			$value = 'boolean' === $field['type'] ? true === $g['value'] : $g['value'];
			if ( true === $value || ( is_string( $value ) && in_array( $value, array_merge( $field['excluded'], $field['counted'] ), true ) ) ) {
				$out[ $field['attribute'] ] = $value;
			}
		}
		return $out;
	}

	/**
	 * Whether a product with this tax status and class is taxed by the state.
	 *
	 * @param string $status    Tax status (`taxable`, `shipping`, `none`).
	 * @param string $tax_class Tax class slug ('' for standard).
	 * @return bool
	 */
	public static function isTaxable( string $status, string $tax_class ): bool {
		return 'taxable' === $status && ! in_array( $tax_class, self::NON_TAXABLE_CLASSES, true );
	}

	/**
	 * Whether a product belongs to a group.
	 *
	 * @param array $g     Group.
	 * @param array $facts See attributesFor().
	 * @return bool
	 */
	public static function belongs( array $g, array $facts ): bool {
		if ( 'tax_class' === $g['by'] ) {
			$class = (string) ( $facts['taxClass'] ?? '' );
			return ( '' === $class ? self::STANDARD_CLASS : $class ) === $g['term'];
		}
		$ids = 'category' === $g['by'] ? ( $facts['categories'] ?? array() ) : ( $facts['tags'] ?? array() );
		return in_array( (int) $g['term'], array_map( 'intval', (array) $ids ), true );
	}

	/**
	 * Group to add, checked; null when a part is wrong.
	 *
	 * @param string $by     Kind.
	 * @param string $term   Term id, or tax class slug.
	 * @param string $state  State.
	 * @param string $answer Answer (see parseValue()).
	 * @param array  $fields State => field.
	 * @return array|null Group.
	 */
	public static function group( string $by, string $term, string $state, string $answer, array $fields ): ?array {
		if ( ! in_array( $by, self::KINDS, true ) || ! isset( $fields[ $state ] ) || '' === $term ) {
			return null;
		}
		if ( 'tax_class' !== $by && ! ctype_digit( $term ) ) {
			return null;
		}
		$value = self::parseValue( $fields[ $state ], $answer );
		if ( null === $value || false === $value ) {
			return null;
		}
		return array(
			'by'    => $by,
			'term'  => $term,
			'state' => $state,
			'value' => $value,
		);
	}

	/**
	 * Groups with a new one: a group of the same products for the same state is replaced.
	 *
	 * @param array $groups Groups.
	 * @param array $g      New group.
	 * @return array Groups.
	 */
	public static function withGroup( array $groups, array $g ): array {
		$out = array();
		foreach ( $groups as $old ) {
			if ( $old['by'] !== $g['by'] || $old['term'] !== $g['term'] || $old['state'] !== $g['state'] ) {
				$out[] = $old;
			}
		}
		$out[] = $g;
		return $out;
	}

	/**
	 * Suggested groups: categories and tags whose name holds a word of HINTS, for the states whose
	 * field offers the value (Minnesota), skipping those already in the list.
	 *
	 * @param array $terms  List of array( 'by' => 'category'|'tag', 'id' => int, 'name' => string ).
	 * @param array $fields State => field.
	 * @param array $groups Groups already saved.
	 * @return array List of array( 'by', 'term', 'name', 'state', 'value' ).
	 */
	public static function suggestions( array $terms, array $fields, array $groups ): array {
		$out = array();
		foreach ( $terms as $t ) {
			$words = preg_split( '/[^a-z]+/', strtolower( (string) $t['name'] ), -1, PREG_SPLIT_NO_EMPTY );
			foreach ( (array) $words as $w ) {
				if ( ! isset( self::HINTS[ $w ] ) ) {
					continue;
				}
				foreach ( $fields as $state => $f ) {
					if ( 'choice' !== $f['type'] || ! in_array( self::HINTS[ $w ], $f['excluded'], true ) ) {
						continue;
					}
					$taken = false;
					foreach ( $groups as $g ) {
						$taken = $taken || ( $g['by'] === $t['by'] && $g['term'] === (string) $t['id'] && $g['state'] === $state );
					}
					if ( ! $taken ) {
						$out[] = array(
							'by'    => $t['by'],
							'term'  => (string) $t['id'],
							'name'  => (string) $t['name'],
							'state' => $state,
							'value' => self::HINTS[ $w ],
						);
					}
				}
				break;
			}
		}
		return $out;
	}

	/**
	 * Rows of a CSV file: `sku,state,category`, comma or semicolon, header optional (then columns
	 * are found by name). `category`: `exempt` (or `none` to remove) for Colorado, a category
	 * code (or `none`) for Minnesota.
	 *
	 * @param string $text   File content.
	 * @param array  $fields State => field.
	 * @return array Array( 'rows' => list of array( 'line', 'sku', 'state', 'attribute', 'value' ),
	 *               'errors' => list of array( 'line', 'sku', 'code', 'value' ) ). Codes:
	 *               `sku_missing`, `state_unknown`, `value_unknown`, `too_many`.
	 */
	public static function parseCsv( string $text, array $fields ): array {
		if ( 0 === strncmp( $text, "\xEF\xBB\xBF", 3 ) ) {
			$text = substr( $text, 3 );
		}
		$lines  = preg_split( '/\r\n|\r|\n/', $text );
		$rows   = array();
		$errors = array();
		$cols   = array(
			'sku'      => 0,
			'state'    => 1,
			'category' => 2,
		);
		$delim  = null;
		$read   = 0;
		foreach ( (array) $lines as $i => $raw ) {
			if ( '' === trim( (string) $raw ) ) {
				continue;
			}
			if ( null === $delim ) {
				$delim = substr_count( $raw, ';' ) > substr_count( $raw, ',' ) ? ';' : ',';
				$cells = array_map( 'strtolower', array_map( 'trim', str_getcsv( $raw, $delim ) ) );
				if ( in_array( 'sku', $cells, true ) ) {
					foreach ( array_keys( $cols ) as $name ) {
						$at            = array_search( $name, $cells, true );
						$cols[ $name ] = false === $at ? -1 : (int) $at;
					}
					continue;
				}
			}
			$line  = $i + 1;
			$cells = array_map( 'trim', str_getcsv( $raw, $delim ) );
			$sku   = $cols['sku'] >= 0 ? (string) ( $cells[ $cols['sku'] ] ?? '' ) : '';
			$state = strtoupper( $cols['state'] >= 0 ? (string) ( $cells[ $cols['state'] ] ?? '' ) : '' );
			$value = $cols['category'] >= 0 ? (string) ( $cells[ $cols['category'] ] ?? '' ) : '';
			if ( ++$read > self::MAX_ROWS ) {
				$errors[] = array(
					'line'  => $line,
					'sku'   => $sku,
					'code'  => 'too_many',
					'value' => (string) self::MAX_ROWS,
				);
				break;
			}
			$code = null;
			if ( '' === $sku ) {
				$code = 'sku_missing';
			} elseif ( ! isset( $fields[ $state ] ) ) {
				$code  = 'state_unknown';
				$value = $state;
			} else {
				$parsed = self::parseValue( $fields[ $state ], $value );
				if ( false === $parsed ) {
					$code = 'value_unknown';
				}
			}
			if ( null !== $code ) {
				$errors[] = array(
					'line'  => $line,
					'sku'   => $sku,
					'code'  => $code,
					'value' => $value,
				);
				continue;
			}
			$rows[] = array(
				'line'      => $line,
				'sku'       => $sku,
				'state'     => $state,
				'attribute' => $fields[ $state ]['attribute'],
				'value'     => $parsed,
			);
		}
		return array(
			'rows'   => $rows,
			'errors' => $errors,
		);
	}
}
