<?php
/**
 * "Packaging" tab of the product, variation choice and bulk action (T223).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Packaging;

/**
 * The merchant picks the template of a product in its "Packaging" tab; a variation can take
 * another one ("Same as the product" by default). Saving writes the copy of the version in use;
 * a product that keeps its template keeps its copy, unless "Show the current version" is ticked
 * (same rule as the Shopify screen: editing a template never changes products by itself). In the
 * product list, "Set packaging template" in Bulk actions opens the templates screen with the
 * products ticked. A preview shows what customers of each country of the rules see.
 */
final class ProductPanel {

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
	 * Storage.
	 *
	 * @var Store
	 */
	private $store;

	/**
	 * Rule bundle.
	 *
	 * @var array
	 */
	private $bundle;

	/**
	 * Templates screen (bulk choice).
	 *
	 * @var TemplatesScreen
	 */
	private $screen;

	/**
	 * Templates read once per request.
	 *
	 * @var array|null
	 */
	private $templates = null;

	/**
	 * Panel of a plugin.
	 *
	 * @param string          $prefix Prefix.
	 * @param PackagingData   $data   Materials.
	 * @param Store           $store  Storage.
	 * @param array           $bundle Rule bundle.
	 * @param TemplatesScreen $screen Templates screen.
	 */
	public function __construct( string $prefix, PackagingData $data, Store $store, array $bundle, TemplatesScreen $screen ) {
		$this->prefix = $prefix;
		$this->data   = $data;
		$this->store  = $store;
		$this->bundle = $bundle;
		$this->screen = $screen;
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_filter( 'woocommerce_product_data_tabs', array( $this, 'tab' ) );
		add_action( 'woocommerce_product_data_panels', array( $this, 'render' ) );
		add_action( 'woocommerce_process_product_meta', array( $this, 'save' ), 20 );
		add_action( 'woocommerce_product_after_variable_attributes', array( $this, 'renderVariation' ), 20, 3 );
		add_action( 'woocommerce_save_product_variation', array( $this, 'saveVariation' ), 20, 2 );
	}

	/**
	 * Templates.
	 *
	 * @return array Id => template.
	 */
	private function templates(): array {
		if ( null === $this->templates ) {
			$this->templates = $this->store->templates()['templates'];
		}
		return $this->templates;
	}

	/**
	 * Tab.
	 *
	 * @param array $tabs Tabs.
	 * @return array Tabs.
	 */
	public function tab( $tabs ) {
		$tabs[ $this->prefix ] = array(
			'label'    => __( 'Packaging', 'tribino' ),
			'target'   => $this->prefix . '_panel',
			'class'    => array(),
			'priority' => 76,
		);
		return $tabs;
	}

	/**
	 * Select of the templates.
	 *
	 * @param string $id      Id.
	 * @param string $name    Field name.
	 * @param string $current Template id selected.
	 * @param string $none_label Label of the empty choice.
	 * @return string HTML.
	 */
	private function select( string $id, string $name, string $current, string $none_label ): string {
		$h = '<select name="' . esc_attr( $name ) . '" id="' . esc_attr( $id ) . '"><option value="" id="' . esc_attr( $id . '-none' ) . '">' . esc_html( $none_label ) . '</option>';
		foreach ( $this->templates() as $tid => $t ) {
			$h .= '<option value="' . esc_attr( $tid ) . '" id="' . esc_attr( $id . '-' . $tid ) . '"' . selected( $current, $tid, false ) . '>' . esc_html( $t['name'] ) . '</option>';
		}
		if ( '' !== $current && ! isset( $this->templates()[ $current ] ) ) {
			// Template deleted: the copy stays until another template is chosen.
			$h .= '<option value="' . esc_attr( $current ) . '" id="' . esc_attr( $id . '-deleted' ) . '" selected>' . esc_html__( 'Deleted template (packaging kept)', 'tribino' ) . '</option>';
		}
		return $h . '</select>';
	}

	/**
	 * State of a copy: version shown, outdated, template deleted, missing parts, Info-tri.
	 *
	 * @param string     $id   Id base.
	 * @param array|null $copy Copy.
	 * @param string     $name Field name of the "update" box.
	 */
	private function state( string $id, ?array $copy, string $name ): void {
		if ( null === $copy ) {
			return;
		}
		$tpl = $copy['template'];
		$t   = $this->templates()[ $tpl['id'] ] ?? null;
		/* translators: 1: version number, 2: template name, 3: date. */
		echo '<p class="cfb-pk-panel__state" id="' . esc_attr( $id . '-shown' ) . '">' . esc_html( sprintf( __( 'Shows version %1$d of "%2$s", in use since %3$s.', 'tribino' ), $tpl['version'], $tpl['name'], TemplatesScreen::day( $tpl['since'] ) ) ) . '</p>';
		if ( null === $t ) {
			echo '<p class="cfb-pk-panel__state" id="' . esc_attr( $id . '-deleted' ) . '">' . esc_html__( 'This template was deleted: the product keeps the packaging written before. Choose another template to change it.', 'tribino' ) . '</p>';
		} elseif ( $tpl['revision'] < $t['revision'] ) {
			$v = Templates::current( $t );
			/* translators: 1: version number, 2: date. */
			echo '<p class="cfb-pk-panel__state" id="' . esc_attr( $id . '-outdated' ) . '"><label id="' . esc_attr( $id . '-update-label' ) . '"><input type="checkbox" value="1" name="' . esc_attr( $name ) . '" id="' . esc_attr( $id . '-update' ) . '"> ' . esc_html( sprintf( __( 'The template changed: show its current version (%1$d, since %2$s)', 'tribino' ), $v['version'], TemplatesScreen::day( $v['since'] ) ) ) . '</label></p>';
		}
		if ( $copy['missing'] > 0 ) {
			/* translators: %d: number of parts. */
			echo '<p class="cfb-pk-panel__state" id="' . esc_attr( $id . '-missing' ) . '">' . esc_html( sprintf( _n( '%d part waits for the manufacturer.', '%d parts wait for the manufacturer.', $copy['missing'], 'tribino' ), $copy['missing'] ) ) . '</p>';
		}
		if ( $copy['packaging'] && ! $copy['packaging_glass_beverage'] && array() === $copy['packaging_fr_info_tri'] ) {
			echo '<p class="cfb-pk-panel__state" id="' . esc_attr( $id . '-infotri' ) . '">' . esc_html__( 'Info-tri missing: customers in France see nothing for this product. Add the Info-tri lines to the template, then update its products.', 'tribino' ) . '</p>';
		}
	}

	/**
	 * Panel.
	 */
	public function render(): void {
		global $product_object;
		$product = $product_object instanceof \WC_Product ? $product_object : null;
		$p       = $this->prefix;
		$copy    = null !== $product && $product->get_id() ? Store::copyOf( $product->get_id() ) : null;
		echo '<div id="' . esc_attr( $p . '_panel' ) . '" class="panel woocommerce_options_panel hidden cfb-pk-panel">';
		echo '<p class="cfb-pk-panel__intro" id="' . esc_attr( $p . '_intro' ) . '">' . esc_html__( 'Choose the packaging this product ships in. Customers see how to sort it on the product page, apart from the description: in France, the Info-tri copied from the packaging.', 'tribino' ) . '</p>';
		if ( array() === $this->templates() ) {
			echo '<p class="cfb-pk-panel__state" id="' . esc_attr( $p . '_no_template' ) . '">' . esc_html__( 'No packaging template yet.', 'tribino' ) . ' <a id="' . esc_attr( $p . '_create' ) . '" href="' . esc_url( TemplatesScreen::url( $p, array( 'view' => 'new' ) ) ) . '">' . esc_html__( 'Create template', 'tribino' ) . '</a></p>';
		} else {
			echo '<p class="cfb-pk-panel__row" id="' . esc_attr( $p . '_template_row' ) . '"><label for="' . esc_attr( $p . '_template' ) . '" id="' . esc_attr( $p . '_template_label' ) . '">' . esc_html__( 'Packaging template', 'tribino' ) . '</label>' . $this->select( $p . '_template', $p . '_template', null !== $copy ? $copy['template']['id'] : '', __( 'No packaging described', 'tribino' ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- select() escapes every value.
			echo '<input type="hidden" name="' . esc_attr( $p . '_seen' ) . '" value="1" id="' . esc_attr( $p . '_seen' ) . '">';
			$this->state( $p . '_state', $copy, $p . '_update' );
			echo '<p class="cfb-pk-panel__state" id="' . esc_attr( $p . '_manage' ) . '"><a id="' . esc_attr( $p . '_manage_link' ) . '" href="' . esc_url( TemplatesScreen::url( $p ) ) . '">' . esc_html__( 'Manage packaging templates', 'tribino' ) . '</a></p>';
		}
		if ( null !== $product && $product->is_type( 'variable' ) ) {
			echo '<p class="cfb-pk-panel__state" id="' . esc_attr( $p . '_variations' ) . '">' . esc_html__( 'A variation shipped in other packaging can take its own template in its Variations panel.', 'tribino' ) . '</p>';
		}
		$this->preview( $p . '_preview', $copy );
		echo '<style id="' . esc_attr( $p . '_panel_style' ) . '">' . self::css( $p ) . InfoTri::css() . '</style>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static CSS, prefix made of [a-z_].
		echo '</div>';
	}

	/**
	 * Countries where a rule shows the Info-tri (from the rules, never in the code).
	 *
	 * @return string[] Country codes.
	 */
	private function countries(): array {
		$out = array();
		foreach ( InfoTri::activeRules( $this->bundle ) as $r ) {
			foreach ( (array) ( $r['productData'] ?? array() ) as $d ) {
				if ( InfoTri::ATTRIBUTE === ( $d['attribute'] ?? '' ) ) {
					$out = array_merge( $out, array_keys( (array) ( $r['display']['languages']['byCountry'] ?? array() ) ) );
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * What customers of each country of the rules see (saved copy).
	 *
	 * @param string     $id   Id base.
	 * @param array|null $copy Copy.
	 */
	private function preview( string $id, ?array $copy ): void {
		if ( null === $copy ) {
			return;
		}
		$rules = InfoTri::activeRules( $this->bundle );
		$all   = function_exists( 'WC' ) && WC()->countries ? WC()->countries->get_countries() : array();
		foreach ( $this->countries() as $country ) {
			$shown = InfoTri::decide( $rules, $copy, $country, \Cfb\Emballage\Clock::today() );
			$cid   = $id . '_' . strtolower( $country );
			/* translators: %s: country name, as in the WooCommerce settings ("France"). */
			echo '<div class="cfb-pk-panel__preview" id="' . esc_attr( $cid ) . '"><p id="' . esc_attr( $cid . '_title' ) . '"><strong id="' . esc_attr( $cid . '_title_text' ) . '">' . esc_html( sprintf( __( 'What customers in %s see (saved packaging)', 'tribino' ), self::countryName( $country, $all ) ) ) . '</strong></p>';
			if ( null === $shown ) {
				echo '<p id="' . esc_attr( $cid . '_nothing' ) . '">' . esc_html__( 'Nothing: glass beverage packaging, or no Info-tri line yet.', 'tribino' ) . '</p>';
			} else {
				echo InfoTri::html( str_replace( '_', '-', $cid ) . '-block', $shown, (array) ( $this->bundle['texts'] ?? array() ), $this->data ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- InfoTri escapes every value.
			}
			echo '</div>';
		}
	}

	/**
	 * Name of a country as the WooCommerce settings write it ("France", not "FR"), its code when
	 * WooCommerce does not know it (T356, as the toys tab of T355).
	 *
	 * @param string $code      ISO code.
	 * @param array  $countries Code => name (`WC()->countries->get_countries()`).
	 * @return string Name.
	 */
	public static function countryName( string $code, array $countries ): string {
		$name = isset( $countries[ $code ] ) ? trim( html_entity_decode( wp_strip_all_tags( (string) $countries[ $code ] ), ENT_QUOTES, 'UTF-8' ) ) : '';
		return '' !== $name ? $name : $code;
	}

	/**
	 * Saves the template of a product (after WooCommerce saved it).
	 *
	 * @param int $post_id Product.
	 */
	public function save( $post_id ): void {
		$p = $this->prefix;
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce checks woocommerce_meta_nonce before this hook.
		if ( ! isset( $_POST[ $p . '_seen' ] ) ) {
			return;
		}
		$tid    = sanitize_key( wp_unslash( (string) ( $_POST[ $p . '_template' ] ?? '' ) ) );
		$update = ! empty( $_POST[ $p . '_update' ] );
		// phpcs:enable
		$this->write( (int) $post_id, $tid, $update );
	}

	/**
	 * Writes, keeps or clears the copy of a post for a chosen template.
	 *
	 * @param int    $post_id Post.
	 * @param string $tid     Template chosen ('' for none).
	 * @param bool   $update  Write the current version even when the template is the same.
	 */
	private function write( int $post_id, string $tid, bool $update ): void {
		if ( '' === $tid ) {
			Store::clear( $post_id );
			return;
		}
		$t = $this->templates()[ $tid ] ?? null;
		if ( null === $t ) {
			return;
		}
		$copy = Store::copyOf( $post_id );
		if ( null !== $copy && $copy['template']['id'] === $tid && ! $update ) {
			return;
		}
		$this->store->apply( $t, array( $post_id ) );
	}

	/**
	 * Choice of a variation.
	 *
	 * @param int      $loop      Index of the variation.
	 * @param array    $data      Variation data.
	 * @param \WP_Post $variation Variation.
	 */
	public function renderVariation( $loop, $data, $variation ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- signature of the hook.
		if ( array() === $this->templates() ) {
			return;
		}
		$vid  = (int) $variation->ID;
		$copy = Store::copyOf( $vid );
		$id   = $this->prefix . '_variation_' . $vid;
		echo '<div class="form-row form-row-full cfb-pk-variation" id="' . esc_attr( $id ) . '"><label for="' . esc_attr( $id . '_template' ) . '" id="' . esc_attr( $id . '_label' ) . '">' . esc_html__( 'Packaging template', 'tribino' ) . '</label> ';
		echo $this->select( $id . '_template', $this->prefix . '_variation_template[' . (int) $loop . ']', null !== $copy ? $copy['template']['id'] : '', __( 'Same as the product', 'tribino' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- select() escapes every value.
		$this->state( $id . '_state', $copy, $this->prefix . '_variation_update[' . (int) $loop . ']' );
		echo '</div>';
	}

	/**
	 * Saves the choice of a variation.
	 *
	 * @param int $variation_id Variation.
	 * @param int $i            Index in the form.
	 */
	public function saveVariation( $variation_id, $i ): void {
		$p = $this->prefix;
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce checks the nonce of the variations before this hook.
		if ( ! isset( $_POST[ $p . '_variation_template' ] ) || ! is_array( $_POST[ $p . '_variation_template' ] ) ) {
			return;
		}
		$tid    = sanitize_key( wp_unslash( (string) ( $_POST[ $p . '_variation_template' ][ $i ] ?? '' ) ) );
		$update = ! empty( $_POST[ $p . '_variation_update' ][ $i ] );
		// phpcs:enable
		$this->write( (int) $variation_id, $tid, $update );
	}



	/**
	 * Style of the panel.
	 *
	 * @param string $p Prefix.
	 * @return string CSS.
	 */
	public static function css( string $p ): string {
		$s = '#' . $p . '_panel';
		return $s . '{padding:0 12px 12px}'
			. $s . ' p{padding-left:0 !important}'
			. $s . ' .cfb-pk-panel__row label{float:none;width:auto;margin:0 8px 0 0;display:inline-block;font-weight:600}'
			. $s . ' .cfb-pk-panel__row select{float:none;max-width:100%}'
			. $s . ' .cfb-pk-panel__state label{float:none;width:auto;margin:0;display:inline}'
			. $s . ' .cfb-pk-panel__preview{border:1px solid #dcdcde;margin:12px 0;padding:4px 12px}';
	}
}
