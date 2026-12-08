<?php
/**
 * Settings view of the hazard sheets screen (T331).
 *
 * @package Cfb\Emballage
 */

namespace Cfb\Emballage\Clp;

/**
 * Supplier, languages, display, cart line, GPSR block. Every element has an id; works without
 * JavaScript.
 */
final class SettingsView {

	/**
	 * The form.
	 *
	 * @param string  $id    Id base.
	 * @param array   $s     Settings.
	 * @param ClpData $data  Tables.
	 * @param string  $nonce Nonce field (HTML).
	 */
	public static function render( string $id, array $s, ClpData $data, string $nonce ): void {
		echo '<form method="post" id="' . esc_attr( $id ) . '">' . $nonce; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- output of wp_nonce_field().

		// Supplier.
		echo '<fieldset class="cfb-box" id="' . esc_attr( $id . '-supplier' ) . '"><legend class="cfb-legend" id="' . esc_attr( $id . '-supplier-legend' ) . '">' . esc_html__( 'Supplier', 'tribino' ) . '</legend>';
		echo '<p class="description" id="' . esc_attr( $id . '-supplier-help' ) . '">' . esc_html__( 'Shown with the hazard information of every product, as on the label: who places the product on the market in the EU (CLP Article 17(1)(a)).', 'tribino' ) . '</p>';
		self::text( $id . '-supplier-name', 'supplier[name]', __( 'Name', 'tribino' ), (string) $s['supplier']['name'], 'Hollaby Candles GmbH' );
		self::area( $id . '-supplier-address', 'supplier[address]', __( 'Address', 'tribino' ), (string) $s['supplier']['address'] );
		self::text( $id . '-supplier-phone', 'supplier[phone]', __( 'Telephone', 'tribino' ), (string) $s['supplier']['phone'], '+49 30 1234567' );
		echo '</fieldset>';

		// Languages.
		echo '<fieldset class="cfb-box" id="' . esc_attr( $id . '-langs' ) . '"><legend class="cfb-legend" id="' . esc_attr( $id . '-langs-legend' ) . '">' . esc_html__( 'Languages', 'tribino' ) . '</legend>';
		$modes = array(
			'auto'   => __( 'Automatic: the official languages of the delivery country of the customer (CLP Article 17(2)); the language of your store outside the EU', 'tribino' ),
			'manual' => __( 'Always the languages ticked below (the first one shown, the others under a selector)', 'tribino' ),
		);
		foreach ( $modes as $mode => $label ) {
			echo '<p id="' . esc_attr( $id . '-langs-' . $mode . '-row' ) . '"><label id="' . esc_attr( $id . '-langs-' . $mode . '-label' ) . '"><input type="radio" name="languages" value="' . esc_attr( $mode ) . '" id="' . esc_attr( $id . '-langs-' . $mode ) . '"' . checked( $s['languages'], $mode, false ) . '> ' . esc_html( $label ) . '</label></p>';
		}
		echo '<ul class="cfb-langs" id="' . esc_attr( $id . '-langs-list' ) . '">';
		foreach ( $data->languages() as $l ) {
			echo '<li id="' . esc_attr( $id . '-lang-' . $l . '-item' ) . '"><label id="' . esc_attr( $id . '-lang-' . $l . '-label' ) . '"><input type="checkbox" name="list[]" value="' . esc_attr( $l ) . '" id="' . esc_attr( $id . '-lang-' . $l ) . '"' . checked( in_array( $l, (array) $s['list'], true ), true, false ) . '> <span lang="' . esc_attr( $l ) . '" id="' . esc_attr( $id . '-lang-' . $l . '-name' ) . '">' . esc_html( $data->languageName( $l ) ) . '</span></label></li>';
		}
		echo '</ul>';
		echo '<p id="' . esc_attr( $id . '-choice-row' ) . '"><label class="cfb-label" for="' . esc_attr( $id . '-choice' ) . '" id="' . esc_attr( $id . '-choice-label' ) . '">' . esc_html__( 'Where one language is enough (Luxembourg: German or French)', 'tribino' ) . '</label>';
		echo '<select name="choice" id="' . esc_attr( $id . '-choice' ) . '"><option value="" id="' . esc_attr( $id . '-choice-store' ) . '">' . esc_html__( 'The language of my store, else the first', 'tribino' ) . '</option>';
		foreach ( array( 'de', 'fr' ) as $l ) {
			echo '<option value="' . esc_attr( $l ) . '" id="' . esc_attr( $id . '-choice-' . $l ) . '"' . selected( $s['choice'], $l, false ) . '>' . esc_html( $data->languageName( $l ) ) . '</option>';
		}
		echo '</select></p>';
		echo '</fieldset>';

		// Display.
		echo '<fieldset class="cfb-box" id="' . esc_attr( $id . '-display' ) . '"><legend class="cfb-legend" id="' . esc_attr( $id . '-display-legend' ) . '">' . esc_html__( 'Display', 'tribino' ) . '</legend>';
		self::text( $id . '-title', 'title', __( 'Title of the block', 'tribino' ), (string) $s['title'], __( 'Hazard information', 'tribino' ) );
		echo '<p class="description" id="' . esc_attr( $id . '-title-help' ) . '">' . esc_html__( 'Empty: "Hazard information" in the language of the block.', 'tribino' ) . '</p>';
		echo '<p id="' . esc_attr( $id . '-open-row' ) . '"><label class="cfb-label" for="' . esc_attr( $id . '-open' ) . '" id="' . esc_attr( $id . '-open-label' ) . '">' . esc_html__( 'Statements', 'tribino' ) . '</label><select name="open" id="' . esc_attr( $id . '-open' ) . '">';
		$opens = array(
			'auto'   => __( 'Open on computers, folded on phones', 'tribino' ),
			'open'   => __( 'Always open', 'tribino' ),
			'closed' => __( 'Always folded', 'tribino' ),
		);
		foreach ( $opens as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '" id="' . esc_attr( $id . '-open-' . $value ) . '"' . selected( $s['open'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></p>';
		self::box( $id . '-ufi', 'show_ufi', __( 'Show the UFI of the product', 'tribino' ), ! empty( $s['showUfi'] ) );
		self::box( $id . '-cart', 'cart_line', __( 'Add a line to the cart: "Hazardous products in your cart", with a link to each', 'tribino' ), ! empty( $s['cartLine'] ) );
		echo '<p class="description" id="' . esc_attr( $id . '-display-help' ) . '">' . esc_html__( 'Pictograms and signal word always stay visible. The block uses the colours and font of your theme.', 'tribino' ) . '</p>';
		echo '</fieldset>';

		// GPSR.
		echo '<fieldset class="cfb-box" id="' . esc_attr( $id . '-gpsr' ) . '"><legend class="cfb-legend" id="' . esc_attr( $id . '-gpsr-legend' ) . '">' . esc_html__( 'Product safety (GPSR)', 'tribino' ) . '</legend>';
		self::box( $id . '-gpsr-enabled', 'gpsr[enabled]', __( 'Show the manufacturer and the responsible person in the EU (GPSR Article 19): in the hazard block, and on its own on products without a hazard sheet for customers in the EU', 'tribino' ), ! empty( $s['gpsr']['enabled'] ) );
		self::area( $id . '-gpsr-manufacturer', 'gpsr[manufacturer]', __( 'Manufacturer: name, postal address, e-mail or website', 'tribino' ), (string) $s['gpsr']['manufacturer'] );
		self::area( $id . '-gpsr-eu', 'gpsr[eu_responsible]', __( 'Responsible person in the EU, if the manufacturer is outside the EU', 'tribino' ), (string) $s['gpsr']['euResponsible'] );
		echo '</fieldset>';

		echo '<p class="submit" id="' . esc_attr( $id . '-actions' ) . '"><button type="submit" class="button button-primary" name="cfb_do" value="settings" id="' . esc_attr( $id . '-save' ) . '">' . esc_html__( 'Save the settings', 'tribino' ) . '</button></p>';
		echo '</form>';
	}

	/**
	 * One-line field.
	 *
	 * @param string $id          Id.
	 * @param string $name        Name.
	 * @param string $label       Label.
	 * @param string $value       Value.
	 * @param string $placeholder Example.
	 */
	private static function text( string $id, string $name, string $label, string $value, string $placeholder = '' ): void {
		echo '<p id="' . esc_attr( $id . '-row' ) . '"><label class="cfb-label" for="' . esc_attr( $id ) . '" id="' . esc_attr( $id . '-label' ) . '">' . esc_html( $label ) . '</label><input type="text" class="regular-text" name="' . esc_attr( $name ) . '" id="' . esc_attr( $id ) . '" value="' . esc_attr( $value ) . '" placeholder="' . esc_attr( $placeholder ) . '" maxlength="' . esc_attr( (string) Settings::MAX ) . '"></p>';
	}

	/**
	 * Several lines.
	 *
	 * @param string $id    Id.
	 * @param string $name  Name.
	 * @param string $label Label.
	 * @param string $value Value.
	 */
	private static function area( string $id, string $name, string $label, string $value ): void {
		echo '<p id="' . esc_attr( $id . '-row' ) . '"><label class="cfb-label" for="' . esc_attr( $id ) . '" id="' . esc_attr( $id . '-label' ) . '">' . esc_html( $label ) . '</label><textarea class="large-text" rows="3" name="' . esc_attr( $name ) . '" id="' . esc_attr( $id ) . '" maxlength="' . esc_attr( (string) Settings::MAX ) . '">' . esc_textarea( $value ) . '</textarea></p>';
	}

	/**
	 * Check box.
	 *
	 * @param string $id    Id.
	 * @param string $name  Name.
	 * @param string $label Label.
	 * @param bool   $on    Ticked.
	 */
	private static function box( string $id, string $name, string $label, bool $on ): void {
		echo '<p id="' . esc_attr( $id . '-row' ) . '"><label id="' . esc_attr( $id . '-label' ) . '"><input type="checkbox" name="' . esc_attr( $name ) . '" value="1" id="' . esc_attr( $id ) . '"' . checked( $on, true, false ) . '> ' . esc_html( $label ) . '</label></p>';
	}
}
