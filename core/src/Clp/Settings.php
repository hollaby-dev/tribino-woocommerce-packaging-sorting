<?php
/**
 * Settings of the hazard block (T331, A3-clp.md 7).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Clp;

/**
 * Pure, except load() and save(). `supplier` (name, address, phone: Article 17(1)(a), the same
 * for every product), `languages` (`auto`: those of the delivery country; `manual`: the list
 * `list`, the first shown), `choice` (language shown where one suffices, LU), `showUfi`, `open`
 * (`auto`: folded under 750 px; `open`; `closed`), `title` (empty: "Hazard information" in the
 * language of the store), `cartLine`, `gpsr` (enabled, manufacturer, EU responsible person).
 */
final class Settings {

	/** Longest text of a field, address included. */
	const MAX = 300;

	/**
	 * Defaults before the first save.
	 *
	 * @return array Settings.
	 */
	public static function defaults(): array {
		return array(
			'supplier'  => array(
				'name'    => '',
				'address' => '',
				'phone'   => '',
			),
			'languages' => 'auto',
			'list'      => array(),
			'choice'    => '',
			'showUfi'   => true,
			'open'      => 'auto',
			'title'     => '',
			'cartLine'  => false,
			'gpsr'      => array(
				'enabled'       => false,
				'manufacturer'  => '',
				'euResponsible' => '',
			),
		);
	}

	/**
	 * Settings from a request (unslashed, sanitised as text): unknown values fall back to the
	 * defaults, languages are kept only if the tables have them.
	 *
	 * @param array    $post  Request.
	 * @param string[] $langs Languages of the tables.
	 * @return array Settings.
	 */
	public static function fromPost( array $post, array $langs ): array {
		$text   = static function ( $v, bool $lines = false ): string {
			if ( ! is_scalar( $v ) ) {
				return '';
			}
			$v = str_replace( "\r", '', (string) $v );
			$v = $lines ? (string) preg_replace( '/[ \t]+/u', ' ', $v ) : (string) preg_replace( '/\s+/u', ' ', $v );
			$v = trim( $v );
			return function_exists( 'mb_substr' ) ? mb_substr( $v, 0, self::MAX, 'UTF-8' ) : substr( $v, 0, self::MAX );
		};
		$s      = self::defaults();
		$sup    = (array) ( $post['supplier'] ?? array() );
		$gpsr   = (array) ( $post['gpsr'] ?? array() );
		$list   = array();
		$wanted = is_array( $post['list'] ?? null ) ? $post['list'] : (array) preg_split( '/[\s,;]+/', (string) ( $post['list'] ?? '' ) );
		foreach ( $wanted as $l ) {
			$l = strtolower( trim( (string) $l ) );
			if ( in_array( $l, $langs, true ) && ! in_array( $l, $list, true ) ) {
				$list[] = $l;
			}
		}
		$s['supplier']  = array(
			'name'    => $text( $sup['name'] ?? '' ),
			'address' => $text( $sup['address'] ?? '', true ),
			'phone'   => $text( $sup['phone'] ?? '' ),
		);
		$s['languages'] = 'manual' === ( $post['languages'] ?? '' ) && array() !== $list ? 'manual' : 'auto';
		$s['list']      = $list;
		$choice         = strtolower( (string) ( $post['choice'] ?? '' ) );
		$s['choice']    = in_array( $choice, $langs, true ) ? $choice : '';
		$s['showUfi']   = ! empty( $post['show_ufi'] );
		$s['open']      = in_array( $post['open'] ?? '', array( 'auto', 'open', 'closed' ), true ) ? (string) $post['open'] : 'auto';
		$s['title']     = $text( $post['title'] ?? '' );
		$s['cartLine']  = ! empty( $post['cart_line'] );
		$s['gpsr']      = array(
			'enabled'       => ! empty( $gpsr['enabled'] ),
			'manufacturer'  => $text( $gpsr['manufacturer'] ?? '', true ),
			'euResponsible' => $text( $gpsr['eu_responsible'] ?? '', true ),
		);
		return $s;
	}

	/**
	 * Supplier as one line ("Name, address, phone"), '' when no name.
	 *
	 * @param array $s Settings.
	 * @return string Line.
	 */
	public static function supplierLine( array $s ): string {
		$sup = (array) ( $s['supplier'] ?? array() );
		if ( '' === trim( (string) ( $sup['name'] ?? '' ) ) ) {
			return '';
		}
		$parts = array_filter(
			array( (string) $sup['name'], str_replace( "\n", ', ', (string) ( $sup['address'] ?? '' ) ), (string) ( $sup['phone'] ?? '' ) ),
			static function ( $p ) {
				return '' !== trim( $p );
			}
		);
		return implode( ', ', $parts );
	}

	/**
	 * Settings of a plugin (defaults merged).
	 *
	 * @param string $prefix Prefix.
	 * @return array Settings.
	 */
	public static function load( string $prefix ): array {
		$saved = get_option( $prefix . '_settings', array() );
		return array_replace_recursive( self::defaults(), is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Saves the settings.
	 *
	 * @param string $prefix Prefix.
	 * @param array  $s      Settings.
	 */
	public static function save( string $prefix, array $s ): void {
		update_option( $prefix . '_settings', $s, true );
	}
}
