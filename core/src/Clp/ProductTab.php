<?php
/**
 * "Hazard (CLP)" tab of the product, and the hazard sheet of each variation (T330).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Clp;

use Cfb\Emballage\Admin\AttributeSchema;
use Cfb\Emballage\Woo\CartInput;

/**
 * The tab shows the hazard sheet of the product (pictograms, signal word, codes), lets the
 * merchant choose another validated sheet or none, and set the nominal quantity. A variation
 * gets the same two fields in its panel. The rule of AttachPlan holds here too: one sheet per
 * product, a refused choice keeps the previous one and says why.
 */
final class ProductTab {

	/**
	 * Prefix of the plugin.
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * Sheets.
	 *
	 * @var SheetStore
	 */
	private $store;

	/**
	 * Tables, or null.
	 *
	 * @var ClpData|null
	 */
	private $data;

	/**
	 * Address of the SVG files.
	 *
	 * @var string
	 */
	private $assets;

	/**
	 * Tab of a plugin.
	 *
	 * @param string       $prefix Prefix.
	 * @param SheetStore   $store  Sheets.
	 * @param ClpData|null $data   Tables.
	 * @param string       $assets Address of the SVG files.
	 */
	public function __construct( string $prefix, SheetStore $store, ?ClpData $data, string $assets ) {
		$this->prefix = $prefix;
		$this->store  = $store;
		$this->data   = $data;
		$this->assets = $assets;
	}

	/**
	 * Hooks the tab, the variation fields and their saving.
	 */
	public function register(): void {
		add_filter( 'woocommerce_product_data_tabs', array( $this, 'tab' ) );
		add_action( 'woocommerce_product_data_panels', array( $this, 'render' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save' ) );
		add_action( 'woocommerce_product_after_variable_attributes', array( $this, 'renderVariation' ), 10, 3 );
		add_action( 'woocommerce_admin_process_variation_object', array( $this, 'saveVariation' ), 10, 2 );
	}

	/**
	 * Tab "Hazard (CLP)".
	 *
	 * @param array $tabs Tabs.
	 * @return array Tabs.
	 */
	public function tab( $tabs ) {
		$tabs[ $this->prefix ] = array(
			'label'    => __( 'Hazard (CLP)', 'tribino' ),
			'target'   => $this->prefix . '_panel',
			'class'    => array(),
			'priority' => 75,
		);
		return $tabs;
	}

	/**
	 * Stored nominal quantity.
	 *
	 * @param \WC_Product $product Product.
	 * @return string Quantity.
	 */
	private static function nominal( $product ): string {
		return (string) CartInput::decodeAttribute( $product->get_meta( AttributeSchema::metaKey( AttachPlan::NOMINAL ), true, 'edit' ) );
	}

	/**
	 * Select of the validated sheets.
	 *
	 * @param string $name    Field name.
	 * @param string $id      Id.
	 * @param int    $current Current sheet.
	 * @param array  $names   Id => name.
	 * @param string $help    Id of the help.
	 */
	private function select( string $name, string $id, int $current, array $names, string $help ): void {
		echo '<select name="' . esc_attr( $name ) . '" id="' . esc_attr( $id ) . '" class="select short" aria-describedby="' . esc_attr( $help ) . '">';
		echo '<option value="0" id="' . esc_attr( $id . '-none' ) . '">' . esc_html__( 'No hazard sheet', 'tribino' ) . '</option>';
		foreach ( $names as $sid => $label ) {
			echo '<option value="' . esc_attr( (string) $sid ) . '" id="' . esc_attr( $id . '-' . $sid ) . '"' . selected( $current, (int) $sid, false ) . '>' . esc_html( $label ) . '</option>';
		}
		if ( $current > 0 && ! isset( $names[ $current ] ) ) {
			echo '<option value="' . esc_attr( (string) $current ) . '" id="' . esc_attr( $id . '-' . $current ) . '" selected>' . esc_html__( 'Deleted hazard sheet', 'tribino' ) . '</option>';
		}
		echo '</select>';
	}

	/**
	 * Panel of the tab.
	 */
	public function render(): void {
		global $product_object;
		$product = $product_object instanceof \WC_Product ? $product_object : null;
		$id      = $this->prefix . '_panel';
		echo '<div id="' . esc_attr( $id ) . '" class="panel woocommerce_options_panel hidden">';
		if ( null === $this->data ) {
			echo '<p class="form-field" id="' . esc_attr( $id . '_error' ) . '" role="alert">' . esc_html__( 'The plugin could not read its tables of official CLP texts, so no hazard sheet can be shown for now. Reinstall the plugin; if it happens again, contact support.', 'tribino' ) . '</p></div>';
			return;
		}
		$names   = $this->store->validatedNames();
		$current = $product ? SheetStore::sheetOf( $product ) : 0;
		$screen  = SheetsScreen::url( $this->prefix );
		echo '<div class="options_group" id="' . esc_attr( $id . '_fields' ) . '">';
		echo '<p class="form-field" id="' . esc_attr( $id . '_intro' ) . '">' . esc_html__( 'Hazardous mixtures sold online show the pictograms, signal word and statements of their label (CLP Article 48a). Choose the hazard sheet of this product; leave "No hazard sheet" when the safety data sheet says it is not classified.', 'tribino' ) . '</p>';
		if ( array() === $names && 0 === $current ) {
			echo '<p class="form-field" id="' . esc_attr( $id . '_empty' ) . '">' . esc_html__( 'No validated hazard sheet yet.', 'tribino' ) . ' <a href="' . esc_url( \Cfb\Emballage\Core::pro() ? SheetsScreen::url( $this->prefix, array( 'view' => 'import' ) ) : SheetsScreen::url( $this->prefix ) ) . '" id="' . esc_attr( $id . '_import' ) . '">' . esc_html( \Cfb\Emballage\Core::pro() ? __( 'Import a safety data sheet', 'tribino' ) : __( 'Enter a hazard sheet', 'tribino' ) ) . '</a></p>';
		} else {
			echo '<p class="form-field" id="' . esc_attr( $id . '_sheet_row' ) . '"><label for="' . esc_attr( $this->prefix . '_sheet' ) . '" id="' . esc_attr( $id . '_sheet_label' ) . '">' . esc_html__( 'Hazard sheet', 'tribino' ) . '</label>';
			$this->select( $this->prefix . '_sheet', $this->prefix . '_sheet', $current, $names, $id . '_sheet_help' );
			echo '<span class="description" id="' . esc_attr( $id . '_sheet_help' ) . '">' . esc_html__( 'Sheets are made from safety data sheets in Products > Hazard sheets.', 'tribino' ) . '</span></p>';
		}
		$nominal = $product ? self::nominal( $product ) : '';
		$guess   = $product ? AttachPlan::quantityIn( $product->get_name() ) : null;
		echo '<p class="form-field" id="' . esc_attr( $id . '_nominal_row' ) . '"><label for="' . esc_attr( $this->prefix . '_nominal' ) . '" id="' . esc_attr( $id . '_nominal_label' ) . '">' . esc_html__( 'Nominal quantity', 'tribino' ) . '</label>';
		echo '<input type="text" class="short" name="' . esc_attr( $this->prefix . '_nominal' ) . '" id="' . esc_attr( $this->prefix . '_nominal' ) . '" value="' . esc_attr( $nominal ) . '" maxlength="40" placeholder="' . esc_attr( null !== $guess ? $guess : '200 ml' ) . '" aria-describedby="' . esc_attr( $id . '_nominal_help' ) . '">';
		echo '<span class="description" id="' . esc_attr( $id . '_nominal_help' ) . '">' . esc_html__( 'As on the label, for example 200 ml or 500 g. Variations with their own size have their own field.', 'tribino' ) . '</span></p>';
		echo '</div>';
		$sheet = $current > 0 ? $this->store->get( $current ) : null;
		if ( $current > 0 && ( null === $sheet || 'publish' !== $sheet['status'] ) ) {
			echo '<p class="form-field cfb-clp-warning" id="' . esc_attr( $id . '_gone' ) . '" role="alert">' . esc_html__( 'The hazard sheet of this product was deleted: the product page shows no hazard information. Choose another sheet or "No hazard sheet".', 'tribino' ) . '</p>';
		} elseif ( null !== $sheet && is_array( $sheet['sheet'] ) ) {
			$this->summary( $id . '_summary', $sheet );
		}
		if ( $product && $product->is_type( 'variable' ) ) {
			echo '<p class="form-field" id="' . esc_attr( $id . '_variations' ) . '">' . esc_html__( 'Variations take the hazard sheet of the product. A variation with another fragrance or mixture gets its own sheet in the Variations tab; the product then has none.', 'tribino' ) . '</p>';
		}
		echo '<p class="form-field" id="' . esc_attr( $id . '_screen' ) . '"><a href="' . esc_url( $screen ) . '" id="' . esc_attr( $id . '_screen_link' ) . '">' . esc_html__( 'All hazard sheets', 'tribino' ) . '</a></p>';
		echo '</div>';
	}

	/**
	 * What the sheet says: pictograms, signal word, codes, link to change it.
	 *
	 * @param string $id    Id base.
	 * @param array  $sheet Sheet.
	 */
	private function summary( string $id, array $sheet ): void {
		$s      = $sheet['sheet'];
		$lang   = strtolower( substr( (string) get_locale(), 0, 2 ) );
		$lang   = in_array( $lang, $this->data->languages(), true ) ? $lang : 'en';
		$signal = array(
			'danger'    => __( 'Danger', 'tribino' ),
			'attention' => __( 'Warning', 'tribino' ),
		);
		echo '<div class="options_group" id="' . esc_attr( $id ) . '">';
		echo '<p class="form-field" id="' . esc_attr( $id . '_pictos' ) . '">';
		foreach ( (array) $s['pictograms'] as $code ) {
			echo '<img src="' . esc_url( $this->assets . strtolower( (string) $code ) . '.svg' ) . '" width="40" height="40" alt="' . esc_attr( $this->data->pictogramAlt( (string) $code, $lang ) ) . '" id="' . esc_attr( $id . '_' . strtolower( (string) $code ) ) . '"> ';
		}
		echo '<strong id="' . esc_attr( $id . '_signal' ) . '">' . esc_html( $signal[ (string) $s['signal'] ] ?? __( 'No signal word', 'tribino' ) ) . '</strong></p>';
		echo '<p class="form-field" id="' . esc_attr( $id . '_codes' ) . '">' . esc_html( implode( ' ', array_merge( (array) $s['h'], (array) $s['euh'], (array) $s['p'] ) ) ) . '</p>';
		echo '<p class="form-field" id="' . esc_attr( $id . '_edit' ) . '"><a href="' . esc_url(
			SheetsScreen::url(
				$this->prefix,
				array(
					'view'  => 'edit',
					'sheet' => $sheet['id'],
				)
			)
		) . '" id="' . esc_attr( $id . '_edit_link' ) . '">' . esc_html__( 'Edit this hazard sheet (all its products follow)', 'tribino' ) . '</a></p>';
		echo '</div>';
	}

	/**
	 * Sheet and nominal quantity of a variation.
	 *
	 * @param int      $loop      Index of the variation.
	 * @param array    $data      Data (unused).
	 * @param \WP_Post $variation Variation.
	 */
	public function renderVariation( $loop, $data, $variation ): void {
		$product = wc_get_product( $variation->ID );
		if ( ! $product || null === $this->data ) {
			return;
		}
		$loop    = (int) $loop;
		$id      = $this->prefix . '_v_' . $loop;
		$names   = $this->store->validatedNames();
		$current = SheetStore::sheetOf( $product );
		echo '<div class="cfb-clp-variation" id="' . esc_attr( $id ) . '">';
		if ( array() !== $names || $current > 0 ) {
			echo '<p class="form-row form-row-first" id="' . esc_attr( $id . '_sheet_row' ) . '"><label for="' . esc_attr( $id . '_sheet' ) . '" id="' . esc_attr( $id . '_sheet_label' ) . '">' . esc_html__( 'Hazard sheet (CLP)', 'tribino' ) . '</label>';
			$this->select( $this->prefix . '_v_sheet[' . $loop . ']', $id . '_sheet', $current, $names, $id . '_sheet_help' );
			echo '<span class="description" id="' . esc_attr( $id . '_sheet_help' ) . '">' . esc_html__( 'Only if this variation has another mixture than the product.', 'tribino' ) . '</span></p>';
		}
		$guess = null;
		foreach ( $product->get_attributes() as $value ) {
			$guess = null === $guess && is_string( $value ) ? AttachPlan::quantityIn( str_replace( '-', ' ', $value ) ) : $guess;
		}
		echo '<p class="form-row form-row-last" id="' . esc_attr( $id . '_nominal_row' ) . '"><label for="' . esc_attr( $id . '_nominal' ) . '" id="' . esc_attr( $id . '_nominal_label' ) . '">' . esc_html__( 'Nominal quantity', 'tribino' ) . '</label>';
		echo '<input type="text" class="short" name="' . esc_attr( $this->prefix . '_v_nominal[' . $loop . ']' ) . '" id="' . esc_attr( $id . '_nominal' ) . '" value="' . esc_attr( self::nominal( $product ) ) . '" maxlength="40" placeholder="' . esc_attr( null !== $guess ? $guess : '200 ml' ) . '"></p>';
		echo '</div>';
	}

	/**
	 * Saves the sheet and nominal quantity of the product (the product is saved by WooCommerce).
	 *
	 * @param \WC_Product $product Product.
	 */
	public function save( $product ): void {
		if ( $product instanceof \WC_Product_Variation || null === $this->data ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce checks woocommerce_meta_nonce before this hook.
		$nominal = isset( $_POST[ $this->prefix . '_nominal' ] ) ? sanitize_text_field( wp_unslash( $_POST[ $this->prefix . '_nominal' ] ) ) : null;
		$sheet   = isset( $_POST[ $this->prefix . '_sheet' ] ) ? absint( $_POST[ $this->prefix . '_sheet' ] ) : null;
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$this->apply( $product, $sheet, $nominal, 'product' );
	}

	/**
	 * Saves the sheet and nominal quantity of a variation.
	 *
	 * @param \WC_Product_Variation $variation Variation.
	 * @param int                   $i         Index in the request.
	 */
	public function saveVariation( $variation, $i ): void {
		if ( null === $this->data ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce checks the save-variations nonce before this hook.
		$nominals = isset( $_POST[ $this->prefix . '_v_nominal' ] ) && is_array( $_POST[ $this->prefix . '_v_nominal' ] ) ? map_deep( wp_unslash( $_POST[ $this->prefix . '_v_nominal' ] ), 'sanitize_text_field' ) : array();
		$sheets   = isset( $_POST[ $this->prefix . '_v_sheet' ] ) && is_array( $_POST[ $this->prefix . '_v_sheet' ] ) ? map_deep( wp_unslash( $_POST[ $this->prefix . '_v_sheet' ] ), 'sanitize_text_field' ) : array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$nominal = isset( $nominals[ $i ] ) ? sanitize_text_field( (string) $nominals[ $i ] ) : null;
		$sheet   = isset( $sheets[ $i ] ) ? absint( $sheets[ $i ] ) : null;
		$this->apply( $variation, $sheet, $nominal, 'variation' );
	}

	/**
	 * Writes a choice, unless it breaks "one sheet per product".
	 *
	 * @param \WC_Product $product Product or variation.
	 * @param int|null    $sheet   Sheet chosen, 0 for none, null when not sent.
	 * @param string|null $nominal Quantity, null when not sent.
	 * @param string      $type    `product` or `variation`.
	 */
	private function apply( $product, ?int $sheet, ?string $nominal, string $type ): void {
		if ( null !== $nominal ) {
			$nominal = substr( trim( $nominal ), 0, 40 );
			SheetStore::write( $product, array( AttachPlan::NOMINAL => '' === $nominal ? null : $nominal ) );
		}
		$current = SheetStore::sheetOf( $product );
		if ( null === $sheet || $sheet === $current ) {
			return;
		}
		if ( 0 === $sheet ) {
			SheetStore::write( $product, AttachPlan::cleared() );
			return;
		}
		$chosen = $this->store->get( $sheet );
		if ( null === $chosen || 'publish' !== $chosen['status'] ) {
			return;
		}
		$target = array(
			'id'     => $product->get_id(),
			'parent' => 'variation' === $type ? $product->get_parent_id() : 0,
			'type'   => $type,
			'sheet'  => $current,
		);
		$status = AttachPlan::status( $target, $this->relatives( $product, $type ), $sheet );
		if ( 'conflict' === $status['status'] ) {
			$other = $this->store->get( $status['from'] );
			\Cfb\Emballage\Admin\SaveRefusal::add( Messages::conflict( $status['reason'], null !== $other ? $other['name'] : '#' . $status['from'] ) );
			return;
		}
		SheetStore::write( $product, $this->store->values( $chosen ) );
	}

	/**
	 * Rows AttachPlan::status() needs: the variations of a product, or the product of a variation.
	 *
	 * @param \WC_Product $product Product or variation.
	 * @param string      $type    Type.
	 * @return array Rows.
	 */
	private function relatives( $product, string $type ): array {
		$rows = array();
		$ids  = 'variation' === $type ? array( $product->get_parent_id() ) : $product->get_children();
		foreach ( $ids as $rid ) {
			$p = wc_get_product( $rid );
			if ( $p ) {
				$rows[] = array(
					'id'     => $p->get_id(),
					'parent' => 'variation' === $type ? 0 : $product->get_id(),
					'type'   => 'variation' === $type ? 'product' : 'variation',
					'sheet'  => SheetStore::sheetOf( $p ),
				);
			}
		}
		return $rows;
	}
}
