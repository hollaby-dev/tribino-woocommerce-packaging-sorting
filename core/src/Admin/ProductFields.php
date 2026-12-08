<?php
/**
 * Attribute fields on the product edit screen and on each variation (docs/03-woocommerce.md 2.2).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Admin;

/**
 * Fields in the "General" tab of the product (`woocommerce_product_options_general_product_data`)
 * and in each variation (`woocommerce_product_after_variable_attributes`). Saved through the
 * product object (`woocommerce_admin_process_product_object`,
 * `woocommerce_admin_process_variation_object`), after the nonce check of WooCommerce. An
 * empty variation field inherits the value of the product (`Woo\CartInput`).
 */
final class ProductFields {

	/**
	 * Attributes asked by the plugin.
	 *
	 * @var AttributeSchema
	 */
	private $schema;

	/**
	 * Prefix of the HTML ids and form names (`cfb_consigne`).
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * Title of the field group.
	 *
	 * @var string
	 */
	private $title;

	/**
	 * Fields of one plugin.
	 *
	 * @param AttributeSchema $schema Attributes.
	 * @param string          $prefix Prefix of ids and names, `[a-z0-9_]`.
	 * @param string          $title  Title of the group, translated by the plugin.
	 */
	public function __construct( AttributeSchema $schema, string $prefix, string $title ) {
		$this->schema = $schema;
		$this->prefix = $prefix;
		$this->title  = $title;
	}

	/**
	 * Hooks the fields into the product screen.
	 */
	public function register(): void {
		add_action( 'woocommerce_product_options_general_product_data', array( $this, 'renderProduct' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'saveProduct' ) );
		add_action( 'woocommerce_product_after_variable_attributes', array( $this, 'renderVariation' ), 10, 3 );
		add_action( 'woocommerce_admin_process_variation_object', array( $this, 'saveVariation' ), 10, 2 );
	}

	/**
	 * Fields of the product.
	 */
	public function renderProduct(): void {
		global $product_object;
		$product = $product_object instanceof \WC_Product ? $product_object : null;
		echo '<div class="options_group" id="' . esc_attr( $this->prefix . '_product_fields' ) . '">';
		echo '<p class="form-field" id="' . esc_attr( $this->prefix . '_product_fields_title' ) . '"><strong>' . esc_html( $this->title ) . '</strong></p>';
		foreach ( $this->schema->fields() as $key => $f ) {
			$value = $product ? $this->stored( $product, $key ) : '';
			$id    = $this->prefix . '_' . $key;
			$this->field( $f, $id, $id, $value, __( 'Not set', 'tribino' ), 'form-field' );
		}
		echo '</div>';
	}

	/**
	 * Fields of a variation.
	 *
	 * @param int      $loop      Index of the variation in the form.
	 * @param array    $data      Variation data (unused).
	 * @param \WP_Post $variation Variation post.
	 */
	public function renderVariation( $loop, $data, $variation ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassBeforeLastUsed -- signature of the hook.
		$product = wc_get_product( $variation->ID );
		$loop    = (int) $loop;
		echo '<div class="' . esc_attr( $this->prefix . '_variation_fields' ) . '" id="' . esc_attr( $this->prefix . '_variation_fields_' . $loop ) . '">';
		echo '<p class="form-row form-row-full" id="' . esc_attr( $this->prefix . '_variation_fields_title_' . $loop ) . '"><strong>' . esc_html( $this->title ) . '</strong></p>';
		foreach ( $this->schema->fields() as $key => $f ) {
			$value = $product ? $this->stored( $product, $key ) : '';
			$this->field( $f, $this->prefix . '_' . $key . '_' . $loop, $this->prefix . '_' . $key . '[' . $loop . ']', $value, __( 'Same as the product', 'tribino' ), 'form-row form-row-full' );
		}
		echo '</div>';
	}

	/**
	 * Saves the fields of the product.
	 *
	 * @param \WC_Product $product Product being saved.
	 */
	public function saveProduct( $product ): void {
		foreach ( array_keys( $this->schema->fields() ) as $key ) {
			$name = $this->prefix . '_' . $key;
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checks woocommerce_meta_nonce before this hook.
			$raw = isset( $_POST[ $name ] ) ? sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) : '';
			$this->apply( $product, $key, $raw );
		}
	}

	/**
	 * Saves the fields of a variation.
	 *
	 * @param \WC_Product_Variation $variation Variation being saved.
	 * @param int                   $i         Index of the variation in the form.
	 */
	public function saveVariation( $variation, $i ): void {
		foreach ( array_keys( $this->schema->fields() ) as $key ) {
			$name = $this->prefix . '_' . $key;
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checks the save-variations nonce before this hook.
			$raw = isset( $_POST[ $name ][ $i ] ) ? sanitize_text_field( wp_unslash( $_POST[ $name ][ $i ] ) ) : '';
			$this->apply( $variation, $key, $raw );
		}
	}

	/**
	 * Writes one attribute; an invalid value keeps the stored one and says why.
	 *
	 * @param \WC_Product $product Product.
	 * @param string      $key     Attribute.
	 * @param string      $raw     Form value.
	 */
	private function apply( $product, string $key, string $raw ): void {
		$r = $this->schema->parse( $key, $raw );
		if ( ! $r['ok'] ) {
			SaveRefusal::add(
				sprintf(
					/* translators: 1: field label, 2: product name. */
					__( '%1$s of "%2$s" was not saved: the value is not valid.', 'tribino' ),
					$this->schema->fields()[ $key ]['label'],
					$product->get_name()
				)
			);
			return;
		}
		if ( $r['clear'] ) {
			$product->delete_meta_data( AttributeSchema::metaKey( $key ) );
		} else {
			$product->update_meta_data( AttributeSchema::metaKey( $key ), AttributeSchema::encode( $r['value'] ) );
		}
	}

	/**
	 * Form text of the stored value.
	 *
	 * @param \WC_Product $product Product.
	 * @param string      $key     Attribute.
	 * @return string Text.
	 */
	private function stored( $product, string $key ): string {
		$raw = $product->get_meta( AttributeSchema::metaKey( $key ), true, 'edit' );
		return AttributeSchema::formText( \Cfb\Emballage\Woo\CartInput::decodeAttribute( $raw ) );
	}

	/**
	 * One field, with the helpers of WooCommerce (label, description, id).
	 *
	 * @param array  $f       Definition.
	 * @param string $id      HTML id.
	 * @param string $name    Form name.
	 * @param string $value   Current text.
	 * @param string $placeholder Label of the empty choice.
	 * @param string $wrapper Class of the wrapper.
	 */
	private function field( array $f, string $id, string $name, string $value, string $placeholder, string $wrapper ): void {
		$common = array(
			'id'            => $id,
			'name'          => $name,
			'label'         => $f['label'],
			'value'         => $value,
			'wrapper_class' => $wrapper,
			'desc_tip'      => isset( $f['help'] ),
			'description'   => $f['help'] ?? '',
		);
		if ( 'choice' === $f['type'] || 'boolean' === $f['type'] ) {
			$options = 'boolean' === $f['type'] ? array( 'yes' => __( 'Yes', 'tribino' ) ) : $f['options'];
			woocommerce_wp_select( $common + array( 'options' => array( '' => $placeholder ) + $options ) );
			return;
		}
		$attributes = 'integer' === $f['type'] ? array(
			'min'  => (string) ( $f['min'] ?? 0 ),
			'step' => '1',
		) : array();
		if ( isset( $f['max'] ) ) {
			$attributes['max'] = (string) $f['max'];
		}
		woocommerce_wp_text_input(
			$common + array(
				'type'              => array(
					'integer' => 'number',
					'date'    => 'date',
				)[ $f['type'] ] ?? 'text',
				'placeholder'       => $placeholder,
				'custom_attributes' => $attributes,
			)
		);
	}
}
