<?php
/**
 * Products, categories, tags and tax classes of the store, for the exemption screens.
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\DeliveryFee;

use Cfb\Emballage\Admin\AttributeSchema;

/**
 * WordPress glue, tested end to end (T229). Product ids are read without loading the products, so
 * a count stays cheap on a large catalog; the home screen still loads it after the page, with a
 * placeholder, because a store of 50 000 products takes a moment.
 */
final class Catalog {

	/**
	 * Product statuses counted (all but the trash and auto-drafts).
	 */
	const STATUSES = array( 'publish', 'private', 'draft', 'pending', 'future' );

	/**
	 * Categories and tags of products.
	 *
	 * @return array List of array( 'by' => 'category'|'tag', 'id' => int, 'name' => string ).
	 */
	public static function terms(): array {
		$out = array();
		foreach ( array(
			'category' => 'product_cat',
			'tag'      => 'product_tag',
		) as $by => $taxonomy ) {
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
					'number'     => 500,
				)
			);
			if ( is_wp_error( $terms ) ) {
				continue;
			}
			foreach ( (array) $terms as $t ) {
				$out[] = array(
					'by'   => $by,
					'id'   => (int) $t->term_id,
					'name' => html_entity_decode( (string) $t->name, ENT_QUOTES, 'UTF-8' ),
				);
			}
		}
		return $out;
	}

	/**
	 * Tax classes of the store, standard first.
	 *
	 * @return array Slug => name.
	 */
	public static function taxClasses(): array {
		$out = array( Exemptions::STANDARD_CLASS => __( 'Standard rate', 'tribino' ) );
		if ( class_exists( '\WC_Tax' ) ) {
			foreach ( \WC_Tax::get_tax_rate_classes() as $c ) {
				$out[ (string) $c->slug ] = (string) $c->name;
			}
		}
		return $out;
	}

	/**
	 * Name of the products of a group, for the lists: "Category: Food".
	 *
	 * @param array $g     Group.
	 * @param array $terms See terms().
	 * @return string Name, or an empty string when the category or tag no longer exists.
	 */
	public static function groupName( array $g, array $terms ): string {
		if ( 'tax_class' === $g['by'] ) {
			$classes = self::taxClasses();
			/* translators: %s: name of a tax class, such as Reduced rate. */
			return isset( $classes[ $g['term'] ] ) ? sprintf( __( 'Tax class: %s', 'tribino' ), $classes[ $g['term'] ] ) : '';
		}
		foreach ( $terms as $t ) {
			if ( $t['by'] === $g['by'] && (string) $t['id'] === $g['term'] ) {
				/* translators: %s: name of a product category. */
				$category = __( 'Category: %s', 'tribino' );
				/* translators: %s: name of a product tag. */
				$tag = __( 'Tag: %s', 'tribino' );
				return sprintf( 'category' === $g['by'] ? $category : $tag, $t['name'] );
			}
		}
		return '';
	}

	/**
	 * Ids of the products of a group (sub-categories included).
	 *
	 * @param array $g Group.
	 * @return int[] Ids.
	 */
	public static function groupIds( array $g ): array {
		$args = array(
			'post_type'      => 'product',
			'post_status'    => self::STATUSES,
			'fields'         => 'ids',
			'posts_per_page' => -1,
			'no_found_rows'  => true,
		);
		if ( 'tax_class' === $g['by'] ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- counted once, on demand.
			$args['meta_query'] = Exemptions::STANDARD_CLASS === $g['term'] ? array(
				'relation' => 'OR',
				array(
					'key'   => '_tax_class',
					'value' => '',
				),
				array(
					'key'     => '_tax_class',
					'compare' => 'NOT EXISTS',
				),
			) : array(
				array(
					'key'   => '_tax_class',
					'value' => $g['term'],
				),
			);
		} else {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- counted once, on demand.
			$args['tax_query'] = array(
				array(
					'taxonomy'         => 'category' === $g['by'] ? 'product_cat' : 'product_tag',
					'terms'            => array( (int) $g['term'] ),
					'include_children' => true,
				),
			);
		}
		return array_map( 'intval', get_posts( $args ) );
	}

	/**
	 * Ids of the products and variations with their own value of an attribute (product field, CSV).
	 *
	 * @param string $attribute Attribute.
	 * @return int[] Ids.
	 */
	public static function ownIds( string $attribute ): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => array( 'product', 'product_variation' ),
					'post_status'    => self::STATUSES,
					'fields'         => 'ids',
					'posts_per_page' => -1,
					'no_found_rows'  => true,
					'meta_key'       => AttributeSchema::metaKey( $attribute ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- counted once, on demand.
				)
			)
		);
	}

	/**
	 * Number of exempt products of each state: its groups and the products with their own value.
	 *
	 * @param array $fields State => exemption field.
	 * @param array $groups Groups.
	 * @return array State => int.
	 */
	public static function counts( array $fields, array $groups ): array {
		$out = array();
		foreach ( $fields as $state => $f ) {
			$ids = self::ownIds( $f['attribute'] );
			foreach ( $groups as $g ) {
				if ( $g['state'] === $state ) {
					$ids = array_merge( $ids, self::groupIds( $g ) );
				}
			}
			$out[ $state ] = count( array_unique( $ids ) );
		}
		return $out;
	}
}
