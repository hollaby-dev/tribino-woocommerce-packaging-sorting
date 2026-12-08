<?php
/**
 * Packaging templates: model, checks and the copy written on products (T223).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Packaging;

/**
 * Pure port of apps/admin/src/routes/emballage/templates-data.ts (T338): a template has a name,
 * a revision (save counter) and dated versions; the last one is in use. A version lists the parts
 * of the packaging (level, name, material of the closed list or "requested", separable by hand),
 * or says the product is sold loose. As in the Shopify app (T340), each part may carry the line of
 * the French Info-tri copied from the packaging ("Flacon : bac de tri"), and a version may be
 * household glass beverage packaging, which Article L541-9-3 of the French Environment Code
 * excludes. The Shopify app also stores `soldInFrance` and refuses a template sold in France
 * without Info-tri; `check` gives the same answer for such a draft (shared cases).
 *
 * Products carry a full copy of the version in use (meta `_cfb_packaging`, JSON with the keys of
 * the Shopify variant copy plus `packaging_glass_beverage` and `packaging_fr_info_tri`, keys of
 * the rule keymap): readers never resolve a template, and deleting a template changes nothing on
 * the storefront. Same checks and same keys of messages as the Shopify screen (shared cases of
 * apps/admin/scripts/woo-packaging-cases.ts).
 */
final class Templates {

	/** Levels of a part (PPWR Article 3: sales, grouped, e-commerce packaging). */
	const ROLES = array( 'primary', 'secondary', 'ecommerce' );

	/** Longest Info-tri line kept (a line of the printed Info-tri is short). */
	const INFO_TRI_MAX = 200;

	/**
	 * Colon of a "part : instruction" line: ASCII or full width (U+FF1A), as `infoTriIncomplete`
	 * of the Shopify app (T352).
	 */
	const COLON = '[:\x{FF1A}]';

	/** White space of JavaScript `\s` (PCRE `\s` alone misses the no-break spaces), T352. */
	const SPACE = '[\s\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]+';

	/** Parts of a version at most (the screen offers this many rows). */
	const MAX_PARTS = 20;

	/**
	 * Version in use.
	 *
	 * @param array $t Template.
	 * @return array Version.
	 */
	public static function current( array $t ): array {
		return $t['versions'][ count( $t['versions'] ) - 1 ];
	}

	/**
	 * `YYYY-MM-DD` of a real day.
	 *
	 * @param string $s Text.
	 * @return bool True for a date.
	 */
	public static function isIsoDate( string $s ): bool {
		return 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/**
	 * Parts waiting for the manufacturer.
	 *
	 * @param array  $v         Version.
	 * @param string $requested Code of "requested".
	 * @return int Count.
	 */
	public static function missing( array $v, string $requested ): int {
		if ( ! empty( $v['noPackaging'] ) ) {
			return 0;
		}
		$n = 0;
		foreach ( (array) $v['parts'] as $p ) {
			$n += $requested === $p['material'] ? 1 : 0;
		}
		return $n;
	}

	/**
	 * Info-tri lines of a version, in the order of the parts.
	 *
	 * @param array $v Version.
	 * @return string[] Lines.
	 */
	public static function infoTriLines( array $v ): array {
		if ( ! empty( $v['noPackaging'] ) ) {
			return array();
		}
		$out = array();
		foreach ( (array) $v['parts'] as $p ) {
			$line = self::line( (string) ( $p['infoTri'] ?? '' ) );
			if ( '' !== $line && ! self::incomplete( $line ) ) {
				$out[] = $line;
			}
		}
		return $out;
	}

	/**
	 * Part numbers (from 1) whose Info-tri line still needs a look: it ends with a colon (never
	 * shown to customers) or has no colon at all (T352).
	 *
	 * @param array $v Version (or draft).
	 * @return int[] Part numbers.
	 */
	public static function infoTriToCheck( array $v ): array {
		$out = array();
		if ( ! empty( $v['noPackaging'] ) || ! empty( $v['glassBeverage'] ) ) {
			return $out;
		}
		foreach ( array_values( (array) $v['parts'] ) as $i => $p ) {
			$line = self::clean( (string) ( $p['infoTri'] ?? '' ) );
			if ( self::incomplete( $line ) || self::noColon( $line ) ) {
				$out[] = $i + 1;
			}
		}
		return $out;
	}

	/**
	 * A packaged version (not glass beverage) without any Info-tri line: France shows nothing.
	 *
	 * @param array $v Version.
	 * @return bool True when missing.
	 */
	public static function infoTriMissing( array $v ): bool {
		return empty( $v['noPackaging'] ) && empty( $v['glassBeverage'] ) && array() === self::infoTriLines( $v );
	}

	/**
	 * One line of text: spaces collapsed, trimmed, cut at INFO_TRI_MAX characters.
	 *
	 * @param string $s Text.
	 * @return string Line.
	 */
	public static function line( string $s ): string {
		$s = self::clean( $s );
		return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, self::INFO_TRI_MAX, 'UTF-8' ) : substr( $s, 0, self::INFO_TRI_MAX );
	}

	/**
	 * Spaces collapsed and trimmed, not cut (`infoTriLine` of the Shopify app).
	 *
	 * @param string $s Text.
	 * @return string Line.
	 */
	public static function clean( string $s ): string {
		return trim( (string) preg_replace( '/' . self::SPACE . '/u', ' ', $s ), " \t\n\r\0\x0B" );
	}

	/**
	 * The line ends with a colon: its instruction is not copied yet.
	 *
	 * @param string $line Clean line.
	 * @return bool True when incomplete.
	 */
	public static function incomplete( string $line ): bool {
		return 1 === preg_match( '/' . self::COLON . '$/u', $line );
	}

	/**
	 * A line without any colon ("Flacon"): warned, not refused, the official generator may vary.
	 *
	 * @param string $line Clean line.
	 * @return bool True when there is no colon.
	 */
	public static function noColon( string $line ): bool {
		return '' !== $line && 1 !== preg_match( '/' . self::COLON . '/u', $line );
	}

	/**
	 * Length in code points (`infoTriLength` of the Shopify app, `[...line].length`).
	 *
	 * @param string $line Line.
	 * @return int Length.
	 */
	public static function length( string $line ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $line, 'UTF-8' ) : (int) preg_match_all( '/./us', $line );
	}

	/**
	 * Part name as an ASCII code (`Cap` -> `cap`, `Etiquette avant` -> `etiquette-avant`), as
	 * `partSlug` of the Shopify app (letters with a diacritic lose it; others become a dash).
	 *
	 * @param string $name Name.
	 * @return string Code.
	 */
	public static function slug( string $name ): string {
		$from = array( 'à', 'á', 'â', 'ã', 'ä', 'å', 'ç', 'è', 'é', 'ê', 'ë', 'ì', 'í', 'î', 'ï', 'ñ', 'ò', 'ó', 'ô', 'õ', 'ö', 'ù', 'ú', 'û', 'ü', 'ý', 'ÿ', 'À', 'Á', 'Â', 'Ã', 'Ä', 'Å', 'Ç', 'È', 'É', 'Ê', 'Ë', 'Ì', 'Í', 'Î', 'Ï', 'Ñ', 'Ò', 'Ó', 'Ô', 'Õ', 'Ö', 'Ù', 'Ú', 'Û', 'Ü', 'Ý' );
		$to   = array( 'a', 'a', 'a', 'a', 'a', 'a', 'c', 'e', 'e', 'e', 'e', 'i', 'i', 'i', 'i', 'n', 'o', 'o', 'o', 'o', 'o', 'u', 'u', 'u', 'u', 'y', 'y', 'A', 'A', 'A', 'A', 'A', 'A', 'C', 'E', 'E', 'E', 'E', 'I', 'I', 'I', 'I', 'N', 'O', 'O', 'O', 'O', 'O', 'U', 'U', 'U', 'U', 'Y' );
		$s    = strtolower( str_replace( $from, $to, $name ) );
		$s    = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', $s ), '-' );
		return '' === $s ? 'part' : $s;
	}

	/**
	 * Check of a draft (port of `checkDraft`): errors block the save, warnings do not.
	 *
	 * @param array $d   Draft: `name`, `noPackaging`, `parts` (`role`, `name`, `material`,
	 *                   `separable`), `change` (`fix` or `new`), `since`.
	 * @param array $ctx `today`, `existing` (template or null), `names` (other templates),
	 *                   `requested` (code of "requested").
	 * @return array Array( 'errors', 'warnings', 'ok' ), issues as array( 'key', 'params' ).
	 */
	public static function check( array $d, array $ctx ): array {
		$errors   = array();
		$warnings = array();
		$name     = trim( (string) $d['name'] );
		$lower    = static function ( string $s ): string {
			return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
		};
		if ( '' === $name ) {
			$errors[] = self::issue( 'emballage.issue.name_missing' );
		} else {
			foreach ( (array) $ctx['names'] as $other ) {
				if ( $lower( trim( (string) $other ) ) === $lower( $name ) ) {
					$errors[] = self::issue( 'emballage.issue.name_taken' );
					break;
				}
			}
		}
		if ( empty( $d['noPackaging'] ) ) {
			$parts = array_values( (array) $d['parts'] );
			if ( array() === $parts ) {
				$errors[] = self::issue( 'emballage.issue.parts_missing' );
			}
			$requested = 0;
			foreach ( $parts as $i => $p ) {
				$n = array( 'n' => (string) ( $i + 1 ) );
				if ( '' === trim( (string) $p['name'] ) ) {
					$errors[] = self::issue( 'emballage.issue.part_name_missing', $n );
				}
				if ( '' === (string) $p['material'] ) {
					$errors[] = self::issue( 'emballage.issue.part_material_missing', $n );
				}
				$requested += (string) $ctx['requested'] === (string) $p['material'] ? 1 : 0;
			}
			if ( $requested > 0 ) {
				$warnings[] = self::issue( 1 === $requested ? 'emballage.issue.requested.one' : 'emballage.issue.requested', array( 'n' => (string) $requested ) );
			}
		}
		if ( empty( $d['noPackaging'] ) && ! empty( $d['soldInFrance'] ) && empty( $d['glassBeverage'] ) ) {
			// Shopify screen (T340): a template sold in France is refused without any Info-tri line
			// (condition `info-tri-recopiee`); a line ending with a colon still waits for its
			// instruction; a line without a colon is only warned (T352). The WooCommerce form has no
			// "sold in France" box: it warns instead (infoTriIssues).
			$any   = false;
			$lines = array();
			foreach ( array_values( (array) $d['parts'] ) as $i => $p ) {
				$l   = self::clean( (string) ( $p['infoTri'] ?? '' ) );
				$any = $any || '' !== $l;
				if ( self::incomplete( $l ) ) {
					$lines[] = self::issue( 'emballage.issue.infotri_line_incomplete', array( 'n' => (string) ( $i + 1 ) ) );
				} elseif ( self::length( $l ) > self::INFO_TRI_MAX ) {
					$lines[] = self::issue(
						'emballage.issue.infotri_line_long',
						array(
							'n'   => (string) ( $i + 1 ),
							'max' => (string) self::INFO_TRI_MAX,
						)
					);
				} elseif ( self::noColon( $l ) ) {
					$warnings[] = self::issue( 'emballage.issue.infotri_line_no_colon', array( 'n' => (string) ( $i + 1 ) ) );
				}
			}
			if ( ! $any ) {
				$errors[] = self::issue( 'emballage.issue.infotri_missing' );
			}
			$errors = array_merge( $errors, $lines );
		}
		$existing = $ctx['existing'] ?? null;
		if ( null === $existing || 'new' === $d['change'] ) {
			$since = (string) $d['since'];
			if ( ! self::isIsoDate( $since ) ) {
				$errors[] = self::issue( 'emballage.issue.since_invalid' );
			} elseif ( $since > (string) $ctx['today'] ) {
				$errors[] = self::issue( 'emballage.issue.since_future' );
			} elseif ( null !== $existing && $since <= self::current( $existing )['since'] ) {
				$errors[] = self::issue( 'emballage.issue.since_before', array( 'date' => self::current( $existing )['since'] ) );
			}
		}
		return array(
			'errors'   => $errors,
			'warnings' => $warnings,
			'ok'       => array() === $errors,
		);
	}

	/**
	 * Issues of the French Info-tri (WooCommerce only, ahead of the Shopify app): a packaged
	 * version that is not glass beverage packaging and has no line is saved but shows nothing in
	 * France; too many parts block the save.
	 *
	 * @param array $d Draft (`noPackaging`, `glassBeverage`, `parts` with `infoTri`).
	 * @return array Array( 'errors', 'warnings' ).
	 */
	public static function infoTriIssues( array $d ): array {
		$errors   = array();
		$warnings = array();
		if ( count( (array) $d['parts'] ) > self::MAX_PARTS && empty( $d['noPackaging'] ) ) {
			$errors[] = self::issue( 'emballage.issue.too_many_parts', array( 'n' => (string) self::MAX_PARTS ) );
		}
		$v = array(
			'noPackaging'   => ! empty( $d['noPackaging'] ),
			'glassBeverage' => ! empty( $d['glassBeverage'] ),
			'parts'         => (array) $d['parts'],
		);
		if ( self::infoTriMissing( $v ) ) {
			$warnings[] = self::issue( 'emballage.issue.infotri_missing' );
		}
		if ( empty( $d['soldInFrance'] ) ) {
			// Same lines as the Shopify screen, as warnings (T352); `check` already gives them for a
			// draft that says "sold in France".
			foreach ( self::infoTriToCheck( $v ) as $n ) {
				$line       = self::clean( (string) ( array_values( $v['parts'] )[ $n - 1 ]['infoTri'] ?? '' ) );
				$warnings[] = self::issue( self::incomplete( $line ) ? 'emballage.issue.infotri_line_incomplete' : 'emballage.issue.infotri_line_no_colon', array( 'n' => (string) $n ) );
			}
		}
		return array(
			'errors'   => $errors,
			'warnings' => $warnings,
		);
	}

	/**
	 * Template saved from a checked draft (port of `templateFromDraft`): a fix rewrites the
	 * version in use, a new packaging adds a dated version; the revision always goes up.
	 *
	 * @param array      $d        Draft (also `glassBeverage`, parts with `infoTri`).
	 * @param array|null $existing Template edited, null for a new one.
	 * @param string     $new_id   Id of a new template.
	 * @return array Template.
	 */
	public static function fromDraft( array $d, ?array $existing, string $new_id ): array {
		$parts = array();
		if ( empty( $d['noPackaging'] ) ) {
			foreach ( (array) $d['parts'] as $p ) {
				$parts[] = array(
					'role'      => in_array( $p['role'] ?? '', self::ROLES, true ) ? $p['role'] : 'primary',
					'name'      => trim( (string) $p['name'] ),
					'material'  => (string) $p['material'],
					'separable' => ! empty( $p['separable'] ),
					'infoTri'   => self::line( (string) ( $p['infoTri'] ?? '' ) ),
				);
			}
		}
		$body = array(
			'noPackaging'   => ! empty( $d['noPackaging'] ),
			'glassBeverage' => ! empty( $d['glassBeverage'] ) && empty( $d['noPackaging'] ),
			'parts'         => $parts,
		);
		if ( null === $existing ) {
			return array(
				'id'       => $new_id,
				'name'     => trim( (string) $d['name'] ),
				'revision' => 1,
				'versions' => array(
					array(
						'version' => 1,
						'since'   => (string) $d['since'],
					) + $body,
				),
			);
		}
		$versions = $existing['versions'];
		$last     = self::current( $existing );
		if ( 'new' === $d['change'] ) {
			$versions[] = array(
				'version' => (int) $last['version'] + 1,
				'since'   => (string) $d['since'],
			) + $body;
		} else {
			$versions[ count( $versions ) - 1 ] = array_merge( $last, $body );
		}
		return array_merge(
			$existing,
			array(
				'name'     => trim( (string) $d['name'] ),
				'revision' => (int) $existing['revision'] + 1,
				'versions' => $versions,
			)
		);
	}

	/**
	 * Template read from storage; null when unreadable (never a broken screen for one template).
	 *
	 * @param string   $id        Id.
	 * @param mixed    $raw       Stored array.
	 * @param string[] $materials Allowed codes (with "requested").
	 * @return array|null Template.
	 */
	public static function parse( string $id, $raw, array $materials ): ?array {
		if ( ! is_array( $raw ) || ! is_string( $raw['name'] ?? null ) || ! is_array( $raw['versions'] ?? null ) || array() === $raw['versions'] ) {
			return null;
		}
		$versions = array();
		foreach ( $raw['versions'] as $v ) {
			if ( ! is_array( $v ) || ! is_int( $v['version'] ?? null ) || ! is_string( $v['since'] ?? null ) || ! is_array( $v['parts'] ?? null ) ) {
				return null;
			}
			$parts = array();
			foreach ( $v['parts'] as $p ) {
				if ( ! is_array( $p ) || ! in_array( $p['role'] ?? null, self::ROLES, true ) || ! is_string( $p['name'] ?? null ) || ! in_array( $p['material'] ?? null, $materials, true ) ) {
					return null;
				}
				$parts[] = array(
					'role'      => $p['role'],
					'name'      => $p['name'],
					'material'  => $p['material'],
					'separable' => true === ( $p['separable'] ?? null ),
					'infoTri'   => is_string( $p['infoTri'] ?? null ) ? $p['infoTri'] : '',
				);
			}
			$versions[] = array(
				'version'       => $v['version'],
				'since'         => $v['since'],
				'noPackaging'   => true === ( $v['noPackaging'] ?? null ),
				'glassBeverage' => true === ( $v['glassBeverage'] ?? null ),
				'parts'         => $parts,
			);
		}
		return array(
			'id'       => $id,
			'name'     => $raw['name'],
			'revision' => is_int( $raw['revision'] ?? null ) ? $raw['revision'] : 1,
			'versions' => $versions,
		);
	}

	/**
	 * Copy of the version in use written on a product or a variation (port of `variantValue`,
	 * plus the French Info-tri). An element "requested" is left out of `packaging_components`
	 * and counted in `missing`.
	 *
	 * @param array  $t         Template.
	 * @param string $version   Version of the material list.
	 * @param string $requested Code of "requested".
	 * @return array Copy (to encode as JSON).
	 */
	public static function copy( array $t, string $version, string $requested ): array {
		$v          = self::current( $t );
		$parts      = ! empty( $v['noPackaging'] ) ? array() : (array) $v['parts'];
		$components = array();
		$out_parts  = array();
		foreach ( $parts as $p ) {
			if ( $requested !== $p['material'] ) {
				$components[] = self::slug( $p['name'] ) . ':' . $p['material'];
			}
			$out_parts[] = array(
				'role'      => $p['role'],
				'name'      => $p['name'],
				'material'  => $p['material'],
				'separable' => (bool) $p['separable'],
				'info_tri'  => self::line( (string) ( $p['infoTri'] ?? '' ) ),
			);
		}
		return array(
			'format'                   => 1,
			'packaging'                => empty( $v['noPackaging'] ),
			'packaging_components'     => $components,
			'parts'                    => $out_parts,
			'missing'                  => self::missing( $v, $requested ),
			'packaging_glass_beverage' => ! empty( $v['glassBeverage'] ),
			'packaging_fr_info_tri'    => self::infoTriLines( $v ),
			'template'                 => array(
				'id'       => $t['id'],
				'name'     => $t['name'],
				'version'  => $v['version'],
				'since'    => $v['since'],
				'revision' => $t['revision'],
			),
			'materials'                => $version,
		);
	}

	/**
	 * Copy read from a product; null when absent or unreadable.
	 *
	 * @param mixed $raw Meta value (JSON).
	 * @return array|null Copy with `packaging`, `parts`, `missing`, `template`... normalised.
	 */
	public static function readCopy( $raw ): ?array {
		if ( ! is_string( $raw ) || '' === $raw ) {
			return null;
		}
		$o = json_decode( $raw, true );
		if ( ! is_array( $o ) || 1 !== ( $o['format'] ?? null ) || ! is_bool( $o['packaging'] ?? null ) || ! is_array( $o['parts'] ?? null ) || ! is_array( $o['template'] ?? null ) ) {
			return null;
		}
		$lines = array();
		foreach ( (array) ( $o['packaging_fr_info_tri'] ?? array() ) as $l ) {
			$l = is_string( $l ) ? self::line( $l ) : '';
			if ( '' !== $l && ! self::incomplete( $l ) ) {
				$lines[] = $l;
			}
		}
		$o['packaging_fr_info_tri']    = $lines;
		$o['packaging_glass_beverage'] = true === ( $o['packaging_glass_beverage'] ?? null );
		$o['missing']                  = is_int( $o['missing'] ?? null ) ? $o['missing'] : 0;
		$o['template']                 = array(
			'id'       => is_string( $o['template']['id'] ?? null ) ? $o['template']['id'] : '',
			'name'     => is_string( $o['template']['name'] ?? null ) ? $o['template']['name'] : '',
			'version'  => is_int( $o['template']['version'] ?? null ) ? $o['template']['version'] : 0,
			'since'    => is_string( $o['template']['since'] ?? null ) ? $o['template']['since'] : '',
			'revision' => is_int( $o['template']['revision'] ?? null ) ? $o['template']['revision'] : 0,
		);
		return $o;
	}

	/**
	 * Attributes of the rules for a copy (keys of the rule keymap).
	 *
	 * @param array $copy Copy.
	 * @return array Attributes.
	 */
	public static function attributes( array $copy ): array {
		return array(
			'packaging'                => (bool) $copy['packaging'],
			'packaging_components'     => array_values( (array) ( $copy['packaging_components'] ?? array() ) ),
			'packaging_glass_beverage' => (bool) $copy['packaging_glass_beverage'],
			'packaging_fr_info_tri'    => array_values( (array) $copy['packaging_fr_info_tri'] ),
		);
	}

	/**
	 * Usage of the templates (pure): items carrying a copy, the outdated ones, the missing ones.
	 *
	 * @param array $items     List of array( 'id' => post id, 'copy' => readCopy() or null ).
	 * @param array $templates Id => template.
	 * @return array Array( 'byTemplate' => id => array( 'count', 'outdated' => ids, 'ids' ),
	 *               'missing' => items with a part requested, 'infoTriMissing' => items without
	 *               Info-tri, 'unreadable' => items whose copy cannot be read ).
	 */
	public static function usage( array $items, array $templates ): array {
		$out = array(
			'byTemplate'     => array(),
			'missing'        => 0,
			'infoTriMissing' => 0,
			'unreadable'     => 0,
		);
		foreach ( $items as $item ) {
			$copy = $item['copy'];
			if ( null === $copy ) {
				++$out['unreadable'];
				continue;
			}
			$out['missing']        += $copy['missing'] > 0 ? 1 : 0;
			$out['infoTriMissing'] += $copy['packaging'] && ! $copy['packaging_glass_beverage'] && array() === $copy['packaging_fr_info_tri'] ? 1 : 0;
			$tid                    = $copy['template']['id'];
			if ( ! isset( $templates[ $tid ] ) ) {
				continue;
			}
			if ( ! isset( $out['byTemplate'][ $tid ] ) ) {
				$out['byTemplate'][ $tid ] = array(
					'count'    => 0,
					'outdated' => array(),
					'ids'      => array(),
				);
			}
			++$out['byTemplate'][ $tid ]['count'];
			$out['byTemplate'][ $tid ]['ids'][] = (int) $item['id'];
			if ( $copy['template']['revision'] < (int) $templates[ $tid ]['revision'] ) {
				$out['byTemplate'][ $tid ]['outdated'][] = (int) $item['id'];
			}
		}
		return $out;
	}

	/**
	 * Id of a new template (`tpl_` then base 36 of the time and 4 random characters).
	 *
	 * @param int $now  Unix time in milliseconds.
	 * @param int $rand Random number.
	 * @return string Id.
	 */
	public static function newId( int $now, int $rand ): string {
		return 'tpl_' . base_convert( (string) $now, 10, 36 ) . str_pad( base_convert( (string) ( abs( $rand ) % 1679616 ), 10, 36 ), 4, '0', STR_PAD_LEFT );
	}

	/**
	 * An issue.
	 *
	 * @param string $key    Key of the message.
	 * @param array  $params Name => value.
	 * @return array Issue.
	 */
	private static function issue( string $key, array $params = array() ): array {
		return array(
			'key'    => $key,
			'params' => $params,
		);
	}
}
