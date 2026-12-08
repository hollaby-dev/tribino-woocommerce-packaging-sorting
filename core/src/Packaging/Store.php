<?php
/**
 * Storage of the packaging plugin: templates, shipping packaging, copies on products (T223).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Packaging;

/**
 * Templates in one option (`<prefix>_templates`, id => template with its history, not autoloaded:
 * only the admin reads it); shipping packaging in `<prefix>_shipping` (read by the cart); the copy
 * of the version in use in the meta `_cfb_packaging` of a product, or of a variation that has its
 * own packaging (the variation copy wins over the product's). Writes go through the post meta
 * API with the JSON slashed, so quotes and backslashes of names survive.
 */
final class Store {

	/** Meta of the copy (product or variation). */
	const META = '_cfb_packaging';

	/** Products written per request at most (apply, update): well under the time of a shared host. */
	const MAX_WRITES = 500;

	/**
	 * Prefix.
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * Materials and wording.
	 *
	 * @var PackagingData
	 */
	private $data;

	/**
	 * Storage of a plugin.
	 *
	 * @param string        $prefix Prefix.
	 * @param PackagingData $data   Materials.
	 */
	public function __construct( string $prefix, PackagingData $data ) {
		$this->prefix = $prefix;
		$this->data   = $data;
	}

	/**
	 * Allowed material codes, with "requested".
	 *
	 * @return string[] Codes.
	 */
	public function materialCodes(): array {
		return array_merge( $this->data->materials(), array( $this->data->requested() ) );
	}

	/**
	 * Templates read, by name; unreadable ones counted.
	 *
	 * @return array Array( 'templates' => id => template, 'unreadable' => int ).
	 */
	public function templates(): array {
		$raw = get_option( $this->prefix . '_templates', array() );
		$out = array();
		$bad = 0;
		foreach ( is_array( $raw ) ? $raw : array() as $id => $t ) {
			$parsed = Templates::parse( (string) $id, $t, $this->materialCodes() );
			if ( null === $parsed ) {
				++$bad;
				continue;
			}
			$out[ (string) $id ] = $parsed;
		}
		uasort(
			$out,
			static function ( $a, $b ): int {
				return strcasecmp( $a['name'], $b['name'] );
			}
		);
		return array(
			'templates'  => $out,
			'unreadable' => $bad,
		);
	}

	/**
	 * Saves a template (others untouched, unreadable ones kept as they are).
	 *
	 * @param array $t Template.
	 * @return bool True when written.
	 */
	public function saveTemplate( array $t ): bool {
		$raw = get_option( $this->prefix . '_templates', array() );
		$raw = is_array( $raw ) ? $raw : array();
		$id  = $t['id'];
		unset( $t['id'] );
		$raw[ $id ] = $t;
		update_option( $this->prefix . '_templates', $raw, false );
		return is_array( get_option( $this->prefix . '_templates' )[ $id ] ?? null );
	}

	/**
	 * Deletes a template; products keep their copy.
	 *
	 * @param string $id Id.
	 */
	public function deleteTemplate( string $id ): void {
		$raw = get_option( $this->prefix . '_templates', array() );
		if ( is_array( $raw ) && isset( $raw[ $id ] ) ) {
			unset( $raw[ $id ] );
			update_option( $this->prefix . '_templates', $raw, false );
		}
	}

	/**
	 * Shipping packaging.
	 *
	 * @return array Array( 'config' => array|null, 'unreadable' => bool ).
	 */
	public function shipping(): array {
		$raw    = get_option( $this->prefix . '_shipping', null );
		$config = Shipping::decode( $raw, $this->materialCodes(), $this->data->requested() );
		return array(
			'config'     => $config,
			'unreadable' => null === $config && null !== $raw && false !== $raw,
		);
	}

	/**
	 * Saves the shipping packaging; null removes it.
	 *
	 * @param array|null $config Configuration.
	 */
	public function saveShipping( ?array $config ): void {
		if ( null === $config ) {
			delete_option( $this->prefix . '_shipping' );
			return;
		}
		update_option( $this->prefix . '_shipping', $config, true );
	}

	/**
	 * Copy of a product or variation; null without one.
	 *
	 * @param int $post_id Post.
	 * @return array|null Copy.
	 */
	public static function copyOf( int $post_id ): ?array {
		return Templates::readCopy( get_post_meta( $post_id, self::META, true ) );
	}

	/**
	 * Copy shown for a product or a variation: its own, else its parent's.
	 *
	 * @param \WC_Product $product Product.
	 * @return array|null Copy.
	 */
	public static function shownCopy( \WC_Product $product ): ?array {
		$own = self::copyOf( $product->get_id() );
		if ( null !== $own || ! $product->get_parent_id() ) {
			return $own;
		}
		return self::copyOf( $product->get_parent_id() );
	}

	/**
	 * Writes the copy of a template on posts (products or variations).
	 *
	 * @param array $t   Template.
	 * @param int[] $ids Posts.
	 * @return int Posts written.
	 */
	public function apply( array $t, array $ids ): int {
		$json = (string) wp_json_encode( Templates::copy( $t, $this->data->materialsVersion(), $this->data->requested() ) );
		$done = 0;
		foreach ( array_slice( array_values( array_unique( array_map( 'intval', $ids ) ) ), 0, self::MAX_WRITES ) as $id ) {
			if ( $id <= 0 || ! in_array( get_post_type( $id ), array( 'product', 'product_variation' ), true ) ) {
				continue;
			}
			update_post_meta( $id, self::META, wp_slash( $json ) );
			++$done;
		}
		return $done;
	}

	/**
	 * Removes the copy of a post.
	 *
	 * @param int $id Post.
	 */
	public static function clear( int $id ): void {
		delete_post_meta( $id, self::META );
	}

	/**
	 * Every post carrying a copy, with its parent and the raw value.
	 *
	 * @return array List of array( 'id', 'parent', 'type', 'raw' ).
	 */
	public static function rawItems(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one read of the copies for the screen; no cache needed.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT pm.post_id AS id, p.post_parent AS parent, p.post_type AS type, pm.meta_value AS raw FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_type IN ('product','product_variation') AND p.post_status NOT IN ('trash','auto-draft') ORDER BY pm.post_id", self::META ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Items for Templates::usage().
	 *
	 * @param array $raw Rows of rawItems().
	 * @return array List of array( 'id', 'copy' ).
	 */
	public static function usageItems( array $raw ): array {
		$out = array();
		foreach ( $raw as $r ) {
			$out[] = array(
				'id'   => (int) $r['id'],
				'copy' => Templates::readCopy( $r['raw'] ),
			);
		}
		return $out;
	}

	/**
	 * Products of the catalogue (not trashed), and those described (own copy or a variation's).
	 *
	 * @param array $raw Rows of rawItems().
	 * @return array Array( 'total', 'described' ).
	 */
	public static function coverage( array $raw ): array {
		$described = array();
		foreach ( $raw as $r ) {
			$described[ 'product_variation' === $r['type'] ? (int) $r['parent'] : (int) $r['id'] ] = true;
		}
		$counts = wp_count_posts( 'product' );
		$total  = 0;
		foreach ( array( 'publish', 'draft', 'pending', 'private', 'future' ) as $status ) {
			$total += (int) ( $counts->$status ?? 0 );
		}
		return array(
			'total'     => $total,
			'described' => count( $described ),
		);
	}
}
