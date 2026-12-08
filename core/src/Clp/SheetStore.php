<?php
/**
 * Hazard sheets of the store: a private post type, and the products and variations they are
 * attached to (T330).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Clp;

use Cfb\Emballage\Admin\AttributeSchema;

/**
 * A sheet is a post of the type `<prefix>_sheet` (not public, no address, no REST): a `draft`
 * while its values wait for validation, `publish` once validated. Its meta: the form state
 * (SheetForm), the normalised sheet (SheetValidator), how its SDS was read, the attachment of
 * the SDS in the media library, the time of validation. Products and variations carry the id of
 * their sheet and the `clp_*` attributes (AttachPlan), so the product page (T331) and the engine
 * only read the product.
 */
final class SheetStore {

	/**
	 * Prefix of the plugin (`cfb_clp`).
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * Store of a plugin.
	 *
	 * @param string $prefix Prefix, `[a-z0-9_]`.
	 */
	public function __construct( string $prefix ) {
		$this->prefix = $prefix;
	}

	/**
	 * Post type of the sheets.
	 *
	 * @return string `cfb_clp_sheet`.
	 */
	public function postType(): string {
		return substr( $this->prefix . '_sheet', 0, 20 );
	}

	/**
	 * Registers the post type (`init`).
	 */
	public function register(): void {
		register_post_type(
			$this->postType(),
			array(
				'label'               => __( 'Hazard sheets', 'tribino' ),
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => false,
				'show_in_nav_menus'   => false,
				'show_in_rest'        => false,
				'rewrite'             => false,
				'query_var'           => false,
				'can_export'          => true,
				'supports'            => array( 'title' ),
			)
		);
	}

	/**
	 * Meta key of a sheet.
	 *
	 * @param string $name Name.
	 * @return string Key.
	 */
	private function key( string $name ): string {
		return '_' . $this->prefix . '_' . $name;
	}

	/**
	 * A sheet, or null.
	 *
	 * @param int $id Post id.
	 * @return array|null Array( 'id', 'name', 'status' (draft, publish), 'state', 'sheet',
	 *                    'read' => array( 'status', 'file', 'pages' ), 'attachment', 'validatedAt' ).
	 */
	public function get( int $id ): ?array {
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post instanceof \WP_Post || $this->postType() !== $post->post_type || ! in_array( $post->post_status, array( 'draft', 'publish' ), true ) ) {
			return null;
		}
		$state = get_post_meta( $id, $this->key( 'state' ), true );
		$sheet = get_post_meta( $id, $this->key( 'sheet' ), true );
		$read  = get_post_meta( $id, $this->key( 'read' ), true );
		return array(
			'id'          => $id,
			'name'        => (string) $post->post_title,
			'status'      => (string) $post->post_status,
			'state'       => is_array( $state ) ? $state : SheetForm::blank( (string) $post->post_title ),
			'sheet'       => is_array( $sheet ) ? $sheet : null,
			'read'        => is_array( $read ) ? $read : array(
				'status' => 'manual',
				'file'   => '',
				'pages'  => 0,
			),
			'attachment'  => (int) get_post_meta( $id, $this->key( 'sds' ), true ),
			'validatedAt' => (string) get_post_meta( $id, $this->key( 'validated_at' ), true ),
		);
	}

	/**
	 * All sheets, validated first, by name.
	 *
	 * @return array List of get().
	 */
	public function all(): array {
		$ids = get_posts(
			array(
				'post_type'      => $this->postType(),
				'post_status'    => array( 'draft', 'publish' ),
				'posts_per_page' => 500, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- ids only, a store has tens of sheets; one per SDS.
				'orderby'        => 'title',
				'order'          => 'ASC',
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		$out = array();
		foreach ( $ids as $id ) {
			$s = $this->get( (int) $id );
			if ( null !== $s ) {
				$out[] = $s;
			}
		}
		usort(
			$out,
			static function ( array $a, array $b ): int {
				return array( 'publish' === $a['status'] ? 0 : 1, strtolower( $a['name'] ) ) <=> array( 'publish' === $b['status'] ? 0 : 1, strtolower( $b['name'] ) );
			}
		);
		return $out;
	}

	/**
	 * Validated sheets, id => name (lists of choice).
	 *
	 * @return array Id => name.
	 */
	public function validatedNames(): array {
		$out = array();
		foreach ( $this->all() as $s ) {
			if ( 'publish' === $s['status'] ) {
				$out[ $s['id'] ] = $s['name'];
			}
		}
		return $out;
	}

	/**
	 * New sheet waiting for validation.
	 *
	 * @param array $state      Form state.
	 * @param array $read       Array( 'status', 'file', 'pages' ).
	 * @param int   $attachment Attachment of the SDS, 0.
	 * @return int Post id, 0 on failure.
	 */
	public function createDraft( array $state, array $read, int $attachment ): int {
		$id = wp_insert_post(
			array(
				'post_type'   => $this->postType(),
				'post_status' => 'draft',
				'post_title'  => '' !== $state['name'] ? $state['name'] : __( 'Hazard sheet', 'tribino' ),
			),
			true
		);
		if ( is_wp_error( $id ) || ! $id ) {
			return 0;
		}
		update_post_meta( $id, $this->key( 'state' ), $state );
		update_post_meta( $id, $this->key( 'read' ), $read );
		if ( $attachment > 0 ) {
			update_post_meta( $id, $this->key( 'sds' ), $attachment );
		}
		return (int) $id;
	}

	/**
	 * Saves a validated sheet (`publish`).
	 *
	 * @param int   $id    Sheet.
	 * @param array $state Form state, every value validated.
	 * @param array $sheet Normalised sheet of SheetValidator.
	 */
	public function saveValidated( int $id, array $state, array $sheet ): void {
		wp_update_post(
			array(
				'ID'          => $id,
				'post_title'  => $state['name'],
				'post_status' => 'publish',
			)
		);
		update_post_meta( $id, $this->key( 'state' ), $state );
		update_post_meta( $id, $this->key( 'sheet' ), $sheet );
		update_post_meta( $id, $this->key( 'validated_at' ), gmdate( 'Y-m-d\TH:i:s\Z' ) );
	}

	/**
	 * Deletes a sheet (its SDS stays in the media library).
	 *
	 * @param int $id Sheet.
	 */
	public function delete( int $id ): void {
		if ( null !== $this->get( $id ) ) {
			wp_delete_post( $id, true );
		}
	}

	/**
	 * Products and variations attached to a sheet.
	 *
	 * @param int $id Sheet.
	 * @return int[] Ids.
	 */
	public function attachedIds( int $id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one indexed query on the meta key; no WooCommerce API filters products and variations by a meta value.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND pm.meta_value = %s AND p.post_type IN ('product', 'product_variation') AND p.post_status NOT IN ('trash', 'auto-draft')",
				AttributeSchema::metaKey( AttachPlan::SHEET ),
				AttributeSchema::encode( $id )
			)
		);
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Number of products and variations of each sheet.
	 *
	 * @return array Sheet id => count.
	 */
	public function attachedCounts(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one query for the counters of the list.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.meta_value AS sheet, COUNT(*) AS n FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_type IN ('product', 'product_variation') AND p.post_status NOT IN ('trash', 'auto-draft') GROUP BY pm.meta_value",
				AttributeSchema::metaKey( AttachPlan::SHEET )
			),
			ARRAY_A
		);
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ (int) json_decode( (string) $r['sheet'] ) ] = (int) $r['n'];
		}
		return $out;
	}

	/**
	 * Rows of the catalogue for AttachPlan: products and variations of any status but trash,
	 * their SKU, categories, sheet, nominal quantity and, for a variation, its attribute values
	 * (term names, not slugs: "1,5 l" has the slug "15-l").
	 *
	 * @return array Rows.
	 */
	public function rows(): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- four queries for the whole catalogue instead of one per product.
		$posts = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID AS id, p.post_parent AS parent, p.post_type AS type, p.post_title AS title, MAX(CASE WHEN pm.meta_key = '_sku' THEN pm.meta_value END) AS sku, MAX(CASE WHEN pm.meta_key = %s THEN pm.meta_value END) AS sheet, MAX(CASE WHEN pm.meta_key = %s THEN pm.meta_value END) AS nominal FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key IN ('_sku', %s, %s) WHERE p.post_type IN ('product', 'product_variation') AND p.post_status NOT IN ('trash', 'auto-draft') GROUP BY p.ID, p.post_parent, p.post_type, p.post_title ORDER BY p.post_title, p.ID",
				AttributeSchema::metaKey( AttachPlan::SHEET ),
				AttributeSchema::metaKey( AttachPlan::NOMINAL ),
				AttributeSchema::metaKey( AttachPlan::SHEET ),
				AttributeSchema::metaKey( AttachPlan::NOMINAL )
			),
			ARRAY_A
		);
		$cats  = $wpdb->get_results( "SELECT tr.object_id AS id, tt.term_id AS term FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tt.taxonomy = 'product_cat'", ARRAY_A );
		$attrs = $wpdb->get_results( "SELECT pm.post_id AS id, pm.meta_key AS k, pm.meta_value AS v FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.post_type = 'product_variation' AND pm.meta_key LIKE 'attribute\\_%'", ARRAY_A );
		$terms = $wpdb->get_results( "SELECT tt.taxonomy AS tax, t.slug AS slug, t.name AS name FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE tt.taxonomy LIKE 'pa\\_%'", ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		$by_cat = array();
		foreach ( (array) $cats as $c ) {
			$by_cat[ (int) $c['id'] ][] = (int) $c['term'];
		}
		$names = array();
		foreach ( (array) $terms as $t ) {
			$names[ $t['tax'] . '|' . $t['slug'] ] = (string) $t['name'];
		}
		$by_attr = array();
		foreach ( (array) $attrs as $a ) {
			$tax                         = substr( (string) $a['k'], strlen( 'attribute_' ) );
			$by_attr[ (int) $a['id'] ][] = $names[ $tax . '|' . $a['v'] ] ?? (string) $a['v'];
		}
		$out = array();
		foreach ( (array) $posts as $p ) {
			$id      = (int) $p['id'];
			$variant = 'product_variation' === $p['type'];
			$out[]   = array(
				'id'      => $id,
				'parent'  => $variant ? (int) $p['parent'] : 0,
				'type'    => $variant ? 'variation' : 'product',
				'title'   => (string) $p['title'],
				'sku'     => (string) $p['sku'],
				'cats'    => $by_cat[ $variant ? (int) $p['parent'] : $id ] ?? array(),
				'sheet'   => null === $p['sheet'] ? 0 : (int) json_decode( (string) $p['sheet'] ),
				'nominal' => null === $p['nominal'] ? '' : (string) \Cfb\Emballage\Woo\CartInput::decodeAttribute( $p['nominal'] ),
				'attrs'   => $by_attr[ $id ] ?? array(),
			);
		}
		return $out;
	}

	/**
	 * Public address of the SDS of a sheet, when the merchant links it on the product page.
	 *
	 * @param array $sheet Sheet of get().
	 * @return string|null Address.
	 */
	public function sdsUrl( array $sheet ): ?string {
		if ( $sheet['attachment'] <= 0 || empty( $sheet['state']['linkSds'] ) ) {
			return null;
		}
		$url = wp_get_attachment_url( $sheet['attachment'] );
		return is_string( $url ) && '' !== $url ? $url : null;
	}

	/**
	 * Attributes a validated sheet writes on its products.
	 *
	 * @param array $sheet Sheet of get().
	 * @return array Attribute => value or null.
	 */
	public function values( array $sheet ): array {
		return AttachPlan::values( $sheet['id'], (array) $sheet['sheet'], $this->sdsUrl( $sheet ) );
	}

	/**
	 * Writes attributes on a product or variation (saved by the caller).
	 *
	 * @param \WC_Product $product Product.
	 * @param array       $values  Attribute => value, null removes.
	 */
	public static function write( $product, array $values ): void {
		foreach ( $values as $key => $value ) {
			if ( null === $value ) {
				$product->delete_meta_data( AttributeSchema::metaKey( $key ) );
			} else {
				$product->update_meta_data( AttributeSchema::metaKey( $key ), AttributeSchema::encode( $value ) );
			}
		}
	}

	/**
	 * Sheet attached to a product or variation (its own, not its product's), 0.
	 *
	 * @param \WC_Product $product Product.
	 * @return int Sheet id.
	 */
	public static function sheetOf( $product ): int {
		return (int) \Cfb\Emballage\Woo\CartInput::decodeAttribute( $product->get_meta( AttributeSchema::metaKey( AttachPlan::SHEET ), true, 'edit' ) );
	}
}
